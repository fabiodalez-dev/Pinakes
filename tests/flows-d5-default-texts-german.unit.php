<?php
declare(strict_types=1);

/**
 * Flows review D5-B3 — a German installation gets German default texts.
 *
 * config/default_texts.php had it_IT, en_US, fr_FR and da_DK. German is one of
 * the five languages the installer offers, but with no de_DE entry both the
 * installer (Installer::getLocaleDefaultTexts) and the running application
 * (ConfigStore) fell back to the Italian texts: footer, contact page, privacy
 * page and the whole cookie banner of a German library were in Italian.
 *
 * Asks the REAL Installer for the defaults of every locale it offers.
 *
 *   A. Every offered locale has its own texts with exactly the keys of it_IT.
 *   B. de_DE: nothing is left in Italian, and the cookie banner language and
 *      country are de / DE.
 *
 * No database needed. Run: php tests/flows-d5-default-texts-german.unit.php
 */

$ROOT = dirname(__DIR__);

if (!function_exists('__')) {
    function __(string $key, mixed ...$args): string
    {
        return $args ? sprintf($key, ...$args) : $key;
    }
}
require_once $ROOT . '/installer/classes/Installer.php';

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$method = new ReflectionMethod(Installer::class, 'getLocaleDefaultTexts');
$method->setAccessible(true);
$installer = new Installer($ROOT);
/** @return array<string, string> flattened "section.key" => text */
$textsOf = static function (string $locale) use ($method, $installer): array {
    $flat = [];
    foreach ((array) $method->invoke($installer, $locale) as $section => $entries) {
        foreach ((array) $entries as $key => $value) {
            $flat[$section . '.' . $key] = (string) $value;
        }
    }
    ksort($flat);
    return $flat;
};

$italian = $textsOf('it_IT');
// Keys whose value is legitimately the same in two languages.
$sameAllowed = ['privacy.page_title'];

echo "A. Every locale the installer offers has its own default texts\n";
foreach (['en_US', 'de_DE', 'fr_FR', 'da_DK'] as $locale) {
    $texts = $textsOf($locale);
    $check(array_keys($texts) === array_keys($italian), "{$locale}: same keys as it_IT (" . count($texts) . ')');
    $stillItalian = [];
    foreach ($texts as $key => $value) {
        if ($value === $italian[$key] && !in_array($key, $sameAllowed, true)) {
            $stillItalian[] = $key;
        }
    }
    $check($stillItalian === [], "{$locale}: no text falls back to Italian" . ($stillItalian === [] ? '' : ' — ' . implode(', ', array_slice($stillItalian, 0, 4)) . (count($stillItalian) > 4 ? ', …' : '')));
    $check(trim(implode('', $texts)) !== '' && !in_array('', $texts, true), "{$locale}: no empty text");
}

echo "B. German specifics\n";
$german = $textsOf('de_DE');
$check(($german['privacy.cookie_banner_language'] ?? null) === 'de', 'cookie banner language is de');
$check(($german['privacy.cookie_banner_country'] ?? null) === 'DE', 'cookie banner country is DE');
$check(($german['contacts.page_title'] ?? '') !== 'Contattaci' && ($german['cookie_banner.accept_all_text'] ?? '') !== 'Accetta tutti', 'the visible labels are not the Italian ones');
foreach (['contacts.page_content', 'privacy.page_content', 'privacy.cookie_policy_content', 'cookie_banner.banner_description', 'cookie_banner.preferences_description'] as $key) {
    $check(preg_match('#^<p>.+</p>$#s', $german[$key] ?? '') === 1, "{$key} keeps the <p> wrapper the editor expects");
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
