<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Work that should happen after the HTTP answer has reached the client.
 *
 * Used where the time an endpoint takes must not depend on what it found:
 * registration sends several mails for a new address and one notice for an
 * address that already has an account, so the mail work runs once the answer
 * is out and both paths answer in the same time.
 *
 * - Where the SAPI can end the response early (PHP-FPM: fastcgi_finish_request,
 *   LiteSpeed LSAPI: litespeed_finish_request), defer() queues the work. A
 *   shutdown function then writes and closes the session (otherwise the next
 *   request of the same visitor would wait on the session lock for the whole
 *   mail work), ends the response, ignores a client abort and runs the queue.
 * - Everywhere else (cli, apache2handler, cli-server) defer() runs the work at
 *   once, as the code did before.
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
            || function_exists('litespeed_finish_request');
    }

    /** Number of queued pieces of work not run yet. */
    public static function pending(): int
    {
        return count(self::$queue);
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

        try {
            // Write and release the session first: the visitor's next request
            // (the page the redirect points to) must not wait on its lock.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            if (self::$testFinisher !== null) {
                (self::$testFinisher)();
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                \call_user_func('litespeed_finish_request');
            }
        } catch (\Throwable $e) {
            self::logFailure('finish request', $e);
        }

        ignore_user_abort(true);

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
