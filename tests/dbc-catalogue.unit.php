<?php
declare(strict_types=1);

use App\Support\DbcCatalogue;

require dirname(__DIR__) . '/vendor/autoload.php';

$edition = [
    'identifiers' => [['type' => 'ISBN', 'value' => '978-0-306-40615-7']],
    'titles' => ['main' => ['Eksempel']],
    'publisher' => ['Forlag'],
    'abstract' => ['<b>Tekst</b>'],
    'edition' => ['publicationYear' => ['display' => '1997']],
];
$work = ['manifestations' => ['mostRelevant' => [
    null, ['titles' => ['main' => ['Wrong edition']], 'identifiers' => [['type' => 'ISBN', 'value' => '9780007348183']]],
    $edition,
]], 'creators' => [['display' => 'Forfatter']]];
$payload = ['data' => ['search' => ['works' => [[], $work]]]];
$record = DbcCatalogue::matchEdition($payload, '0306406152');
if (($record['title'] ?? null) !== 'Eksempel' || $record['authors'] !== ['Forfatter']
    || $record['description'] !== 'Tekst' || $record['publisher'] !== 'Forlag' || $record['year'] !== '1997') {
    throw new RuntimeException('Exact Danish edition failed');
}
if (DbcCatalogue::matchEdition($payload, '9788702173062') !== null
    || DbcCatalogue::matchEdition($payload, 'not a book') !== null
    || DbcCatalogue::matchEdition(['errors' => [['message' => 'failed']]] + $payload, '0306406152') !== null) {
    throw new RuntimeException('Rejected response was accepted');
}
echo "DBC exact edition, mismatches and GraphQL errors passed\n";
