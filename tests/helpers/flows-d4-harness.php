<?php
declare(strict_types=1);

/**
 * Shared bootstrap of the "flows review, domain 4" suites (public front end,
 * patron area, CMS, public API).
 *
 * Gives a suite: the slot database on a strict connection, a check() counter,
 * the REAL Slim application built from app/Routes/web.php (route middlewares
 * included), and a plain HTTP client for the Apache vhost that serves this
 * checkout — the only place where the global middlewares of public/index.php
 * (CSP, security headers) can be observed.
 */

use Slim\Psr7\Factory\ServerRequestFactory;

$d4Root = dirname(__DIR__, 2);
require_once $d4Root . '/vendor/autoload.php';

// Exactly what config/container.php sets for the running application.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** The slot connection, counting the statements sent through it. */
final class D4Db extends mysqli
{
    public int $statements = 0;

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $this->statements++;
        return parent::query($query, $result_mode);
    }

    public function prepare(string $query): mysqli_stmt|false
    {
        $this->statements++;
        return parent::prepare($query);
    }
}

final class D4
{
    public static string $root;
    /** @var array<string,string> */
    public static array $env = [];
    public static int $passed = 0;
    public static int $failed = 0;
    private static ?\Slim\App $app = null;

    public static function boot(string $root): void
    {
        self::$root = $root;
        foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) ?: [] as $line) {
            if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            self::$env[trim($key)] = trim(trim($value), "\"'");
        }
        // The slot's .env switches every rate limiter off for the browser
        // suites. These suites prove the limiters are wired, so the flag is
        // cleared for this process only (the vhost keeps its own environment).
        $_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT'] = '';
        putenv('PINAKES_E2E_BYPASS_RATE_LIMIT=');
        $_SESSION = [];
    }

    public static function db(): D4Db
    {
        return self::connect(null);
    }

    /**
     * A connection with the credentials of .env (overridable through the
     * E2E_DB_* variables): the socket when one is configured and exists,
     * host and port otherwise. $database null means the configured one.
     */
    public static function connect(?string $database): D4Db
    {
        $env = self::$env;
        $socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
        $host = getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1');
        $user = getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? '');
        $pass = getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? ''));
        $configured = getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? '');
        $name = $database ?? $configured;
        $port = (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? '3306'));
        $useSocket = $socket !== '' && file_exists($socket);
        $db = $useSocket
            ? new D4Db(null, $user, $pass, $name, 0, $socket)
            : new D4Db($host, $user, $pass, $name, $port);
        $db->set_charset('utf8mb4');
        if ($database === null) {
            // Code that opens a connection of its own (ConfigStore, some
            // middlewares) reads these, from $_ENV first.
            $settings = ['DB_HOST' => $useSocket ? 'localhost' : $host, 'DB_USER' => $user, 'DB_PASS' => $pass, 'DB_NAME' => $name, 'DB_PORT' => (string) $port];
            if ($useSocket) {
                $settings['DB_SOCKET'] = $socket;
            }
            foreach ($settings as $key => $value) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        return $db;
    }

    /**
     * Make sure an encryption key exists for this process. A developer's .env
     * has one; a bare environment (CI) has none, and SettingsEncryption then
     * refuses to encrypt. Returns the closure that puts everything back.
     */
    public static function ensureEncryptionKey(): \Closure
    {
        $before = [];
        foreach (['PLUGIN_ENCRYPTION_KEY', 'APP_KEY'] as $name) {
            $before[$name] = [array_key_exists($name, $_ENV) ? $_ENV[$name] : null, getenv($name)];
            if (!array_key_exists($name, $_ENV) && isset(self::$env[$name]) && self::$env[$name] !== '') {
                $_ENV[$name] = self::$env[$name];
            }
        }
        $has = static fn (string $name): bool => (string) ($_ENV[$name] ?? '') !== '' || (string) getenv($name) !== '';
        if (!$has('PLUGIN_ENCRYPTION_KEY') && !$has('APP_KEY')) {
            $_ENV['PLUGIN_ENCRYPTION_KEY'] = 'flows-d4-test-key-' . bin2hex(random_bytes(16));
        }
        \App\Support\SettingsEncryption::resetKeyCache();

        return static function () use ($before): void {
            foreach ($before as $name => [$envValue, $processValue]) {
                if ($envValue === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $envValue;
                }
                putenv($processValue === false ? $name : $name . '=' . $processValue);
            }
            \App\Support\SettingsEncryption::resetKeyCache();
        };
    }

    /** Remove every encryption key from this process; returns the restore closure. */
    public static function withoutEncryptionKey(): \Closure
    {
        $before = [];
        foreach (['PLUGIN_ENCRYPTION_KEY', 'APP_KEY'] as $name) {
            $before[$name] = [array_key_exists($name, $_ENV) ? $_ENV[$name] : null, getenv($name)];
            unset($_ENV[$name]);
            putenv($name);
        }
        \App\Support\SettingsEncryption::resetKeyCache();

        return static function () use ($before): void {
            foreach ($before as $name => [$envValue, $processValue]) {
                if ($envValue !== null) {
                    $_ENV[$name] = $envValue;
                }
                if ($processValue !== false) {
                    putenv($name . '=' . $processValue);
                }
            }
            \App\Support\SettingsEncryption::resetKeyCache();
        };
    }

    /**
     * Where the web server that serves this checkout answers, or '' when the
     * environment names none: E2E_BASE_URL, then APP_URL, then the .env.
     */
    public static function baseUrl(): string
    {
        foreach ([getenv('E2E_BASE_URL'), getenv('APP_URL'), self::$env['APP_URL'] ?? '', self::$env['APP_CANONICAL_URL'] ?? ''] as $candidate) {
            if (is_string($candidate) && preg_match('#^https?://#i', $candidate) === 1) {
                return rtrim($candidate, '/');
            }
        }
        return '';
    }

    /** True when that web server answers at all (any HTTP status). */
    public static function serverReachable(): bool
    {
        if (self::baseUrl() === '') {
            return false;
        }
        $ch = curl_init(self::baseUrl() . '/health');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 60]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $status > 0;
    }

    public static function check(bool $ok, string $label, string $detail = ''): void
    {
        echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
        $ok ? self::$passed++ : self::$failed++;
    }

    public static function section(string $title): void
    {
        echo PHP_EOL . $title . PHP_EOL;
    }

    public static function finish(): never
    {
        echo PHP_EOL . self::$passed . ' passed, ' . self::$failed . ' failed' . PHP_EOL;
        exit(self::$failed === 0 ? 0 : 1);
    }

    /** The real application: every route of web.php with its own middlewares. */
    public static function app(mysqli $db): \Slim\App
    {
        if (self::$app === null) {
            $container = new \DI\Container([
                'db' => $db,
                'hookManager' => new \App\Support\HookManager($db),
                // The same services config/container.php gives the front end.
                'pluginManager' => static fn (\Psr\Container\ContainerInterface $c) => new \App\Support\PluginManager($c->get('db'), $c->get('hookManager')),
                'themeManager' => static fn (\Psr\Container\ContainerInterface $c) => new \App\Support\ThemeManager($c->get('db')),
                'themeColorizer' => static fn () => new \App\Support\ThemeColorizer(),
            ]);
            $app = new \Slim\App(new \Slim\Psr7\Factory\ResponseFactory(), $container);
            (require self::$root . '/app/Routes/web.php')($app);
            self::$app = $app;
        }
        return self::$app;
    }

    /**
     * One request through the real application (in process).
     *
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $body
     * @param array<string,string> $headers
     * @param array<string,string> $server
     */
    public static function request(
        mysqli $db,
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        array $headers = [],
        array $server = []
    ): \Psr\Http\Message\ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server + ['REMOTE_ADDR' => '127.0.0.1']);
        if ($query !== []) {
            $request = $request->withQueryParams($query)->withUri($request->getUri()->withQuery(http_build_query($query)));
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return self::app($db)->handle($request);
    }

    /**
     * A GET through the real application, with an uncaught exception reported
     * as what the error middleware of public/index.php turns it into: a 500.
     *
     * @param array<string,mixed> $query
     * @return array{status:int, headers:array<string,string>, body:string, error:string}
     */
    public static function get(mysqli $db, string $path, array $query = []): array
    {
        $level = ob_get_level();
        try {
            $response = self::request($db, 'GET', $path, $query);
            $headers = [];
            foreach ($response->getHeaders() as $name => $values) {
                $headers[strtolower($name)] = implode("\n", $values);
            }
            return ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => (string) $response->getBody(), 'error' => ''];
        } catch (\Slim\Exception\HttpNotFoundException $e) {
            return ['status' => 404, 'headers' => [], 'body' => '', 'error' => 'route not found'];
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            return ['status' => 500, 'headers' => [], 'body' => '', 'error' => get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * One request to the Apache vhost that serves this checkout.
     *
     * @param array<int,string> $headers
     * @param array<string,mixed>|null $post
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public static function http(string $path, array $headers = [], ?array $post = null, ?string $cookieJar = null): array
    {
        $ch = curl_init(self::baseUrl() . $path);
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 240,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $responseHeaders[$name] = isset($responseHeaders[$name])
                        ? $responseHeaders[$name] . "\n" . trim($value)
                        : trim($value);
                }
                return strlen($line);
            },
        ]);
        if ($cookieJar !== null) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
        }
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => is_string($body) ? $body : ''];
    }

    /** Read one row of system_settings, or null when it does not exist. */
    public static function settingRow(mysqli $db, string $category, string $key): ?array
    {
        $stmt = $db->prepare('SELECT setting_value FROM system_settings WHERE category = ? AND setting_key = ?');
        $stmt->bind_param('ss', $category, $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $row;
    }

    /** Put a system_settings row back to exactly what settingRow() returned. */
    public static function restoreSetting(mysqli $db, string $category, string $key, ?array $row): void
    {
        if ($row === null) {
            $stmt = $db->prepare('DELETE FROM system_settings WHERE category = ? AND setting_key = ?');
            $stmt->bind_param('ss', $category, $key);
        } else {
            $value = $row[0];
            $stmt = $db->prepare('INSERT INTO system_settings (category, setting_key, setting_value) VALUES (?, ?, ?)
                                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $stmt->bind_param('sss', $category, $key, $value);
        }
        $stmt->execute();
        $stmt->close();
        \App\Support\ConfigStore::clearCache();
    }

    public static function setSetting(mysqli $db, string $category, string $key, string $value): void
    {
        self::restoreSetting($db, $category, $key, [$value]);
    }
}

D4::boot($d4Root);
