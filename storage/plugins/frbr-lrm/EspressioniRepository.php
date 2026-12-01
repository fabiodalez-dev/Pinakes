<?php

declare(strict_types=1);

namespace App\Plugins\FrbrLrm;

use mysqli;

/**
 * Data layer for FRBR/LRM Expression (espressioni) records.
 * Soft-delete aware. Prepared statements throughout,
 * except softDelete()'s integer-cast UPDATE.
 */
class EspressioniRepository
{
    public function __construct(private mysqli $db)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function listForOpera(int $operaId): array
    {
        $translatorDisplay = \App\Support\AuthorName::displaySql('t');
        $curatorDisplay = \App\Support\AuthorName::displaySql('c');
        $sql = "SELECT e.*, {$translatorDisplay} AS traduttore_nome, {$curatorDisplay} AS curatore_nome
                FROM espressioni e
                LEFT JOIN autori t ON e.traduttore_autore_id = t.id
                LEFT JOIN autori c ON e.curatore_autore_id = c.id
                WHERE e.opera_id = ? AND e.deleted_at IS NULL
                ORDER BY e.anno_espressione ASC, e.id ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param('i', $operaId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     * @phpstan-impure reads the current row: a write in between changes the answer
     */
    public function getById(int $id): ?array
    {
        // The parent join also hides expressions orphaned by an opera
        // soft-deleted before 1.0.2 (until ensureSchema() heals them).
        $stmt = $this->db->prepare(
            "SELECT e.* FROM espressioni e
               INNER JOIN opere o ON o.id = e.opera_id AND o.deleted_at IS NULL
              WHERE e.id = ? AND e.deleted_at IS NULL LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /** True when a non-deleted espressione with this id realises the given opera. */
    public function belongsToOpera(int $espressioneId, int $operaId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM espressioni e
               INNER JOIN opere o ON o.id = e.opera_id AND o.deleted_at IS NULL
              WHERE e.id = ? AND e.opera_id = ? AND e.deleted_at IS NULL LIMIT 1"
        );
        $stmt->bind_param('ii', $espressioneId, $operaId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $found;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        $sql = "INSERT INTO espressioni
                  (opera_id, lingua, tipo_espressione, traduttore_autore_id, curatore_autore_id,
                   revisore_autore_id, titolo_espressione, anno_espressione, note)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $this->db->prepare($sql);
        $operaId = (int) ($data['opera_id'] ?? 0);
        $lingua = ($data['lingua'] ?? '') !== '' ? (string) $data['lingua'] : null;
        $tipo = (string) ($data['tipo_espressione'] ?? 'testo');
        $trad = !empty($data['traduttore_autore_id']) ? (int) $data['traduttore_autore_id'] : null;
        $cur = !empty($data['curatore_autore_id']) ? (int) $data['curatore_autore_id'] : null;
        $rev = !empty($data['revisore_autore_id']) ? (int) $data['revisore_autore_id'] : null;
        $titolo = ($data['titolo_espressione'] ?? '') !== '' ? (string) $data['titolo_espressione'] : null;
        $anno = ($data['anno_espressione'] ?? '') !== '' ? (int) $data['anno_espressione'] : null;
        $note = ($data['note'] ?? '') !== '' ? (string) $data['note'] : null;
        // 9 params: opera_id(i) lingua(s) tipo(s) trad(i) cur(i) rev(i) titolo(s) anno(i) note(s)
        $stmt->bind_param('issiiisis', $operaId, $lingua, $tipo, $trad, $cur, $rev, $titolo, $anno, $note);
        $stmt->execute();
        $id = (int) $this->db->insert_id;
        $stmt->close();
        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): bool
    {
        $sql = "UPDATE espressioni SET
                  lingua = ?, tipo_espressione = ?, traduttore_autore_id = ?,
                  curatore_autore_id = ?, revisore_autore_id = ?, titolo_espressione = ?,
                  anno_espressione = ?, note = ?, updated_at = NOW()
                WHERE id = ? AND deleted_at IS NULL";
        $stmt = $this->db->prepare($sql);
        $lingua = ($data['lingua'] ?? '') !== '' ? (string) $data['lingua'] : null;
        $tipo = (string) ($data['tipo_espressione'] ?? 'testo');
        $trad = !empty($data['traduttore_autore_id']) ? (int) $data['traduttore_autore_id'] : null;
        $cur = !empty($data['curatore_autore_id']) ? (int) $data['curatore_autore_id'] : null;
        $rev = !empty($data['revisore_autore_id']) ? (int) $data['revisore_autore_id'] : null;
        $titolo = ($data['titolo_espressione'] ?? '') !== '' ? (string) $data['titolo_espressione'] : null;
        $anno = ($data['anno_espressione'] ?? '') !== '' ? (int) $data['anno_espressione'] : null;
        $note = ($data['note'] ?? '') !== '' ? (string) $data['note'] : null;
        // 9 params: lingua(s) tipo(s) trad(i) cur(i) rev(i) titolo(s) anno(i) note(s) id(i)
        $stmt->bind_param('ssiiisisi', $lingua, $tipo, $trad, $cur, $rev, $titolo, $anno, $note, $id);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    public function softDelete(int $id): bool
    {
        $this->db->query("UPDATE libri SET espressione_id = NULL WHERE espressione_id = " . (int) $id);
        $stmt = $this->db->prepare("UPDATE espressioni SET deleted_at = NOW() WHERE id = ?");
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }
}
