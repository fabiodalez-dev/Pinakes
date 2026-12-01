<?php
/**
 * Rate Limiter Class
 *
 * Fixed-window request counter for the public SRU endpoint and the SBN
 * search route. One row per (key, window bucket); a client may burst up to
 * 2x maxRequests across a bucket boundary, which is acceptable for DoS
 * protection. window_start holds the UTC start of the counting window.
 *
 * @package Z39Server
 */

declare(strict_types=1);

namespace Z39Server;

use mysqli;

class RateLimiter
{
    private mysqli $db;
    private int $maxRequests;
    private int $windowSeconds;
    private string $scope;
    /** @var \Closure(): int */
    private \Closure $clock;

    /** Longest accepted window, and the age after which rows are purged. */
    private const MAX_WINDOW = 86400;
    /** Length of z39_rate_limits.ip_address (VARCHAR(45)). */
    private const KEY_MAX_LENGTH = 45;

    /**
     * @param string $scope empty for the SRU endpoint (rows keyed by bare IP);
     *                      a short name (e.g. 'sbn') gives a route its own budget
     * @param (\Closure(): int)|null $clock epoch seconds, injectable for tests
     */
    public function __construct(mysqli $db, int $maxRequests, int $windowSeconds, string $scope = '', ?\Closure $clock = null)
    {
        $this->db = $db;
        $this->maxRequests = $maxRequests;
        // A 0/negative window (empty setting) would divide by zero; an
        // over-long one would outlive the cleanup horizon.
        $this->windowSeconds = max(1, min(self::MAX_WINDOW, $windowSeconds));
        $this->scope = $scope;
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Client IP for rate limiting, shared by the SRU endpoint and the SBN
     * search route.
     *
     * Forwarding headers are honoured only when the direct peer is a trusted
     * proxy (TRUSTED_PROXIES, exact IPs or CIDRs, plus $extraTrustedProxies).
     * X-Forwarded-For is then walked from the RIGHT: each proxy appends the
     * address it received the request from, so the rightmost entry that is
     * not one of our proxies is the real client. The leftmost entry is
     * whatever the client chose to send and must never win. A malformed
     * chain fails closed to the direct peer.
     *
     * @param array<string,mixed> $server $_SERVER-shaped array
     * @param list<string> $extraTrustedProxies exact IPs trusted in addition to TRUSTED_PROXIES
     */
    public static function resolveClientIp(array $server, array $extraTrustedProxies = []): string
    {
        $isTrusted = static fn (string $ip): bool =>
            in_array($ip, $extraTrustedProxies, true) || \App\Support\HtmlHelper::isTrustedProxyIp($ip);

        $remoteAddr = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }
        if (!$isTrusted($remoteAddr)) {
            return $remoteAddr;
        }

        $forwardedFor = trim((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwardedFor !== '') {
            $chain = array_map('trim', explode(',', $forwardedFor));
            foreach ($chain as $hop) {
                if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                    return $remoteAddr;
                }
            }
            foreach (array_reverse($chain) as $hop) {
                if (!$isTrusted($hop)) {
                    return $hop;
                }
            }
            // Every hop is one of our proxies: the leftmost is the farthest.
            return $chain[0];
        }

        // Single-value headers, only when the proxy sends no X-Forwarded-For.
        foreach (['HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP'] as $header) {
            $value = trim((string) ($server[$header] ?? ''));
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }

        return $remoteAddr;
    }

    /**
     * Count this request against the client's budget and tell whether it is
     * still allowed.
     *
     * Fixed-window counter: every request of the same storage key inside the
     * same window bucket (UTC start aligned on windowSeconds) increments ONE
     * row, keyed by the existing UNIQUE(ip_address, window_start). A request
     * is refused once the bucket holds more than maxRequests.
     *
     * Fails open (and logs) when a statement cannot be prepared, so a broken
     * table never takes the public endpoints down.
     *
     * @param string $clientIp Client IP address
     * @return bool True if within limit, false if exceeded
     */
    public function checkLimit(string $clientIp): bool
    {
        $now = (int) ($this->clock)();

        // Constant cleanup horizon, independent of this instance's window:
        // windows are clamped to <= MAX_WINDOW, so no limiter can purge the
        // live bucket of another limiter with a longer window.
        $cutoff = gmdate('Y-m-d H:i:s', $now - self::MAX_WINDOW);
        $cleanupStmt = $this->db->prepare("DELETE FROM z39_rate_limits WHERE window_start < ?");
        if ($cleanupStmt) {
            $cleanupStmt->bind_param('s', $cutoff);
            $cleanupStmt->execute();
            $cleanupStmt->close();
        } else {
            \App\Support\SecureLogger::error("[RateLimiter] Failed to prepare cleanup statement: " . $this->db->error);
        }

        // gmdate, not date: with local time the repeated hour at the DST
        // fall-back would map two different buckets to the same string.
        $bucketStart = gmdate('Y-m-d H:i:s', intdiv($now, $this->windowSeconds) * $this->windowSeconds);
        $key = $this->storageKey($clientIp);

        // Atomic upsert: no SELECT-then-UPDATE race between concurrent requests.
        $stmt = $this->db->prepare("
            INSERT INTO z39_rate_limits (ip_address, request_count, window_start, last_request)
            VALUES (?, 1, ?, NOW())
            ON DUPLICATE KEY UPDATE
                request_count = request_count + 1,
                last_request = NOW()
        ");

        if (!$stmt) {
            // If prepare fails, allow request but log error
            \App\Support\SecureLogger::error("[RateLimiter] Failed to prepare statement: " . $this->db->error);
            return true;
        }

        $stmt->bind_param('ss', $key, $bucketStart);
        $stmt->execute();
        $stmt->close();

        $checkStmt = $this->db->prepare("
            SELECT request_count
            FROM z39_rate_limits
            WHERE ip_address = ?
            AND window_start = ?
        ");

        if (!$checkStmt) {
            \App\Support\SecureLogger::error("[RateLimiter] Failed to prepare check statement: " . $this->db->error);
            return true;
        }

        $checkStmt->bind_param('ss', $key, $bucketStart);
        $checkStmt->execute();
        // Use bind_result/fetch for compatibility without mysqlnd extension
        $checkStmt->bind_result($requestCount);
        $found = $checkStmt->fetch();
        $checkStmt->close();

        if ($found && (int)$requestCount > $this->maxRequests) {
            return false;
        }

        return true;
    }

    /**
     * Row key for a client: the bare IP for the unscoped (SRU) limiter, or
     * "scope|ip" so another route keeps an independent budget. '|' never
     * appears in an IP address, so scoped keys cannot collide with SRU rows.
     * The column is VARCHAR(45): a key that would not fit hashes the IP.
     */
    private function storageKey(string $clientIp): string
    {
        if ($this->scope === '') {
            return $clientIp;
        }
        $key = $this->scope . '|' . $clientIp;
        if (strlen($key) > self::KEY_MAX_LENGTH) {
            $key = substr($this->scope . '|' . sha1($clientIp), 0, self::KEY_MAX_LENGTH);
        }
        return $key;
    }
}
