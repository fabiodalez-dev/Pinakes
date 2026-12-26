<?php
declare(strict_types=1);

use App\Services\SeriesIndex;

require dirname(__DIR__) . '/vendor/autoload.php';

$work = [
    'key' => '/works/OL100W', 'series_key' => ['OL11L'], 'series_name' => ['Serie'],
    'series_position' => ['12bis'], 'title' => 'Uno', 'isbn' => ['9780306406157'],
];
$docs = [
    $work, $work,
    ['key' => '/works/OL101W', 'isbn' => [], 'title' => 'Due'] + $work,
    ['key' => '/works/OL102W', 'series_key' => ['OL11L', 'OL22L']] + $work,
    ['key' => '/works/OL103W', 'series_name' => ['Serie due']] + $work,
    ['key' => '/works/OL104W', 'series_position' => []] + $work,
    ['key' => 'bad'] + $work,
];
$books = [['id' => 42, 'titolo' => 'Locale', 'isbn10' => '0306406152', 'numero_serie' => '12bis']];
$result = SeriesIndex::compare('serie', $docs, $books);
if (count($result['OL11L']) !== 2 || $result['OL11L'][0]['book'] !== 42
    || $result['OL11L'][1]['book'] !== null || $result['OL11L'][1]['candidates'] !== ['Locale']) {
    throw new RuntimeException('Unexpected exact match, duplicate or unverified volume');
}
$books[0]['isbn_set'] = $books[0]['isbn10'];
unset($books[0]['isbn10']);
if (SeriesIndex::compare('serie', [$work], $books)['OL11L'][0]['book'] !== null) {
    throw new RuntimeException('The ISBN of a set cannot identify an edition');
}
echo "Series matching, deduplication and special numbers passed\n";
