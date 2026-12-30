<?php
declare(strict_types=1);

use App\Support\I18n;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (!I18n::setLocale('ru_RU') || I18n::translate('Catalogo') !== 'Каталог') {
    throw new RuntimeException('Russian catalogue unavailable');
}
foreach ([1 => 'книга', 2 => 'книги', 5 => 'книг', 11 => 'книг', 14 => 'книг', 21 => 'книга', 23 => 'книги'] as $value => $expected) {
    if (I18n::translatePlural('libro', 'libri', $value) !== $expected) {
        throw new RuntimeException("Unexpected Russian form for $value");
    }
}
// Three forms for every counted word, or one wording that fits every number.
$forms = require $root . '/app/Support/russian_plurals.php';
foreach (['app', 'storage/plugins', 'installer'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php' || $file->getPathname() === "$root/app/helpers.php") {
            continue;
        }
        preg_match_all('/\b(?:__n|plural_forms)\(\s*([\'"])((?:\\\\.|(?!\1).)+)\1\s*,\s*([\'"])((?:\\\\.|(?!\3).)+)\3/', file_get_contents($file->getPathname()), $calls, PREG_SET_ORDER);
        foreach ($calls as $call) {
            [$one, $many] = [stripslashes($call[2]), stripslashes($call[4])];
            if (!isset($forms[$one]) && I18n::translate($one) !== I18n::translate($many)) {
                throw new RuntimeException("No Russian number forms for \"$one\" ({$file->getPathname()})");
            }
        }
    }
}
// Every interface string is translated: what has no Cyrillic is a name, a code or an address.
$english = json_decode(file_get_contents($root . '/locale/en_US.json'), true);
foreach (json_decode(file_get_contents($root . '/locale/ru_RU.json'), true) as $key => $text) {
    if ($text === $english[$key] && $text !== 'Google Books API' && !preg_match('/\p{Cyrillic}/u', $text) && preg_match('/\b(?:the|and|of|to|is|are|not|with|for|your|this|book|books|save|error|loan|loans)\b/i', $text)) {
        throw new RuntimeException("Left in English: $key");
    }
}
$tokens = static function (array $mail): array {
    preg_match_all('/\{\{[^}]+\}\}/', implode(' ', $mail), $m);
    sort($m[0]);
    return $m[0];
};
$en = require $root . '/app/Support/mail_templates/en_US.php';
$ru = require $root . '/app/Support/mail_templates/ru_RU.php';
foreach ($en as $key => $message) {
    if (!isset($ru[$key]) || $tokens($message) !== $tokens($ru[$key])) {
        throw new RuntimeException("Missing placeholders in $key");
    }
}
$seed = file_get_contents($root . '/installer/database/data_ru_RU.sql');
foreach (["'cookie_banner_language', 'ru'", "'cookie_banner_country', 'RU'", "'/katalog-knig'", "'/registraciya'"] as $item) {
    if (!str_contains($seed, $item)) {
        throw new RuntimeException("Missing installer value $item");
    }
}
// Plugin names and descriptions come from plugin.json, where no __() literal shows them to ci-check-locales.
foreach (glob(dirname(__DIR__) . '/storage/plugins/*/plugin.json') ?: [] as $manifest) {
    $description = json_decode((string) file_get_contents($manifest), true)['description'] ?? '';
    foreach (['en_US', 'de_DE', 'fr_FR', 'da_DK', 'ru_RU'] as $locale) {
        $catalogue = json_decode((string) file_get_contents(dirname(__DIR__) . "/locale/$locale.json"), true);
        if (($catalogue[$description] ?? $description) === $description) {
            throw new RuntimeException("Plugin description without a $locale translation: $manifest");
        }
    }
}
// A language the editor asks for must be on disk, or TinyMCE stays in English.
foreach (['it_IT', 'de_DE', 'fr_FR', 'da_DK', 'ru_RU'] as $locale) {
    App\Support\I18n::setLocale($locale);
    $code = tinymce_language();
    if (!str_contains((string) file_get_contents(dirname(__DIR__) . "/public/assets/tinymce/langs/$code.js"), "addI18n(\"$code\"")) {
        throw new RuntimeException("No TinyMCE language pack for $locale");
    }
}
echo "Russian catalogue, number forms, mail and installer passed\n";
