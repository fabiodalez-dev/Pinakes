<?php
declare(strict_types=1);

/**
 * Flows review D5-A3 — the installer's two ways of importing schema.sql and
 * the seed data must both work and must produce the same database.
 *
 * 1. mysql client route (runMysqlClientImport): the configured DB_SOCKET was
 *    never passed to the client, so an install that reaches MySQL through a
 *    socket (host/port not usable) always failed there and fell back to PDO.
 * 2. PDO route (hosting without exec()): the splitter was not quote-aware
 *    (a `--` or a ";\n" inside a string literal cut the statement in two), and
 *    up to ten failed schema statements were swallowed as "warnings".
 *
 * Every import below is the REAL Installer code, run in a subprocess against a
 * sandbox database; the PDO route is forced with `-d disable_functions=exec`,
 * which is exactly the condition that selects it in production.
 *
 *   A. Client route with DB_SOCKET set and an unusable host/port: it imports.
 *   B. PDO route: schema.sql + data_it_IT.sql import, and the result has the
 *      same tables, columns and row counts as the client route.
 *   C. PDO route, valid SQL the old splitter broke: `--` inside a DEFAULT,
 *      ";<newline>" inside a seeded string.
 *   D. PDO route, a failing schema statement stops the import instead of
 *      being swallowed.
 *
 * Both routes are compared with a reference that depends on neither: the same
 * files run by the server through mysqli::multi_query().
 *
 * Needs MySQL or MariaDB, over a socket (DB_SOCKET in .env) or TCP. The client
 * route is exercised when a `mysql` client that can reach the server is on the
 * PATH, and skipped (loudly) otherwise. Sandbox databases <DB_NAME>_d5imp_*,
 * dropped at the end. Run: php tests/flows-d5-installer-sql-import.unit.php
 */

// ---------------------------------------------------------------------------
// Subprocess mode: one import with the installer copy of <site>.
// ---------------------------------------------------------------------------
if (($argv[1] ?? '') === '--import') {
    [, , $site, $mode] = $argv;
    if (!function_exists('__')) {
        function __(string $key, mixed ...$args): string
        {
            return $args ? sprintf($key, ...$args) : $key;
        }
    }
    require $site . '/installer/classes/Installer.php';
    $_SESSION = ['app_locale' => 'it_IT'];
    $result = ['ok' => false, 'error' => null, 'exec' => function_exists('exec')];
    try {
        $installer = new Installer($site);
        $installer->loadEnvConfig();
        if ($mode === 'client') {
            // The client route on its own: importSchema() would hide a client
            // failure behind its PDO fallback.
            foreach (['importSchemaViaExec' => 'schema.sql', 'importDataViaExec' => 'data_it_IT.sql'] as $method => $file) {
                $m = new ReflectionMethod(Installer::class, $method);
                $m->setAccessible(true);
                $m->invoke($installer, $site . '/installer/database/' . $file);
            }
        } else {
            $installer->importSchema();
            $installer->importData();
        }
        $result['ok'] = true;
    } catch (\Throwable $e) {
        $result['error'] = $e->getMessage();
    }
    echo json_encode($result);
    exit(0);
}

$ROOT = dirname(__DIR__);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

// .env decoded by the application's own parser (quotes, escapes: the
// installer writes DB_PASS="p\$ss" for p$ss), then the E2E_DB_* overrides
// first, as the other suites resolve them.
require $ROOT . '/vendor/autoload.php';
$dotenv = is_file($ROOT . '/.env') ? Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env')) : [];
$env = [];
foreach (['HOST', 'USER', 'PASS', 'NAME', 'PORT', 'SOCKET'] as $part) {
    $override = getenv('E2E_DB_' . $part);
    $value = $override !== false && $override !== '' ? $override : ($dotenv['DB_' . $part] ?? null);
    if ($value !== null && $value !== '') {
        $env['DB_' . $part] = (string) $value;
    }
}
// Socket when .env has one, host and port otherwise (CI connects over TCP).
$socket = (string) ($env['DB_SOCKET'] ?? '');
if ($socket !== '' && !file_exists($socket)) {
    $socket = '';
}
$dbHost = (string) ($env['DB_HOST'] ?? '127.0.0.1');
$dbPort = (int) ($env['DB_PORT'] ?? 3306);
$connect = static function (?string $database) use ($env, $socket, $dbHost, $dbPort): mysqli {
    $db = $socket !== ''
        ? new mysqli('localhost', $env['DB_USER'] ?? '', $env['DB_PASS'] ?? '', $database, $dbPort, $socket)
        : new mysqli($dbHost, $env['DB_USER'] ?? '', $env['DB_PASS'] ?? '', $database, $dbPort);
    $db->set_charset('utf8mb4');
    return $db;
};
// Sandbox names: <DB_NAME>_d5imp_<suffix>. The prefix keeps the start of the
// configured name (a developer account is granted on its own prefix, e.g.
// fabiodal_biblioteca_wt%), but a long name must leave room for the suffixes
// within MySQL's 64 characters: it is then cut and a short hash of the whole
// name keeps two long names apart.
$sandboxBase = (string) preg_replace('/[^A-Za-z0-9_]/', '', (string) ($env['DB_NAME'] ?? 'pinakes_test'));
$sandboxSuffixRoom = 8; // the longest suffix below is "client"
$sandboxPrefix = $sandboxBase . '_d5imp_';
if (strlen($sandboxPrefix) + $sandboxSuffixRoom > 64) {
    $hash = '_' . substr(sha1($sandboxBase), 0, 6);
    $sandboxPrefix = substr($sandboxBase, 0, 64 - $sandboxSuffixRoom - strlen('_d5imp_') - strlen($hash)) . $hash . '_d5imp_';
}
// Every sandbox is dropped and recreated: never one named like the configured database.
$realNames = array_map('strtolower', array_filter([(string) ($env['DB_NAME'] ?? ''), (string) ($dotenv['DB_NAME'] ?? ''), (string) (getenv('DB_NAME') ?: '')], static fn (string $n): bool => $n !== ''));

