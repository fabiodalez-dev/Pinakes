<?php
declare(strict_types=1);

/**
 * Flows review D5-A1 — the SMTP configuration of installer step 6 must be the
 * one EmailService sends with.
 *
 * Step 6 (and ConfigStore::set('mail.driver', ...)) stores the driver as
 * email.driver_mode. EmailService looked only at email.type, which nothing but
 * the admin settings page writes, so after an install with "SMTP" every
 * notification, password reset and book-club email silently went through
 * PHP mail() until the Email tab was saved once from the admin.
 * And an SMTP server configured with "no encryption" got the literal string
 * 'none' as SMTPSecure.
 *
 *   A. Rows as step 6 writes them (driver_mode=smtp, no type), pointing at
 *      Mailpit: a real EmailService::sendEmail() reaches Mailpit.
 *   B. smtp_security=none: no forced encryption (SMTPSecure ''). With a
 *      username PHPMailer still upgrades to STARTTLS when the server offers
 *      it, so the password never crosses the network in clear and a server
 *      that refuses AUTH before STARTTLS (usual on 587) keeps accepting mail
 *      after an upgrade; an auth-less relay (no username) is not upgraded.
 *      tls/ssl are passed through.
 *   C. The REAL installer/steps/step6.php stores email.type next to
 *      email.driver_mode (smtp -> smtp, phpmailer -> mail, mail -> mail).
 *
 * Needs MySQL (sandbox database <DB_NAME>_d5mail, dropped at the end).
 * Section A needs Mailpit on 127.0.0.1:1025/8025 and is skipped (loudly)
 * without it. Run: php tests/flows-d5-email-driver-mode.unit.php
 */

use App\Support\EmailService;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

// .env decoded by the application's own parser (quotes, escapes), then the
// E2E_DB_* overrides first, as the other suites resolve them.
$dotenv = is_file($ROOT . '/.env') ? Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env')) : [];
$env = [];
foreach (['HOST', 'USER', 'PASS', 'NAME', 'PORT', 'SOCKET'] as $part) {
    $override = getenv('E2E_DB_' . $part);
    $env['DB_' . $part] = $override !== false && $override !== '' ? $override : (string) ($dotenv['DB_' . $part] ?? '');
}
$connect = static function (?string $database) use ($env): mysqli {
    $db = new mysqli(
        $env['DB_HOST'] !== '' ? $env['DB_HOST'] : 'localhost',
        $env['DB_USER'],
        $env['DB_PASS'],
        $database,
        (int) ($env['DB_PORT'] !== '' ? $env['DB_PORT'] : 3306),
        $env['DB_SOCKET'] !== '' ? $env['DB_SOCKET'] : null
    );
    $db->set_charset('utf8mb4');
    return $db;
};

$sandbox = ($env['DB_NAME'] !== '' ? $env['DB_NAME'] : 'pinakes_test') . '_d5mail';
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
$db->query(
    "CREATE TABLE system_settings (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        category VARCHAR(50) NOT NULL,
        setting_key VARCHAR(100) NOT NULL,
        setting_value TEXT,
        description TEXT,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_setting (category, setting_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

/** @param array<string, string> $rows */
$seed = static function (array $rows) use ($db): void {
    $db->query('DELETE FROM system_settings');
    $stmt = $db->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('email', ?, ?)");
    foreach ($rows as $key => $value) {
        $stmt->bind_param('ss', $key, $value);
        $stmt->execute();
    }
    $stmt->close();
};
$mailerOf = static function (EmailService $service): \PHPMailer\PHPMailer\PHPMailer {
    $prop = new ReflectionProperty(EmailService::class, 'mailer');
    $prop->setAccessible(true);
    return $prop->getValue($service);
};
$mailpit = static function (string $method, string $path): ?array {
    $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => 5, 'ignore_errors' => true]]);
    $raw = @file_get_contents('http://127.0.0.1:8025' . $path, false, $ctx);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
};

