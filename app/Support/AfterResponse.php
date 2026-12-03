<?php
declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ResponseInterface;

/**
 * Work that should happen after the HTTP answer has reached the client.
 *
 * Used where the time an endpoint takes must not depend on what it found:
 * registration sends several mails for a new address and one notice for an
 * address that already has an account, so the mail work runs once the answer
 * is out and both paths answer in the same time.
 *
 * defer() queues the work where the SAPI can end the response early, and a
 * shutdown function (flush()) then ignores a client abort, writes and closes
 * the session (otherwise the next request of the same visitor would wait on
 * the session lock for the whole mail work), ends the response and runs the
 * queue. Every SAPI that serves a client can end it early:
 *
 * - PHP-FPM: fastcgi_finish_request().
 * - LiteSpeed LSAPI: litespeed_finish_request().
 * - Apache mod_php (apache2handler, e.g. the official php:*-apache Docker
 *   image): there is no finish call, but a client stops reading once it has
 *   the number of bytes announced in Content-Length on a connection marked
 *   Connection: close. The controller must pass its response through
 *   finalize() AFTER defer(): that sets those two headers and turns off
 *   mod_deflate for this request (a compressed body would drop the length
 *   and go out chunked, and the client would wait for the final chunk).
 *   flush() then ends every output buffer and flushes to Apache. Shutdown
 *   functions run before PHP flushes its own buffers, which is why this is
 *   done here.
 * - CGI (cgi-fcgi: mod_fcgid, IIS FastCGI; plain cgi) and the built-in server
 *   (cli-server): no finish call either, so the same length-delimited path as
 *   mod_php. This is best effort where the web server holds the CGI output in
 *   its own buffer until the script ends (an IIS responseBufferLimit, a large
 *   FcgidOutputBufferSize, an output filter that re-encodes the body): there
 *   the client still waits for the work. FPM, LSAPI or mod_php are the
 *   deployments where the timing is guaranteed.
 *
 * Under the plain CLI there is no client: defer() runs the work at once.
 *
 * Every piece of work runs inside try/catch(\Throwable) in both modes: a
 * failure is logged (class and code only, never the message, which for mail
 * can carry an address) and never stops the next one.
 */
final class AfterResponse
{
    /** @var list<callable(): mixed> */
    private static array $queue = [];

    private static bool $shutdownRegistered = false;

    private static bool $flushing = false;

    /** @var (callable(): mixed)|null */
    private static $testFinisher = null;

    private static ?string $testSapi = null;

    /** @var (callable(string): mixed)|null */
    private static $testTrace = null;

