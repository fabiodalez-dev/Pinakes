<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\BookVisibility;
use App\Support\SchemaInfo;
use mysqli;

/** Never include these rows in shared book DTOs. */
final class ReaderJournal
{
    /** The last save was refused because the entry had changed meanwhile. */
    public bool $conflict = false;

    public function __construct(private mysqli $db, private int $reader)
    {
    }

    /** What a form was filled with. An entry not saved yet has a revision too. */
    public static function revision(?array $row): string
    {
        if (!isset($row['session_no'])) {
            return 'new';
        }
        return md5(json_encode([(int) $row['session_no'], (string) $row['state'], (string) $row['unit'],
            $row['progress'] === null ? null : (int) $row['progress'], (string) $row['note']], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Suggestions are private. Copying one requires a separate save in the journal. */
    public function clubPositions(int $book): array
    {
        if ($book < 1 || $this->reader < 1 || !SchemaInfo::hasTable($this->db, 'bookclub_progress')) {
            return [];
        }
        try {
            $stmt = $this->db->prepare("SELECT c.name, p.percent
                FROM bookclub_progress p JOIN bookclub_books b ON b.id=p.club_book_id
                JOIN bookclub_clubs c ON c.id=b.club_id AND c.deleted_at IS NULL AND c.is_active=1
                JOIN bookclub_members m ON m.club_id=b.club_id AND m.user_id=p.user_id AND m.status='active'
                JOIN plugins pl ON pl.name='book-club' AND pl.is_active=1
                WHERE p.user_id=? AND b.libro_id=? AND p.percent BETWEEN 0 AND 100
                ORDER BY p.updated_at DESC, p.id DESC LIMIT 10");
            $stmt->execute([$this->reader, $book]);
            return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('Club reading suggestions unavailable');
            return [];
        }
    }

    public function entries(int $selected = 0): array
    {
        if ($this->reader < 1 || !SchemaInfo::hasTable($this->db, 'reader_journal')) {
            return [];
        }
        $visible = BookVisibility::catalogue($this->db, 'l');
        $stmt = $this->db->prepare("SELECT j.id, j.session_no, j.state, j.unit, j.progress, j.note, j.updated_at,
                l.id AS libro_id, l.titolo, l.numero_pagine, l.tipo_media
            FROM reader_journal j JOIN libri l ON l.id = j.libro_id
            WHERE j.utente_id = ? AND l.deleted_at IS NULL AND $visible
            ORDER BY (l.id = ?) DESC, j.updated_at DESC, j.id DESC LIMIT 50");
        $stmt->execute([$this->reader, $selected]);
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        if ($selected > 0 && (int) ($rows[0]['libro_id'] ?? 0) !== $selected) {
            $stmt = $this->db->prepare("SELECT l.id AS libro_id, l.titolo, l.numero_pagine, l.tipo_media
                FROM libri l WHERE l.id = ? AND l.deleted_at IS NULL AND $visible");
            $stmt->execute([$selected]);
            if ($book = $stmt->get_result()->fetch_assoc()) {
                array_unshift($rows, $book + ['state' => 'reading', 'unit' => $book['tipo_media'] === 'libro' ? 'pages' : 'minutes']);
            }
        }
        return $rows;
    }

    public static function total(string $unit, array $row): ?int
    {
        if ($unit === 'percent') {
            return 100;
        }
        if ($unit !== 'pages' || $row['tipo_media'] !== 'libro') {
            return null;
        }
        $pages = (int) $row['numero_pagine'];
        return $pages > 0 ? $pages : null;
    }

    public function save(array $input): bool
    {
        $this->conflict = false;
        $book = filter_var($input['book'] ?? null, FILTER_VALIDATE_INT);
        $session = filter_var($input['session'] ?? null, FILTER_VALIDATE_INT);
        $unit = $input['unit'] ?? '';
        $state = $input['state'] ?? '';
        $note = $input['note'] ?? '';
        if (is_string($note)) {
            $note = str_replace(["\r\n", "\r"], "\n", $note);
        }
        // The old position may exceed a corrected page count. A restart discards it.
        $restart = ($input['action'] ?? '') === 'restart';
        $raw = $restart ? '' : ($input['progress'] ?? '');
        $value = $raw === '' ? null : filter_var($raw, FILTER_VALIDATE_INT);
        if ($this->reader < 1 || !$book || $book < 1 || !$session || $session < 1
            || !in_array($state, ['next', 'reading', 'finished', 'stopped'], true)
            || !in_array($unit, ['pages', 'minutes', 'percent'], true)
            || !is_string($note) || mb_strlen($note) > 4000
            || $value === false || ($value !== null && ($value < 0 || $value > 999999))
            || !SchemaInfo::hasTable($this->db, 'reader_journal')) {
            return false;
        }
        $visible = BookVisibility::catalogue($this->db, 'l');
        $this->db->begin_transaction();
        try {
            $stmt = $this->db->prepare("SELECT l.tipo_media, l.numero_pagine FROM libri l
                WHERE l.id = ? AND l.deleted_at IS NULL AND $visible FOR UPDATE");
            $stmt->execute([$book]);
            $row = $stmt->get_result()->fetch_assoc();
            $total = $row ? self::total($unit, $row) : null;
            if (!$row || ($total !== null && $value !== null && $value > $total)) {
                $this->db->rollback();
                return false;
            }
            $stmt = $this->db->prepare('SELECT session_no, state, unit, progress, note FROM reader_journal
                WHERE utente_id = ? AND libro_id = ? ORDER BY session_no DESC LIMIT 1 FOR UPDATE');
            $stmt->execute([$this->reader, $book]);
            $previous = $stmt->get_result()->fetch_assoc();
            $latest = (int) ($previous['session_no'] ?? 1);
            if ($session !== $latest) {
                $this->db->rollback();
                $this->conflict = true;
                return false;
            }
            // A page left open must not overwrite what another one saved. The
            // same form sent twice asks for what is already there: accept it.
            if (isset($input['revision']) && $input['revision'] !== self::revision($previous)) {
                $same = !$restart && $previous && self::revision($previous) === self::revision([
                    'session_no' => $session, 'state' => $state, 'unit' => $unit, 'progress' => $value, 'note' => trim($note),
                ]);
                $this->db->rollback();
                $this->conflict = !$same;
                return $same;
            }
            if ($restart) {
                if (!$previous || !in_array($previous['state'], ['finished', 'stopped'], true)) {
                    $this->db->rollback();
                    return false;
                }
                $session++;
                $state = 'reading';
                $note = '';
                $value = null;
            }
            $stmt = $this->db->prepare('INSERT INTO reader_journal (utente_id, libro_id, session_no, state, unit, progress, note)
                VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE state = VALUES(state), unit = VALUES(unit),
                progress = VALUES(progress), note = VALUES(note)');
            $stmt->execute([$this->reader, $book, $session, $state, $unit, $value, trim($note)]);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }
}