// The installer shells out to a client called `mysql`. Whether one is on the
// PATH and can reach this server depends on the machine (a MariaDB server image
// ships `mariadb` only; an old client may not speak the server's auth plugin).
// Probe it the way the installer will use it; without it section A is skipped
// and the PDO route is still checked against the client-independent reference.
$clientUsable = static function () use ($env, $socket, $dbHost, $dbPort): bool {
    if (!function_exists('exec')) {
        return false;
    }
    $target = $socket !== ''
        ? '--socket=' . escapeshellarg($socket)
        : '--host=' . escapeshellarg($dbHost) . ' --port=' . $dbPort . ' --protocol=TCP';
    $cmd = 'MYSQL_PWD=' . escapeshellarg((string) ($env['DB_PASS'] ?? '')) . ' mysql ' . $target
        . ' --user=' . escapeshellarg((string) ($env['DB_USER'] ?? '')) . ' -e ' . escapeshellarg('SELECT 1') . ' 2>&1';
    $out = [];
    $code = 1;
    exec($cmd, $out, $code);
    return $code === 0;
};
$haveClient = $clientUsable();

// --only=A,C,D runs a subset (B imports the whole schema twice: minutes).
$only = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = array_map('strtoupper', explode(',', substr($arg, 7)));
    }
}
$runs = static fn (string $section): bool => $only === null || in_array($section, $only, true);

$tmpRoot = sys_get_temp_dir() . '/pk_d5imp_' . bin2hex(random_bytes(5));
mkdir($tmpRoot, 0700, true);
$copyDir = static function (string $from, string $to) use (&$copyDir): void {
    mkdir($to, 0700, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        is_dir($from . '/' . $f) ? $copyDir($from . '/' . $f, $to . '/' . $f) : copy($from . '/' . $f, $to . '/' . $f);
    }
};
$quote = static fn (string $v): string => '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $v) . '"';

$databases = [];
$admin = $connect(null);
/**
 * A site directory with its own copy of the installer and a .env that reaches
 * MySQL through the socket only: host and port point at nothing.
 */
