<?php
declare(strict_types=1);

/**
 * GoodLib (#562): Anna's Archive closed in December 2026. An install that had
 * it switched on shows no link to it any more, the other sources stay as they
 * were set, and the Internet Archive is offered in its place, off until chosen.
 *
 * Run: php tests/goodlib-annas-archive-closed-562.unit.php
 */

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';
require_once $root . '/storage/plugins/goodlib/GoodLibPlugin.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$s = hardeningDbSettings();
$db = hardeningSandboxConnect($s['base']);

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    $cond ? $passed++ : $failed++;
    echo ($cond ? 'OK ' : 'FAIL ') . $label . "\n";
};

$book = ['titolo' => 'La peste', 'autori' => [['nome' => 'Albert Camus']], 'autore_principale' => 'Albert Camus', 'isbn13' => '9788845247408'];
$render = static function (GoodLibPlugin $plugin, string $method, ?array $other = null) use ($book): string {
    ob_start();
    $plugin->$method($other ?? $book);
    return (string) ob_get_clean();
};

$db->begin_transaction();
try {
    $name = 'goodlib-test-' . bin2hex(random_bytes(4));
    $db->query("INSERT INTO plugins (name, display_name, version, main_file, path) VALUES ('{$name}', 'GoodLib', '1.0.3', 'wrapper.php', '{$name}')");
    $id = (int) $db->insert_id;
    $fresh = static function () use ($db, $id): GoodLibPlugin {
        $plugin = new GoodLibPlugin($db);
        $plugin->setPluginId($id);
        return $plugin;
    };
    // As 1.0.3 left it, with everything switched on.
    foreach (['anna_enabled' => '1', 'anna_domain' => 'annas-archive.gl', 'zlib_enabled' => '1', 'zlib_domain' => 'z-lib.fm', 'gutenberg_enabled' => '1', 'show_frontend' => '1', 'show_admin' => '1'] as $key => $value) {
        $db->query("INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES ({$id}, '{$key}', '{$value}', 1, NOW())");
    }

    foreach (['renderFrontendBadges', 'renderAdminBadges'] as $method) {
        $html = $render($fresh(), $method);
        $check(stripos($html, 'anna') === false, "{$method}: no link to Anna's Archive");
        $check(str_contains($html, 'https://z-lib.fm/s/9788845247408') && str_contains($html, 'www.gutenberg.org'), "{$method}: the other sources stay");
        $check(!str_contains($html, 'archive.org'), "{$method}: the Internet Archive waits to be chosen");
    }
    $stored = static function () use ($db, $id): array {
        $rows = $db->query("SELECT setting_key, setting_value FROM plugin_settings WHERE plugin_id = {$id}")->fetch_all(MYSQLI_ASSOC);
        return array_column($rows, 'setting_value', 'setting_key');
    };
    $before = $stored();
    $fresh()->onActivate();
    $after = $stored();
    $check(array_diff_assoc($before, $after) === [], 'activated again, nothing that was set is written over');
    $check(($after['archive_enabled'] ?? null) === '0', 'and the new source is written down as off');
    $html = $render($fresh(), 'renderFrontendBadges');
    $check(str_contains($html, 'https://z-lib.fm/s/') && str_contains($html, 'www.gutenberg.org'), 'the public page still shows what it showed');

    // A first activation cut short: any one key may be the one that is missing.
    foreach (['gutenberg_enabled' => '1', 'archive_enabled' => '0', 'show_admin' => '1'] as $missing => $default) {
        $db->query("DELETE FROM plugin_settings WHERE plugin_id = {$id} AND setting_key = '{$missing}'");
        $kept = $stored();
        $fresh()->onActivate();
        $check(array_diff_assoc($kept, $stored()) === [] && ($stored()[$missing] ?? null) === $default, "without {$missing}, only that one is filled in");
    }

    $check($fresh()->saveSettings(['archive_enabled' => '1', 'show_admin' => '1']), 'the settings are saved');
    $html = $render($fresh(), 'renderAdminBadges');
    $check(str_contains($html, 'https://archive.org/search?query=La+peste+Albert+Camus+mediatype%3Atexts"'), 'chosen, it is searched by title and author, among the texts');
    // The Internet Archive reads its query as a language: a "?" finds nothing,
    // an open bracket or a slash is an error, a capital NOT excludes a word.
    foreach ([
        'Do Androids Dream of Electric Sheep?' => 'Do Androids Dream of Electric Sheep',
        'AC/DC (vol. 1' => 'AC DC vol 1',
        'To Have and Have NOT' => 'To Have and Have not',
        "L'étranger" => "L'étranger",
        'Notturno: storia' => 'Notturno storia',
    ] as $title => $searched) {
        $html = $render($fresh(), 'renderAdminBadges', ['titolo' => $title] + $book);
        $check(str_contains($html, 'search?query=' . urlencode($searched . ' Albert Camus mediatype:texts') . '"'), "searched as words: {$title}");
        $check(str_contains($html, htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' Albert Camus'), "and shown as it is written: {$title}");
    }
    $check(!str_contains($html, 'z-lib') && !str_contains($html, 'gutenberg'), 'and what was switched off is gone');
    // A title of signs only, with no author: an ISBN is searched, nothing is not.
    $signs = ['titolo' => "???'", 'autori' => [], 'autore_principale' => ''];
    $html = $render($fresh(), 'renderAdminBadges', $signs + $book);
    $check(str_contains($html, 'search?query=' . urlencode('9788845247408 mediatype:texts') . '"'), 'no words: the ISBN is searched');
    $nothing = ['isbn13' => '', 'isbn10' => ''] + $signs + $book;
    $check(trim($render($fresh(), 'renderAdminBadges', $nothing)) === '', 'no words and no ISBN: no link, and no empty list');
    $check($fresh()->saveSettings(['archive_enabled' => '1', 'gutenberg_enabled' => '1', 'show_admin' => '1']), 'another source is switched on');
    $html = $render($fresh(), 'renderAdminBadges', $nothing);
    $check(!str_contains($html, 'archive.org') && str_contains($html, 'www.gutenberg.org'), 'the other source keeps its link');

    // The panel saves a mirror while the activation is at work: just before its
    // first write, after anything it may have read.
    $db->query("DELETE FROM plugin_settings WHERE plugin_id = {$id} AND setting_key = 'zlib_domain'");
    $racing = new class ($db, $id) extends mysqli {
        private bool $saved = false;
        public function __construct(private mysqli $real, private int $plugin) {}
        public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
        {
            return $this->real->query($query, $result_mode);
        }
        public function prepare(string $query): mysqli_stmt|false
        {
            if (!$this->saved && stripos($query, 'INSERT INTO plugin_settings') !== false) {
                $this->saved = true;
                $this->real->query("INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES ({$this->plugin}, 'zlib_domain', 'mirror.example', 1, NOW())");
            }
            return $this->real->prepare($query);
        }
    };
    $plugin = new GoodLibPlugin($racing);
    $plugin->setPluginId($id);
    $plugin->onActivate();
    $check(($stored()['zlib_domain'] ?? null) === 'mirror.example', 'a mirror saved during the activation is not written over');
    $check(stripos($fresh()->renderSettingsHtml(), 'anna') === false, "the settings do not offer Anna's Archive");
} finally {
    $db->rollback();
}

echo ($failed > 0 ? 'FAILED ' : 'SUCCESS ') . "passed: {$passed}, failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
