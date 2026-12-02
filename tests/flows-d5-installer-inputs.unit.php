<?php
declare(strict_types=1);

/**
 * Flows review D5-M1d, D5-M1c, D5-B1 — what the installer stores and promises.
 *
 * M1d. Validator::sanitize() HTML-encoded every value BEFORE it was stored:
 *      "Biblioteca dell'Orto & C." reached system_settings as
 *      "Biblioteca dell&#039;Orto &amp; C." (and a canonical URL with & reached
 *      .env as &amp;). The application escapes on output, so the entities were
 *      shown literally everywhere. Escaping belongs to the output, which every
 *      installer step already does.
 * M1c. When public/uploads is missing, step 1 wrote an .htaccess with a bare
 *      "php_flag engine off": outside mod_php (PHP-FPM, LiteSpeed) that
 *      directive is a 500 for every file under /uploads.
 * B1.  Step 5 advertised "JPG, PNG, GIF, WEBP - Max 5MB" and validated to that,
 *      then Installer::uploadLogo() (like the admin settings page) refused GIFs
 *      and anything above 2 MB.
 *
 * Runs the REAL step files (4, 5, 6, 1) with a recording PDO and a temporary
 * site directory.
 *
 * No database needed. Run: php tests/flows-d5-installer-inputs.unit.php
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
    // Leave the step through its catch instead of its header() + exit.
    throw new Exception('PK_TEST_STOP');
}
function renderHeader($step, $title): void
{
}
function renderFooter(): void
{
}

require_once $ROOT . '/installer/classes/Installer.php';
require_once $ROOT . '/installer/classes/Validator.php';

final class D5InputsFakeStatement
{
    /** @param array<int, array{sql: string, params: array<int|string, mixed>}> $log */
    public function __construct(private array &$log, private string $sql)
    {
    }

    public function execute(array $params = []): bool
    {
        $this->log[] = ['sql' => $this->sql, 'params' => $params];
        return true;
    }

    public function fetchColumn(): mixed
    {
        return false;
    }

    public function fetch(): mixed
    {
        return false;
    }
}
final class D5InputsFakePdo
{
    /** @var array<int, array{sql: string, params: array<int|string, mixed>}> */
    public array $log = [];

    public function prepare(string $sql): D5InputsFakeStatement
    {
        return new D5InputsFakeStatement($this->log, $sql);
    }

    public function lastInsertId(): string
    {
        return '1';
    }
}
final class D5InputsInstaller extends Installer
{
    public D5InputsFakePdo $fakePdo;

    public function __construct($baseDir)
    {
        parent::__construct($baseDir);
        $this->fakePdo = new D5InputsFakePdo();
    }

    public function getDatabaseConnection()
    {
        return $this->fakePdo;
    }
}

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_d5inputs_' . bin2hex(random_bytes(5));
mkdir($tmpRoot, 0700, true);
$mkSite = static function () use ($tmpRoot): string {
    $site = $tmpRoot . '/site_' . bin2hex(random_bytes(4));
    mkdir($site, 0700, true);
    file_put_contents($site . '/.env', "APP_ENV=production\nPLUGIN_ENCRYPTION_KEY=" . bin2hex(random_bytes(32))
        . "\nFORCE_HTTPS=false\nAPP_CANONICAL_URL=http://old.example.org\n");
    return $site;
};
/**
 * @param array<string, mixed> $post
 * @param array<string, mixed> $files
 * @return array{log: array<int, array{sql: string, params: array<int|string, mixed>}>, html: string, site: string}
 */
$runStep = static function (int $step, string $method, array $post = [], array $files = [], ?string $site = null) use ($ROOT, $mkSite): array {
    $site ??= $mkSite();
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_HOST'] = 'library.example.org';
    $_SESSION = ['app_locale' => 'it_IT'];
    $_POST = $post;
    $_FILES = $files;
    $_GET = [];
    $installer = new D5InputsInstaller($site);
    $validator = new Validator();
    $baseDir = $site;
    $installerBasePath = '';
    ob_start();
    try {
        (static function () use ($installer, $validator, $baseDir, $installerBasePath, $ROOT, $step): void {
            require $ROOT . "/installer/steps/step{$step}.php";
        })();
    } finally {
        $html = (string) ob_get_clean();
    }
    return ['log' => $installer->fakePdo->log, 'html' => $html, 'site' => $site];
};
/** Value bound for system_settings (category, key) in a recorded run. */
$setting = static function (array $log, string $category, string $key): ?string {
    foreach ($log as $entry) {
        $p = array_values($entry['params']);
        if (str_contains($entry['sql'], 'system_settings') && ($p[0] ?? null) === $category && ($p[1] ?? null) === $key) {
            return (string) $p[2];
        }
    }
    return null;
};

// ---------------------------------------------------------------------------
echo "M1d. Values are stored as typed, not HTML-encoded\n";
// ---------------------------------------------------------------------------
$validator = new Validator();
$check($validator->sanitize("  Biblioteca dell'Orto & C.  ") === "Biblioteca dell'Orto & C.", 'sanitize(): quotes and & are kept, the value is trimmed');
$check($validator->sanitize('Sala <b>studio</b>') === 'Sala studio', 'sanitize(): tags are still stripped');
$check($validator->sanitize(['a' => "l'a", 'b' => ' x ']) === ['a' => "l'a", 'b' => 'x'], 'sanitize(): arrays are handled element by element');

$run = $runStep(5, 'POST', ['app_name' => "Biblioteca dell'Orto & C.", 'canonical_url' => 'http://library.example.org/a&b', 'force_https' => '0']);
$check($setting($run['log'], 'app', 'name') === "Biblioteca dell'Orto & C.", 'step 5: app.name is stored as typed (got ' . var_export($setting($run['log'], 'app', 'name'), true) . ')');
$envValues = Installer::readEnvFile($run['site'] . '/.env') ?? [];
$check(($envValues['APP_CANONICAL_URL'] ?? null) === 'http://library.example.org/a&b', 'step 5: the canonical URL reaches .env with its & (got ' . var_export($envValues['APP_CANONICAL_URL'] ?? null, true) . ')');

