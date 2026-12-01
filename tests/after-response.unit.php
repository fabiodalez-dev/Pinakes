<?php
declare(strict_types=1);

/**
 * App\Support\AfterResponse: work run after the HTTP answer has gone out.
 *
 *   A. Under the CLI the SAPI cannot end a response early: defer() runs the
 *      work at once, nothing is queued, a throwing callable does not escape.
 *   B. With a finisher injected (standing in for fastcgi_finish_request):
 *      defer() queues; flush() calls the finisher once and FIRST, then runs
 *      the work in order; a throwing callable does not stop the next one; a
 *      defer() from inside deferred work runs in the same flush; a second
 *      flush() does nothing.
 *   C. An active session is written and closed before the finisher runs, so
 *      the visitor's next request does not wait on the session lock.
 *   D. Removing the finisher restores immediate mode and drops the queue.
 *
 * No database. Run: php tests/after-response.unit.php
 */

use App\Support\AfterResponse;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// Session settings before any output: no cookie or cache header to send
// under the CLI, files in the temp directory (section C).
$sessionDir = sys_get_temp_dir() . '/afterresp-sess-' . bin2hex(random_bytes(4));
@mkdir($sessionDir, 0700, true);
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_save_path($sessionDir);

$errorLog = tempnam(sys_get_temp_dir(), 'afterresp');
ini_set('error_log', (string) $errorLog);
register_shutdown_function(static function () use ($errorLog, $sessionDir): void {
    @unlink((string) $errorLog);
    array_map('unlink', glob($sessionDir . '/*') ?: []);
    @rmdir($sessionDir);
});

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

echo "A. CLI: immediate\n";
$check(PHP_SAPI === 'cli', 'A. running under the CLI SAPI');
$check(AfterResponse::isDeferring() === false, 'A. isDeferring() is false');
$ran = false;
AfterResponse::defer(static function () use (&$ran): void {
    $ran = true;
});
$check($ran === true, 'A. the work ran before defer() returned');
$check(AfterResponse::pending() === 0, 'A. nothing is queued');
$escaped = false;
try {
    AfterResponse::defer(static function (): void {
        throw new RuntimeException('boom');
    });
} catch (\Throwable) {
    $escaped = true;
}
$check($escaped === false, 'A. a throwing callable does not escape defer()');

echo "B. Finishing SAPI (injected finisher)\n";
$events = [];
$finishes = 0;
AfterResponse::useFinisherForTests(static function () use (&$events, &$finishes): void {
    $finishes++;
    $events[] = 'finisher';
});
$check(AfterResponse::isDeferring() === true, 'B. isDeferring() is true');
AfterResponse::defer(static function () use (&$events): void {
    $events[] = 'w1';
    AfterResponse::defer(static function () use (&$events): void {
        $events[] = 'nested';
    });
});
AfterResponse::defer(static function () use (&$events): void {
    $events[] = 'w2-throws';
    throw new RuntimeException('second fails');
});
AfterResponse::defer(static function () use (&$events): void {
    $events[] = 'w3';
});
$check($events === [], 'B. nothing ran at defer() time');
$check(AfterResponse::pending() === 3, 'B. three pieces of work are queued');
AfterResponse::flush();
$check($events === ['finisher', 'w1', 'nested', 'w2-throws', 'w3'], 'B. finisher first, then the work in order, nested defer included (' . implode(',', $events) . ')');
$check($finishes === 1, 'B. the finisher was called once');
$check(AfterResponse::pending() === 0, 'B. the queue is empty after flush()');
AfterResponse::flush();
$check($finishes === 1 && count($events) === 5, 'B. a second flush() does nothing');

echo "C. The session is closed before the response ends\n";
session_start();
$_SESSION['after_response_test'] = 'kept';
$sessionId = session_id();
$activeBefore = session_status() === PHP_SESSION_ACTIVE;
$statusInFinisher = null;
AfterResponse::useFinisherForTests(static function () use (&$statusInFinisher): void {
    $statusInFinisher = session_status();
});
AfterResponse::defer(static function (): void {
});
AfterResponse::flush();
$check($activeBefore, 'C. session active before flush');
$check($statusInFinisher === PHP_SESSION_NONE, 'C. inside the finisher the session is already closed');
$sessionFile = $sessionDir . '/sess_' . $sessionId;
$check(is_file($sessionFile) && str_contains((string) file_get_contents($sessionFile), 'kept'), 'C. and its data was written');
@unlink($sessionFile);

echo "D. Back to immediate mode\n";
AfterResponse::defer(static function (): void {
});
$check(AfterResponse::pending() === 1, 'D. (one queued before the reset)');
AfterResponse::useFinisherForTests(null);
$check(AfterResponse::pending() === 0, 'D. removing the finisher drops the queue');
$check(AfterResponse::isDeferring() === false, 'D. isDeferring() is false again');
$ran = false;
AfterResponse::defer(static function () use (&$ran): void {
    $ran = true;
});
$check($ran === true, 'D. defer() runs at once again');

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
