<?php
declare(strict_types=1);

/**
 * Shared set-up of the tests/flows-d1-*.unit.php suites (authentication,
 * sessions and user management fixes of the 0.9.7 flows review).
 *
 * Starts a real PHP session (several code paths under test guard on
 * session_status()), buffers output so setcookie()/header() keep working
 * after the first OK line, and offers the check/summary helpers and a
 * disposable database built from installer/database/schema.sql.
 */

$flowsRoot = dirname(__DIR__, 2);
require_once $flowsRoot . '/vendor/autoload.php';
require_once __DIR__ . '/hardening-sandbox-db.php';

ini_set('session.use_cookies', '0');
ob_start();
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// config/settings.php (used by code that opens its own connection, such as
// SessionRoleRevalidator) reads the DB_* variables public/index.php loads from
// .env; on the command line nothing has loaded them.
// Decoded with the same dotenv parser public/index.php uses, so a quoted or
// escaped value (DB_PASS="p\$ss") reaches MySQL exactly as the app sends it.
$flowsDotenvFile = $flowsRoot . '/.env';
$flowsDotenv = is_file($flowsDotenvFile) ? \Dotenv\Dotenv::parse((string) file_get_contents($flowsDotenvFile)) : [];
foreach ($flowsDotenv as $flowsKey => $flowsValue) {
    $flowsKey = (string) $flowsKey;
    if (str_starts_with($flowsKey, 'DB_') && getenv($flowsKey) === false) {
        $flowsValue = (string) $flowsValue;
        putenv("{$flowsKey}={$flowsValue}");
        $_ENV[$flowsKey] = $flowsValue;
    }
}

// Links mailed by the code under test are built on a configured host only.
putenv('APP_CANONICAL_URL=https://library.example');
$_ENV['APP_CANONICAL_URL'] = 'https://library.example';

$GLOBALS['flowsPassed'] = 0;
$GLOBALS['flowsFailed'] = 0;

function flowsCheck(bool $ok, string $label, string $detail = ''): void
{
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $GLOBALS['flowsPassed']++ : $GLOBALS['flowsFailed']++;
}

function flowsSection(string $title): void
{
    echo PHP_EOL . $title . PHP_EOL;
}

/** Print the totals and end the script with the exit code CI reads. */
function flowsFinish(): never
{
    echo PHP_EOL . "Passed: {$GLOBALS['flowsPassed']}  Failed: {$GLOBALS['flowsFailed']}" . PHP_EOL;
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    exit($GLOBALS['flowsFailed'] === 0 ? 0 : 1);
}

/**
 * A request with a parsed body, as the controllers receive it.
 *
 * @param array<string, mixed> $body
 * @param array<string, string> $headers
 */
function flowsRequest(string $method, string $path, array $body = [], array $headers = [], array $query = []): \Psr\Http\Message\ServerRequestInterface
{
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, $path);
    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }
    if ($query !== []) {
        $request = $request->withQueryParams($query);
    }
    return $body === [] ? $request : $request->withParsedBody($body);
}

/**
 * Insert a user in $db and return its id.
 *
 * @param array<string, mixed> $extra columns overriding the defaults
 */
function flowsUser(mysqli $db, string $tag, string $tipo = 'standard', array $extra = []): int
{
    static $n = 0;
    $n++;
    $row = array_merge([
        'codice_tessera' => 'FD' . substr(md5($tag . getmypid()), 0, 8) . $n,
        'nome' => 'Flows',
        'cognome' => "{$tag} {$n}",
        'email' => strtolower("{$tag}-{$n}@example.invalid"),
        'password' => password_hash('Passw0rd-' . $n, PASSWORD_BCRYPT, ['cost' => 4]),
        'tipo_utente' => $tipo,
        'stato' => 'attivo',
        'email_verificata' => 1,
    ], $extra);
    $columns = implode(', ', array_map(static fn (string $c): string => "`{$c}`", array_keys($row)));
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $stmt = $db->prepare("INSERT INTO utenti ({$columns}) VALUES ({$marks})");
    $values = array_values($row);
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
}

