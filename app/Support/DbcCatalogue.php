<?php
declare(strict_types=1);

namespace App\Support;

/** Optional OPAC profile for Danish libraries with FBI access. */
final class DbcCatalogue
{
    public const ENDPOINT = 'https://fbi-api.dbc.dk/opac/graphql';

    public static function lookup(string $isbn, string $token, int $timeout): ?array
    {
        $code = IsbnFormatter::bookVariants($isbn)['isbn13'] ?? null;
        if (!$code || trim($token) === '' || preg_match('/[\r\n]/', $token)) {
            return null;
        }
        $query = <<<'GRAPHQL'
            query PinakesEdition($q: SearchQueryInput!) {
              search(q: $q) {
                works(offset: 0, limit: 5) {
                  creators { display }
                  manifestations {
                    mostRelevant {
                      identifiers { type value }
                      titles { main }
                      publisher
                      edition { publicationYear { display } }
                      abstract
                    }
                  }
                }
              }
            }
            GRAPHQL;
        $result = HttpClient::post(self::ENDPOINT, json_encode([
            'query' => $query, 'variables' => ['q' => ['all' => $code]],
        ], JSON_THROW_ON_ERROR), [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], [
            'https_only' => true, 'verify' => true, 'max_redirects' => 0,
            'ssrf_guard' => true, 'timeout' => $timeout, 'max_bytes' => 1048576,
        ]);
        if (!$result['ok'] || $result['status'] !== 200) {
            throw new \RuntimeException('DBC HTTP ' . (int) $result['status']);
        }
        $payload = json_decode((string) $result['body'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !empty($payload['errors'])) {
            throw new \RuntimeException('DBC GraphQL error');
        }
        return self::matchEdition($payload, $code);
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
        $works = $payload['data']['search']['works'] ?? null;
        if (!$wanted || !empty($payload['errors']) || !is_array($works)) {
            return null;
        }
        foreach ($works as $work) {
            $editions = $work['manifestations']['mostRelevant'] ?? null;
            if (!is_array($editions) || !array_is_list($editions)) {
                continue;
            }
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
