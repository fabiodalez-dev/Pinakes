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
 *   3. a body within the limit is returned whole, with status and headers;
 *   4. the endpoint answers the size refusal 400 with the 5 MB message, and a
 *      network failure 502 (downloadErrorResponse(), the catch of download()).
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
    // Count what the client really took: a client that hangs up mid-body
    // makes fwrite() fail long before the whole body is out.
    $sent = 0;
    while ($sent < $bytes) {
        $written = @fwrite($conn, str_repeat('x', min(65536, $bytes - $sent)));
        if ($written === false || $written === 0) { break; }
        $sent += $written;
    }
    fclose($conn);
    file_put_contents($argv[1], "{$m[1]} {$bytes} {$sent}\n", FILE_APPEND);
}
PHP);
$serverLog = tempnam(sys_get_temp_dir(), 'd3coverlog');
$process = proc_open([PHP_BINARY, $serverScript, $serverLog], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$address = is_resource($process) ? trim((string) fgets($pipes[1])) : '';
$stop = static function () use (&$process, $serverScript, $serverLog): void {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    @unlink($serverScript);
    @unlink($serverLog);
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

/**
 * How many body bytes the fixture managed to hand over for the last request
 * of $kind. The responder logs once the connection is closed, which can be a
 * moment after the client gave up: poll (bounded) instead of asserting a time.
 */
$bytesDelivered = static function (string $kind, int $requested) use ($serverLog): ?int {
    for ($i = 0; $i < 200; $i++) {
        $lines = preg_split('/\n/', trim((string) @file_get_contents($serverLog))) ?: [];
        foreach (array_reverse($lines) as $line) {
            [$k, $n, $sent] = array_pad(explode(' ', $line), 3, '');
            if ($k === $kind && (int) $n === $requested) {
                return (int) $sent;
            }
        }
        usleep(50000);
    }
    return null;
};

$limit = 100000;
// Far beyond what the loopback socket buffers hold: a client that reads the
// whole body before checking its size takes all of it, one that stops while
// the body is arriving leaves most of it unsent.
$big = 64 * 1024 * 1024;
foreach (['sized' => 'announced by Content-Length', 'unsized' => 'not announced'] as $kind => $label) {
    file_put_contents($serverLog, '');
    try {
        [$status, , $body] = $fetchHop->invoke($controller, "{$base}/{$kind}/{$big}", [], $limit);
        $outcome = 'returned HTTP ' . $status . ' with ' . strlen($body) . ' bytes';
    } catch (OverflowException $e) {
        $outcome = 'refused as too large';
    } catch (Throwable $e) {
        $outcome = 'threw ' . get_class($e) . ': ' . $e->getMessage();
    }
    $check($outcome === 'refused as too large', "{$big} bytes against a {$limit}-byte limit, size {$label}: refused as too large", $outcome);
    $delivered = $bytesDelivered($kind, $big);
    $check($delivered !== null && $delivered < $big / 2,
        "… and the transfer stopped while the body was arriving (size {$label})",
        $delivered === null ? 'the fixture logged nothing' : "{$delivered} of {$big} bytes left the server");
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

// ── what the admin gets back from POST /admin/cover/download ──────────────
// The limit used to be checked after the download, answering 400 with the
// 5 MB message. Enforced inside the transfer it became an exception that the
// endpoint answered as a network failure: 502 "Errore nel download della
// copertina". The size refusal must still be a 400 naming the limit, and a
// real network failure must stay a 502.
$sizeError = null;
try {
    $fetchHop->invoke($controller, "{$base}/sized/3000000", [], $limit);
} catch (Throwable $e) {
    $sizeError = $e;
}
$networkError = null;
try {
    // A port nobody listens on: connection refused.
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $closedPort = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $fetchHop->invoke($controller, "http://{$closedPort}/sized/10", [], $limit);
} catch (Throwable $e) {
    $networkError = $e;
}
$answer = new ReflectionMethod($controller, 'downloadErrorResponse');
$answer->setAccessible(true);
$asResponse = static function (?Throwable $e) use ($answer, $controller): array {
    if (!$e instanceof RuntimeException) {
        return ['status' => 0, 'error' => 'no RuntimeException: ' . ($e === null ? 'none' : get_class($e))];
    }
    $response = $answer->invoke($controller, new Slim\Psr7\Response(), $e);
    $body = json_decode((string) $response->getBody(), true);
    return ['status' => $response->getStatusCode(), 'error' => (string) ($body['error'] ?? '')];
};
$r = $asResponse($sizeError);
$check($r['status'] === 400 && $r['error'] === __('File troppo grande. Dimensione massima 5MB.'), 'too large: the endpoint answers 400 naming the 5 MB limit', json_encode($r));
$r = $asResponse($networkError);
$check($r['status'] === 502 && $r['error'] === __('Errore nel download della copertina.'), 'connection refused: still 502, generic download error', json_encode($r));

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
