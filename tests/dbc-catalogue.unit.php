<?php
declare(strict_types=1);

use App\Support\DbcCatalogue;
use App\Support\IsbnFormatter;

require dirname(__DIR__) . '/vendor/autoload.php';

$edition = [
    'identifiers' => [['type' => 'ISBN', 'value' => '978-0-306-40615-7']],
    'titles' => ['main' => ['Eksempel']],
    'publisher' => ['Forlag'],
    'abstract' => ['<b>Tekst</b>'],
    'edition' => ['publicationYear' => ['display' => '1997']],
];
// The shape of an answer to DbcCatalogue::QUERY, checked on 2026-12-30 by running
// it with graphql-js on the schema https://fbi-api.dbc.dk/opac/graphql publishes.
$other = ['titles' => ['main' => ['Wrong edition']], 'identifiers' => [['type' => 'ISBN', 'value' => '9780007348183']]];
$answer = static fn (?array $hits, array $relevant): array => ['data' => ['complexSearch' => ['errorMessage' => null, 'works' => [[], [
    'creators' => [['display' => 'Forfatter']],
    'manifestations' => ['searchHits' => $hits, 'mostRelevant' => $relevant],
]]]]];
$payload = $answer([['match' => null], ['match' => $edition]], [$other]);
$record = DbcCatalogue::matchEdition($payload, '0306406152');
if (($record['title'] ?? null) !== 'Eksempel' || $record['authors'] !== ['Forfatter']
    || $record['description'] !== 'Tekst' || $record['publisher'] !== 'Forlag' || $record['year'] !== '1997') {
    throw new RuntimeException('Exact Danish edition failed');
}
if ((DbcCatalogue::matchEdition($answer(null, [null, $other, $edition]), '9780306406157')['title'] ?? null) !== 'Eksempel') {
    throw new RuntimeException('Edition outside the search hits not found');
}
if (DbcCatalogue::cql(IsbnFormatter::bookVariants('978-0-306-40615-7')) !== 'term.isbn="9780306406157" OR term.isbn="0306406152"'
    || DbcCatalogue::cql(IsbnFormatter::bookVariants('9791220000000')) !== 'term.isbn="9791220000000"') {
    throw new RuntimeException('The search is not by ISBN');
}
if (DbcCatalogue::matchEdition($payload, '9788702173062') !== null
    || DbcCatalogue::matchEdition($payload, 'not a book') !== null
    || DbcCatalogue::matchEdition(['errors' => [['message' => 'failed']]] + $payload, '0306406152') !== null) {
    throw new RuntimeException('Rejected response was accepted');
}
echo "DBC exact edition, mismatches and GraphQL errors passed\n";
