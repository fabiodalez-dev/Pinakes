<?php
declare(strict_types=1);

/**
 * Flows review D5-A1 / D5-B3 — the upgrade step for installations that already
 * exist (the "platform" migration fragment).
 *
 *   email.type   An installation whose Email tab was never saved from the
 *                admin has email.driver_mode (written by the installer) and no
 *                email.type. The migration creates type from driver_mode
 *                where the row is missing, and never touches a type that
 *                exists (whatever its value).
 *   German texts German installations were seeded with the Italian default
 *                texts. The migration replaces a text only where the install
 *                language is German and the stored value is still exactly the
 *                Italian default.
 *
 * Runs the REAL fragment, split with the Updater's own statement splitter (the
 * production path), against a sandbox database seeded with the OLD state; then
 * runs it again to prove it is idempotent.
 *
 * Needs MySQL (sandbox database <DB_NAME>_d5mig, dropped at the end).
 * Run: php tests/flows-d5-platform-migration.unit.php
 */

// The fragment under test: one place to update when it is merged into
// installer/database/migrations/migrate_<version>.sql.
const D5_PLATFORM_MIGRATION = '/installer/database/migrations/pending/migrate_0.9.7-beta.3.sql';

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$dotenv = Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env'));
// E2E_DB_* first, then .env: the resolution the other suites use
// (hardeningDbSettings() in tests/helpers/hardening-sandbox-db.php).
$env = [];
foreach (['HOST', 'USER', 'PASS', 'NAME', 'PORT', 'SOCKET'] as $part) {
    $override = getenv('E2E_DB_' . $part);
    $env['DB_' . $part] = $override !== false && $override !== '' ? $override : (string) ($dotenv['DB_' . $part] ?? '');
}
$socket = $env['DB_SOCKET'];
$connect = static function (?string $database) use ($env, $socket): mysqli {
    $db = new mysqli($env['DB_HOST'] !== '' ? $env['DB_HOST'] : 'localhost', $env['DB_USER'], $env['DB_PASS'], $database,
        (int) ($env['DB_PORT'] !== '' ? $env['DB_PORT'] : 3306), $socket !== '' ? $socket : null);
    $db->set_charset('utf8mb4');
    return $db;
};

$migrationFile = $ROOT . D5_PLATFORM_MIGRATION;
if (!is_file($migrationFile)) {
    fwrite(STDERR, "FAIL: migration fragment not found: {$migrationFile}\n");
    exit(1);
}
// Split exactly as Updater::runMigrations() does.
$updaterRef = new ReflectionClass(App\Support\Updater::class);
$splitter = $updaterRef->getMethod('splitSqlStatements');
$splitter->setAccessible(true);
// (comment lines dropped first, as it does: a comment may hold an apostrophe)
$migrationSql = implode("\n", array_filter(
    explode("\n", (string) file_get_contents($migrationFile)),
    static fn (string $line): bool => preg_match('/^\s*--/', $line) !== 1
));
$statements = $splitter->invoke($updaterRef->newInstanceWithoutConstructor(), $migrationSql);

$texts = require $ROOT . '/config/default_texts.php';

$sandbox = ($env['DB_NAME'] !== '' ? $env['DB_NAME'] : 'pinakes_test') . '_d5mig';
// Never a configured database (E2E_DB_NAME, the .env DB_NAME, a DB_NAME the
// process environment carries): the sandbox is dropped and recreated.
$realNames = array_map('strtolower', array_filter([$env['DB_NAME'], (string) ($dotenv['DB_NAME'] ?? ''), (string) (getenv('DB_NAME') ?: '')], static fn (string $n): bool => $n !== ''));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandbox) !== 1 || in_array(strtolower($sandbox), $realNames, true)) {
    fwrite(STDERR, "refusing sandbox database name '{$sandbox}'\n");
    exit(1);
}
$admin = $connect(null);
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db = $connect($sandbox);

