<?php
declare(strict_types=1);

/**
 * The per-account login counter treats two spellings as one account exactly
 * when the login treats them as one account.
 *
 * The login finds the account with `LOWER(email) = LOWER(?)` under the
 * collation of utenti.email (utf8mb4_unicode_ci on a standard install), which
 * folds case, accents and some letters ('ß' = 'ss'). The counter's key was a
 * PHP approximation of that: without ext-intl it folded only case, and even
 * with it 'ß' and 'ss' got two keys. Five failures with one spelling and the
 * next spelling started from an empty counter, from the same address.
 *
 *   a. With the database the key comes from the column's own collation: every
 *      spelling the login matches to an account gets the same key.
 *   b. Two addresses the login keeps apart keep two keys.
 *   c. Without a connection the old PHP folding is still used (case, spaces).
 *
 * Run: php tests/login-account-key-collation.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Support\RateLimiter;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$env = [];
foreach (preg_split('/\r?\n/', (string) @file_get_contents(dirname(__DIR__) . '/.env')) as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim(trim($v), "\"'");
    }
}
$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
$user = getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? '');
$pass = getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? '');
$name = getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? '');
try {
    $db = $socket !== '' && file_exists($socket)
        ? new mysqli(null, $user, $pass, $name, 0, $socket)
        : new mysqli(getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'), $user, $pass, $name, (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)));
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: database unreachable — this suite is mandatory: {$e->getMessage()}\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . "\n";
};
/** Whether the login query would match $typed to an account stored as $stored. */
$loginMatches = static function (string $stored, string $typed) use ($db): bool {
    $stmt = $db->prepare("SELECT LOWER(email) = LOWER(?) FROM (SELECT CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE " . (string) $db->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utenti' AND COLUMN_NAME = 'email'")->fetch_row()[0] . " AS email) t");
    $stmt->bind_param('ss', $typed, $stored);
    $stmt->execute();
    return (int) $stmt->get_result()->fetch_row()[0] === 1;
};

echo "a. spellings the login merges share one key\n";
foreach ([
    ['strasse@example.org', 'straße@example.org'],
    ['admin@example.org', 'ädmin@example.org'],
    ['admin@example.org', ' ADMIN@Example.org '],
    ['aeon@example.org', 'æon@example.org'],
] as [$stored, $typed]) {
    if (!$loginMatches($stored, trim($typed))) {
        echo "  (skip: the login keeps {$stored} and {$typed} apart under this collation)\n";
        continue;
    }
    $check(RateLimiter::accountKey($stored, $db) === RateLimiter::accountKey($typed, $db), "a. {$typed} counts against {$stored}");
}

echo "b. addresses the login keeps apart keep two keys\n";
$check(!$loginMatches('anna@example.org', 'anne@example.org'), 'b. (the login keeps anna and anne apart)');
$check(RateLimiter::accountKey('anna@example.org', $db) !== RateLimiter::accountKey('anne@example.org', $db), 'b. anna and anne: two keys');

echo "c. without a connection\n";
$check(RateLimiter::accountKey(' Admin@Example.org ') === RateLimiter::accountKey('admin@example.org'), 'c. case and spaces still fold');

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