try {
    // -----------------------------------------------------------------------
    echo "A. Step 6 rows (driver_mode=smtp, no type): the email goes out via SMTP\n";
    // -----------------------------------------------------------------------
    $installerRows = [
        'driver_mode'   => 'smtp',
        'from_email'    => 'no-reply@pinakes-d5.test',
        'from_name'     => 'Pinakes D5',
        'smtp_host'     => '127.0.0.1',
        'smtp_port'     => '1025',
        'smtp_username' => '',
        'smtp_password' => '',
        'smtp_security' => 'none',
    ];
    $seed($installerRows);
    $service = new EmailService($db);
    $check($mailerOf($service)->Mailer === 'smtp', 'the mailer is configured for SMTP, not PHP mail()');
    $check($mailerOf($service)->Host === '127.0.0.1' && $mailerOf($service)->Port === 1025, 'with the host and port step 6 stored');

    if ($mailpit('GET', '/api/v1/info') === null) {
        echo "  SKIP Mailpit is not listening on 127.0.0.1:8025 — real send not exercised\n";
    } else {
        $subject = 'D5-A1 probe ' . bin2hex(random_bytes(6));
        $sent = $service->sendEmail('reader@pinakes-d5.test', $subject, '<p>probe</p>');
        $check($sent === true, 'sendEmail() reports success');
        $found = $mailpit('GET', '/api/v1/search?query=' . rawurlencode('subject:"' . $subject . '"'));
        $messages = is_array($found['messages'] ?? null) ? $found['messages'] : [];
        $check(count($messages) === 1, 'the message arrived in Mailpit (SMTP was really used)');
        foreach ($messages as $message) {
            $ctx = stream_context_create(['http' => [
                'method' => 'DELETE',
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode(['IDs' => [(string) ($message['ID'] ?? '')]]),
                'timeout' => 5,
                'ignore_errors' => true,
            ]]);
            @file_get_contents('http://127.0.0.1:8025/api/v1/messages', false, $ctx);
        }
    }

    $seed(['driver_mode' => 'mail', 'type' => 'smtp', 'smtp_host' => '127.0.0.1']);
    $check($mailerOf(new EmailService($db))->Mailer === 'mail', 'driver_mode=mail wins over a stale type=smtp');
    // The pair the migration leaves alone: the stored type says mail, the
    // driver chosen in the installer says SMTP. driver_mode decides.
    $seed(['driver_mode' => 'smtp', 'type' => 'mail', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1025']);
    $check($mailerOf(new EmailService($db))->Mailer === 'smtp', 'driver_mode=smtp wins over a stored type=mail');
    $seed(['driver_mode' => 'phpmailer', 'smtp_host' => '127.0.0.1']);
    $check($mailerOf(new EmailService($db))->Mailer === 'mail', 'driver_mode=phpmailer sends with mail()');
    $seed(['type' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1025']);
    $check($mailerOf(new EmailService($db))->Mailer === 'smtp', 'a legacy install with only type=smtp still uses SMTP');

    // -----------------------------------------------------------------------
    echo "B. smtp_security=none: no forced encryption, STARTTLS still protects the login\n";
    // -----------------------------------------------------------------------
    $seed(['driver_mode' => 'smtp', 'smtp_host' => 'smtp.pinakes-d5.test', 'smtp_port' => '587',
        'smtp_username' => 'mailer', 'smtp_password' => 'x', 'smtp_security' => 'none']);
    $mailer = $mailerOf(new EmailService($db));
    $check($mailer->SMTPSecure === '', "none + username: SMTPSecure is '' (got " . var_export($mailer->SMTPSecure, true) . ')');
    $check($mailer->SMTPAutoTLS === true, 'none + username: opportunistic STARTTLS is on (AUTH never goes in clear when the server offers TLS)');
    $check($mailer->SMTPAuth === true && $mailer->Username === 'mailer', 'none + username: authentication is still used');

    $seed(['driver_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1025',
        'smtp_username' => '', 'smtp_password' => '', 'smtp_security' => 'none']);
    $mailer = $mailerOf(new EmailService($db));
    $check($mailer->SMTPSecure === '' && $mailer->SMTPAutoTLS === false && $mailer->SMTPAuth === false,
        'none without username (auth-less relay): no encryption, no STARTTLS upgrade, no AUTH');

    foreach (['tls' => 'tls', 'ssl' => 'ssl', 'TLS' => 'tls'] as $stored => $expected) {
        $seed(['driver_mode' => 'smtp', 'smtp_host' => 'smtp.pinakes-d5.test', 'smtp_username' => 'mailer',
            'smtp_password' => 'x', 'smtp_security' => $stored]);
        $mailer = $mailerOf(new EmailService($db));
        $check($mailer->SMTPSecure === $expected, "smtp_security={$stored} -> SMTPSecure={$expected}");
    }
    $seed(['driver_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_username' => '', 'smtp_security' => 'tls']);
    $mailer = $mailerOf(new EmailService($db));
    $check($mailer->SMTPSecure === 'tls' && $mailer->SMTPAuth === false, 'tls without username: explicit STARTTLS, no AUTH');
} finally {
    $db->close();
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->close();
}

// ---------------------------------------------------------------------------
echo "C. Installer step 6 stores email.type next to email.driver_mode\n";
// ---------------------------------------------------------------------------
if (!function_exists('__')) {
    function __(string $key, mixed ...$args): string
    {
        return $args ? sprintf($key, ...$args) : $key;
    }
}
function completeStep($n): void
{
    // Leave step 6 through its catch instead of its header() + exit.
    throw new Exception('PK_TEST_STOP');
}
function renderHeader($step, $title): void
{
}
function renderFooter(): void
{
}
function installerCsrfField(): string
{
    return '';
}
function verifyInstallerCsrf(): bool
{
    return true;
}

require_once $ROOT . '/installer/classes/Installer.php';
require_once $ROOT . '/installer/classes/Validator.php';

final class D5MailFakeStatement
{
    /** @param array<int, array<int, string>> $rows */
    public function __construct(private array &$rows)
    {
    }

    public function execute(array $params): bool
    {
        $this->rows[] = $params;
        return true;
    }
}
final class D5MailFakePdo
{
    /** @var array<int, array<int, string>> */
    public array $rows = [];

    public function prepare(string $sql): D5MailFakeStatement
    {
        return new D5MailFakeStatement($this->rows);
    }
}
final class D5MailInstaller extends Installer
{
    public D5MailFakePdo $fakePdo;

    public function __construct($baseDir)
    {
        parent::__construct($baseDir);
        $this->fakePdo = new D5MailFakePdo();
    }

    public function getDatabaseConnection()
    {
        return $this->fakePdo;
    }
}

$tmpRoot = sys_get_temp_dir() . '/pk_d5mail_' . bin2hex(random_bytes(5));
mkdir($tmpRoot, 0700, true);
file_put_contents($tmpRoot . '/.env', "APP_ENV=production\nPLUGIN_ENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n");

/** @return array<string, string> */
$runStep6 = static function (string $driver) use ($ROOT, $tmpRoot): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST'] = 'library.example.org';
    $_SESSION = [];
    $_POST = [
        'email_driver'    => $driver,
        'from_email'      => 'no-reply@example.org',
        'from_name'       => 'Library',
        'smtp_host'       => 'smtp.example.org',
        'smtp_port'       => '587',
        'smtp_username'   => '',
        'smtp_password'   => '',
        'smtp_encryption' => 'tls',
    ];
    $installer = new D5MailInstaller($tmpRoot);
    $validator = new Validator();
    ob_start();
    try {
        (static function () use ($installer, $validator, $ROOT): void {
            require $ROOT . '/installer/steps/step6.php';
        })();
    } finally {
        ob_end_clean();
    }
    $out = [];
    foreach ($installer->fakePdo->rows as [$category, $key, $value]) {
        if ($category === 'email') {
            $out[$key] = $value;
        }
    }
    return $out;
};

foreach (['smtp' => 'smtp', 'phpmailer' => 'mail', 'mail' => 'mail'] as $driver => $expectedType) {
    $rows = $runStep6($driver);
    $check(($rows['driver_mode'] ?? null) === $driver, "driver {$driver}: email.driver_mode is stored");
    $check(($rows['type'] ?? null) === $expectedType, "driver {$driver}: email.type={$expectedType} is stored too");
}

@unlink($tmpRoot . '/.env');
@rmdir($tmpRoot);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
