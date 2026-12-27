<?php
declare(strict_types=1);

/**
 * Shared bootstrap of the tests/flows-d3-*.unit.php scripts: the slot
 * database from .env, an OK/FAIL counter and a cleanup stack that also runs
 * when a test dies on an uncaught exception.
 *
 * Usage:
 *   $t = require __DIR__ . '/helpers/flows-review-d3.php';
 *   $db = $t->db; $t->check(cond, label); $t->onCleanup(fn() => ...); $t->finish();
 */

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

return (static function () use ($root): object {
    $env = [];
    foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) ?: [] as $line) {
        if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $env[trim($key)] = trim(trim($value), "\"'");
    }
    $user = getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? '');
    $pass = getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? ''));
    $name = getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? '');
    $socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
    $connect = static fn (string $class = mysqli::class): mysqli => $socket !== '' && file_exists($socket)
        ? new $class(null, $user, $pass, $name, 0, $socket)
        : new $class(getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'), $user, $pass, $name, (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)));
    try {
        $db = $connect();
        $db->set_charset('utf8mb4');
        \App\Support\DateHelper::synchronizeDatabaseSession($db);
    } catch (Throwable $e) {
        fwrite(STDERR, "FAIL: database unreachable — this suite is mandatory: {$e->getMessage()}\n");
        exit(1);
    }

    $t = new class($db, $root, $connect) {
        public int $passed = 0;
        public int $failed = 0;
        public string $run;
        /** @var list<callable> */
        private array $cleanups = [];
        private bool $cleaned = false;
        /** @var list<string> directories ensureDir() created, deepest first */
        private array $createdDirs = [];

        /** @param Closure(class-string<mysqli>=): mysqli $connect a second connection to the same database */
        public function __construct(public mysqli $db, public string $root, public Closure $connect)
        {
            $this->run = bin2hex(random_bytes(5));
        }

        public function check(bool $ok, string $label, string $detail = ''): void
        {
            echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
            $ok ? $this->passed++ : $this->failed++;
        }

        public function section(string $title): void
        {
            echo PHP_EOL . $title . PHP_EOL;
        }

        public function onCleanup(callable $fn): void
        {
            $this->cleanups[] = $fn;
        }

        public function cleanup(): void
        {
            if ($this->cleaned) {
                return;
            }
            $this->cleaned = true;
            // A test that died inside a transaction must not leave it open
            // under the DELETEs below.
            try { $this->db->rollback(); } catch (Throwable) {}
            foreach (array_reverse($this->cleanups) as $fn) {
                try { $fn(); } catch (Throwable $e) { fwrite(STDERR, 'cleanup: ' . $e->getMessage() . PHP_EOL); }
            }
            // Last, once the files are gone: the folders this run had to create.
            foreach ($this->createdDirs as $path) {
                if (is_dir($path) && count((array) scandir($path)) === 2) {
                    @rmdir($path);
                }
            }
        }

        /**
         * Make sure a directory the test writes into exists (a clean checkout
         * has no untracked folders such as public/uploads/autori). Every level
         * this call had to create is removed again after the cleanups, deepest
         * first, and only if it is empty by then.
         */
        public function ensureDir(string $dir): void
        {
            $created = [];
            for ($path = $dir; !is_dir($path) && $path !== dirname($path); $path = dirname($path)) {
                $created[] = $path;
            }
            if ($created === []) {
                return;
            }
            mkdir($dir, 0755, true);
            array_push($this->createdDirs, ...$created);
        }

        /** One scalar, null when the query has no row. */
        public function scalar(string $sql): mixed
        {
            $row = $this->db->query($sql)->fetch_row();
            return $row === null ? null : $row[0];
        }

        public function finish(): never
        {
            $this->cleanup();
            $this->db->close();
            echo PHP_EOL . "{$this->passed} passed, {$this->failed} failed" . PHP_EOL;
            exit($this->failed === 0 ? 0 : 1);
        }
    };

    set_exception_handler(static function (Throwable $e) use ($t): void {
        $t->cleanup();
        fwrite(STDERR, 'FAIL: uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL);
        exit(1);
    });

    return $t;
})();
