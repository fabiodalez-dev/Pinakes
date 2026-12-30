<?php
declare(strict_types=1);

namespace App\Support;

/** Optional OPAC profile for Danish libraries with FBI access. */
final class DbcCatalogue
{
    public const ENDPOINT = 'https://fbi-api.dbc.dk/opac/graphql';

    /**
     * DBC looks ISBNs up through complexSearch and term.isbn; "search" covers
     * title, creator and subject only. searchHits are the editions that
     * matched, mostRelevant the others of the same work.
     */
    public const QUERY = <<<'GRAPHQL'
        query PinakesEdition($cql: String!) {
          complexSearch(cql: $cql) {
            errorMessage
            works(offset: 0, limit: 5) {
              creators { display }
              manifestations {
                searchHits { match { ...PinakesManifestation } }
                mostRelevant { ...PinakesManifestation }
              }
            }
          }
        }
        fragment PinakesManifestation on Manifestation {
          identifiers { type value }
          titles { main }
          publisher
          edition { publicationYear { display } }
          abstract
        }
        GRAPHQL;

    public static function lookup(string $isbn, string $token, int $timeout): ?array
    {
        $variants = array_filter(IsbnFormatter::bookVariants($isbn));
        $code = $variants['isbn13'] ?? null;
        if (!$code || trim($token) === '' || preg_match('/[\r\n]/', $token)) {
            return null;
        }
        $result = HttpClient::post(self::ENDPOINT, json_encode([
            'query' => self::QUERY, 'variables' => ['cql' => self::cql($variants)],
        ], JSON_THROW_ON_ERROR), [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], [
            'https_only' => true, 'verify' => true, 'max_redirects' => 0,
            'ssrf_guard' => true, 'timeout' => $timeout, 'max_bytes' => 1048576,
        ]);
        if ($result['status'] === 401) {
            throw new \RuntimeException('DBC refused the access token: wrong or expired (HTTP 401)');
        }
        if (!$result['ok'] || $result['status'] !== 200) {
            throw new \RuntimeException('DBC HTTP ' . (int) $result['status']);
        }
        $payload = json_decode((string) $result['body'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !empty($payload['errors'])) {
            throw new \RuntimeException('DBC GraphQL error');
        }
        if (!empty($payload['data']['complexSearch']['errorMessage'])) {
            throw new \RuntimeException('DBC search error');
        }
        return self::matchEdition($payload, $code);
    }

    /**
     * Older records carry the ISBN-10 only.
     *
     * @param array<string, string> $variants see IsbnFormatter::bookVariants()
     */
    public static function cql(array $variants): string
    {
        $codes = array_intersect_key($variants, ['isbn13' => 1, 'isbn10' => 1]);
        return implode(' OR ', array_map(static fn (string $code): string => 'term.isbn="' . $code . '"', $codes));
    }

    private static function plain(mixed $value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }
        return is_string($value) ? trim(strip_tags($value)) : '';
    }

    public static function matchEdition(array $payload, string $isbn): ?array
    {
        $wanted = IsbnFormatter::bookVariants($isbn)['isbn13'] ?? null;
        $works = $payload['data']['complexSearch']['works'] ?? null;
        if (!$wanted || !empty($payload['errors']) || !is_array($works)) {
            return null;
        }
        foreach ($works as $work) {
            $hits = $work['manifestations']['searchHits'] ?? null;
            $others = $work['manifestations']['mostRelevant'] ?? null;
            $editions = array_merge(
                is_array($hits) ? array_column($hits, 'match') : [],
                is_array($others) ? array_values($others) : []
            );
            foreach ($editions as $edition) {
                $title = self::plain($edition['titles']['main'] ?? null);
                if ($title === '' || !is_array($edition['identifiers'] ?? null)) {
                    continue;
                }
                foreach ($edition['identifiers'] as $identifier) {
                    if (!str_starts_with(strtoupper(self::plain($identifier['type'] ?? null)), 'ISBN')) {
                        continue;
                    }
                    $code = IsbnFormatter::bookVariants(self::plain($identifier['value'] ?? null));
                    if (($code['isbn13'] ?? null) !== $wanted) {
                        continue;
                    }
                    $authors = is_array($work['creators'] ?? null) ? array_column($work['creators'], 'display') : [];
                    $year = self::plain($edition['edition']['publicationYear']['display'] ?? null);
                    return array_filter([
                        'title' => $title, 'isbn13' => $wanted,
                        'authors' => array_values(array_filter(array_map(self::plain(...), $authors))),
                        'description' => self::plain($edition['abstract'] ?? null),
                        'publisher' => self::plain($edition['publisher'] ?? null),
                        'year' => preg_match('/^[12]\d{3}$/D', $year) ? $year : null,
                    ]);
                }
            }
        }
        return null;
    }
}
