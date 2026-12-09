<?php
declare(strict_types=1);

/**
 * z39-server REICAT book panel: SBN BID, polo and level typed in the book
 * form are saved exactly, and can be cleared.
 *
 * The visible BID input used to have no name (a hidden twin was posted, set
 * only by the SBN import), and the save went through COALESCE(?, col), so a
 * hand-typed BID was lost and nothing could ever be cleared.
 *
 *   A. a pasted BID is stored, polo derived from it
 *   B. a corrected BID/polo replaces the old one
 *   C. emptied BID/polo and "Non specificato" clear all three
 *   D. "Non specificato" alone clears only the level
 *   E. saves that do not post the fields (imports, mobile API) change nothing;
 *      a partial post changes only what it carries
 *   F. invalid level / over-long BID leave that column unchanged, no exception
 *   G. a soft-deleted book is never written
 *   H. the SBN import path (COALESCE) still never erases a stored level
 *   I. the view posts exactly one visible name="sbn_bid"
 *
 * Disposable database (tests/helpers/hardening-sandbox-db.php; SKIP without one).
 * Run: php tests/z39-reicat-book-identifiers.unit.php   (exit 0 iff all pass)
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

echo "I. view contract\n";
$view = (string) file_get_contents($root . '/storage/plugins/z39-server/views/reicat/book-fields.php');
preg_match_all('/<input\b[^>]*\bname="sbn_bid"[^>]*>/s', $view, $m);
$check(count($m[0]) === 1, 'I exactly one element posts name="sbn_bid"');
$check(isset($m[0][0]) && !preg_match('/type="hidden"/', $m[0][0]) && str_contains($m[0][0], 'id="sbn_bid"'),
    'I it is the visible text input #sbn_bid');
$check(!str_contains($view, 'sbn_bid_display'), 'I the unnamed sbn_bid_display twin is gone');

try {
    $sandbox = hardeningSandboxDb('z39bid');
    $sandboxError = null;
} catch (\Throwable $e) {
    $sandbox = null;
    $sandboxError = $e->getMessage();
}
if ($sandboxError !== null) {
    $check(false, 'the disposable database could be built: ' . $sandboxError);
} elseif ($sandbox === null) {
    echo "SKIP: no database configured (E2E_DB_* or .env)\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail === 0 ? 0 : 1);
} else {
    $db = $sandbox['db'];
    $previousPost = $_POST;
    try {
        $db->query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");
        $db->query("INSERT INTO plugins (name, display_name, version, is_active, path, main_file) VALUES ('z39-server', 'Z39 Server', '1.4.2', 1, 'z39-server', 'wrapper.php')");
        $plugin = new Z39ServerPlugin($db, new \App\Support\HookManager($db));
        $schema = $plugin->ensureSchema();
        $check($schema['failed'] === [], 'the plugin creates its own tables and columns');

        $db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili) VALUES ('Live', 1, 1)");
        $live = (int) $db->insert_id;
        $db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, deleted_at) VALUES ('Gone', 1, 1, NOW())");
        $gone = (int) $db->insert_id;

        $row = static function (int $id) use ($db): array {
            $res = $db->query("SELECT sbn_bid, sbn_polo, sbn_authority_level FROM libri WHERE id = {$id}");
            return array_values($res->fetch_assoc());
        };
        $seed = static function (int $id, ?string $bid, ?string $polo, ?string $level) use ($db): void {
            $stmt = $db->prepare('UPDATE libri SET sbn_bid = ?, sbn_polo = ?, sbn_authority_level = ? WHERE id = ?');
            $stmt->bind_param('sssi', $bid, $polo, $level, $id);
            $stmt->execute();
            $stmt->close();
        };
        $save = static function (int $id, array $post) use ($plugin): void {
            $_POST = $post;
            $plugin->persistReicatBookFields($id, []);
        };
        $rmb = 'IT\\ICCU\\RMB\\0769708';

        echo "A. pasted BID\n";
        $save($live, ['sbn_bid' => $rmb, 'sbn_polo' => '', 'sbn_authority_level' => '']);
        $check($row($live) === [$rmb, 'RMB', null], 'A BID stored verbatim, polo derived (' . json_encode($row($live)) . ')');

        echo "B. correction\n";
        $cfi = 'IT\\ICCU\\CFI\\0123456';
        $save($live, ['sbn_bid' => $cfi, 'sbn_polo' => 'CFI', 'sbn_authority_level' => '51']);
        $check($row($live) === [$cfi, 'CFI', '51'], 'B BID, polo and level replaced');

        echo "C. clearing\n";
        $seed($live, $rmb, 'RMB', '95');
        $save($live, ['sbn_bid' => '', 'sbn_polo' => '', 'sbn_authority_level' => '']);
        $check($row($live) === [null, null, null], 'C all three cleared (' . json_encode($row($live)) . ')');

        echo "D. Non specificato\n";
        $seed($live, $rmb, 'RMB', '95');
        $save($live, ['sbn_bid' => $rmb, 'sbn_polo' => 'RMB', 'sbn_authority_level' => '']);
        $check($row($live) === [$rmb, 'RMB', null], 'D only the level cleared');

        echo "E. unrelated saves\n";
        $seed($live, $rmb, 'RMB', '95');
        $save($live, []);
        $check($row($live) === [$rmb, 'RMB', '95'], 'E empty POST keeps everything');
        $save($live, ['titolo' => 'Live 2']);
        $check($row($live) === [$rmb, 'RMB', '95'], 'E POST with unrelated keys keeps everything');
        $save($live, ['sbn_polo' => 'XYZ']);
        $check($row($live) === [$rmb, 'XYZ', '95'], 'E only the posted polo changes');

        echo "F. invalid input\n";
        $seed($live, $rmb, 'RMB', '95');
        $threw = null;
        try {
            $save($live, ['sbn_bid' => str_repeat('B', 65), 'sbn_polo' => 'NEW', 'sbn_authority_level' => 'xx']);
        } catch (\Throwable $e) {
            $threw = $e->getMessage();
        }
        $check($threw === null, 'F no exception for an over-long BID / invalid level');
        $check($row($live) === [$rmb, 'NEW', '95'], 'F BID and level unchanged, polo still written (' . json_encode($row($live)) . ')');

        echo "G. soft-deleted\n";
        $seed($gone, $rmb, 'RMB', '95');
        $save($gone, ['sbn_bid' => '', 'sbn_polo' => '', 'sbn_authority_level' => '']);
        $check($row($gone) === [$rmb, 'RMB', '95'], 'G a soft-deleted book is not written');

        echo "H. import path\n";
        $seed($live, null, null, '51');
        $m = new ReflectionMethod(Z39ServerPlugin::class, 'persistSbnIdentifiers');
        $m->invoke($plugin, $live, $rmb, 'RMB', null);
        $check($row($live) === [$rmb, 'RMB', '51'], 'H import keeps the stored level (COALESCE)');
    } catch (\Throwable $e) {
        $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $_POST = $previousPost;
        ($sandbox['drop'])();
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
