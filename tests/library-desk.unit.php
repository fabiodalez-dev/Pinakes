<?php
declare(strict_types=1);

use App\Services\LibraryDesk;

$x = require __DIR__ . '/helpers/shared-isbn-427.php';
$t = $x->t;
$desk = new LibraryDesk($t->db);
$code = $x->isbn13(21);
$one = $x->book('One', ['isbn_set' => $code]);
$two = $x->book('Two', ['isbn_set' => $code]);
$x->book('Removed', ['isbn_set' => $code, 'deleted_at' => '2025-01-01 12:00:00']);
if ($t->db->query("SHOW COLUMNS FROM libri LIKE 'is_desiderata'")->num_rows > 0) {
    $x->book('Wanted', ['isbn_set' => $code, 'is_desiderata' => 1]);
}
$t->check(array_map('intval', array_column($desk->rows('search', 1, $code), 'id')) === [$one, $two],
    'only held volumes of a shared set appear at the desk');
$t->check(array_map('intval', array_column($desk->rows('search', 1, 'ISBN-10: ' . $x->isbn10(21)), 'id')) === [$one, $two],
    'a labelled ISBN-10 finds the shared ISBN-13');
$upc = '036000291452';
$barcodeBook = $x->book('UPC', ['isbn_set' => '0' . $upc]);
$t->check(in_array($barcodeBook, array_map('intval', array_column($desk->rows('search', 1, $upc), 'id')), true),
    'a scanned UPC finds the set saved in its 13-digit form');
$t->check($desk->rows('search', 1, '') === [] && $desk->rows('search', 1, str_repeat('a', 81)) === [], 'reject empty and oversized search keys');
$t->check($desk->rows('search', 2, $code) === [], 'pagination is stable');
$t->check($desk->rows('unknown') === [], 'unknown queue cannot select records');
foreach (LibraryDesk::queues() as $key => $label) {
    $t->check(count($desk->rows($key, 1, '', 1)) <= LibraryDesk::PAGE + 1, "bounded queue $key");
}
$stock = $x->book('Shelf', ['collocazione' => $x->prefix . '%A']);
$copyCode = $t->db->real_escape_string(substr($x->prefix, 0, 24));
$t->db->query("INSERT INTO copie (libro_id, numero_inventario, stato) VALUES ($stock, '$copyCode', 'prestato')");
$rows = $desk->rows('shelves', 1, '', 0, ['prefix' => $x->prefix . '%']);
$t->check(count($rows) === 1 && (int) $rows[0]['id'] === $stock && $rows[0]['stato'] === 'prestato', 'the shelf view preserves loan status');
$t->check($desk->rows('shelves', 1, '', 0, ['prefix' => $x->prefix . '_']) === [], 'a location prefix is literal');
$invalid = $x->book('Damaged', ['copertina_url' => '/uploads/copertine/does-not-exist-596.jpg']);
$position = (int) $t->db->query("SELECT COUNT(*) FROM libri WHERE id < $invalid AND deleted_at IS NULL")->fetch_row()[0];
$found = [];
for ($page = intdiv($position, LibraryDesk::PAGE) + 1; $page > 0; $page--) {
    $audit = $desk->rows('audit', $page);
    $found = array_filter($audit, static fn ($row) => (int) $row['id'] === $invalid);
    if ($found || ($audit && (int) $audit[0]['id'] < $invalid)) {
        break;
    }
}
$t->check($found && reset($found)['flagged'], 'the desk flags a lost cover without issuing a remote lookup');
$t->finish();
