<?php
declare(strict_types=1);

/**
 * Book data from several sources: the cover kept is the best one found, judged by
 * the source of the cover itself.
 *
 * The score of the cover already chosen was the one of the source that opened the
 * record. On a record opened by Google Books or SBN, a Goodreads (or Google) cover
 * replaced the better Open Library cover found in between.
 *
 * Run: php tests/book-data-merger-cover-source.unit.php
 */

use App\Support\BookDataMerger;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$merge = static function (array $steps): array {
    $record = null;
    foreach ($steps as [$source, $data]) {
        $record = BookDataMerger::merge($record, $data, $source);
    }
    return $record ?? [];
};

$record = $merge([
    ['google-books', ['title' => 'T', 'image' => 'google.jpg']],
    ['open-library', ['title' => 'T', 'image' => 'openlibrary.jpg']],
    ['goodreads', ['image' => 'goodreads.jpg']],
]);
$check($record['image'] === 'openlibrary.jpg', 'Google, Open Library, Goodreads: the Open Library cover stays', $record['image']);

$record = $merge([
    ['sbn', ['title' => 'T']],
    ['open-library', ['image' => 'openlibrary.jpg']],
    ['google-books', ['image' => 'google.jpg']],
]);
$check($record['image'] === 'openlibrary.jpg', 'SBN without a cover, Open Library, Google: the Open Library cover stays', $record['image']);

$record = $merge([
    ['scraping-pro', ['title' => 'T']],
    ['google-books', ['image' => 'google.jpg']],
    ['open-library', ['image' => 'openlibrary.jpg']],
]);
$check($record['image'] === 'openlibrary.jpg', 'a first source without a cover does not protect a poorer one', $record['image']);

$record = $merge([
    ['google-books', ['title' => 'T', 'image' => 'google.jpg']],
    ['goodreads', ['image' => 'goodreads.jpg']],
    ['open-library', ['image' => 'openlibrary.jpg']],
]);
$check($record['image'] === 'openlibrary.jpg', 'a better cover still replaces', $record['image']);

// A record put together elsewhere, or a cover a plugin set by hand: the only
// source known is the one that opened the record.
$record = BookDataMerger::merge(['title' => 'T', 'image' => 'pro.jpg', '_primary_source' => 'scraping-pro'], ['image' => 'openlibrary.jpg'], 'open-library') ?? [];
$check($record['image'] === 'pro.jpg', 'a cover of unknown source is judged by the record\'s source', $record['image']);

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