    /**
     * Run $work after the response, or now when the response cannot be ended early.
     *
     * @param callable(): mixed $work
     */
    public static function defer(callable $work): void
    {
        // A defer() issued from deferred work runs in the same flush.
        if (!self::isDeferring() || self::$flushing) {
            self::run($work);
            return;
        }

        self::$queue[] = $work;
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** Whether defer() queues work instead of running it at once. */
    public static function isDeferring(): bool
    {
        return self::$testFinisher !== null
            || function_exists('fastcgi_finish_request')
            || function_exists('litespeed_finish_request')
            || self::endsByLength();
    }

    /** Number of queued pieces of work not run yet. */
    public static function pending(): int
    {
        return count(self::$queue);
    }

    /**
     * Prepare $response so that, under mod_php, the client has the whole
     * answer before the queued work runs: Content-Length set to the body
     * size, Connection: close, and no output compression for this request.
     * Call it after defer(), on the response the controller returns.
     *
     * Returns $response unchanged when the SAPI ends responses itself (FPM,
     * LSAPI) or when the body size is unknown. Otherwise the headers are set
     * whether or not work is queued: they depend only on the body, so two
     * answers with the same body look the same, and a caller that queues work
     * for one case only (a notice to an existing account) does not reveal
     * which case it was through the headers.
     */
    public static function finalize(ResponseInterface $response): ResponseInterface
    {
        if (!self::endsByLength()) {
            return $response;
        }
        $size = $response->getBody()->getSize();
        if ($size === null) {
            return $response;
        }

        if (function_exists('apache_setenv')) {
            // mod_deflate / mod_brotli would replace the length with chunked
            // encoding and hold the response until the script ends.
            \call_user_func('apache_setenv', 'no-gzip', '1');
            \call_user_func('apache_setenv', 'no-brotli', '1');
        }
        if (!headers_sent()) {
            // A PHP-level compressor would invalidate the length as well.
            @ini_set('zlib.output_compression', '0');
        }

        return $response
            ->withHeader('Content-Length', (string) $size)
            ->withHeader('Connection', 'close');
    }

    /**
     * End the response and run the queue. Registered as a shutdown function
     * on the first defer(); public for tests. A second call with an empty
     * queue does nothing.
     */
    public static function flush(): void
    {
        if (self::$queue === []) {
            return;
        }

        // First: once the client has its answer it may close the connection,
        // and the work below must still run.
        ignore_user_abort(true);
        self::trace('ignore_user_abort');

        try {
            // Write and release the session: the visitor's next request (the
            // page the redirect points to) must not wait on its lock.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            self::trace('session_close');

            if (self::$testFinisher !== null) {
                (self::$testFinisher)();
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                \call_user_func('litespeed_finish_request');
            } elseif (self::endsByLength()) {
                // The headers finalize() set tell the client where the answer
                // ends; push it all out to Apache now.
                while (ob_get_level() > 0) {
                    if (!@ob_end_flush()) {
                        break;
                    }
                }
                self::trace('ob_end');
                flush();
                self::trace('flush');
            }
        } catch (\Throwable $e) {
            self::logFailure('finish request', $e);
        }

        self::$flushing = true;
        try {
            while (self::$queue !== []) {
                $work = array_shift(self::$queue);
                self::run($work);
            }
        } finally {
            self::$flushing = false;
        }
    }

    /**
     * Test seam: a callable standing in for fastcgi_finish_request(), which
     * also turns deferral on under the CLI. null restores the real detection
     * and drops whatever is still queued.
     *
     * @internal
     * @param (callable(): mixed)|null $finisher
     */
    public static function useFinisherForTests(?callable $finisher): void
    {
        self::$testFinisher = $finisher;
        if ($finisher === null) {
            self::$queue = [];
        }
    }

    /**
     * Test seam: pretend to run under $sapi (e.g. 'apache2handler'); $trace
     * receives the name of each step flush() has just done. null restores
     * PHP_SAPI and drops whatever is still queued.
     *
     * @internal
     * @param (callable(string): mixed)|null $trace
     */
    public static function useSapiForTests(?string $sapi, ?callable $trace = null): void
    {
        self::$testSapi = $sapi;
        self::$testTrace = $sapi === null ? null : $trace;
        if ($sapi === null) {
            self::$queue = [];
        }
    }

    /**
     * SAPIs with a client but no call that ends the response: the answer is
     * delimited by Content-Length + Connection: close (finalize()) and pushed
     * out by flush().
     */
    private static function endsByLength(): bool
    {
        return in_array(self::$testSapi ?? PHP_SAPI, ['apache2handler', 'cgi-fcgi', 'cgi', 'cli-server'], true);
    }

    private static function trace(string $step): void
    {
        if (self::$testTrace !== null) {
            (self::$testTrace)($step);
        }
    }

    /** @param callable(): mixed $work */
    private static function run(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            self::logFailure('deferred work', $e);
        }
    }

    private static function logFailure(string $what, \Throwable $e): void
    {
        try {
            SecureLogger::error('[AfterResponse] ' . $what . ' failed: ' . get_class($e) . ' (code ' . (int) $e->getCode() . ')');
        } catch (\Throwable) {
            // logging must never break the remaining work
        }
    }
}
