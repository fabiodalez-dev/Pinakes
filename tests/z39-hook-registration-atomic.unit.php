<?php
declare(strict_types=1);

/**
 * z39-server hook registration is all-or-nothing.
 *
 * registerHooks() deletes the plugin's hooks and re-inserts the full set. It
 * used to do that in autocommit, logging and continuing on a failed insert,
 * so a failure part-way left a partial hook set (e.g. no author.save.after:
 * the authority panel silently stops saving) while onActivate() reported
 * success. Invariant checked here: after onActivate() the plugin's hook set
 * is either the complete new set or exactly what it was before, and a
 * failure is reported.
 *
 *   A. happy path: every hook registered and active
 *   B. a failure on the last insert: onActivate() throws and the previous
 *      rows are untouched (same ids: the DELETE was rolled back too), both
 *      with mysqli reporting off (return values) and in exception mode
 *   C. recovery: once the failure is gone the full set is back, no duplicates
 *   D. inside a caller's transaction registration neither commits nor nests:
 *      the caller's rollback undoes it together with the caller's own write
 *
 * Disposable database (tests/helpers/hardening-sandbox-db.php; SKIP without one).
 * Run: php tests/z39-hook-registration-atomic.unit.php   (exit 0 iff all pass)
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/z39-server/Z39ServerPlugin.php';

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK   {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

try {
    $sandbox = hardeningSandboxDb('z39hooks');
    $sandboxError = null;
} catch (\Throwable $e) {
    $sandbox = null;
    $sandboxError = $e->getMessage();
}
if ($sandboxError !== null) {
    $check(false, 'the disposable database could be built: ' . $sandboxError);
} elseif ($sandbox === null) {
    echo "SKIP: no database configured (E2E_DB_* or .env)\n";
    exit(0);
} else {
    $db = $sandbox['db'];
    $previousReport = (new \mysqli_driver())->report_mode;
    $columnDef = static fn (int $len): string =>
        "ALTER TABLE plugin_hooks MODIFY callback_method VARCHAR({$len}) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL";
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db->query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");
        $db->query("INSERT INTO plugins (name, display_name, version, is_active, path, main_file) VALUES ('z39-server', 'Z39 Server', '1.0.0', 1, 'z39-server', 'wrapper.php')");
        $pluginId = (int) $db->insert_id;
        $plugin = new Z39ServerPlugin($db, new \App\Support\HookManager($db));

        $hookRows = static function () use ($db, $pluginId): array {
            $res = $db->query("SELECT id, hook_name, callback_method, is_active FROM plugin_hooks WHERE plugin_id = {$pluginId} ORDER BY id");
            $rows = $res->fetch_all(MYSQLI_ASSOC);
            $res->free();
            return $rows;
        };
        $pairs = static fn (array $rows): array =>
            array_map(static fn (array $r): string => $r['hook_name'] . '->' . $r['callback_method'], $rows);

        echo "A. happy path\n";
        $plugin->onActivate();
        $full = $hookRows();
        $expected = $pairs($full);
        sort($expected);
        $check(count($full) >= 7, 'A onActivate registers the full hook set (' . count($full) . ' hooks)');
        $check(in_array('author.save.after->persistReicatAuthorFields', $expected, true), 'A author.save.after is part of it');
        $check(array_unique(array_column($full, 'is_active')) === ['1'], 'A every hook is active');

        echo "B. failure on the last insert\n";
        $db->query("DELETE FROM plugin_hooks WHERE plugin_id = {$pluginId} AND hook_name = 'author.save.after'");
        $snapshot = $hookRows();
        $check(count($snapshot) === count($full) - 1, 'B fixture: author.save.after removed');
        // 'persistReicatAuthorFields' is 25 chars, every other method <= 24:
        // only the author.save.after insert overflows (strict mode refuses it).
        $db->query($columnDef(24));
        foreach (['reporting off' => MYSQLI_REPORT_OFF, 'exception mode' => MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT] as $label => $mode) {
            mysqli_report($mode);
            $threw = null;
            try {
                $plugin->onActivate();
            } catch (\Throwable $e) {
                $threw = $e;
            }
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $check($threw !== null, "B {$label}: onActivate() reports the failure" . ($threw ? ' (' . get_class($threw) . ')' : ''));
            $after = $hookRows();
            $check($after === $snapshot, "B {$label}: the hook set is exactly as before, ids included (" . count($after) . ' rows)');
        }

        echo "C. recovery\n";
        $db->query($columnDef(255));
        $plugin->onActivate();
        $now = $pairs($hookRows());
        sort($now);
        $check($now === $expected, 'C the full set is registered again (' . count($now) . ' hooks)');
        $check(count(array_filter($now, static fn (string $p): bool => $p === 'author.save.after->persistReicatAuthorFields')) === 1,
            'C exactly one author.save.after -> persistReicatAuthorFields');

        echo "D. caller-owned transaction\n";
        // onActivate() is not usable here: ensureSchema() runs DDL, which
        // commits implicitly. Drive registerHooks() directly.
        $db->query("DELETE FROM plugin_hooks WHERE plugin_id = {$pluginId} AND hook_name = 'author.save.after'");
        $beforeTx = $hookRows();
        $register = new \ReflectionMethod(Z39ServerPlugin::class, 'registerHooks');
        $register->setAccessible(true);
        $db->begin_transaction();
        $db->query("UPDATE plugins SET display_name = 'tx-marker' WHERE id = {$pluginId}");
        $register->invoke($plugin);
        $inside = $pairs($hookRows());
        sort($inside);
        $check($inside === $expected, 'D inside the transaction the full set is visible');
        $db->rollback();
        $marker = $db->query("SELECT display_name FROM plugins WHERE id = {$pluginId}")->fetch_row()[0];
        $check($marker === 'Z39 Server', "D the caller's own write was rolled back (not committed by registration)");
        $check($hookRows() === $beforeTx, "D the registration was rolled back with it: no nested commit");
    } catch (\Throwable $e) {
        $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        mysqli_report($previousReport);
        ($sandbox['drop'])();
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