$run = $runStep(6, 'POST', [
    'email_driver' => 'smtp', 'from_email' => 'no-reply@example.org', 'from_name' => "Biblioteca dell'Orto",
    'smtp_host' => 'smtp.example.org', 'smtp_port' => '587', 'smtp_username' => 'orto&co', 'smtp_password' => '', 'smtp_encryption' => 'tls',
]);
$check($setting($run['log'], 'email', 'from_name') === "Biblioteca dell'Orto", 'step 6: email.from_name is stored as typed (got ' . var_export($setting($run['log'], 'email', 'from_name'), true) . ')');
$check($setting($run['log'], 'email', 'smtp_username') === 'orto&co', 'step 6: email.smtp_username is stored as typed');

$run = $runStep(4, 'POST', ['nome' => "Anna D'Angelo", 'cognome' => 'R&amp;D', 'email' => 'admin@example.org',
    'password' => 'Str0ng!Passw0rd#2026', 'password_confirm' => 'Str0ng!Passw0rd#2026']);
$insert = null;
foreach ($run['log'] as $entry) {
    if (str_contains($entry['sql'], 'INSERT INTO utenti')) {
        $insert = $entry['params'];
    }
}
$check(is_array($insert) && ($insert['nome'] ?? $insert[':nome'] ?? null) === "Anna D'Angelo", "step 4: the administrator's name keeps its apostrophe");
$check(is_array($insert) && ($insert['cognome'] ?? $insert[':cognome'] ?? null) === 'R&amp;D', 'step 4: text typed literally as "&amp;" is not decoded behind the user\'s back');

// The values are escaped where they are printed.
$run = $runStep(6, 'POST', ['email_driver' => 'smtp', 'from_email' => 'not-an-email', 'from_name' => 'A "quoted" <name>',
    'smtp_host' => 'x" onfocus="y', 'smtp_port' => '587', 'smtp_username' => "o'brien", 'smtp_password' => '', 'smtp_encryption' => 'tls']);
$check(!str_contains($run['html'], 'x" onfocus="y') && str_contains($run['html'], 'x&quot; onfocus=&quot;y'), 'step 6 re-renders a rejected value escaped');
$run = $runStep(5, 'POST', ['app_name' => '', 'canonical_url' => 'x" onfocus="y']);
$check(!str_contains($run['html'], 'value="x" onfocus="y"'), 'step 5 re-renders a rejected value escaped');

// ---------------------------------------------------------------------------
echo "M1c. The uploads .htaccess is safe outside mod_php\n";
// ---------------------------------------------------------------------------
$site = $mkSite();
$run = $runStep(1, 'GET', [], [], $site);
$htaccess = $site . '/public/uploads/.htaccess';
$check(is_file($htaccess), 'step 1 creates public/uploads/.htaccess when the directory is missing');
$content = is_file($htaccess) ? (string) file_get_contents($htaccess) : '';
// Every php_flag line must sit inside an <IfModule> block.
$depth = 0;
$bare = 0;
foreach (preg_split('/\R/', $content) ?: [] as $line) {
    $line = trim($line);
    if (stripos($line, '<IfModule') === 0) {
        $depth++;
    } elseif (stripos($line, '</IfModule') === 0) {
        $depth--;
    } elseif (stripos($line, 'php_flag') === 0 && $depth === 0) {
        $bare++;
    }
}
$check($content !== '' && stripos($content, 'php_flag engine off') !== false, 'it still switches the PHP engine off under mod_php');
$check($bare === 0, 'no php_flag directive outside an <IfModule> (a bare one is a 500 under PHP-FPM)');
$check(str_contains($run['html'], 'chmod 777 public/uploads'), 'the manual instructions are unchanged (777)');

// ---------------------------------------------------------------------------
echo "B1. Step 5 promises what uploadLogo() accepts: PNG/JPG/WEBP up to 2 MB\n";
// ---------------------------------------------------------------------------
$run = $runStep(5, 'GET');
$check(preg_match('/<input[^>]*name="logo_file"[^>]*accept="([^"]*)"/', $run['html'], $m) === 1 && !str_contains($m[1], 'gif'), 'the file picker does not offer GIF');
$check(!str_contains($run['html'], '5MB') && !str_contains($run['html'], 'GIF'), 'the hint does not mention GIF or 5MB');
$check(str_contains($run['html'], '2MB'), 'the hint states the real 2MB limit');

$gif = $tmpRoot . '/logo.gif';
file_put_contents($gif, base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
$run = $runStep(5, 'POST', ['app_name' => 'Library', 'canonical_url' => ''],
    ['logo_file' => ['name' => 'logo.gif', 'type' => 'image/gif', 'tmp_name' => $gif, 'error' => UPLOAD_ERR_OK, 'size' => filesize($gif)]]);
$check(str_contains($run['html'], 'Tipo di file non consentito'), 'a GIF is refused by the form validation, with its own message');

$png = $tmpRoot . '/logo.png';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
$run = $runStep(5, 'POST', ['app_name' => 'Library', 'canonical_url' => ''],
    ['logo_file' => ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => 3 * 1024 * 1024]]);
$check(str_contains($run['html'], 'Il file supera la dimensione massima di 2 MB'), 'a 3 MB PNG is refused by the form validation at 2 MB');

// Cleanup
$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) && !is_link($p) ? $rm($p) : unlink($p);
    }
    rmdir($dir);
};
$rm($tmpRoot);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
