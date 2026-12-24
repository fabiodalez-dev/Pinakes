<?php
declare(strict_types=1);

/**
 * Bulk edit of the genre by name, with two genres of that name: the choice follows the
 * order of the imports, the top-level genre and then the one under the oldest parent.
 *
 * Run: php tests/bulk-edit-genre-same-name.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_BGEN_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
$t->onCleanup(static function () use ($db, $like): void {
    $ids = array_map(static fn (array $r): int => (int) $r[0], $db->query("SELECT id FROM libri WHERE titolo LIKE '{$like}'")->fetch_all(MYSQLI_NUM));
    if ($ids !== []) {
        $in = implode(',', $ids);
        $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$in})");
        $db->query("DELETE FROM copie WHERE libro_id IN ({$in})");
        $db->query("DELETE FROM libri WHERE id IN ({$in})");
    }
    $db->query("DELETE FROM collane WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM generi WHERE nome LIKE '{$like}' AND parent_id IS NOT NULL");
    $db->query("DELETE FROM generi WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM autori WHERE nome LIKE '{$like}'");
});
$mkBook = static function (string $label, array $cols = []) use ($db, $prefix): array {
    $title = "{$prefix} {$label}";
    $set = '';
    foreach ($cols as $col => $value) {
        $set .= ", `{$col}` = '" . $db->real_escape_string((string) $value) . "'";
    }
    $db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title) . "', copie_totali = 1, copie_disponibili = 1, created_at = NOW(), updated_at = NOW(){$set}");
    return [(int) $db->insert_id, $title];
};
$book = static fn (int $id): array => $db->query("SELECT * FROM libri WHERE id = {$id} AND deleted_at IS NULL")->fetch_assoc() ?? [];

$mkGenre = static function (string $name, ?int $parent) use ($db): int {
    $stmt = $db->prepare('INSERT INTO generi (nome, parent_id, created_at) VALUES (?, ?, NOW())');
    $stmt->bind_param('si', $name, $parent);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$prose = $mkGenre("{$prefix} Prose", null);
$verse = $mkGenre("{$prefix} Verse", null);
$name = "{$prefix} Short";
// Created in the reverse order of their parents: ids do not decide.
$underVerse = $mkGenre($name, $verse);
$underProse = $mkGenre($name, $prose);

$resolve = new ReflectionMethod(\App\Support\BulkFieldEditor::class, 'resolveGenre');
$got = $resolve->invoke(null, $db, $name);
$t->check($got === ['genere_id' => $prose, 'sottogenere_id' => $underProse], 'the one under the oldest parent', json_encode($got));
$top = $mkGenre($name, null);
$got = $resolve->invoke(null, $db, $name);
$t->check($got === ['genere_id' => $top, 'sottogenere_id' => null], 'a top-level genre comes first', json_encode($got));
$got = $resolve->invoke(null, $db, (string) $underVerse);
$t->check($got === ['genere_id' => $verse, 'sottogenere_id' => $underVerse], 'the genre picked from the list, by id, is that one', json_encode($got));

$t->finish();
