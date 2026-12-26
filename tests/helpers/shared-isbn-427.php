<?php
declare(strict_types=1);

/**
 * Fixtures of the tests on multi-volume sets (#427): books whose title starts
 * with a per-run prefix, removed at the end, and valid ISBNs nobody else has.
 *
 * Usage: $x = require __DIR__ . '/helpers/shared-isbn-427.php'; $t = $x->t;
 */

$t = require __DIR__ . '/flows-review-d3.php';
require_once $t->root . '/app/helpers.php';

return new class($t) {
    public \mysqli $db;
    public string $prefix;

    public function __construct(public object $t)
    {
        $this->db = $t->db;
        $this->prefix = 'ZZ_SET427_' . $t->run;
        $db = $this->db;
        $like = $db->real_escape_string($this->prefix) . '%';
        $t->onCleanup(static function () use ($db, $like): void {
            // Soft-deleted books included: everything this run made.
            $ids = array_map(static fn (array $r): int => (int) $r[0], $db->query("SELECT id FROM libri WHERE titolo LIKE '{$like}'")->fetch_all(MYSQLI_NUM));
            if ($ids !== []) {
                $in = implode(',', $ids);
                $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$in})");
                $db->query("DELETE FROM copie WHERE libro_id IN ({$in})");
                $db->query("DELETE FROM libri WHERE id IN ({$in})");
            }
            $db->query("DELETE FROM collane WHERE nome LIKE '{$like}'");
            $db->query("DELETE FROM generi WHERE nome LIKE '{$like}'");
            $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
            $db->query("DELETE FROM autori WHERE nome LIKE '{$like}'");
        });
    }

    public function isbn10(int $n): string
    {
        $nine = str_pad((string) (hexdec(substr($this->t->run, 0, 7)) % 10000000), 7, '0', STR_PAD_LEFT) . sprintf('%02d', $n);
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (10 - $i) * (int) $nine[$i];
        }
        $digit = (11 - $sum % 11) % 11;
        return $nine . ($digit === 10 ? 'X' : (string) $digit);
    }

    public function isbn13(int $n): string
    {
        return (string) \App\Support\IsbnFormatter::isbn10ToIsbn13($this->isbn10($n));
    }

    /** @param array<string, scalar|null> $columns */
    public function book(string $label, array $columns = []): int
    {
        $set = "titolo = '" . $this->db->real_escape_string($this->title($label)) . "', copie_totali = 1, copie_disponibili = 1";
        foreach ($columns as $column => $value) {
            $set .= ", `{$column}` = " . ($value === null ? 'NULL' : "'" . $this->db->real_escape_string((string) $value) . "'");
        }
        $this->db->query("INSERT INTO libri SET {$set}");
        $id = (int) $this->db->insert_id;
        \App\Support\SearchIndexBuilder::rebuild($this->db, $id);
        return $id;
    }

    public function title(string $label): string
    {
        return "{$this->prefix} {$label}";
    }

    /** @return array<string, mixed> */
    public function row(int $id): array
    {
        return $this->db->query("SELECT * FROM libri WHERE id = {$id} AND deleted_at IS NULL")->fetch_assoc() ?? [];
    }

    /** @return array<string, mixed> isbn13, isbn10, ean and isbn_set of the book */
    public function codes(int $id): array
    {
        return array_intersect_key($this->row($id), array_flip(['isbn13', 'isbn10', 'ean', 'isbn_set']));
    }

    /** Live books of this run. */
    public function count(): int
    {
        $like = $this->db->real_escape_string($this->prefix) . '%';
        return (int) $this->db->query("SELECT COUNT(*) FROM libri WHERE titolo LIKE '{$like}' AND deleted_at IS NULL")->fetch_row()[0];
    }
};
