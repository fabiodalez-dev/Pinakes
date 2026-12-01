<?php
declare(strict_types=1);

/**
 * z39-server RateLimiter: the limit holds over the whole window.
 *
 * The limiter used to key its row on (ip, window_start = current second), so
 * every request in a new second inserted a fresh row with request_count = 1:
 * one request per second was never refused. It is now a fixed-window counter
 * (one row per key and window bucket) and these checks drive what a client
 * sees, allowed or refused, against the table the plugin really creates.
 *
 *   A. one request per second: refused after max within the window
 *   B. same-second burst still limited
 *   C. another IP is unaffected
 *   D. the next window allows again
 *   E. one row per IP per window
 *   F. legacy per-second rows neither break nor bypass it; day-old rows go
 *   G. the 'sbn' scope keeps a budget separate from the SRU one
 *   H. a short-window limiter never purges a long-window bucket
 *   I. absurd windows (0, 10^9) are clamped and still limit
 *
 * Disposable database (tests/helpers/hardening-sandbox-db.php; SKIP without one).
 * Run: php tests/z39-rate-limiter-window.unit.php   (exit 0 iff all pass)
 */

use Z39Server\RateLimiter;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/z39-server/Z39ServerPlugin.php';
require_once $root . '/storage/plugins/z39-server/classes/RateLimiter.php';

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK   {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

try {
    $sandbox = hardeningSandboxDb('z39rl');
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
    try {
        $db->query("INSERT INTO plugins (name, display_name, version, is_active, path, main_file) VALUES ('z39-server', 'Z39 Server', '1.0.0', 1, 'z39-server', 'wrapper.php')");
        $plugin = new Z39ServerPlugin($db, new \App\Support\HookManager($db));
        $schema = $plugin->ensureSchema();
        $check($schema['failed'] === [], 'the plugin creates its own tables (' . implode(', ', $schema['failed']) . ')');

        $t0 = intdiv(time(), 3600) * 3600 + 10;
        $now = $t0;
        $clock = static function () use (&$now): int { return $now; };
        $limiter = static fn (int $max, int $window, string $scope = ''): RateLimiter =>
            new RateLimiter($db, $max, $window, $scope, $clock);
        $rowsFor = static function (string $key) use ($db): array {
            $stmt = $db->prepare('SELECT COUNT(*), COALESCE(MAX(request_count), 0) FROM z39_rate_limits WHERE ip_address = ?');
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $stmt->bind_result($n, $max);
            $stmt->fetch();
            $stmt->close();
            return [(int) $n, (int) $max];
        };

        echo "A. one request per second\n";
        $ipA = '198.51.100.1';
        $rl = $limiter(3, 3600);
        $res = [];
        foreach ([0, 1, 2, 3, 900] as $offset) {
            $now = $t0 + $offset;
            $res[] = $rl->checkLimit($ipA);
        }
        $check($res === [true, true, true, false, false], 'A 3 allowed, then refused at +3s and +900s (' . json_encode($res) . ')');

        echo "B. same-second burst\n";
        $ipB = '198.51.100.2';
        $now = $t0;
        $res = [];
        for ($i = 0; $i < 4; $i++) {
            $res[] = $rl->checkLimit($ipB);
        }
        $check($res === [true, true, true, false], 'B burst: 3 allowed then refused');

        echo "C. another IP\n";
        $now = $t0 + 901;
        $check($rl->checkLimit('198.51.100.3') === true, 'C a different IP is still allowed while A is refused');
        $check($rl->checkLimit($ipA) === false, 'C A is still refused');

        echo "D. next window\n";
        $now = $t0 + 3600;
        $check($rl->checkLimit($ipA) === true, 'D the next window allows A again');

        echo "E. one row per window\n";
        $ipE = '198.51.100.5';
        $now = $t0;
        for ($i = 0; $i < 5; $i++) {
            $now = $t0 + $i * 60;
            $rl->checkLimit($ipE);
        }
        [$n, $count] = $rowsFor($ipE);
        $check($n === 1 && $count === 5, "E 5 calls in one window: 1 row with request_count 5 (rows={$n}, count={$count})");

        echo "F. legacy rows\n";
        $ipF = '198.51.100.6';
        $ins = $db->prepare('INSERT INTO z39_rate_limits (ip_address, request_count, window_start, last_request) VALUES (?, 1, ?, NOW())');
        for ($i = 11; $i < 61; $i++) {
            $ts = gmdate('Y-m-d H:i:s', $t0 - $i);
            $ins->bind_param('ss', $ipF, $ts);
            $ins->execute();
        }
        $oldKey = '198.51.100.99';
        $oldTs = gmdate('Y-m-d H:i:s', $t0 - 2 * 86400);
        $ins->bind_param('ss', $oldKey, $oldTs);
        $ins->execute();
        $ins->close();
        $res = [];
        foreach ([0, 1, 2, 3] as $offset) {
            $now = $t0 + $offset;
            $res[] = $rl->checkLimit($ipF);
        }
        $check($res === [true, true, true, false], 'F with 50 legacy rows: 3 allowed then refused (' . json_encode($res) . ')');
        $check($rowsFor($oldKey)[0] === 0, 'F rows older than a day are purged');

        echo "G. scope isolation\n";
        $ipG = '203.0.113.7';
        $now = $t0;
        $sbn = $limiter(2, 3600, 'sbn');
        $sru = $limiter(2, 3600);
        $g = [$sbn->checkLimit($ipG), $sbn->checkLimit($ipG), $sbn->checkLimit($ipG)];
        $check($g === [true, true, false], 'G sbn budget exhausted after 2');
        $check($sru->checkLimit($ipG) === true, 'G the SRU budget of the same IP is untouched');
        $sru->checkLimit($ipG);
        $check($sru->checkLimit($ipG) === false, 'G SRU exhausted after its own 2');
        $ipG2 = '203.0.113.8';
        $sru->checkLimit($ipG2);
        $sru->checkLimit($ipG2);
        $check($sru->checkLimit($ipG2) === false && $sbn->checkLimit($ipG2) === true, 'G vice versa: SRU exhausted, sbn still allowed');
        $longIp = '0000:0000:0000:0000:0000:ffff:192.168.100.228';
        $check(strlen($longIp) === 45, 'G the long IP is 45 chars');
        $g = [];
        try {
            for ($i = 0; $i < 3; $i++) {
                $g[] = $sbn->checkLimit($longIp);
            }
        } catch (\Throwable $e) {
            $g[] = get_class($e) . ': ' . $e->getMessage();
        }
        $check($g === [true, true, false], 'G a 45-char IP with scope does not throw and is limited (' . json_encode($g) . ')');

        echo "H. cross-window safety\n";
        $ipH = '203.0.113.9';
        $now = $t0;
        $sbnH = $limiter(1, 3600, 'sbn');
        $sbnH->checkLimit($ipH);
        $check($sbnH->checkLimit($ipH) === false, 'H sbn over its limit');
        $short = $limiter(1000, 60);
        for ($i = 0; $i < 10; $i++) {
            $now = $t0 + 120 + $i * 61;
            $short->checkLimit($ipH);
        }
        $now = $t0 + 1500;
        $check($sbnH->checkLimit($ipH) === false, 'H a 60s limiter running for 10 minutes did not reset the sbn bucket');

        echo "I. clamped windows\n";
        $now = $t0;
        foreach ([0, 1000000000] as $w) {
            try {
                $c = $limiter(1, $w);
                $ip = '192.0.2.' . ($w === 0 ? '10' : '11');
                $r = [$c->checkLimit($ip), $c->checkLimit($ip)];
                $check($r === [true, false], "I window {$w}: no exception, still limits");
            } catch (\Throwable $e) {
                $check(false, "I window {$w} threw " . get_class($e) . ': ' . $e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        ($sandbox['drop'])();
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
