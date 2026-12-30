<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\BookVisibility;
use App\Support\SchemaInfo;
use mysqli;

/** Private, account-scoped lists, quotations and catalogue filters. */
final class ReaderItems
{
    public function __construct(private mysqli $db, private int $reader)
    {
    }

    private function available(): bool
    {
        return $this->reader > 0 && SchemaInfo::hasTable($this->db, 'reader_items');
    }

    public function entries(): array
    {
        if (!$this->available()) {
            return [];
        }
        $visible = BookVisibility::catalogue($this->db, 'l');
        $stmt = $this->db->prepare("SELECT i.id, i.kind, i.label, i.libro_id, i.value_text, l.titolo
            FROM reader_items i LEFT JOIN libri l ON l.id = i.libro_id AND l.deleted_at IS NULL AND $visible
            WHERE i.utente_id = ? AND (i.kind = 'search' OR l.id IS NOT NULL)
            ORDER BY i.kind, i.label, i.id DESC");
        $stmt->execute([$this->reader]);
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function submit(array $data): bool
    {
        if (!$this->available()) {
            return false;
        }
        if (isset($data['remove'])) {
            $stmt = $this->db->prepare('DELETE FROM reader_items WHERE id = ? AND utente_id = ?');
            $stmt->execute([(int) filter_var($data['remove'], FILTER_VALIDATE_INT), $this->reader]);
            return $stmt->affected_rows === 1;
        }
        $kind = $data['kind'] ?? '';
        $label = is_string($data['label'] ?? null) ? trim($data['label']) : '';
        $value = is_string($data['value'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $data['value'])) : '';
        if (!in_array($kind, ['list', 'search', 'quote'], true) || $label === '' || mb_strlen($label) > 160 || mb_strlen($value) > 4000) {
            return false;
        }

        $book = null;
        if ($kind === 'search') {
            // Store only public catalogue parameters. No arbitrary redirect URLs.
            parse_str($value, $filters);
            $keys = ['q', 'search', 'genere_id', 'disponibilita', 'editore', 'anno_min', 'anno_max',
                'tipo_media', 'autore_id', 'autore', 'sort'];
            $clean = [];
            foreach ($keys as $key) {
                if (isset($filters[$key]) && is_string($filters[$key]) && trim($filters[$key]) !== '') {
                    $clean[$key] = mb_substr(trim($filters[$key]), 0, 200);
                }
            }
            $value = http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
            if ($value === '') {
                return false;
            }
        } else {
            $book = filter_var($data['book'] ?? null, FILTER_VALIDATE_INT);
            if (!$book || $book < 1 || ($kind === 'quote' && $value === '')) {
                return false;
            }
            $visible = BookVisibility::catalogue($this->db, 'l');
            $stmt = $this->db->prepare("SELECT id FROM libri l WHERE l.id = ? AND l.deleted_at IS NULL AND $visible");
            $stmt->execute([$book]);
            if (!$stmt->get_result()->fetch_row()) {
                return false;
            }
            if ($kind === 'list') {
                $value = '';
            }
        }
        $stmt = $this->db->prepare('INSERT INTO reader_items(utente_id, kind, label, libro_id, value_text)
            SELECT ?, ?, ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM reader_items
            WHERE utente_id = ? AND kind = ? AND label = ? AND libro_id <=> ? AND BINARY value_text = BINARY ?)');
        $params = [$this->reader, $kind, $label, $book, $value];
        $stmt->execute(array_merge($params, $params));
        return true;
    }
}
