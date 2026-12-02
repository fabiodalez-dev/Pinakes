<?php
declare(strict_types=1);

/**
 * D3-A8 — the cover download had no size limit while the body was arriving.
 *
 * CoverController::downloadCover() let cURL buffer the whole response and
 * only afterwards compared strlen() with 5 MB: a host that streams a huge
 * body made the PHP worker hold all of it in memory (up to the 20 s timeout
 * or memory_limit, whichever came first).
 *
 * downloadCover() itself only talks to public HTTPS hosts (scheme, port and
 * resolved IP are checked on every hop), so it cannot be pointed at a local
 * fixture. The exchange of a single hop lives in fetchHop(); this test drives
 * that real method, through reflection, against a throw-away HTTP responder
 * it starts on a free local port (a few lines of stream_socket_server):
 *   1. a body larger than the limit that announces its size is refused;
 *   2. a body larger than the limit that does NOT announce its size
 *      (no Content-Length) is cut off while it is still arriving;
 *   3. a body within the limit is returned whole, with status and headers.
 *
 * No database, no network. Run: php tests/flows-d3-cover-download-size-cap.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

// ── fixture: GET /sized/<n> answers n bytes with a Content-Length,
//             GET /unsized/<n> the same bytes without one (connection close).
$serverScript = tempnam(sys_get_temp_dir(), 'd3cover');
file_put_contents($serverScript, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) { fwrite(STDERR, $errstr); exit(1); }
echo stream_socket_get_name($server, false), "\n";
while ($conn = @stream_socket_accept($server, 30)) {
    $request = (string) fgets($conn);
    while (($line = fgets($conn)) !== false && trim($line) !== '') {}
    if (preg_match('#^GET /(sized|unsized)/(\d+) #', $request, $m) !== 1) {
        fwrite($conn, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($conn);
        continue;
    }
    $bytes = (int) $m[2];
    $head = "HTTP/1.1 200 OK\r\nContent-Type: image/jpeg\r\nConnection: close\r\n";
    if ($m[1] === 'sized') { $head .= "Content-Length: {$bytes}\r\n"; }
    fwrite($conn, $head . "\r\n");
    for ($sent = 0; $sent < $bytes; $sent += 8192) {
        if (@fwrite($conn, str_repeat('x', min(8192, $bytes - $sent))) === false) { break; }
    }
    fclose($conn);
}
PHP);
$process = proc_open([PHP_BINARY, $serverScript], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$address = is_resource($process) ? trim((string) fgets($pipes[1])) : '';
$stop = static function () use (&$process, $serverScript): void {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    @unlink($serverScript);
};
if ($address === '') {
    $stop();
    fwrite(STDERR, "FAIL: could not start the local HTTP fixture\n");
    exit(1);
}
register_shutdown_function($stop);
$base = 'http://' . $address;

$controller = new App\Controllers\CoverController();
$fetchHop = new ReflectionMethod($controller, 'fetchHop');
$fetchHop->setAccessible(true);

$limit = 100000;
$big = 3000000;
foreach (['sized' => 'announced by Content-Length', 'unsized' => 'not announced'] as $kind => $label) {
    try {
        [$status, , $body] = $fetchHop->invoke($controller, "{$base}/{$kind}/{$big}", [], $limit);
        $outcome = 'returned HTTP ' . $status . ' with ' . strlen($body) . ' bytes';
    } catch (Throwable $e) {
        $outcome = 'threw';
    }
    $check($outcome === 'threw', "{$big} bytes against a {$limit}-byte limit, size {$label}: the transfer is aborted", $outcome);
}

try {
    [$status, $headers, $body] = $fetchHop->invoke($controller, "{$base}/sized/50000", [], $limit);
    $check($status === 200, 'within the limit: HTTP 200', 'HTTP ' . $status);
    $check(strlen($body) === 50000, 'within the limit: the whole body is returned', (string) strlen($body));
    $check(stripos($headers, 'HTTP/') === 0, 'within the limit: the response headers are returned');
    [, , $body] = $fetchHop->invoke($controller, "{$base}/unsized/50000", [], $limit);
    $check(strlen($body) === 50000, 'within the limit, size not announced: the whole body is returned', (string) strlen($body));
} catch (Throwable $e) {
    $check(false, 'within the limit: the download succeeds', $e->getMessage());
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
