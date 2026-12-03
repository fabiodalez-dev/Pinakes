<?php
declare(strict_types=1);

/**
 * D3-M4, migration — books left with genere_id = sottogenere_id.
 *
 * Until this release GenereRepository::merge() of a sub-genre into its parent
 * left the books of that sub-genre with both columns equal. The code no longer
 * does it (tests/flows-d3-catalogue-queries.unit.php); the migration fragment
 * repairs the rows earlier merges wrote.
 *
 * The REAL fragment runs, the way the Updater runs a migration file (comment
 * lines dropped, split on ';'), against a disposable database built from
 * schema.sql and seeded with the old state:
 *   - the sub-genre of the affected books becomes NULL, archived books too;
 *   - their updated_at moves, so the change feeds keyed on it see the fix;
 *   - their genre, and every other book, are untouched (updated_at included);
 *   - a second run changes nothing and raises no error.
 *
 * Run: php tests/flows-d3-migration-genre-equals-subgenre.unit.php
 */

// One place to update when the fragment is merged into a migrate_<version>.sql.
const D3_CATALOGUE_MIGRATION = __DIR__ . '/../installer/database/migrations/pending/migrate_0.9.7-beta.3.sql';

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$migration = @file_get_contents(D3_CATALOGUE_MIGRATION);
if (!is_string($migration) || trim($migration) === '') {
    fwrite(STDERR, 'FAIL: migration not found: ' . D3_CATALOGUE_MIGRATION . PHP_EOL);
    exit(1);
}

$sandbox = hardeningSandboxDb('d3genremig');
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured — this suite is mandatory\n");
    exit(1);
}
$db = $sandbox['db'];
set_exception_handler(static function (Throwable $e) use ($sandbox): void {
    $sandbox['drop']();
    fwrite(STDERR, 'FAIL: uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL);
    exit(1);
});

$run = static function () use ($db, $migration): void {
    $sql = implode("\n", array_filter(explode("\n", $migration), static fn (string $l): bool => !str_starts_with(trim($l), '--')));
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            $db->query($statement);
        }
    }
};

// ── the state an earlier merge left behind ───────────────────────────────────
$db->query("INSERT INTO generi (nome, parent_id) VALUES ('Narrativa', NULL)");
$genre = (int) $db->insert_id;
$db->query("INSERT INTO generi (nome, parent_id) VALUES ('Romanzo', {$genre})");
$sub = (int) $db->insert_id;
$db->query("INSERT INTO generi (nome, parent_id) VALUES ('Saggistica', NULL)");
$other = (int) $db->insert_id;
$old = '2020-01-02 03:04:05';
$mk = static function (string $title, ?int $g, ?int $s, bool $archived = false) use ($db, $old): int {
    $db->query(sprintf(
        "INSERT INTO libri (titolo, genere_id, sottogenere_id, copie_totali, copie_disponibili, deleted_at, created_at, updated_at) VALUES ('%s', %s, %s, 1, 1, %s, '%s', '%s')",
        $db->real_escape_string($title),
        $g === null ? 'NULL' : (string) $g,
        $s === null ? 'NULL' : (string) $s,
        $archived ? "'2024-05-06 07:08:09'" : 'NULL',
        $old,
        $old
    ));
    return (int) $db->insert_id;
};
$broken = $mk('Merged sub-genre', $genre, $genre);
$brokenArchived = $mk('Merged sub-genre, archived', $genre, $genre, true);
$fine = $mk('Proper sub-genre', $genre, $sub);
$onlyGenre = $mk('Genre only', $other, null);
$none = $mk('No genre', null, null);
// The books are read with their archive state on purpose: the repair covers tombstones.
$row = static fn (int $id): array => $db->query("SELECT genere_id, sottogenere_id, deleted_at, updated_at FROM libri WHERE id = {$id}")->fetch_assoc() ?? [];
$snapshot = static fn (): array => $db->query('SELECT id, genere_id, sottogenere_id, deleted_at, updated_at FROM libri ORDER BY id')->fetch_all(MYSQLI_ASSOC);

echo PHP_EOL . 'first run' . PHP_EOL;
$run();
$r = $row($broken);
$check($r['sottogenere_id'] === null, 'the sub-genre equal to the genre is cleared', var_export($r['sottogenere_id'], true));
$check((int) $r['genere_id'] === $genre, 'the genre stays');
// The change feeds keyed on libri.updated_at (ResourceSync change list, the
// Mobile API /catalog/sync delta) must see the corrected book: its marker
// moves, through the column's ON UPDATE CURRENT_TIMESTAMP, on the changed
// rows only (the untouched ones below keep theirs).
$check($r['updated_at'] !== $old && strtotime((string) $r['updated_at']) > strtotime($old), 'and its change marker (updated_at) moves', (string) $r['updated_at']);
$r = $row($brokenArchived);
$check($r['sottogenere_id'] === null && (int) $r['genere_id'] === $genre, 'same on an archived book');
$check($r['deleted_at'] === '2024-05-06 07:08:09', 'which stays archived');
$r = $row($fine);
$check((int) $r['sottogenere_id'] === $sub && (int) $r['genere_id'] === $genre && $r['updated_at'] === $old, 'a book with a real sub-genre is untouched', json_encode($r));
$r = $row($onlyGenre);
$check($r['sottogenere_id'] === null && (int) $r['genere_id'] === $other && $r['updated_at'] === $old, 'a book with a genre only is untouched');
$r = $row($none);
$check($r['genere_id'] === null && $r['sottogenere_id'] === null && $r['updated_at'] === $old, 'a book without genre is untouched');
$check((int) $db->query('SELECT COUNT(*) FROM generi')->fetch_row()[0] === 3, 'no genre is removed');

echo PHP_EOL . 'second run' . PHP_EOL;
$before = $snapshot();
$threw = null;
try {
    $run();
} catch (Throwable $e) {
    $threw = $e->getMessage();
}
$check($threw === null, 'runs again without error', (string) $threw);
$check($snapshot() === $before, 'and changes nothing (updated_at included)');

$sandbox['drop']();
echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
