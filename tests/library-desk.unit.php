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
$t->check($desk->rows('search', 1, '') === [] && $desk->rows('search', 1, str_repeat('a', 81)) === [], 'reject empty and oversized search keys');
$t->check($desk->rows('search', 2, $code) === [], 'pagination is stable');
$t->check($desk->rows('unknown') === [], 'unknown queue cannot select records');
foreach (LibraryDesk::queues() as $key => $label) {
    $t->check(count($desk->rows($key, 1, '', 1)) <= LibraryDesk::PAGE + 1, "bounded queue $key");
}
$t->finish();
