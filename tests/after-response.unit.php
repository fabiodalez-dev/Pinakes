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
 *   E. apache2handler (SAPI seam): defer() queues; finalize() sets
 *      Content-Length to the body size and Connection: close, keeping status
 *      and headers, with work queued or not (the headers must not tell the
 *      two cases apart).
 *   F. flush() on apache2handler: ignore_user_abort, then the session is
 *      closed, then every output buffer is ended and flushed, then the work
 *      runs (no buffer, no session left inside it).
 *   G. FPM (finisher seam): client aborts are already ignored and the session
 *      closed when the finisher runs; finalize() changes nothing there.
 *   H. CGI (cgi-fcgi: mod_fcgid, IIS; plain cgi) and the built-in server
 *      (cli-server) have no finish call either: they get the mod_php path,
 *      so a registration does not pay the mail work inside the answer there.
 *      Plain cli (no client) still runs the work at once.
 *
 * No database. Run: php tests/after-response.unit.php
 */

use App\Support\AfterResponse;
use Slim\Psr7\Response;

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

echo "E. apache2handler: finalize()\n";
$check(AfterResponse::finalize(new Response()) instanceof Response, 'E. (finalize() on the CLI returns a response)');
$trace = [];
AfterResponse::useSapiForTests('apache2handler', static function (string $step) use (&$trace): void {
    $trace[] = $step;
});
$check(AfterResponse::isDeferring() === true, 'E. isDeferring() is true');
$redirect = (new Response())->withHeader('Location', '/done')->withStatus(302);
$same = AfterResponse::finalize($redirect);
$check($same->getHeaderLine('Content-Length') === '0' && $same->getHeaderLine('Connection') === 'close', 'E. empty queue: the same delimiting headers');
AfterResponse::defer(static function (): void {
});
$check(AfterResponse::pending() === 1, 'E. defer() queues');
$fin = AfterResponse::finalize($redirect);
$check($fin->getStatusCode() === 302 && $fin->getHeaderLine('Location') === '/done', 'E. status and Location kept');
$check($fin->getHeaderLine('Content-Length') === '0' && $fin->getHeaderLine('Connection') === 'close', 'E. empty body: Content-Length 0, Connection close');
$check(AfterResponse::finalize($redirect)->getHeaders() === $fin->getHeaders(), 'E. the same input gives identical headers');
$withBody = new Response(201);
$withBody->getBody()->write('{"data":{"ok":true}}');
$finBody = AfterResponse::finalize($withBody);
$check($finBody->getHeaderLine('Content-Length') === (string) strlen('{"data":{"ok":true}}'), 'E. Content-Length is the body size');

echo "F. apache2handler: flush() order\n";
AfterResponse::useSapiForTests('apache2handler', static function (string $step) use (&$trace): void {
    $trace[] = $step;
});
$trace = [];
ignore_user_abort(false);
session_start();
$_SESSION['apache'] = 'kept';
$apacheSession = session_id();
ob_start();
ob_start();
echo "";
$obInWork = null;
$sessionInWork = null;
$abortInWork = null;
AfterResponse::defer(static function () use (&$trace, &$obInWork, &$sessionInWork, &$abortInWork): void {
    $trace[] = 'run';
    $obInWork = ob_get_level();
    $sessionInWork = session_status();
    $abortInWork = ignore_user_abort();
});
AfterResponse::flush();
$check($trace === ['ignore_user_abort', 'session_close', 'ob_end', 'flush', 'run'], 'F. ignore_user_abort, session close, buffers ended, flush, then the work (' . implode(',', $trace) . ')');
$check($obInWork === 0, 'F. no output buffer left inside the work');
$check($sessionInWork === PHP_SESSION_NONE, 'F. the session is closed inside the work');
$check($abortInWork === 1, 'F. client aborts are ignored inside the work');
$check(str_contains((string) @file_get_contents($sessionDir . '/sess_' . $apacheSession), 'kept'), 'F. the session data was written');
@unlink($sessionDir . '/sess_' . $apacheSession);
$trace = [];
AfterResponse::flush();
$check($trace === [], 'F. a second flush() does nothing');
AfterResponse::useSapiForTests(null);
ignore_user_abort(false);
$check(AfterResponse::pending() === 0 && AfterResponse::isDeferring() === false, 'F. resetting the seam: nothing queued, immediate mode again');

echo "G. FPM: order and finalize()\n";
session_start();
$abortInFinisher = null;
$sessionInFinisher = null;
AfterResponse::useFinisherForTests(static function () use (&$abortInFinisher, &$sessionInFinisher): void {
    $abortInFinisher = ignore_user_abort();
    $sessionInFinisher = session_status();
});
AfterResponse::defer(static function (): void {
});
$fpm = (new Response())->withHeader('Location', '/done')->withStatus(302);
$check(AfterResponse::finalize($fpm) === $fpm, 'G. finalize() returns the response unchanged under FPM, work queued or not');
AfterResponse::flush();
$check($abortInFinisher === 1 && $sessionInFinisher === PHP_SESSION_NONE, 'G. the finisher runs with client aborts ignored and the session closed');
AfterResponse::useFinisherForTests(null);
ignore_user_abort(false);

echo "H. CGI and the built-in server end the answer by its length\n";
foreach (['cgi-fcgi', 'cgi', 'cli-server'] as $sapi) {
    $trace = [];
    AfterResponse::useSapiForTests($sapi, static function (string $step) use (&$trace): void {
        $trace[] = $step;
    });
    $check(AfterResponse::isDeferring() === true, "H. {$sapi}: isDeferring() is true");
    $ranAt = null;
    AfterResponse::defer(static function () use (&$trace, &$ranAt): void {
        $trace[] = 'run';
        $ranAt = count($trace);
    });
    $check($ranAt === null && AfterResponse::pending() === 1, "H. {$sapi}: defer() queues instead of running inside the answer");
    $fin = AfterResponse::finalize((new Response())->withHeader('Location', '/done')->withStatus(302));
    $check($fin->getHeaderLine('Content-Length') === '0' && $fin->getHeaderLine('Connection') === 'close', "H. {$sapi}: finalize() sets Content-Length and Connection: close");
    ob_start();
    AfterResponse::flush();
    $check($trace === ['ignore_user_abort', 'session_close', 'ob_end', 'flush', 'run'], "H. {$sapi}: the answer is flushed before the work (" . implode(',', $trace) . ')');
    AfterResponse::useSapiForTests(null);
    ignore_user_abort(false);
}
AfterResponse::useSapiForTests('cli');
$ran = false;
AfterResponse::defer(static function () use (&$ran): void {
    $ran = true;
});
$check($ran === true && AfterResponse::isDeferring() === false, 'H. plain cli: no client, the work runs at once');
AfterResponse::useSapiForTests(null);

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
