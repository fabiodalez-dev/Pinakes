<?php
declare(strict_types=1);

/**
 * viaf-authority: ISNI canonical storage and OpenRefine reconciliation ranking.
 *
 *  A-E. Every spelling of an ISNI the validator accepts (spaced, hyphenated,
 *       lower-case X check character) is stored as the 16-character canonical
 *       form on autori.isni_id VARCHAR(16) under STRICT_TRANS_TABLES, the URI
 *       is built from it, and two spellings of one ISNI collide on the UNIQUE
 *       slot. An invalid check digit is still rejected.
 *  F.   The two HTTP write actions (set VIAF+ISNI, set ISNI) driven with a real
 *       admin session and CSRF token answer the canonical ISNI and store it.
 *  G.   Reconciliation scores a candidate pool that is not cut alphabetically
 *       before scoring: the exact author is always first with match:true.
 *  H.   Out-of-range / non-numeric limits fall back to the default or clamp to
 *       10, and never take the batch down.
 *
 * Runs on a disposable database built from installer/database/schema.sql
 * (tests/helpers/hardening-sandbox-db.php), dropped at the end.
 *
 * Run:
 *   php tests/viaf-authority-isni-reconcile.unit.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/storage/plugins/viaf-authority/wrapper.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';

use App\Plugins\ViafAuthority\ViafAuthorityPlugin;
use App\Support\SessionRoleRevalidator;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else { $failed++; echo "  FAIL $label\n"; }
};

$sandbox = hardeningSandboxDb('viafisni');
if ($sandbox === null) {
    echo "SKIP: no database configured (E2E_DB_* or .env)\n";
    exit(0);
}
$db = $sandbox['db'];

/** A valid ISNI built from a 15-digit body (MOD 11-2 check character). */
$isniFor = static function (string $body): string {
    $sum = 0;
    for ($i = 0; $i < 15; $i++) {
        $sum = ($sum + (int) $body[$i]) * 2;
    }
    $c = (12 - ($sum % 11)) % 11;
    return $body . ($c === 10 ? 'X' : (string) $c);
};
$hyphenate = static fn (string $isni): string => implode('-', str_split($isni, 4));