/** @return array<string, mixed>|null */
function flowsUserRow(mysqli $db, int $id): ?array
{
    $row = $db->query("SELECT * FROM utenti WHERE id = {$id}")->fetch_assoc();
    return is_array($row) ? $row : null;
}

/** A user_sessions row for $userId (an ordinary sign-in), returns its id. */
function flowsSessionRow(mysqli $db, int $userId, ?string $token = null): int
{
    $hash = hash('sha256', $token ?? ('session:' . bin2hex(random_bytes(16))));
    $expires = gmdate('Y-m-d H:i:s', time() + 86400);
    $stmt = $db->prepare('INSERT INTO user_sessions (utente_id, token_hash, expires_at) VALUES (?, ?, ?)');
    $stmt->bind_param('iss', $userId, $hash, $expires);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
}

function flowsSessionRevoked(mysqli $db, int $rowId): ?bool
{
    $row = $db->query("SELECT is_revoked FROM user_sessions WHERE id = {$rowId}")->fetch_row();
    return $row === null ? null : ((int) $row[0] === 1);
}

/**
 * A disposable database holding copies (structure, foreign keys included) of
 * just the tables the code under test touches. Much cheaper than loading the
 * whole schema, and nothing a test does there reaches the shared database —
 * needed where the test must control EVERY row (e.g. "the last administrator").
 *
 * With FLOWS_KEEP_SANDBOX=1 the database is kept and reused by the next run
 * (its rows are emptied at the start either way).
 *
 * @param list<string> $tables
 * @return array{db: mysqli, name: string, drop: Closure(): void}
 */
function flowsSandbox(string $tag, array $tables): array
{
    $s = hardeningDbSettings();
    if ($s['user'] === '' || $s['base'] === '') {
        fwrite(STDERR, "FAIL: no database configured — this suite is mandatory\n");
        exit(1);
    }
    $base = preg_replace('/[^A-Za-z0-9_]/', '', $s['base']);
    $suffix = '_fd' . preg_replace('/[^a-z0-9]/', '', strtolower($tag));
    $name = $base . $suffix;
    // The sandbox is emptied row by row below and dropped at the end: it must
    // never resolve to a real database. A name that does not fit MySQL's 64
    // characters is refused instead of truncated (truncating could cut the
    // whole suffix off and land on the source database itself).
    $real = array_map('strtolower', array_filter([$s['base'], $s['envName'], $s['processName'], $base], static fn (string $n): bool => $n !== ''));
    if ($suffix === '_fd' || strlen($name) > 64 || in_array(strtolower($name), $real, true)) {
        fwrite(STDERR, "FAIL: refusing sandbox name '{$name}' (too long, tag-less or a real database)\n");
        exit(1);
    }

    $admin = hardeningSandboxConnect('');
    $admin->query("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $admin->close();

    $db = hardeningSandboxConnect($name);
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        $exists = $db->query("SHOW TABLES LIKE '{$table}'")->num_rows > 0;
        if (!$exists) {
            $ddl = $db->query("SHOW CREATE TABLE `{$base}`.`{$table}`")->fetch_row()[1];
            $db->query((string) $ddl);
        }
        $db->query("DELETE FROM `{$table}`");
    }
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    if (in_array('system_settings', $tables, true)) {
        // Outgoing mail goes to a closed local port: the attempt is made (and
        // logged by EmailService as "Failed to send email to <tag>", see EmailService::logTag()),
        // nothing leaves the machine.
        $db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES
            ('email', 'type', 'smtp'), ('email', 'smtp_host', '127.0.0.1'), ('email', 'smtp_port', '1'),
            ('email', 'smtp_security', ''), ('email', 'from_email', 'library@example.test')");
    }

    $drop = static function () use ($db, $name): void {
        try {
            if (getenv('FLOWS_KEEP_SANDBOX') !== '1') {
                $db->query("DROP DATABASE IF EXISTS `{$name}`");
            }
            $db->close();
        } catch (\Throwable) {
            // best effort: the next run reuses or rebuilds it
        }
    };

    return ['db' => $db, 'name' => $name, 'drop' => $drop];
}

/** Whether column $column of $row exists and holds SQL NULL. */
function flowsIsNull(?array $row, string $column): bool
{
    return is_array($row) && array_key_exists($column, $row) && $row[$column] === null;
}
