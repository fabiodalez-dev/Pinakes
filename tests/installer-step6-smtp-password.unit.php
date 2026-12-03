<?php
declare(strict_types=1);

/**
 * Installer step 6 — a fresh install must be able to save an SMTP password.
 *
 * Step 6 encrypts the SMTP password with PLUGIN_ENCRYPTION_KEY. On a fresh
 * install that key lives only in the .env the wizard wrote at step 2: nothing
 * puts it in $_ENV (installer/index.php does that for a reinstall only), so the
 * step found no key and refused every SMTP password with "Chiave di cifratura
 * non disponibile".
 *
 * This runs the REAL installer/steps/step6.php against a site directory whose
 * .env carries the key, with $_ENV empty, and checks what reaches the database.
 *
 *   A. The password row is written, encrypted (ENC:v2:), and decrypts with the
 *      .env key exactly as App\Support\SettingsEncryption does.
 *   B. A .env without any key still fails closed: nothing is stored in clear.
 *   C. A container that injects PLUGIN_ENCRYPTION_KEY into the process
 *      environment with a value different from the .env one: the password is
 *      encrypted with the key the APPLICATION will use (process environment
 *      first, as its immutable Dotenv does), checked by decrypting it in a
 *      separate PHP process booted like public/index.php.
 *
 * No database needed. Run: php tests/installer-step6-smtp-password.unit.php
 */

$ROOT = dirname(__DIR__);

if (!function_exists('__')) {
    function __(string $key, mixed ...$args): string
    {
        return $args ? sprintf($key, ...$args) : $key;
    }
}
function completeStep($n): void
{
    $GLOBALS['pk_completed_step'] = $n;
}
function renderHeader($step, $title): void
{
}
function renderFooter(): void
{
}

require_once $ROOT . '/installer/classes/Installer.php';
require_once $ROOT . '/installer/classes/Validator.php';

/** Records what step 6 writes; stops the script before its exit(). */
final class Step6FakeStatement
{
    /** @param array<int, array{0:string,1:string,2:string}> $rows */
    public function __construct(private array &$rows)
    {
    }

    public function execute(array $params): bool
    {
        $this->rows[] = $params;
        if (count($this->rows) === 8) {
            // Every setting is in: leave through the catch instead of exit().
            throw new Exception('PK_TEST_STOP');
        }
        return true;
    }
}
final class Step6FakePdo
{
    /** @var array<int, array{0:string,1:string,2:string}> */
    public array $rows = [];

    public function prepare(string $sql): Step6FakeStatement
    {
        return new Step6FakeStatement($this->rows);
    }
}
final class Step6Installer extends Installer
{
    public Step6FakePdo $pdo;

    public function __construct($baseDir)
    {
        parent::__construct($baseDir);
        $this->pdo = new Step6FakePdo();
    }

    public function getDatabaseConnection()
    {
        return $this->pdo;
    }
}

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_step6_' . bin2hex(random_bytes(5));
$mkSite = static function (string $env) use ($tmpRoot): string {
    $d = $tmpRoot . '/site_' . bin2hex(random_bytes(4));
    mkdir($d, 0700, true);
    file_put_contents($d . '/.env', $env);
    return $d;
};

/**
 * @return array{rows: array<int, array{0:string,1:string,2:string}>, html: string}
 */
