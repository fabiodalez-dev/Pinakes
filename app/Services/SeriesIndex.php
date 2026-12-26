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

    /** A decision always refers to a provider work in the chosen series. */
    public static function review(\mysqli $db, int $series, array $groups, array $post): array
    {
        if ($series < 1 || !\App\Support\SchemaInfo::hasTable($db, 'series_reviews')) {
            return [];
        }
        foreach ($groups as $key => $entries) {
            if (($post['provider'] ?? null) !== $key) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry['book'] || ($post['work'] ?? null) !== $entry['work']) {
                    continue;
                }
                $decision = $post['decision'] ?? '';
                if (in_array($decision, ['other', 'missing', 'ignore'], true)) {
                    $stmt = $db->prepare('INSERT INTO series_reviews (collana_id, series_key, work_key, title, position_label, decision)
                        VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE decision = VALUES(decision),
                        title = VALUES(title), position_label = VALUES(position_label)');
                    $stmt->execute([$series, $key, $entry['work'], mb_substr($entry['title'], 0, 500),
                        mb_substr($entry['position'], 0, 50), $decision]);
                } elseif ($decision === 'clear') {
                    $db->prepare('DELETE FROM series_reviews WHERE collana_id = ? AND series_key = ? AND work_key = ?')
                        ->execute([$series, $key, $entry['work']]);
                }
            }
        }
        $stmt = $db->prepare('SELECT * FROM series_reviews WHERE collana_id = ?');
        $stmt->execute([$series]);
        $result = [];
        foreach ($stmt->get_result() as $row) {
            $result[$row['series_key']][$row['work_key']] = $row;
        }
        return $result;
    }

    public static function canRequest(\mysqli $db): bool
    {
        return \App\Support\BookVisibility::hasDesiderata($db)
            && (bool) $db->query("SELECT 1 FROM plugins WHERE name='desiderata' AND is_active=1")->fetch_row();
    }

    /** Prefill the staff form only. The operator must explicitly submit it. */
    public static function proposal(\mysqli $db, int $id): array
    {
        if ($id < 1 || !self::canRequest($db) || !\App\Support\SchemaInfo::hasTable($db, 'series_reviews')) {
            return [];
        }
        $stmt = $db->prepare("SELECT r.title AS titolo, r.position_label AS numero_serie, c.nome AS collana
            FROM series_reviews r JOIN collane c ON c.id = r.collana_id
            WHERE r.id = ? AND r.decision = 'missing' AND NOT EXISTS
                (SELECT 1 FROM libri l WHERE l.titolo = r.title AND l.deleted_at IS NULL)");
        $stmt->execute([$id]);
        $record = $stmt->get_result()->fetch_assoc();
        return $record ? $record + ['is_desiderata' => 1] : [];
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
