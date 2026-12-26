<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

/**
 * Which addresses the plugin may contact, or send a browser to.
 *
 * https only. Plain http, and any loopback host, are accepted only when the
 * application itself runs on a local host (development). Private networks are
 * allowed over https on purpose: an identity provider on the library's own
 * network is a normal set-up, and TLS certificate checks still apply.
 */
final class UrlPolicy
{
    private const MAX_LENGTH = 2048;

    public static function allows(mixed $url, bool $appIsLocal): bool
    {
        if (!is_string($url) || $url === '' || strlen($url) > self::MAX_LENGTH) {
            return false;
        }
        // Printable ASCII only, and none of the characters parsers disagree on.
        if (preg_match('/^[\x21-\x7E]+$/', $url) !== 1 || strpbrk($url, '\\<>"`{}|^') !== false) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = self::normalizeHost((string) ($parts['host'] ?? ''));
        if ($host === '' || !self::isWellFormedHost($host)) {
            return false;
        }
        $loopback = self::isLoopbackHost($host);
        if ($loopback && !$appIsLocal) {
            return false;
        }
        return $scheme === 'https' || ($scheme === 'http' && $loopback);
    }

    public static function isLoopbackHost(string $host): bool
    {
        $host = self::normalizeHost($host);
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        $packed = filter_var($host, FILTER_VALIDATE_IP) !== false ? inet_pton($host) : false;
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12); // IPv4-mapped
        }
        return strlen($packed) === 4
            ? $packed[0] === "\x7f" || $packed === "\0\0\0\0"
            : $packed === str_repeat("\0", 15) . "\x01" || $packed === str_repeat("\0", 16);
    }

    private static function normalizeHost(string $host): string
    {
        return strtolower(rtrim(trim($host, '[]'), '.'));
    }

    private static function isWellFormedHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // Link-local addresses are where cloud metadata services answer.
            return !str_starts_with($host, '169.254.') && preg_match('/^(?:fe[89ab]|::ffff:169\.254\.)/', $host) !== 1;
        }
        // "2130706433", "0x7f.1" and "127.1" are IPv4 addresses to cURL.
        if (preg_match('/(?:^|\.)(?:0x[0-9a-f]*|\d+)$/', $host) === 1) {
            return false;
        }
        return preg_match('/^(?=.{1,253}$)[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)*$/', $host) === 1;
    }
}