$mkSite = static function (string $suffix, bool $slim = false) use ($tmpRoot, $ROOT, $copyDir, $env, $socket, $dbHost, $dbPort, $quote, $admin, $sandboxPrefix, $realNames, &$databases): array {
    $database = $sandboxPrefix . $suffix;
    if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $database) !== 1 || in_array(strtolower($database), $realNames, true)) {
        throw new RuntimeException("refusing sandbox database name '{$database}'");
    }
    $admin->query("DROP DATABASE IF EXISTS `{$database}`");
    $admin->query("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $databases[] = $database;

    $site = $tmpRoot . '/site_' . $suffix;
    mkdir($site, 0700, true);
    $copyDir($ROOT . '/installer/classes', $site . '/installer/classes');
    mkdir($site . '/installer/database', 0700, true);
    if ($slim) {
        // Sections C and D are about the splitter and the error handling, not
        // about the size of the schema: one real table and one real seed row,
        // in the dump format of schema.sql (conditional comments included).
        $schema = (string) file_get_contents($ROOT . '/installer/database/schema.sql');
        if (preg_match('/CREATE TABLE `system_settings` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
            throw new RuntimeException('CREATE TABLE system_settings not found in schema.sql');
        }
        file_put_contents(
            $site . '/installer/database/schema.sql',
            "-- slim schema\n/*!40101 SET @saved_cs_client     = @@character_set_client */;\n/*!50503 SET character_set_client = utf8mb4 */;\n"
            . $m[0] . "\n/*!40101 SET character_set_client = @saved_cs_client */;\n"
        );
        file_put_contents(
            $site . '/installer/database/data_it_IT.sql',
            "-- slim data\nINSERT INTO `system_settings` (`category`, `setting_key`, `setting_value`) VALUES ('app', 'name', 'Pinakes');\n"
        );
    } else {
        foreach (['schema.sql', 'data_it_IT.sql'] as $file) {
            copy($ROOT . '/installer/database/' . $file, $site . '/installer/database/' . $file);
        }
    }
    file_put_contents(
        $site . '/.env',
        // With a socket: host and port point at nothing, so only a client
        // that is given the socket can connect. Without: plain TCP.
        ($socket !== '' ? "DB_HOST=127.0.0.1\nDB_PORT=1\n" : 'DB_HOST=' . $quote($dbHost) . "\nDB_PORT={$dbPort}\n")
        . 'DB_USER=' . $quote((string) ($env['DB_USER'] ?? '')) . "\n"
        . 'DB_PASS=' . $quote((string) ($env['DB_PASS'] ?? '')) . "\n"
        . "DB_NAME={$database}\n"
        . 'DB_SOCKET=' . $quote($socket) . "\n"
        . "APP_LOCALE=it_IT\n"
    );
    return [$site, $database];
};
/** @return array{ok: bool, error: ?string, exec: bool} */
$import = static function (string $site, string $mode): array {
    $cmd = escapeshellarg(PHP_BINARY)
        . ($mode === 'pdo' ? ' -d disable_functions=exec' : '')
        . ' ' . escapeshellarg(__FILE__) . ' --import ' . escapeshellarg($site) . ' ' . escapeshellarg($mode) . ' 2>&1';
    $out = (string) shell_exec($cmd);
    $json = json_decode(substr($out, (int) strrpos($out, '{"ok"')), true);
    return is_array($json) ? $json : ['ok' => false, 'error' => 'subprocess output: ' . substr($out, 0, 400), 'exec' => true];
};
/** @return array{tables: array<string, int>, columns: array<int, string>} */
$snapshot = static function (string $database) use ($connect): array {
    $db = $connect($database);
    $tables = [];
    foreach ($db->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetch_all(MYSQLI_NUM) as $row) {
        $name = (string) $row[0];
        $tables[$name] = (int) $db->query("SELECT COUNT(*) FROM `{$name}`")->fetch_row()[0];
    }
    ksort($tables);
    $columns = [];
    $res = $db->query(
        "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COALESCE(COLUMN_DEFAULT, '<null>') AS d, EXTRA
           FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
          ORDER BY TABLE_NAME, ORDINAL_POSITION"
    );
    foreach ($res->fetch_all(MYSQLI_NUM) as $row) {
        $columns[] = implode('|', $row);
    }
    $db->close();
    return ['tables' => $tables, 'columns' => $columns];
};

try {
    $full = $runs('B');

    // The reference both routes are compared with: the same two files fed to
    // the server through mysqli::multi_query(), i.e. parsed by the server
    // itself, with no client program and none of the installer's code.
    $reference = null;
    if ($full) {
        [, $referenceDb] = $mkSite('ref');
        $refConn = $connect($referenceDb);
        foreach (['schema.sql', 'data_it_IT.sql'] as $file) {
            $refConn->multi_query((string) file_get_contents($ROOT . '/installer/database/' . $file));
            do {
                $result = $refConn->store_result();
                if ($result instanceof mysqli_result) {
                    $result->free();
                }
            } while ($refConn->more_results() && $refConn->next_result());
        }
        $refConn->close();
        $reference = $snapshot($referenceDb);
        $check(count($reference['tables']) > 50 && ($reference['tables']['generi'] ?? 0) > 0, 'reference: the server itself imports schema and data (' . count($reference['tables']) . ' tables)');
    }
    $sameAsReference = static function (array $got, string $route) use (&$reference, $check): void {
        $check(array_keys($got['tables']) === array_keys($reference['tables']), "{$route}: same tables as the reference (" . count($got['tables']) . ')');
        $diff = array_diff_assoc($got['tables'], $reference['tables']) + array_diff_assoc($reference['tables'], $got['tables']);
        $check($diff === [], "{$route}: same row count in every table" . ($diff === [] ? '' : ' — differs: ' . implode(', ', array_keys($diff))));
        $check($got['columns'] === $reference['columns'], "{$route}: same columns, types and defaults (" . count($got['columns']) . ' columns)');
    };

    // -----------------------------------------------------------------------
    echo "A. mysql client route" . ($socket !== '' ? " with DB_SOCKET set (host/port unusable)\n" : " over TCP\n");
    // -----------------------------------------------------------------------
    if (!$runs('A')) {
        echo "  (not run: --only without A)\n";
    } elseif ($haveClient) {
        [$clientSite, $clientDb] = $mkSite('client', !$full);
        $run = $import($clientSite, 'client');
        $check($run['ok'] === true, 'schema and seed data import through the mysql client' . ($run['ok'] ? '' : ' — ' . substr((string) $run['error'], 0, 200)));
        $client = $snapshot($clientDb);
        if ($full) {
            $sameAsReference($client, 'client route');
        } else {
            $check(($client['tables']['system_settings'] ?? 0) === 1, 'the client route created the table and seeded its row');
        }
    } else {
        echo "  SKIP client route — no `mysql` client on this machine that can reach the server\n";
    }

    // -----------------------------------------------------------------------
    echo "B. PDO route (exec() disabled) imports the same database\n";
    // -----------------------------------------------------------------------
    if ($full) {
        [$pdoSite, $pdoDb] = $mkSite('pdo');
        $run = $import($pdoSite, 'pdo');
        $check($run['exec'] === false, 'the subprocess really runs without exec()');
        $check($run['ok'] === true, 'schema.sql and data_it_IT.sql import through PDO' . ($run['ok'] ? '' : ' — ' . substr((string) $run['error'], 0, 300)));
        $sameAsReference($snapshot($pdoDb), 'PDO route');
    } else {
        echo "  (not run: --only without B)\n";
    }

    // -----------------------------------------------------------------------
    echo "C. PDO route: string literals with `--` and \";<newline>\" survive\n";
    // -----------------------------------------------------------------------
    if (!$runs('C')) {
        echo "  (not run: --only without C)\n";
    } else {
        [$edgeSite, $edgeDb] = $mkSite('edge', true);
        file_put_contents(
            $edgeSite . '/installer/database/schema.sql',
            "\nCREATE TABLE `zz_d5_edge` (\n"
            . "  `id` int NOT NULL,\n"
            . "  `note` varchar(100) NOT NULL DEFAULT 'a -- b',\n"
            . "  `body` text,\n"
            . "  PRIMARY KEY (`id`)\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='x; /* y */ # z';\n",
            FILE_APPEND
        );
        file_put_contents(
            $edgeSite . '/installer/database/data_it_IT.sql',
            "\nINSERT INTO `zz_d5_edge` (`id`, `body`) VALUES (1, 'line one;\nline two -- still text; it''s \\'quoted\\'');\n",
            FILE_APPEND
        );
        $run = $import($edgeSite, 'pdo');
        $check($run['ok'] === true, 'the import succeeds' . ($run['ok'] ? '' : ' — ' . substr((string) $run['error'], 0, 200)));
        $db = $connect($edgeDb);
        $hasTable = (int) $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz_d5_edge'")->fetch_row()[0] === 1;
        $check($hasTable, 'the table whose DEFAULT contains `--` exists');
        $row = $hasTable ? $db->query('SELECT note, body FROM zz_d5_edge WHERE id = 1')->fetch_assoc() : null;
        $check(($row['note'] ?? null) === 'a -- b', "its DEFAULT is intact: 'a -- b'");
        $check(($row['body'] ?? null) === "line one;\nline two -- still text; it's 'quoted'", 'the seeded string with ";<newline>" is stored whole');
        $comment = $hasTable ? (string) $db->query("SELECT TABLE_COMMENT FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz_d5_edge'")->fetch_row()[0] : '';
        $check($comment === 'x; /* y */ # z', 'a table COMMENT with ; /* */ and # is intact');
        $edgeTables = (int) $db->query('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = "BASE TABLE"')->fetch_row()[0];
        $db->close();
        $check($edgeTables === 2, 'the table declared before it was created too');
    }

    // -----------------------------------------------------------------------
    echo "D. PDO route: a failing schema statement stops the import\n";
    // -----------------------------------------------------------------------
    if (!$runs('D')) {
        echo "  (not run: --only without D)\n";
    } else {
        [$failSite, $failDb] = $mkSite('fail', true);
        file_put_contents(
            $failSite . '/installer/database/schema.sql',
            "\nINSERT INTO `zz_d5_no_such_table` (`id`) VALUES (1);\n",
            FILE_APPEND
        );
        $run = $import($failSite, 'pdo');
        $check($run['ok'] === false, 'importSchema() reports the failure instead of swallowing it');
        $check(str_contains((string) $run['error'], 'zz_d5_no_such_table'), 'and names the statement that failed');
    }
} finally {
    foreach ($databases as $database) {
        $admin->query("DROP DATABASE IF EXISTS `{$database}`");
    }
    $admin->close();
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
    if (is_dir($tmpRoot)) {
        $rm($tmpRoot);
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