try {
    $db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_save_path(sys_get_temp_dir());
        @session_start();
    }
    $_SESSION = [];

    $plugin = new ViafAuthorityPlugin($db, new \App\Support\HookManager($db));

    $newAuthor = static function (string $name) use ($db): int {
        $stmt = $db->prepare('INSERT INTO autori (nome) VALUES (?)');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $id = (int) $db->insert_id;
        $stmt->close();
        return $id;
    };
    $row = static function (int $id) use ($db): array {
        $stmt = $db->prepare('SELECT isni_id, isni_uri, authority_source, viaf_id FROM autori WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        return $r;
    };

    $isniIsNull = static function (int $id) use ($row): bool {
        $r = $row($id);
        return array_key_exists('isni_id', $r) && $r['isni_id'] === null;
    };

    echo "A-E. storeAuthorityOnCreate stores the canonical ISNI\n";
    $known = '0000000121032683';
    $check(ViafAuthorityPlugin::isValidIsni($known), 'fixture ISNI is valid');

    // A. hyphenated
    $a = $newAuthor('Isni Hyphen');
    unset($_SESSION['error_message']);
    $plugin->storeAuthorityOnCreate($a, ['isni_id' => '0000-0001-2103-2683']);
    $r = $row($a);
    $check(($r['isni_id'] ?? null) === $known, 'hyphenated ISNI stored as 16 characters');
    $check(($r['isni_uri'] ?? null) === 'https://isni.org/isni/' . $known, 'ISNI URI built from the canonical form');
    $check(($r['authority_source'] ?? null) === 'isni', 'authority_source is isni');
    $check(!isset($_SESSION['error_message']), 'no error flashed for a hyphenated ISNI');

    // B. spaced and mixed spellings
    foreach (['0000 0001 2103 2683', ' 0000-0001 2103-2683 '] as $spelling) {
        $db->query('UPDATE autori SET isni_id = NULL, isni_uri = NULL');
        $b = $newAuthor('Isni Spelling ' . md5($spelling));
        unset($_SESSION['error_message']);
        $plugin->storeAuthorityOnCreate($b, ['isni_id' => $spelling]);
        $check(($row($b)['isni_id'] ?? null) === $known, "spelling '" . $spelling . "' stored canonical");
        $check(!isset($_SESSION['error_message']), "no error flashed for '" . $spelling . "'");
    }
    $db->query('UPDATE autori SET isni_id = NULL, isni_uri = NULL');

    // C. X check character, lower-case and hyphenated
    $xIsni = null;
    for ($n = 1; $n < 100000 && $xIsni === null; $n++) {
        $cand = $isniFor(str_pad((string) $n, 15, '0', STR_PAD_LEFT));
        if (str_ends_with($cand, 'X')) {
            $xIsni = $cand;
        }
    }
    $check($xIsni !== null, 'found an ISNI with an X check character');
    $c = $newAuthor('Isni X');
    unset($_SESSION['error_message']);
    $plugin->storeAuthorityOnCreate($c, ['isni_id' => strtolower($hyphenate((string) $xIsni))]);
    $check(($row($c)['isni_id'] ?? null) === $xIsni, 'lower-case hyphenated X ISNI stored upper-case, 16 characters');

    // D. same ISNI, different spelling -> UNIQUE collision reported
    $d1 = $newAuthor('Isni Dup One');
    $d2 = $newAuthor('Isni Dup Two');
    $plugin->storeAuthorityOnCreate($d1, ['isni_id' => $known]);
    unset($_SESSION['error_message']);
    $plugin->storeAuthorityOnCreate($d2, ['isni_id' => $hyphenate($known)]);
    $check(str_contains((string) ($_SESSION['error_message'] ?? ''), 'Questo identificativo VIAF/ISNI è già assegnato a un altro autore.'),
        'duplicate in another spelling is reported as a duplicate');
    $check($isniIsNull($d2), 'second author keeps isni_id NULL');

    // E. invalid check digit, hyphenated
    $e = $newAuthor('Isni Invalid');
    unset($_SESSION['error_message']);
    $plugin->storeAuthorityOnCreate($e, ['isni_id' => '0000-0001-2103-2684']);
    $check($isniIsNull($e), 'invalid ISNI not stored');
    $check(isset($_SESSION['error_message']), 'invalid ISNI reported');
    $db->query('UPDATE autori SET isni_id = NULL, isni_uri = NULL');

    echo "F. HTTP write actions answer and store the canonical ISNI\n";
    $adminId = hardeningSeedUser($db, 'viaf-isni-' . bin2hex(random_bytes(3)) . '@example.invalid', 'Pw-' . bin2hex(random_bytes(4)), 'admin');
    SessionRoleRevalidator::reset();
    $_SESSION['user'] = ['id' => $adminId, 'tipo_utente' => 'admin', 'stato' => 'attivo'];
    $token = \App\Support\Csrf::ensureToken();

    $post = static function (string $method, int $id, array $body) use ($plugin): array {
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/viaf/author/' . $id . '/set')
            ->withParsedBody($body);
        $resp = $plugin->{$method}($req, (new ResponseFactory())->createResponse(), ['id' => (string) $id]);
        return [$resp->getStatusCode(), json_decode((string) $resp->getBody(), true)];
    };

    $f1 = $newAuthor('Isni Http Viaf');
    [$st, $json] = $post('setAuthorViafAction', $f1, ['viaf_id' => '', 'isni_id' => $hyphenate($known), 'csrf_token' => $token]);
    $check($st === 200, 'setAuthorViafAction: 200 for a hyphenated ISNI (got ' . $st . ')');
    $check(($json['isni_id'] ?? null) === $known, 'setAuthorViafAction: response carries the canonical ISNI');
    $check(($row($f1)['isni_id'] ?? null) === $known, 'setAuthorViafAction: row holds the canonical ISNI');
    $db->query('UPDATE autori SET isni_id = NULL, isni_uri = NULL');

    $f2 = $newAuthor('Isni Http Isni');
    [$st, $json] = $post('setAuthorIsniAction', $f2, ['isni_id' => ' ' . $hyphenate($known) . ' ', 'csrf_token' => $token]);
    $check($st === 200, 'setAuthorIsniAction: 200 for a hyphenated ISNI (got ' . $st . ')');
    $check(($json['isni_id'] ?? null) === $known, 'setAuthorIsniAction: response carries the canonical ISNI');
    $check(($row($f2)['isni_uri'] ?? null) === 'https://isni.org/isni/' . $known, 'setAuthorIsniAction: URI is canonical');

    [$st, ] = $post('setAuthorIsniAction', $f2, ['isni_id' => '', 'csrf_token' => $token]);
    $check($st === 200 && $isniIsNull($f2), 'empty ISNI still clears the field');
    unset($_SESSION['user']);

    echo "G. reconciliation ranks before truncating\n";
    $db->query('DELETE FROM autori');
    foreach (['Anna Rossi', 'Bruno Rossi', 'Carla Rossi', 'Rossi', '100%_!'] as $n) {
        $newAuthor($n);
    }
    for ($i = 1; $i <= 60; $i++) {
        $newAuthor(sprintf('Aaa Rossi %02d', $i));
    }
    $reconcile = new ReflectionMethod($plugin, 'reconcileQueries');
    $run = static function (array $queries) use ($plugin, $reconcile): array {
        $resp = $reconcile->invoke($plugin, (new ResponseFactory())->createResponse(), (string) json_encode($queries));
        return [$resp->getStatusCode(), json_decode((string) $resp->getBody(), true)];
    };

    [$st, $out] = $run(['q0' => ['query' => 'Rossi']]);
    $res = $out['q0']['result'] ?? [];
    $check($st === 200 && count($res) === 3, 'default limit returns 3 candidates');
    $check(($res[0]['name'] ?? null) === 'Rossi' && ($res[0]['score'] ?? 0) === 100 && ($res[0]['match'] ?? false) === true,
        'exact author first with score 100 and match:true');

    [, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => 1]]);
    $res = $out['q0']['result'] ?? [];
    $check(count($res) === 1 && ($res[0]['name'] ?? null) === 'Rossi' && ($res[0]['match'] ?? false) === true, 'limit 1 still returns the exact match');

    [, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => 10]]);
    $res = $out['q0']['result'] ?? [];
    $scores = array_column($res, 'score');
    $sorted = $scores;
    rsort($sorted);
    $check(count($res) === 10 && ($res[0]['name'] ?? null) === 'Rossi' && $scores === $sorted, 'limit 10: exact first, non-increasing scores');

    [, $out] = $run(['q0' => ['query' => '100%_!']]);
    $res = $out['q0']['result'] ?? [];
    $check(count($res) === 1 && ($res[0]['name'] ?? null) === '100%_!' && ($res[0]['match'] ?? false) === true, 'LIKE metacharacters stay literal (F080)');

    [, $out] = $run(['q0' => ['query' => 'Nessuno Corrisponde']]);
    $check(($out['q0'] ?? null) === ['result' => []], 'no match returns an empty result');

    $newAuthor('Rossì');
    [, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => 2]]);
    $res = $out['q0']['result'] ?? [];
    $names = array_column($res, 'name');
    $check(count($res) === 2 && $names[0] === 'Rossi' && $names[1] === 'Rossì' && ($res[1]['match'] ?? false) === true,
        'accent-insensitive match ranks right after the exact one');

    echo "H. limit bounds\n";
    [$st, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => -1], 'q1' => ['query' => 'Anna']]);
    $check($st === 200, 'negative limit: batch answers 200');
    $check(in_array('Anna Rossi', array_column($out['q1']['result'] ?? [], 'name'), true), 'negative limit: the other query is answered');
    $check(($out['q0']['result'][0]['name'] ?? null) === 'Rossi', 'negative limit: falls back to the default, exact first');
    foreach ([0, 'abc', null] as $lim) {
        [, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => $lim]]);
        $check(count($out['q0']['result'] ?? []) === 3, 'limit ' . var_export($lim, true) . ' returns the default 3');
    }
    [, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => 999]]);
    $check(count($out['q0']['result'] ?? []) === 10, 'limit 999 clamps to 10');
    [, $out] = $run(['q0' => ['query' => 'Rossi', 'limit' => 2]]);
    $check(count($out['q0']['result'] ?? []) === 2, 'limit 2 returns 2');
    [, $out] = $run(['q0' => ['query' => 'Anna'], 'q2' => 'x', 'q3' => ['query' => '   ']]);
    $check(($out['q2'] ?? null) === ['result' => []] && ($out['q3'] ?? null) === ['result' => []]
        && count($out['q0']['result'] ?? []) >= 1, 'non-array and empty queries yield empty results, others answered');
} catch (\Throwable $e) {
    $failed++;
    echo '  FAIL unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    ($sandbox['drop'])();
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
