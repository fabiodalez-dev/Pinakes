<?php
declare(strict_types=1);

/**
 * Public page of a genre: its address has only the name, and two genres under
 * different parents can share it. The page listed the books of one of them, so those of
 * the other could not be reached from anywhere. It lists the books of both.
 *
 * Run: php tests/genre-page-same-name.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_GPAGE_' . $t->run;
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
$below = $mkGenre("{$prefix} Below", $underVerse);
$other = $mkGenre("{$prefix} Other", $verse);
$titles = [];
foreach (['InProse' => ['genere_id' => $underProse], 'InVerse' => ['genere_id' => $underVerse], 'InBelow' => ['genere_id' => $below], 'AsSub' => ['genere_id' => $verse, 'sottogenere_id' => $underVerse], 'Elsewhere' => ['genere_id' => $other]] as $label => $cols) {
    [, $titles[$label]] = $mkBook($label, $cols);
}
$page = static function (string $genre, int $number = 1) use ($db): \Psr\Http\Message\ResponseInterface {
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/genere/x')->withQueryParams(['page' => (string) $number]);
    $controller = (new ReflectionClass(\App\Controllers\FrontendController::class))->newInstance();
    return $controller->genreArchive($request, new \Slim\Psr7\Response(), $db, rawurlencode($genre));
};
$response = $page($name);
$html = (string) $response->getBody();
$t->check($response->getStatusCode() === 200, 'the page opens', (string) $response->getStatusCode());
foreach (['InProse' => 'a book of the first genre', 'InVerse' => 'a book of the second', 'InBelow' => 'a book of a genre below the second', 'AsSub' => 'a book with the second as sub-genre'] as $label => $what) {
    $t->check(str_contains($html, $titles[$label]), "{$what} is listed");
}
$t->check(!str_contains($html, $titles['Elsewhere']), 'a book of another genre is not');
$t->check($page("{$prefix} Nothing")->getStatusCode() === 404, 'an unknown name is still not found');

$t->finish();
