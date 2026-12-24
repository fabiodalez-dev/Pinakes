<?php
declare(strict_types=1);

/**
 * Book lookup: the Dewey number of SBN for a 979 ISBN.
 *
 * The SBN step asked only for the OTHER form of the ISBN, on the assumption that
 * the Z39 plugin had already asked for the one typed. A 979 ISBN has no other form,
 * so without the plugin SBN was never asked at all.
 *
 * No network: SbnClient calls curl_*() without a leading backslash, so the
 * functions below, in its own namespace, answer in their place.
 *
 * Run: php tests/scrape-sbn-only-variant.unit.php
 */

namespace Plugins\Z39Server\Classes {
    function curl_exec(mixed $handle): string
    {
        $url = (string) \curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        if (str_contains($url, '/search.json')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $isbn = (string) ($query['isbn'] ?? '');
            \SbnStub::$asked[] = $isbn;
            return (string) json_encode(['briefRecords' => in_array($isbn, \SbnStub::$known, true) ? [['titolo' => 'T', 'codiceIdentificativo' => 'BID1']] : []]);
        }
        return (string) json_encode(['titolo' => 'T', 'classificazioneDewey' => '853.92 (22.) NARRATIVA', 'codiceIdentificativo' => 'BID1']);
    }

    function curl_getinfo(mixed $handle, ?int $option = null): mixed
    {
        return $option === CURLINFO_HTTP_CODE ? 200 : 0.0;
    }

    function curl_error(mixed $handle): string
    {
        return '';
    }
}

namespace {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    final class SbnStub
    {
        /** @var list<string> */
        public static array $asked = [];
        /** @var list<string> */
        public static array $known = [];
    }

    $passed = 0;
    $failed = 0;
    $check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
        echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . json_encode($got) . ']') . PHP_EOL;
        $ok ? $passed++ : $failed++;
    };
    $controller = (new ReflectionClass(\App\Controllers\ScrapeController::class))->newInstanceWithoutConstructor();
    $enrich = new ReflectionMethod($controller, 'enrichWithSbnData');
    /** @param list<string> $known the ISBNs SBN has; $sources as the plugins declared them */
    $run = static function (string $isbn, array $known, array $sources) use ($controller, $enrich): array {
        SbnStub::$asked = [];
        SbnStub::$known = $known;
        return $enrich->invoke($controller, ['title' => 'T'], $isbn, $sources);
    };
    $sbn = ['sbn' => ['name' => 'SBN']];

    $data = $run('9791220110006', ['9791220110006'], []);
    $check(SbnStub::$asked === ['9791220110006'], 'a 979 ISBN is asked to SBN', SbnStub::$asked);
    $check(($data['classificazione_dewey'] ?? null) === '853.92', 'and its Dewey number is filled in', $data);

    $data = $run('9791220110006', [], $sbn);
    $check(SbnStub::$asked === [], 'not a second time when the plugin has asked already', SbnStub::$asked);

    $data = $run('9788804562627', ['9788804562627'], []);
    $check(($data['classificazione_dewey'] ?? null) === '853.92', 'a 978 ISBN that SBN has only as typed is found too', SbnStub::$asked);

    $data = $run('9788804562627', ['8804562625'], $sbn);
    $check(SbnStub::$asked === ['8804562625'] && ($data['classificazione_dewey'] ?? null) === '853.92', 'after the plugin, only the other form is asked, as before', SbnStub::$asked);

    echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
    exit($failed === 0 ? 0 : 1);
}
