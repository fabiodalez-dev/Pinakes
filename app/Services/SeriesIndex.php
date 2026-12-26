<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\HttpClient;
use App\Support\IsbnFormatter;
use App\Support\QueryCache;

/** A provider may expose multiple editions and incomplete numbering. */
final class SeriesIndex
{
    private static function normalise(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /** Fetch only the series name. Holdings and patron details stay local. */
    public static function lookup(string $name, array $books): ?array
    {
        $term = trim(str_replace(['"', '\\'], ' ', $name));
        if ($term === '' || mb_strlen($term) > 100) {
            return null;
        }
        $result = QueryCache::remember('ol_series_' . hash('sha256', $term), static function () use ($term) {
            $docs = [];
            for ($page = 1; $page <= 3; $page++) {
                if ($page > 1) {
                    sleep(1);
                }
                $url = 'https://openlibrary.org/search.json?' . http_build_query([
                    'q' => 'series:"' . $term . '"',
                    'fields' => 'key,title,series_key,series_name,series_position,isbn',
                    'limit' => 100, 'page' => $page,
                ], '', '&', PHP_QUERY_RFC3986);
                $data = HttpClient::getJson($url, ['User-Agent' => 'Pinakes (https://github.com/fabiodalez-dev/Pinakes)'], [
                    'timeout' => 6, 'max_redirects' => 0, 'max_bytes' => 2097152, 'https_only' => true, 'ssrf_guard' => true,
                ]);
                if (!is_array($data['docs'] ?? null)) {
                    return null;
                }
                $docs = array_merge($docs, $data['docs']);
                if (count($data['docs']) < 100 || count($docs) >= (int) ($data['numFound'] ?? 0)) {
                    break;
                }
            }
            return $docs;
        }, 3600);
        return is_array($result) ? self::compare($name, $result, $books) : null;
    }

    public static function compare(string $name, array $docs, array $books): array
    {
        $owned = [];
        $numbers = [];
        foreach ($books as $book) {
            // The set ISBN never identifies a particular volume.
            foreach (['isbn13', 'isbn10'] as $key) {
                $code = IsbnFormatter::bookVariants((string) ($book[$key] ?? ''))['isbn13'] ?? '';
                if ($code !== '') {
                    $owned[$code] = (int) $book['id'];
                }
            }
            $number = self::normalise((string) ($book['numero_serie'] ?? ''));
            if ($number !== '') {
                $numbers[$number][] = $book['titolo'];
            }
        }
        $groups = [];
        foreach ($docs as $doc) {
            $id = $doc['series_key'][0] ?? '';
            $work = $doc['key'] ?? '';
            $position = $doc['series_position'][0] ?? '';
            $title = $doc['title'] ?? '';
            if (!is_string($id) || !preg_match('/^OL[1-9][0-9]{0,11}L$/D', $id)
                || !is_string($work) || !preg_match('~^/works/OL[1-9][0-9]{0,11}W$~D', $work)
                || !is_string($title) || trim($title) === ''
                || (!is_string($position) && !is_int($position)) || trim((string) $position) === ''
                || ($doc['series_key'] ?? []) !== [$id] || ($doc['series_position'] ?? []) !== [$position]
                || !is_array($doc['series_name'] ?? null) || count($doc['series_name']) !== 1
                || !is_string($doc['series_name'][0] ?? null)
                || self::normalise($doc['series_name'][0]) !== self::normalise($name)) {
                continue;
            }
            $matches = [];
            foreach ((array) ($doc['isbn'] ?? []) as $isbn) {
                if (!is_string($isbn)) {
                    continue;
                }
                $code = IsbnFormatter::bookVariants($isbn)['isbn13'] ?? '';
                if (isset($owned[$code])) {
                    $matches[$owned[$code]] = true;
                }
            }
            $groups[$id][$work] = [
                'title' => $title, 'position' => (string) $position, 'work' => $work,
                'book' => count($matches) === 1 ? array_key_first($matches) : null,
                'candidates' => $numbers[self::normalise((string) $position)] ?? [],
            ];
        }
        foreach ($groups as &$entries) {
            usort($entries, static fn(array $a, array $b) => strnatcasecmp($a['position'], $b['position']));
        }
        return $groups;
    }
}
