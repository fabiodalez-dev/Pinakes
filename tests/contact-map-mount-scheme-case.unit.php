<?php
declare(strict_types=1);

/**
 * The contacts map after consent: the page script must mount every URL the
 * server accepted.
 *
 * MapEmbed::isSafeHttpsUrl() compares the scheme case-insensitively (as RFC
 * 3986 says it is), so `HTTPS://www.google.com/maps/embed?pb=x` is stored and
 * printed in the slot's data-map-src. The script in contact.php checked
 * `src.indexOf('https://') !== 0`: after consent the placeholder went away and
 * no frame appeared. The scheme check is now case-insensitive; path and query
 * are passed on untouched; anything that is not https stays refused.
 *
 * The REAL mountMaps() is cut out of app/Views/frontend/contact.php and run
 * under node against a minimal stand-in for the slot element, next to the PHP
 * validator on the same URLs, so the two sides are held to one answer.
 *
 * Run: php tests/contact-map-mount-scheme-case.unit.php   (needs node)
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Support\MapEmbed;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$view = (string) file_get_contents(__DIR__ . '/../app/Views/frontend/contact.php');
if (preg_match('/function mountMaps\(wrapper\) \{.*?\n    \}\n/s', $view, $m) !== 1) {
    fwrite(STDERR, "FAIL: mountMaps() not found in contact.php\n");
    exit(1);
}
$mountMaps = $m[0];
$node = trim((string) shell_exec('command -v node'));
if ($node === '') {
    fwrite(STDERR, "FAIL: node is required to run the page script\n");
    exit(1);
}

$urls = [
    'https://www.google.com/maps/embed?pb=x' => true,
    'HTTPS://www.google.com/maps/embed?pb=x' => true,
    'HtTpS://www.openstreetmap.org/export/embed.html?bbox=1,2,3,4&Layer=Mapnik' => true,
    'http://www.google.com/maps/embed?pb=x' => false,
    'HTTP://www.google.com/maps/embed?pb=x' => false,
    'javascript:alert(1)//https://' => false,
    '//www.google.com/maps/embed?pb=x' => false,
    'data:text/html,https://x' => false,
];

$script = $mountMaps . <<<'JS'
const urls = JSON.parse(process.argv[2]);
const out = {};
for (const url of urls) {
    const children = [];
    const slot = {
        getAttribute: (name) => (name === 'data-map-src' ? url : 'google'),
        querySelector: () => null,
        appendChild: (el) => children.push(el),
    };
    const wrapper = { querySelectorAll: () => [slot] };
    globalThis.document = { createElement: () => { const attrs = {}; return { attrs, setAttribute: (k, v) => { attrs[k] = v; } }; } };
    mountMaps(wrapper);
    out[url] = children.length === 1 ? children[0].attrs.src : null;
}
process.stdout.write(JSON.stringify(out));
JS;
$file = tempnam(sys_get_temp_dir(), 'mapjs') . '.js';
file_put_contents($file, $script);
$json = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg((string) json_encode(array_keys($urls))) . ' 2>&1');
@unlink($file);
$mounted = json_decode((string) $json, true);
if (!is_array($mounted)) {
    fwrite(STDERR, "FAIL: the page script did not run: {$json}\n");
    exit(1);
}

foreach ($urls as $url => $expected) {
    $src = $mounted[$url] ?? null;
    if ($expected) {
        $check($src === $url, "mounted, URL untouched: {$url}", var_export($src, true));
    } else {
        $check($src === null, "not mounted: {$url}", var_export($src, true));
    }
    $check(MapEmbed::isSafeHttpsUrl($url) === $expected, "and the server agrees: {$url}");
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