$runStep6 = static function (string $siteDir, string $password, array $processEnv = []) use ($ROOT): array {
    // A fresh install: the web server's environment carries none of the app
    // keys, unless the caller injects some (a container).
    unset($_ENV['PLUGIN_ENCRYPTION_KEY'], $_ENV['APP_KEY']);
    putenv('PLUGIN_ENCRYPTION_KEY');
    putenv('APP_KEY');
    foreach ($processEnv as $name => $value) {
        putenv($name . '=' . $value);
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST'] = 'library.example.org';
    $_SESSION = [];
    $_POST = [
        'email_driver'    => 'smtp',
        'from_email'      => 'no-reply@example.org',
        'from_name'       => 'Library',
        'smtp_host'       => 'smtp.example.org',
        'smtp_port'       => '587',
        'smtp_username'   => 'mailer',
        'smtp_password'   => $password,
        'smtp_encryption' => 'tls',
    ];
    $installer = new Step6Installer($siteDir);
    $validator = new Validator();
    ob_start();
    try {
        (static function () use ($installer, $validator, $ROOT): void {
            require $ROOT . '/installer/steps/step6.php';
        })();
    } finally {
        $html = (string) ob_get_clean();
    }
    return ['rows' => $installer->pdo->rows, 'html' => $html];
};
$valueOf = static function (array $rows, string $key): ?string {
    foreach ($rows as [$category, $k, $value]) {
        if ($category === 'email' && $k === $key) {
            return $value;
        }
    }
    return null;
};

// ---------------------------------------------------------------------------
echo "A. Fresh install: the key in .env is enough to store the SMTP password\n";
// ---------------------------------------------------------------------------
$key = bin2hex(random_bytes(32));
$password = 'S3cret "pa$$" \'word\'';
$run = $runStep6($mkSite("APP_ENV=production\nPLUGIN_ENCRYPTION_KEY={$key}\n"), $password);

$check(!str_contains($run['html'], 'Chiave di cifratura non disponibile'), 'step 6 does not report a missing encryption key');
$stored = $valueOf($run['rows'], 'smtp_password');
$check($stored !== null, 'the smtp_password setting reaches the database');
$check($stored !== null && str_starts_with($stored, 'ENC:v2:'), 'it is stored encrypted (ENC:v2:)');
$check($stored !== null && !str_contains($stored, $password), 'the plaintext is not in the stored value');

$plain = false;
if ($stored !== null && str_starts_with($stored, 'ENC:v2:')) {
    $raw = (string) base64_decode(substr($stored, 7), true);
    $plain = openssl_decrypt(
        substr($raw, 28),
        'aes-256-gcm',
        hash('sha256', $key, true),
        OPENSSL_RAW_DATA,
        substr($raw, 0, 12),
        substr($raw, 12, 16),
        "pinakes-settings-v2\0email\0smtp_password"
    );
}
$check($plain === $password, 'it decrypts with the .env key and the SettingsEncryption AAD');
$check($valueOf($run['rows'], 'smtp_host') === 'smtp.example.org', 'the other SMTP settings are written too');

// ---------------------------------------------------------------------------
echo "B. No key anywhere: still fails closed\n";
// ---------------------------------------------------------------------------
$run = $runStep6($mkSite("APP_ENV=production\n"), $password);
$check(str_contains($run['html'], 'Chiave di cifratura non disponibile'), 'step 6 reports the missing key');
$check($valueOf($run['rows'], 'smtp_password') === null, 'no password row is written');

// ---------------------------------------------------------------------------
echo "C. Key injected by the container AND in .env: the app can read the password\n";
// ---------------------------------------------------------------------------
$envKey = bin2hex(random_bytes(32));
$processKey = bin2hex(random_bytes(32));
$site = $mkSite("APP_ENV=production\nPLUGIN_ENCRYPTION_KEY={$envKey}\n");
try {
    $run = $runStep6($site, $password, ['PLUGIN_ENCRYPTION_KEY' => $processKey]);
} finally {
    putenv('PLUGIN_ENCRYPTION_KEY');
}
$stored = $valueOf($run['rows'], 'smtp_password');
$check($stored !== null && str_starts_with($stored, 'ENC:v2:'), 'the password is stored encrypted');
// The application as public/index.php boots it: same process environment,
// immutable Dotenv on the site's .env, then SettingsEncryption.
$appReads = static function (string $siteDir, string $value, array $processEnv) use ($ROOT): string {
    $code = 'require ' . var_export($ROOT . '/vendor/autoload.php', true) . ';'
        . 'Dotenv\\Dotenv::createImmutable(' . var_export($siteDir, true) . ')->safeLoad();'
        . 'echo json_encode(App\\Support\\SettingsEncryption::decrypt(' . var_export($value, true) . ', "email", "smtp_password"));';
    $env = array_filter(getenv(), static fn ($k): bool => !in_array($k, ['PLUGIN_ENCRYPTION_KEY', 'APP_KEY'], true), ARRAY_FILTER_USE_KEY);
    // Through env(1): proc_open() drops a variable whose value is empty, and
    // an exported-but-empty key is exactly what section D needs to pass.
    $cmd = ['/usr/bin/env'];
    foreach ($processEnv as $name => $value) {
        $cmd[] = $name . '=' . $value;
    }
    $cmd = array_merge($cmd, [PHP_BINARY, '-r', $code]);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    return (string) $out;
};
$check($stored !== null && $appReads($site, $stored, ['PLUGIN_ENCRYPTION_KEY' => $processKey]) === json_encode($password),
    'the application (container key wins over .env) decrypts it to the password typed');
// The fresh-install case of section A, read back by the application too.
$site = $mkSite("APP_ENV=production\nPLUGIN_ENCRYPTION_KEY={$envKey}\n");
$stored = $valueOf($runStep6($site, $password)['rows'], 'smtp_password');
$check($stored !== null && $appReads($site, $stored, []) === json_encode($password), 'key only in .env: the application decrypts it too');

// ---------------------------------------------------------------------------
echo "D. PLUGIN_ENCRYPTION_KEY exported EMPTY by the process environment\n";
// ---------------------------------------------------------------------------
// The immutable Dotenv keeps a variable the environment already defines, even
// empty: the .env value never reaches the application, which then falls back
// to APP_KEY. Step 6 must encrypt with that same key, not with the .env one.
$appKey = bin2hex(random_bytes(32));
$site = $mkSite("APP_ENV=production\nPLUGIN_ENCRYPTION_KEY={$envKey}\n");
$processEnv = ['PLUGIN_ENCRYPTION_KEY' => '', 'APP_KEY' => $appKey];
try {
    $run = $runStep6($site, $password, $processEnv);
} finally {
    putenv('PLUGIN_ENCRYPTION_KEY');
    putenv('APP_KEY');
}
$stored = $valueOf($run['rows'], 'smtp_password');
$check($stored !== null && str_starts_with($stored, 'ENC:v2:'), 'D1 the password is stored encrypted');
$check($stored !== null && $appReads($site, $stored, $processEnv) === json_encode($password),
    'D2 empty PLUGIN_ENCRYPTION_KEY + APP_KEY in the environment: the application (APP_KEY) decrypts it');
// Empty in the environment, APP_KEY only in .env: the application uses the
// .env APP_KEY (Dotenv fills in the variable the environment lacks).
$site = $mkSite("APP_ENV=production\nPLUGIN_ENCRYPTION_KEY={$envKey}\nAPP_KEY={$appKey}\n");
$processEnv = ['PLUGIN_ENCRYPTION_KEY' => ''];
try {
    $run = $runStep6($site, $password, $processEnv);
} finally {
    putenv('PLUGIN_ENCRYPTION_KEY');
}
$stored = $valueOf($run['rows'], 'smtp_password');
$check($stored !== null && $appReads($site, $stored, $processEnv) === json_encode($password),
    'D3 empty PLUGIN_ENCRYPTION_KEY, APP_KEY only in .env: the application decrypts it');
// Both exported empty: the application has no key at all, so step 6 must
// fail closed instead of encrypting with a .env key nobody will read.
$site = $mkSite("APP_ENV=production\nPLUGIN_ENCRYPTION_KEY={$envKey}\nAPP_KEY={$appKey}\n");
try {
    $run = $runStep6($site, $password, ['PLUGIN_ENCRYPTION_KEY' => '', 'APP_KEY' => '']);
} finally {
    putenv('PLUGIN_ENCRYPTION_KEY');
    putenv('APP_KEY');
}
$check(str_contains($run['html'], 'Chiave di cifratura non disponibile') && $valueOf($run['rows'], 'smtp_password') === null,
    'D4 both exported empty: step 6 reports the missing key and stores nothing');

// Cleanup
$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) ? $rm($p) : unlink($p);
    }
    rmdir($dir);
};
if (is_dir($tmpRoot)) {
    $rm($tmpRoot);
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
