<?php
declare(strict_types=1);

/**
 * tests/helpers/hardening-sandbox-db.php: a .env the Dotenv parser refuses must
 * not hide DB_NAME from the sandbox guards.
 *
 * hardeningSandboxDb() and flowsSandbox() refuse a sandbox name equal to the
 * application database, which they know through the .env DB_NAME. When one
 * line of .env made Dotenv::parse() throw, the helper fell back to an empty
 * array: DB_NAME vanished, the guard compared against nothing, and a sandbox
 * whose name matched the application database would be emptied and dropped.
 *
 * Runs the REAL helper against a throw-away checkout layout (its .env holds a
 * malformed line) in a process of its own, and checks what it resolves.
 *
 * No database needed. Run: php tests/hardening-sandbox-dotenv-fallback.unit.php
 *   (HARDENING_HELPER=<path> runs another copy of the helper, e.g. an older one)
 */

$ROOT = dirname(__DIR__);
$helper = getenv('HARDENING_HELPER') ?: $ROOT . '/tests/helpers/hardening-sandbox-db.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
};

$tmp = sys_get_temp_dir() . '/pk_hbenv_' . bin2hex(random_bytes(5));
mkdir($tmp . '/tests/helpers', 0700, true);
copy($helper, $tmp . '/tests/helpers/hardening-sandbox-db.php');
symlink($ROOT . '/vendor', $tmp . '/vendor');

$resolve = static function (string $dotenv, array $processEnv = []) use ($tmp): array {
    file_put_contents($tmp . '/.env', $dotenv);
    $code = 'require ' . var_export($tmp . '/tests/helpers/hardening-sandbox-db.php', true) . ';'
        . 'echo json_encode(hardeningDbSettings());';
    // A clean environment: no E2E_DB_* / DB_* of the caller leaks in.
    $env = ['PATH' => (string) getenv('PATH')] + $processEnv;
    $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($proc);
    $decoded = json_decode((string) $out, true);
    return is_array($decoded) ? $decoded : ['error' => trim($out . $err)];
};

try {
    echo "A. A well-formed .env\n";
    $s = $resolve("DB_USER=app\nDB_PASS=\"p\\\$ss\"\nDB_NAME=pinakes_app\n");
    $check(($s['envName'] ?? null) === 'pinakes_app', 'A1 DB_NAME is read', json_encode($s));
    $check(($s['pass'] ?? null) === 'p$ss', 'A2 quotes and escapes are decoded as the application does', json_encode($s));

    echo "B. One line the Dotenv parser refuses\n";
    $s = $resolve("DB_USER=app\nBROKEN LINE=\"unterminated\nDB_NAME=pinakes_app\nDB_PASS=\"p\\\$ss\"\n");
    $check(($s['envName'] ?? null) === 'pinakes_app', 'B1 DB_NAME survives the parse error (the guard still knows the app database)', json_encode($s));
    $check(($s['base'] ?? null) === 'pinakes_app', 'B2 the base name too', json_encode($s));
    $check(($s['pass'] ?? null) === 'p$ss', 'B3 a valid line is still decoded as the application does', json_encode($s));

    echo "C. DB_NAME exported by the process\n";
    $s = $resolve("DB_USER=app\nDB_NAME=pinakes_app\n", ['DB_NAME' => 'pinakes_live']);
    $check(($s['processName'] ?? null) === 'pinakes_live', 'C1 the process DB_NAME is part of what the guards protect', json_encode($s));
} finally {
    @unlink($tmp . '/.env');
    @unlink($tmp . '/vendor');
    @unlink($tmp . '/tests/helpers/hardening-sandbox-db.php');
    @rmdir($tmp . '/tests/helpers');
    @rmdir($tmp . '/tests');
    @rmdir($tmp);
}

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
