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
echo "Russian catalogue, number forms, mail and installer passed\n";
