<?php
declare(strict_types=1);

/**
 * The password length limit is 72 bytes (bcrypt truncates there), and the
 * message says so. It said "72 characters": a 38-character password made of
 * accented letters (73 bytes) was refused with a message saying it fits.
 *
 * Run: php tests/password-limit-bytes-message.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Controllers\UsersController;
use App\Support\I18n;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
};
$policy = (new ReflectionMethod(UsersController::class, 'passwordPolicyError'));
$message = (new ReflectionMethod(UsersController::class, 'fieldErrorMessage'));

$accented = 'Aa1' . str_repeat('è', 35);
// ASCII symbols ($, !, #) take one byte each: the message must say that only
// SOME symbols take more than one, or a user drops valid symbols for nothing.
$someSymbols = [
    'it_IT' => 'alcuni simboli',
    'en_US' => 'some symbols',
    'de_DE' => 'manche Sonderzeichen',
    'fr_FR' => 'certains symboles',
    'da_DK' => 'nogle symboler',
];
foreach (['it_IT', 'en_US', 'de_DE', 'fr_FR', 'da_DK'] as $locale) {
    I18n::setLocale($locale);
    $key = $policy->invoke(null, $accented);
    $text = (string) $message->invoke(null, (string) $key);
    $check($key === 'password_too_long', "{$locale}: 38 accented characters (73 bytes) are refused");
    $check(str_contains($text, '72') && !preg_match('/72 (caratteri|characters|Zeichen|caractères|tegn)\b/u', $text), "{$locale}: the message does not promise 72 characters", $text);
    $check(preg_match('/\bbytes?\b/iu', $text) === 1, "{$locale}: it names the byte limit", $text);
    $check(str_contains($text, $someSymbols[$locale]), "{$locale}: only some symbols are said to take more than one byte", $text);
}
I18n::setLocale('it_IT');
$check($policy->invoke(null, 'Aa1' . str_repeat('x', 69)) === null, 'ASCII: 72 characters are still accepted');

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
