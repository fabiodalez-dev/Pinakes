<?php
declare(strict_types=1);

/**
 * Book lookup: the step that fills the Dewey number from SBN respects the settings of
 * the Z39 plugin. It asked SBN even with SBN, or the whole search client, turned off.
 *
 * No network: SbnClient calls curl_*() without a leading backslash, so the functions
 * below, in its own namespace, answer in their place.
 *
 * Run: php tests/scrape-sbn-disabled.unit.php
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
    final class SbnStub
    {
        /** @var list<string> */
        public static array $asked = [];
        /** @var list<string> */
        public static array $known = [];
    }

    $t = require __DIR__ . '/helpers/flows-review-d3.php';
    $db = $t->db;
    // Everything is undone: the settings are written inside a transaction.
    $db->begin_transaction();
    $t->onCleanup(static function () use ($db): void {
        $db->rollback();
    });
    $row = $db->query("SELECT id FROM plugins WHERE name = 'z39-server'")->fetch_assoc();
    if (!is_array($row)) {
        fwrite(STDERR, "FAIL: the z39-server plugin is not registered in this database\n");
        exit(1);
    }
    $pluginId = (int) $row['id'];
    $controller = (new ReflectionClass(\App\Controllers\ScrapeController::class))->newInstanceWithoutConstructor();
    $enrich = new ReflectionMethod($controller, 'enrichWithSbnData');
    /** @param array<string, string> $settings the ones of the plugin; [] = never saved */
    $run = static function (array $settings, array $sources = []) use ($db, $pluginId, $controller, $enrich): array {
        $db->query("DELETE FROM plugin_settings WHERE plugin_id = {$pluginId} AND setting_key IN ('enable_sbn', 'enable_client')");
        foreach ($settings as $key => $value) {
            $db->query("INSERT INTO plugin_settings (plugin_id, setting_key, setting_value) VALUES ({$pluginId}, '{$key}', '{$value}')");
        }
        SbnStub::$asked = [];
        SbnStub::$known = ['9788804562627', '8804562625'];
        $data = \App\Support\ConfigStore::usingConnection($db, static fn (): array => $enrich->invoke($controller, ['title' => 'T'], '9788804562627', $sources));
        return [SbnStub::$asked, $data['classificazione_dewey'] ?? null];
    };

    foreach (['1', 'true'] as $on) {
        [$asked, $dewey] = $run(['enable_client' => $on, 'enable_sbn' => $on]);
        $t->check($asked !== [] && $dewey === '853.92', "SBN on (\"{$on}\"): the Dewey number is filled in", json_encode([$asked, $dewey]));
    }
    [$asked, $dewey] = $run([]);
    $t->check($asked !== [] && $dewey === '853.92', 'settings never saved: SBN is on, as by default', json_encode([$asked, $dewey]));
    [$asked, $dewey] = $run(['enable_client' => '1', 'enable_sbn' => '0']);
    $t->check($asked === [] && $dewey === null, 'SBN off: SBN is not asked', json_encode([$asked, $dewey]));
    [$asked] = $run(['enable_client' => '0', 'enable_sbn' => '1'], ['sbn' => ['name' => 'SBN']]);
    $t->check($asked === [], 'search client off, the switch of the settings page: SBN is not asked', json_encode($asked));

    // The settings cannot be read: ConfigStore has no connection to give.
    $store = new ReflectionClass(\App\Support\ConfigStore::class);
    $saved = [$store->getStaticPropertyValue('sharedConnection'), $store->getStaticPropertyValue('connectionFailed')];
    $store->setStaticPropertyValue('sharedConnection', null);
    $store->setStaticPropertyValue('connectionFailed', true);
    SbnStub::$asked = [];
    $enrich->invoke($controller, ['title' => 'T'], '9788804562627', []);
    $store->setStaticPropertyValue('sharedConnection', $saved[0]);
    $store->setStaticPropertyValue('connectionFailed', $saved[1]);
    $t->check(SbnStub::$asked === [], 'settings that cannot be read: SBN is not asked', json_encode(SbnStub::$asked));

    $t->finish();
}