try {
    // system_settings exactly as schema.sql declares it.
    $schema = (string) file_get_contents($ROOT . '/installer/database/schema.sql');
    if (preg_match('/CREATE TABLE `system_settings` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
        throw new RuntimeException('CREATE TABLE system_settings not found in schema.sql');
    }
    $db->query($m[0]);
    // The release's single migration file also carries the accounts section,
    // which updates utenti (its other tables are guarded on their existence).
    if (preg_match('/CREATE TABLE `utenti` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
        throw new RuntimeException('CREATE TABLE utenti not found in schema.sql');
    }
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query($m[0]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');

    /** @param array<int, array{0: string, 1: string, 2: ?string}> $rows */
    $seed = static function (array $rows) use ($db): void {
        $db->query('DELETE FROM system_settings');
        $stmt = $db->prepare('INSERT INTO system_settings (category, setting_key, setting_value) VALUES (?, ?, ?)');
        foreach ($rows as [$category, $key, $value]) {
            $stmt->bind_param('sss', $category, $key, $value);
            $stmt->execute();
        }
        $stmt->close();
    };
    /** @return array<string, ?string> "category.key" => value */
    $dump = static function () use ($db): array {
        $out = [];
        // The run-once marker of the entity repair (section C) is bookkeeping.
        foreach ($db->query("SELECT category, setting_key, setting_value FROM system_settings WHERE NOT (category = 'app' AND setting_key = 'installer_entities_decoded') ORDER BY category, setting_key")->fetch_all(MYSQLI_NUM) as $r) {
            $out[$r[0] . '.' . $r[1]] = $r[2];
        }
        return $out;
    };
    $migrate = static function () use ($db, $statements): void {
        foreach ($statements as $statement) {
            $result = $db->query($statement);
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        }
    };
    // Rows of an ordinary installation that the migration has no business with.
    $bystanders = [
        ['app', 'name', "Biblioteca dell'Orto"],
        ['email', 'from_email', 'no-reply@example.org'],
        ['email', 'smtp_host', 'smtp.example.org'],
        ['email', 'smtp_security', 'tls'],
        ['loans', 'pickup_expiry_days', '3'],
    ];
    $bystanderDump = [];
    foreach ($bystanders as [$c, $k, $v]) {
        $bystanderDump["{$c}.{$k}"] = $v;
    }
    ksort($bystanderDump);

    $check(count($statements) > 2, 'the fragment splits into statements with the Updater\'s splitter (' . count($statements) . ')');

    // -----------------------------------------------------------------------
    echo "A. email.type follows email.driver_mode\n";
    // -----------------------------------------------------------------------
    $cases = [
        'installer chose SMTP, Email tab never saved'  => [[['email', 'driver_mode', 'smtp']], ['email.driver_mode' => 'smtp', 'email.type' => 'smtp']],
        'installer chose PHPMailer'                    => [[['email', 'driver_mode', 'phpmailer']], ['email.driver_mode' => 'phpmailer', 'email.type' => 'mail']],
        'installer chose PHP mail()'                   => [[['email', 'driver_mode', 'mail']], ['email.driver_mode' => 'mail', 'email.type' => 'mail']],
        'pair saved from the admin (SMTP)'             => [[['email', 'driver_mode', 'smtp'], ['email', 'type', 'smtp']], ['email.driver_mode' => 'smtp', 'email.type' => 'smtp']],
        'pair saved from the admin (PHPMailer)'        => [[['email', 'driver_mode', 'phpmailer'], ['email', 'type', 'mail']], ['email.driver_mode' => 'phpmailer', 'email.type' => 'mail']],
        // An existing type is never rewritten, not even when it disagrees
        // with driver_mode: EmailService resolves that pair at run time.
        'existing pair that disagrees (smtp / mail)'   => [[['email', 'driver_mode', 'smtp'], ['email', 'type', 'mail']], ['email.driver_mode' => 'smtp', 'email.type' => 'mail']],
        'existing pair that disagrees (mail / smtp)'   => [[['email', 'driver_mode', 'mail'], ['email', 'type', 'smtp']], ['email.driver_mode' => 'mail', 'email.type' => 'smtp']],
        'existing empty type'                          => [[['email', 'driver_mode', 'smtp'], ['email', 'type', '']], ['email.driver_mode' => 'smtp', 'email.type' => '']],
        'legacy install with type only'                => [[['email', 'type', 'smtp']], ['email.type' => 'smtp']],
        'empty driver_mode'                            => [[['email', 'driver_mode', ''], ['email', 'type', 'smtp']], ['email.driver_mode' => '', 'email.type' => 'smtp']],
        'no email driver rows at all'                  => [[], []],
    ];
    foreach ($cases as $label => [$rows, $expected]) {
        $seed(array_merge($bystanders, $rows));
        $migrate();
        $after = $dump();
        $emailDriver = array_intersect_key($after, ['email.driver_mode' => 1, 'email.type' => 1]);
        ksort($expected);
        ksort($emailDriver);
        $check($emailDriver === $expected, "{$label}: " . json_encode($emailDriver));
        $check(array_diff_key($after, ['email.driver_mode' => 1, 'email.type' => 1]) === $bystanderDump, "{$label}: every other setting is untouched");
        $migrate();
        $check($dump() === $after, "{$label}: a second run changes nothing");
    }

    // -----------------------------------------------------------------------
    echo "B. German installations get the German default texts\n";
    // -----------------------------------------------------------------------
    $defaultsOf = static function (string $locale) use ($texts): array {
        $rows = [];
        foreach ($texts[$locale] as $category => $entries) {
            foreach ($entries as $key => $value) {
                $rows[] = [$category, $key, $value];
            }
        }
        return $rows;
    };
    $asDump = static function (array $rows): array {
        $out = [];
        foreach ($rows as [$c, $k, $v]) {
            $out["{$c}.{$k}"] = $v;
        }
        ksort($out);
        return $out;
    };
    $italianRows = $defaultsOf('it_IT');
    $germanDump = $asDump($defaultsOf('de_DE'));

    // A German install as the old installer left it, with two texts the
    // administrator has since rewritten (one of them still in Italian).
    $edited = $italianRows;
    foreach ($edited as &$row) {
        if ($row[0] === 'contacts' && $row[1] === 'page_title') {
            $row[2] = 'Schreiben Sie uns';
        }
        if ($row[0] === 'cookie_banner' && $row[1] === 'accept_all_text') {
            $row[2] = 'Accetta tutti!';
        }
        // Differs from the default by a trailing space only: an edit, kept.
        // utf8mb4_bin pads spaces and would call it equal.
        if ($row[0] === 'contacts' && $row[1] === 'page_content') {
            $row[2] .= ' ';
            $trailingEdit = $row[2];
        }
    }
    unset($row);
    $seed(array_merge($bystanders, [['app', 'locale', 'de_DE']], $edited));
    $migrate();
    $after = $dump();
    $expected = $germanDump;
    $expected['contacts.page_title'] = 'Schreiben Sie uns';
    $expected['cookie_banner.accept_all_text'] = 'Accetta tutti!';
    $check(isset($trailingEdit) && ($after['contacts.page_content'] ?? null) === $trailingEdit, 'a text that differs from the default by a trailing space is kept');
    if (isset($trailingEdit)) {
        $expected['contacts.page_content'] = $trailingEdit;
    }
    $got = array_intersect_key($after, $germanDump);
    $check($got === $expected, 'every untouched Italian default is now German (' . count(array_diff_assoc($got, $expected)) . ' differences)');
    $check($after['contacts.page_title'] === 'Schreiben Sie uns' && $after['cookie_banner.accept_all_text'] === 'Accetta tutti!', 'texts the administrator edited are kept, even one still in Italian');
    $check($after['privacy.cookie_banner_language'] === 'de' && $after['privacy.cookie_banner_country'] === 'DE', 'the cookie banner language and country are de / DE');
    $check(array_diff_key($after, $germanDump, ['app.locale' => 1]) === $bystanderDump, 'every other setting is untouched');
    $migrate();
    $check($dump() === $after, 'a second run changes nothing');

    foreach (['it_IT' => 'Italian', 'fr_FR' => 'French'] as $locale => $name) {
        // The worst case for a false match: an install of another language
        // that holds the Italian texts.
        $seed(array_merge($bystanders, [['app', 'locale', $locale]], $italianRows));
        $before = $dump();
        $migrate();
        $check($dump() === $before, "{$name} installation: nothing is rewritten");
    }
    $seed(array_merge($bystanders, $italianRows));
    $before = $dump();
    $migrate();
    $check($dump() === $before, 'installation without a stored language: nothing is rewritten');

    // -----------------------------------------------------------------------
    echo "\nC. names the old installer stored with HTML entities\n";
    // Before 0.9.7 the installer passed the library name and the sender name
    // through htmlspecialchars(ENT_QUOTES) before saving them: every page and
    // mail escapes them again and showed "dell&#039;Orto".
    $seed(array_merge(array_filter($bystanders, static fn (array $r): bool => $r[1] !== 'name'), [
        ['app', 'name', 'Biblioteca dell&#039;Orto &amp; &quot;Amici&quot;'],
        ['email', 'from_name', 'Biblioteca dell&#039;Orto'],
        ['email', 'smtp_username', 'user&amp;x'],
    ]));
    $migrate();
    $after = $dump();
    $check(($after['app.name'] ?? null) === 'Biblioteca dell\'Orto & "Amici"', 'C1 the library name is decoded (' . ($after['app.name'] ?? 'null') . ')');
    $check(($after['email.from_name'] ?? null) === "Biblioteca dell'Orto", 'C2 the sender name is decoded');
    $check(($after['email.smtp_username'] ?? null) === 'user&amp;x', 'C3 other settings are left alone');
    $check(($after['email.from_email'] ?? null) === 'no-reply@example.org', 'C4 bystanders untouched');
    $migrate();
    $check($dump() === $after, 'C5 a second run changes nothing');
    $db->query("UPDATE system_settings SET setting_value = 'Tom &amp;amp; Jerry' WHERE category = 'app' AND setting_key = 'name'");
    $migrate();
    $check(($dump()['app.name'] ?? null) === 'Tom &amp;amp; Jerry', 'C6 a name saved after the repair is never decoded again');
    $seed(array_merge($bystanders, [['email', 'from_name', 'Plain & simple']]));
    $before = $dump();
    $migrate();
    $after = $dump();
    $check($after === $before, 'C7 names without entities are not touched');

    // C8: the run is interrupted right after the decoding UPDATE, before the
    // marker INSERT (a timeout, a lost connection). The decoding and the marker
    // must commit together: otherwise the next run decodes the name a second
    // time and an entity typed on purpose ("&amp;quot;") ends as a bare quote.
    $seed(array_merge(array_filter($bystanders, static fn (array $r): bool => $r[1] !== 'name'), [
        ['app', 'name', 'Club &amp;quot;Libri&amp;quot;'],
    ]));
    $updateIdx = null;
    foreach ($statements as $i => $statement) {
        if (stripos($statement, 'SET s.setting_value') !== false) {
            $updateIdx = $i;
        }
    }
    $check($updateIdx !== null, 'C8 the decoding UPDATE is found in the fragment');
    if ($updateIdx !== null) {
        // A connection of its own: closing it is the interruption.
        $interrupted = $connect($sandbox);
        foreach (array_slice($statements, 0, $updateIdx + 1) as $statement) {
            $result = $interrupted->query($statement);
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        }
        $interrupted->close();
        $migrate();
        $check(($dump()['app.name'] ?? null) === 'Club &quot;Libri&quot;', 'C8 a run interrupted after the decoding, then run again, decodes the name once (' . ($dump()['app.name'] ?? 'null') . ')');
    }
} finally {
    $db->close();
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->close();
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
