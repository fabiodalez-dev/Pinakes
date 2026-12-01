<?php

declare(strict_types=1);

namespace App\Plugins\ResourceSync;

use App\Support\HookManager;
use App\Support\RateLimiter;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * ResourceSync (ANSI/NISO Z39.99-2014) plugin.
 *
 * Exposes four endpoints required by the ResourceSync Framework:
 *   /.well-known/resourcesync            → Source Description (links to capability list)
 *   /resync/capabilitylist.xml           → Capability List (what capabilities this server offers)
 *   /resync/resourcelist.xml             → Resource List (complete dump of all resources)
 *   /resync/changelist.xml               → Change List (incremental changes since a date)
 *
 * All documents are Sitemap XML with the RS namespace.
 */
class ResourceSyncPlugin
{
    private const RS_NS    = 'http://www.openarchives.org/rs/terms/';
    private const SM_NS    = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const PAGE_SIZE = 500;

    /** @phpstan-ignore property.onlyWritten */
    private HookManager $hookManager;
    private \mysqli $db;
    private ?int $pluginId = null;
    /** Per-request cache for the bibframe-linked-data active check. */
    private ?bool $bibframeActiveCache = null;

    public function __construct(\mysqli $db, HookManager $hookManager)
    {
        $this->db          = $db;
        $this->hookManager = $hookManager;

        // HookManager::doAction() builds the request-serving instance with
        // `new $class($db, $hookManager)` and never calls setPluginId(), so
        // without this lookup getSetting() always returned its default and
        // the opt-in Basic Auth gate could never engage.
        try {
            $result = $db->query("SELECT id FROM plugins WHERE name = 'resource-sync' LIMIT 1");
            if ($result instanceof \mysqli_result && ($row = $result->fetch_assoc()) !== null) {
                $this->pluginId = (int) $row['id'];
            }
        } catch (\Throwable $e) {
            SecureLogger::warning('[ResourceSync] plugin id lookup failed: ' . $e->getMessage());
        }
    }

    public function setPluginId(int $pluginId): void
    {
        $this->pluginId = $pluginId;
    }

    public function onActivate(): void
    {
        $this->db->begin_transaction();
        try {
            $this->registerHookInDb('app.routes.register', 'registerRoutes', 10);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function onDeactivate(): void
    {
        $this->db->begin_transaction();
        try {
            $this->deleteHooksFromDb();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function onInstall(): void
    {
        // FIX F077: seed default for the opt-in Basic Auth gate. Default '0' preserves
        // current spec-compliant public behavior; operators can flip to '1' to require
        // admin/staff Basic Auth on all four ResourceSync endpoints.
        $this->seedSettingDefault('require_basic_auth', '0');
    }

    public function onUninstall(): void {}

    /**
     * FIX F077: seed a default plugin setting on install (no-op if already present).
     */
    private function seedSettingDefault(string $key, string $value): void
    {
        if ($this->pluginId === null) { return; }
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO plugin_settings (plugin_id, setting_key, setting_value, created_at)
             VALUES (?, ?, ?, NOW())'
        );
        if ($stmt === false) { return; }
        $stmt->bind_param('iss', $this->pluginId, $key, $value);
        $stmt->execute();
        $stmt->close();
    }

    private function registerHookInDb(string $hookName, string $method, int $priority): void
    {
        if ($this->pluginId === null) {
            SecureLogger::warning('[ResourceSync] pluginId not set; cannot register hook ' . $hookName);
            return;
        }
        $callbackClass = 'ResourceSyncPlugin'; // must match wrapper.php global class name, not self::class
        $stmt = $this->db->prepare(
            'INSERT INTO plugin_hooks (plugin_id, hook_name, callback_class, callback_method, priority, is_active, created_at)
             VALUES (?, ?, ?, ?, ?, 1, NOW())
             ON DUPLICATE KEY UPDATE priority = VALUES(priority), is_active = 1'
        );
        if ($stmt === false) {
            throw new \RuntimeException('[ResourceSync] prepare() failed for hook ' . $hookName . ': ' . $this->db->error);
        }
        $stmt->bind_param('isssi', $this->pluginId, $hookName, $callbackClass, $method, $priority);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('[ResourceSync] hook upsert failed for ' . $hookName . ': ' . $err);
        }
        $stmt->close();
    }

    private function deleteHooksFromDb(): void
    {
        if ($this->pluginId === null) { return; }
        $stmt = $this->db->prepare('DELETE FROM plugin_hooks WHERE plugin_id = ?');
        if ($stmt === false) {
            throw new \RuntimeException('[ResourceSync] hook delete prepare() failed: ' . $this->db->error);
        }
        $stmt->bind_param('i', $this->pluginId);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('[ResourceSync] hook delete failed: ' . $err);
        }
        $stmt->close();
    }

    /** Register routes via the HookManager. */
    public function registerRoutes(\Slim\App $app): void
    {
        $plugin = $this;

        // RFC 5785 well-known URI — source description
        $app->get('/.well-known/resourcesync', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            // FIX F077: opt-in admin/staff Basic Auth gate (default off for spec compliance).
            $gate = null;
            if (!$plugin->gateRequest($request, $response, $gate)) { return $gate; }
            return $plugin->sourceDescriptionAction($request, $response);
        });

        $app->get('/resync/capabilitylist.xml', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            // FIX F077: opt-in admin/staff Basic Auth gate (default off for spec compliance).
            $gate = null;
            if (!$plugin->gateRequest($request, $response, $gate)) { return $gate; }
            return $plugin->capabilityListAction($request, $response);
        });

        $app->get('/resync/resourcelist.xml', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            // FIX F077: opt-in admin/staff Basic Auth gate (default off for spec compliance).
            $gate = null;
            if (!$plugin->gateRequest($request, $response, $gate)) { return $gate; }
            return $plugin->resourceListAction($request, $response);
        });

        $app->get('/resync/changelist.xml', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            // FIX F077: opt-in admin/staff Basic Auth gate (default off for spec compliance).
            $gate = null;
            if (!$plugin->gateRequest($request, $response, $gate)) { return $gate; }
            return $plugin->changeListAction($request, $response);
        });
    }

    /**
     * FIX F077: opt-in Basic Auth gate.
     *
     * Returns true when the request is allowed to proceed. When the
     * `require_basic_auth` setting is enabled, validates an admin/staff session
     * or HTTP Basic Auth header; otherwise sets `$out` to a 401 challenge
     * (RFC 7235 §3.1) or a 429 throttle response and returns false. When the setting is disabled
     * (default), this is a no-op — preserving ResourceSync spec compliance.
     *
     * @internal Called from route closures; public for closure visibility only.
     */
    public function gateRequest(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?ResponseInterface &$out
    ): bool {
        if (!$this->isSettingEnabled('require_basic_auth', false)) {
            return true;
        }

        // Session-based admin/staff access
        // Fails CLOSED on a stale role: the role is read from the database on
        // this request, not taken from the login-time session snapshot.
        if (
            isset($_SESSION['user']) &&
            \App\Support\SessionRoleRevalidator::holdsActiveRole(['admin', 'staff'], $this->db)
        ) {
            return true;
        }

        $auth = $request->getHeaderLine('Authorization');
        if ($auth !== '' && str_starts_with($auth, 'Basic ')) {
            // Throttle credential guessing per client IP AND account. This is
            // the only brute-force control on the Basic Auth gate, so every
            // attempt must count toward the limit (mirrors the core login
            // throttle: RateLimitMiddleware(15, 300, 'login') and mobile_login
            // 10/300). A success clears only that account's counter, so a
            // valid staff login cannot reset the guesses at another account
            // made from the same IP (same key shape as NCIP).
            $ip      = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
            $decoded = base64_decode(substr($auth, 6), true);
            $parts   = $decoded !== false ? explode(':', $decoded, 2) : [];
            // Plus a failures-only bucket per IP that no success clears, so
            // spraying many accounts (or spellings of one) is capped too.
            $rlId    = 'resourcesync_basic:' . RateLimiter::clientKey($ip) . ':' . RateLimiter::accountKey($parts[0] ?? '');
            $rlIpId  = 'resourcesync_basic_fail:' . RateLimiter::clientKey($ip);
            if (RateLimiter::isLimited($rlIpId, 30, 300, false) || RateLimiter::isLimited($rlId, 10, 300)) {
                $out = $response
                    ->withStatus(429)
                    ->withHeader('Retry-After', '300');
                return false;
            }

            if (count($parts) === 2 && $this->authenticateBasic($parts[0], $parts[1], $request)) {
                RateLimiter::reset($rlId);
                return true;
            }
            RateLimiter::isLimited($rlIpId, 30, 300); // count this failure for the IP
        }

        // Missing, malformed or wrong credentials: RFC 7235 §3.1 — a 401 with
        // a fresh challenge, never 403 (which tells the client not to retry).
        $out = $response
            ->withStatus(401)
            ->withHeader('WWW-Authenticate', 'Basic realm="ResourceSync"');
        return false;
    }

    /**
     * FIX F077: validate admin/staff credentials against the `utenti` table,
     * with the same gates as the interactive login and NCIP: a verified
     * email and the plugin 'login.validate' hook, on the 'resourcesync'
     * channel, so a verification plugin cannot be bypassed here.
     */
    private function authenticateBasic(string $email, string $pass, ServerRequestInterface $request): bool
    {
        $stmt = $this->db->prepare(
            "SELECT password, email_verificata FROM utenti
             WHERE email = ? AND stato = 'attivo'
               AND tipo_utente IN ('admin','staff')
             LIMIT 1"
        );
        if ($stmt === false) { return false; }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($row === null) {
            // Constant-time dummy verify: avoids an account-enumeration timing
            // side channel between "no such admin/staff email" and "wrong
            // password" by always spending one bcrypt verification.
            \App\Support\PasswordTiming::equalize($pass);
            return false;
        }
        if (!password_verify($pass, (string) $row['password'])) {
            return false;
        }
        return (int) ($row['email_verificata'] ?? 0) === 1
            && (bool) \App\Support\Hooks::apply('login.validate', true, [$email, $request, 'resourcesync']);
    }

    /**
     * FIX F077: fetch a plugin setting (raw, no decryption — booleans only here).
     */
    private function getSetting(string $key, string $default = ''): string
    {
        if ($this->pluginId === null) {
            return $default;
        }
        $stmt = $this->db->prepare(
            'SELECT setting_value FROM plugin_settings WHERE plugin_id = ? AND setting_key = ?'
        );
        if ($stmt === false) { return $default; }
        $stmt->bind_param('is', $this->pluginId, $key);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($row === null) { return $default; }
        $value = $row['setting_value'];
        return is_string($value) ? $value : $default;
    }

    /**
     * FIX F077: check a boolean-style plugin setting.
     */
    private function isSettingEnabled(string $key, bool $default = false): bool
    {
        $value = $this->getSetting($key, $default ? '1' : '0');
        return in_array($value, ['1', 'true', 'on', 'yes'], true);
    }

    // ─── Endpoint handlers ────────────────────────────────────────────────────

    public function sourceDescriptionAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $base = $this->baseUrl();
        $xml  = $this->buildSourceDescription($base);
        return $this->xmlResponse($response, $xml);
    }

    public function capabilityListAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $base = $this->baseUrl();
        $xml  = $this->buildCapabilityList($base);
        return $this->xmlResponse($response, $xml);
    }

    public function resourceListAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $base   = $this->baseUrl();
        $pages  = $this->pageCount($this->countBooks());
        $page   = $this->requestedPage($request->getQueryParams());
        if ($page === null && $pages > 1) {
            // ResourceSync 1.1 §10.2: a list too large for one document is
            // published as a Resource List Index that points at its parts.
            $xml = $this->buildListIndex($base, 'resourcelist', '/resync/resourcelist.xml', $pages, null, null);
            return $this->xmlResponse($response, $xml);
        }
        $page  = $page ?? 1;
        $books = $this->fetchBooks($page);
        $xml   = $this->buildResourceList($base, $books, $page, $pages > 1);
        return $this->xmlResponse($response, $xml);
    }

    public function changeListAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $base   = $this->baseUrl();
        $params = $request->getQueryParams();
        // `from` is a W3C datetime in UTC, the columns hold local time: the
        // bound value is the same instant expressed in the app timezone.
        $sinceUtc   = $this->parseUtcDatetime(isset($params['from']) ? (string) $params['from'] : null);
        $sinceParam = $sinceUtc?->format('Y-m-d\TH:i:s\Z');
        $sinceLocal = $sinceUtc?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');

        [$total, $earliestLocal] = $this->changedBooksSummary($sinceLocal);
        // rs:md/@from is always present: the requested boundary when there is
        // one, otherwise the earliest boundary the unfiltered query reached.
        $from  = $sinceParam ?? $this->localToW3cUtc($earliestLocal);
        $pages = $this->pageCount($total);
        $page  = $this->requestedPage($params);
        if ($page === null && $pages > 1) {
            $xml = $this->buildListIndex($base, 'changelist', '/resync/changelist.xml', $pages, $from, $sinceParam);
            return $this->xmlResponse($response, $xml);
        }
        $page  = $page ?? 1;
        $books = $this->fetchChangedBooks($sinceLocal, $page);
        $xml   = $this->buildChangeList($base, $books, $from, $sinceParam, $page, $pages > 1);
        return $this->xmlResponse($response, $xml);
    }

    /**
     * The 1-based part requested with `?page=N`, or null when the client asked
     * for the list itself (which may be an index).
     *
     * @param array<string, mixed> $params
     */
    private function requestedPage(array $params): ?int
    {
        if (!isset($params['page']) || !is_scalar($params['page'])) {
            return null;
        }
        return max(1, (int) $params['page']);
    }

    private function pageCount(int $total): int
    {
        return max(1, (int) ceil($total / self::PAGE_SIZE));
    }

    /**
     * Parse a ResourceSync `from` value (W3C datetime, UTC) into a UTC instant.
     * Returns null for anything that is not a date or date-time.
     */
    private function parseUtcDatetime(?string $raw): ?\DateTimeImmutable
    {
        if ($raw === null || !preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?Z?)?$/', $raw)) {
            return null;
        }
        try {
            $utc = new \DateTimeZone('UTC');
            return (new \DateTimeImmutable(rtrim($raw, 'Z'), $utc))->setTimezone($utc);
        } catch (\Throwable) {
            return null;
        }
    }

    /** A local-time DB datetime as a W3C UTC datetime (now when empty). */
    private function localToW3cUtc(?string $local): string
    {
        $utc = new \DateTimeZone('UTC');
        if ($local === null || $local === '' || $local === '0000-00-00 00:00:00') {
            return (new \DateTimeImmutable('now', $utc))->format('Y-m-d\TH:i:s\Z');
        }
        try {
            return (new \DateTimeImmutable($local, new \DateTimeZone(date_default_timezone_get())))
                ->setTimezone($utc)
                ->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return (new \DateTimeImmutable('now', $utc))->format('Y-m-d\TH:i:s\Z');
        }
    }

    // ─── XML builders ─────────────────────────────────────────────────────────

    private function buildSourceDescription(string $base): string
    {
        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->setIndent(true);
        $xw->setIndentString('  ');
        $xw->startDocument('1.0', 'UTF-8');

        $xw->startElementNs(null, 'urlset', self::SM_NS);
        $xw->writeAttribute('xmlns:rs', self::RS_NS);

        // rs:md — marks this as a Source Description
        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'description');
        $xw->writeAttribute('at', gmdate('c'));
        $xw->endElement();

        // rs:ln rel="self" — canonical URL of this document
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'self');
        $xw->writeAttribute('href', $base . '/.well-known/resourcesync');
        $xw->endElement();

        // one <url> per capability list (we have only one)
        $xw->startElement('url');
        $xw->writeElement('loc', $base . '/resync/capabilitylist.xml');
        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'capabilitylist');
        $xw->endElement();
        $xw->endElement(); // url

        $xw->endElement(); // urlset
        $xw->endDocument();

        return (string) $xw->outputMemory();
    }

    private function buildCapabilityList(string $base): string
    {
        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->setIndent(true);
        $xw->setIndentString('  ');
        $xw->startDocument('1.0', 'UTF-8');

        $xw->startElementNs(null, 'urlset', self::SM_NS);
        $xw->writeAttribute('xmlns:rs', self::RS_NS);

        // rs:md — this document is the capability list; link back to source description
        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'capabilitylist');
        $xw->writeAttribute('at', gmdate('c'));
        $xw->endElement();

        // rs:ln rel="self" — canonical URL of this document
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'self');
        $xw->writeAttribute('href', $base . '/resync/capabilitylist.xml');
        $xw->endElement();

        // rs:ln — up-link to source description
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'up');
        $xw->writeAttribute('href', $base . '/.well-known/resourcesync');
        $xw->endElement();

        $capabilityListUrl = $base . '/resync/capabilitylist.xml';

        // resourcelist capability
        $xw->startElement('url');
        $xw->writeElement('loc', $base . '/resync/resourcelist.xml');
        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'resourcelist');
        $xw->endElement();
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'resourcesync');
        $xw->writeAttribute('href', $capabilityListUrl);
        $xw->endElement();
        $xw->endElement();

        // changelist capability
        $xw->startElement('url');
        $xw->writeElement('loc', $base . '/resync/changelist.xml');
        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'changelist');
        $xw->endElement();
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'resourcesync');
        $xw->writeAttribute('href', $capabilityListUrl);
        $xw->endElement();
        $xw->endElement();

        $xw->endElement(); // urlset
        $xw->endDocument();

        return (string) $xw->outputMemory();
    }

    /**
     * Resource List Index / Change List Index (ResourceSync 1.1 §10.2, §12.2):
     * a <sitemapindex> whose <sitemap> entries are the 1-based parts.
     */
    private function buildListIndex(
        string $base,
        string $capability,
        string $path,
        int $pages,
        ?string $from,
        ?string $sinceParam
    ): string {
        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->setIndent(true);
        $xw->setIndentString('  ');
        $xw->startDocument('1.0', 'UTF-8');

        $xw->startElementNs(null, 'sitemapindex', self::SM_NS);
        $xw->writeAttribute('xmlns:rs', self::RS_NS);

        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', $capability);
        $xw->writeAttribute('at', gmdate('c'));
        if ($from !== null) {
            $xw->writeAttribute('from', $from);
        }
        $xw->endElement();

        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'up');
        $xw->writeAttribute('href', $base . '/resync/capabilitylist.xml');
        $xw->endElement();

        $sinceQuery = $sinceParam !== null ? '&from=' . rawurlencode($sinceParam) : '';
        for ($n = 1; $n <= $pages; $n++) {
            $xw->startElement('sitemap');
            $xw->writeElement('loc', $base . $path . '?page=' . $n . $sinceQuery);
            $xw->endElement();
        }

        $xw->endElement(); // sitemapindex
        $xw->endDocument();

        return (string) $xw->outputMemory();
    }

    /**
     * @param array<int, array<string, mixed>> $books
     */
    private function buildResourceList(string $base, array $books, int $page, bool $indexed): string
    {
        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->setIndent(true);
        $xw->setIndentString('  ');
        $xw->startDocument('1.0', 'UTF-8');

        $xw->startElementNs(null, 'urlset', self::SM_NS);
        $xw->writeAttribute('xmlns:rs', self::RS_NS);

        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'resourcelist');
        $xw->writeAttribute('at', gmdate('c'));
        $xw->endElement();

        $listUrl = $base . '/resync/resourcelist.xml';
        // rs:ln rel="self" — canonical URL of this document (part-aware)
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'self');
        $xw->writeAttribute('href', $indexed ? $listUrl . '?page=' . $page : $listUrl);
        $xw->endElement();

        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'up');
        $xw->writeAttribute('href', $base . '/resync/capabilitylist.xml');
        $xw->endElement();

        if ($indexed) {
            // A part of a Resource List points back at its index (§10.2).
            $xw->startElementNs('rs', 'ln', null);
            $xw->writeAttribute('rel', 'index');
            $xw->writeAttribute('href', $listUrl);
            $xw->endElement();
        }

        foreach ($books as $book) {
            $modified  = $this->w3cDate((string) ($book['updated_at'] ?? $book['created_at'] ?? ''));
            $loc       = $this->resourceLoc($base, $book);

            $xw->startElement('url');
            $xw->writeElement('loc', $loc);
            $xw->writeElement('lastmod', $modified);
            $xw->startElementNs('rs', 'md', null);
            $xw->writeAttribute('type', $this->resourceType());
            $xw->endElement();
            $xw->endElement(); // url
        }

        $xw->endElement(); // urlset
        $xw->endDocument();

        return (string) $xw->outputMemory();
    }

    /**
     * @param array<int, array<string, mixed>> $books
     */
    private function buildChangeList(
        string $base,
        array $books,
        string $from,
        ?string $sinceParam,
        int $page,
        bool $indexed
    ): string {
        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->setIndent(true);
        $xw->setIndentString('  ');
        $xw->startDocument('1.0', 'UTF-8');

        $xw->startElementNs(null, 'urlset', self::SM_NS);
        $xw->writeAttribute('xmlns:rs', self::RS_NS);

        $xw->startElementNs('rs', 'md', null);
        $xw->writeAttribute('capability', 'changelist');
        $xw->writeAttribute('at', gmdate('c'));
        $xw->writeAttribute('from', $from);
        $xw->endElement();

        $listUrl    = $base . '/resync/changelist.xml';
        $sinceQuery = $sinceParam !== null ? 'from=' . rawurlencode($sinceParam) : '';

        // rs:ln rel="self" — canonical URL of this document (part- and since-aware)
        $selfQuery = [];
        if ($indexed) { $selfQuery[] = 'page=' . $page; }
        if ($sinceQuery !== '') { $selfQuery[] = $sinceQuery; }
        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'self');
        $xw->writeAttribute('href', $listUrl . ($selfQuery !== [] ? '?' . implode('&', $selfQuery) : ''));
        $xw->endElement();

        $xw->startElementNs('rs', 'ln', null);
        $xw->writeAttribute('rel', 'up');
        $xw->writeAttribute('href', $base . '/resync/capabilitylist.xml');
        $xw->endElement();

        if ($indexed) {
            // A part of a Change List points back at its index (§12.2).
            $xw->startElementNs('rs', 'ln', null);
            $xw->writeAttribute('rel', 'index');
            $xw->writeAttribute('href', $listUrl . ($sinceQuery !== '' ? '?' . $sinceQuery : ''));
            $xw->endElement();
        }

        foreach ($books as $book) {
            // A book flagged as a request (desiderata) after it was published is
            // a WITHDRAWAL, not a disappearance: it stops being a holding, so
            // the change list owes its subscribers a 'deleted' entry. Staying
            // silent would leave a stale record in every remote catalogue
            // forever — the record simply never comes up again.
            //
            // deleted_at wins when both apply, because a soft-deleted row is
            // gone for a reason that has its own timestamp; a de-listed one is
            // dated by the update that flagged it.
            $delisted = !empty($book['is_delisted']);
            if ($book['deleted_at'] !== null || $delisted) {
                $when = (string) ($book['deleted_at'] ?? $book['updated_at'] ?? $book['created_at'] ?? '');
                $modified = $this->w3cDate($when);
                $change   = 'deleted';
            } else {
                $modified = $this->w3cDate((string) ($book['updated_at'] ?? $book['created_at'] ?? ''));
                $change   = ($book['is_new_entry'] ?? false) ? 'created' : 'updated';
            }

            $xw->startElement('url');
            $xw->writeElement('loc', $this->resourceLoc($base, $book));
            $xw->writeElement('lastmod', $modified);
            $xw->startElementNs('rs', 'md', null);
            $xw->writeAttribute('change', $change);
            $xw->writeAttribute('type', $this->resourceType());
            $xw->endElement();
            $xw->endElement(); // url
        }

        $xw->endElement(); // urlset
        $xw->endDocument();

        return (string) $xw->outputMemory();
    }

    // ─── DB helpers ───────────────────────────────────────────────────────────

    private function countBooks(): int
    {
        $res = $this->db->query(
            'SELECT COUNT(*) FROM libri
             WHERE deleted_at IS NULL
               AND ' . \App\Support\BookVisibility::catalogue($this->db)
        );
        if (!$res instanceof \mysqli_result) {
            return 0;
        }
        $row = $res->fetch_row();
        return (int) ($row[0] ?? 0);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchBooks(int $page = 1): array
    {
        $offset = max(0, $page - 1) * self::PAGE_SIZE;
        // A requested (desiderata) title is not a holding: keep it out of every list and change list.
        $stmt   = $this->db->prepare(
            'SELECT id, titolo, updated_at, created_at,
                    ' . $this->primaryAuthorSelect() . '
             FROM libri
             WHERE deleted_at IS NULL
               AND ' . \App\Support\BookVisibility::catalogue($this->db) . '
             ORDER BY id ASC
             LIMIT ? OFFSET ?'
        );
        if ($stmt === false) {
            return [];
        }
        $limit = self::PAGE_SIZE;
        $stmt->bind_param('ii', $limit, $offset);
        $stmt->execute();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * The change-list WHERE clause, shared by the page query and the summary.
     *
     * @param ?string $sinceLocal lower bound in local time ('Y-m-d H:i:s'), or null
     * @return array{0: string, 1: string, 2: list<string>} [condition, bind types, bind values]
     */
    private function changeListWhere(?string $sinceLocal): array
    {
        // The visibility predicate is applied PER ARM, never over the whole
        // WHERE. ANDing it across everything also silenced the tombstone arm, so
        // a wanted title that was later soft-deleted produced no deletion event
        // on any path — ResourceSync was then strictly worse than OAI-PMH, which
        // at least still reports its own tombstones.
        $visible  = \App\Support\BookVisibility::catalogue($this->db);
        $delisted = \App\Support\BookVisibility::delisted($this->db);
        // A de-listing is only owed to a harvester that was GIVEN the record.
        // is_desiderata = 1 is reached both by withdrawing a catalogued book
        // and by creating a request that was never published, and the flag
        // keeps no memory of which — so the arm announced removals for wishes
        // nobody ever received. Paired with the de-listing arms below, never
        // with the live one.
        $everCatalogued = \App\Support\BookVisibility::everCatalogued($this->db);
        // The soft-delete tombstones owe the same courtesy, with one case to
        // exclude and only one: a row that is a request AND never reached the
        // catalogue. Soft-deleting such a row used to emit change="deleted" for
        // a record no harvester was ever given — a false sync event that also
        // leaked the request's id and timestamps.
        //
        // Written as "not (request and never catalogued)" rather than simply
        // appending $everCatalogued, which would be wrong twice over: on an
        // installation without the plugin everCatalogued() is 0=1 and every
        // soft-delete tombstone would vanish, and an ordinary holding created
        // before catalogued_at was stamped on every insert would stop being
        // announced as deleted. With the column absent, delisted() is 0=1 and
        // this whole guard is inert.
        $publishedOnce = 'NOT (' . $delisted . ' AND NOT (' . $everCatalogued . '))';

        if ($sinceLocal !== null) {
            // FIX F078: bound tombstone exposure on `?from=` queries.
            // - Live rows: deleted_at IS NULL AND updated_at >= ?  (soft-delete consistency)
            // - De-listings: a still-present row now flagged as a request. It is
            //   reported as a deletion, dated by updated_at, and bounded by the
            //   same 90-day window as the tombstones so a ?from=1970-01-01 sweep
            //   cannot pull the whole de-listing history out of the catalogue.
            // - Tombstones: deleted_at IS NOT NULL AND deleted_at >= ?
            //   AND deleted_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
            //   This caps the tombstone window at 90 days regardless of how far back
            //   the harvester asks (?from=1970-01-01 no longer leaks every soft-deleted
            //   id/timestamp ever recorded).
            // The first two arms are mutually exclusive by construction (one
            // wants is_desiderata = 0, the other = 1), so no id can be reported
            // as both live and withdrawn in one response.
            $where = '((deleted_at IS NULL AND updated_at >= ? AND ' . $visible . ')
                    OR (deleted_at IS NULL AND ' . $delisted . ' AND ' . $everCatalogued . ' AND updated_at >= ?
                        AND updated_at >= DATE_SUB(NOW(), INTERVAL 90 DAY))
                    OR (deleted_at IS NOT NULL AND deleted_at >= ? AND ' . $publishedOnce . '
                        AND deleted_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)))';
            return [$where, 'sss', [$sinceLocal, $sinceLocal, $sinceLocal]];
        }

        // Include recent tombstones (≤30 days) for ResourceSync — intentional exception to strict deleted_at IS NULL rule.
        // Recent de-listings ride the same 30-day window.
        $where = '((deleted_at IS NULL AND ' . $visible . ')
                    OR (deleted_at IS NULL AND ' . $delisted . ' AND ' . $everCatalogued . '
                        AND updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                    OR (deleted_at IS NOT NULL AND ' . $publishedOnce . ' AND deleted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)))';
        return [$where, '', []];
    }

    /**
     * Size of the change list and, for the unfiltered list, the earliest
     * boundary it reaches: the older of the oldest listed change and the
     * 30-day tombstone window.
     *
     * @return array{0: int, 1: ?string} [row count, earliest boundary in local time]
     */
    private function changedBooksSummary(?string $sinceLocal): array
    {
        [$where, $types, $values] = $this->changeListWhere($sinceLocal);
        // CI-SOFT-DELETE-EXEMPT: a change list reports deletions too; changeListWhere() admits a deleted row only inside the 30-day tombstone window.
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS n,
                    LEAST(COALESCE(MIN(COALESCE(deleted_at, updated_at, created_at)), DATE_SUB(NOW(), INTERVAL 30 DAY)),
                          DATE_SUB(NOW(), INTERVAL 30 DAY)) AS earliest
             FROM libri
             WHERE ' . $where
        );
        if ($stmt === false) {
            return [0, null];
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$values);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($row === null) {
            return [0, null];
        }
        return [(int) $row['n'], $row['earliest'] !== null ? (string) $row['earliest'] : null];
    }

    /**
     * One part of the change list, oldest change first (ResourceSync lists
     * changes in chronological order so a harvester can replay them).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchChangedBooks(?string $sinceLocal, int $page = 1): array
    {
        [$where, $types, $values] = $this->changeListWhere($sinceLocal);
        $delisted = \App\Support\BookVisibility::delisted($this->db);
        $newEntry = $sinceLocal !== null ? '(created_at >= ?)' : '0';

        // CI-SOFT-DELETE-EXEMPT: a change list reports deletions too; changeListWhere() admits a deleted row only inside the 30-day tombstone window.
        $stmt = $this->db->prepare(
            'SELECT id, titolo, updated_at, created_at, deleted_at,
                    ' . $this->primaryAuthorSelect() . ',
                    (' . $delisted . ') AS is_delisted,
                    ' . $newEntry . ' AS is_new_entry
             FROM libri
             WHERE ' . $where . '
             ORDER BY COALESCE(deleted_at, updated_at, created_at) ASC, id ASC
             LIMIT ? OFFSET ?'
        );
        if ($stmt === false) {
            return [];
        }
        $limit  = self::PAGE_SIZE;
        $offset = max(0, $page - 1) * self::PAGE_SIZE;
        $bindTypes  = ($sinceLocal !== null ? 's' : '') . $types . 'ii';
        $bindValues = array_merge($sinceLocal !== null ? [$sinceLocal] : [], $values, [$limit, $offset]);
        $stmt->bind_param($bindTypes, ...$bindValues);
        $stmt->execute();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * SELECT-list fragment yielding `autore_principale`, so resourceLoc() can
     * build the book's CANONICAL path. Without it book_path() fell back to the
     * 'autore' placeholder and every <loc> of a book with an author was a URL
     * the detail page answers with a 301.
     *
     * Mirrors the derivation of the page that issues that redirect
     * (FrontendController::buildBookDetailStatic(): ruolo = 'principale' only,
     * NOT co-authors — a book credited only to co-authors is canonical under
     * /autore/...). With several 'principale' rows both producers apply the
     * same explicit rule, shared with the catalogue author projection: first
     * in credit order (ordine_credito, NULL last), then lowest autore_id.
     * Changing it here without the page query brings the 301 back. Correlated on
     * `libri.id` because both callers read `FROM libri` without an alias.
     * Shared by fetchBooks() and fetchChangedBooks() so the resource list and
     * the change list can never disagree on a resource's <loc>.
     */
    private function primaryAuthorSelect(): string
    {
        return "(SELECT a.nome
                   FROM libri_autori la
                   JOIN autori a ON a.id = la.autore_id
                  WHERE la.libro_id = libri.id AND la.ruolo = 'principale'
                  ORDER BY COALESCE(la.ordine_credito, 2147483647), la.autore_id
                  LIMIT 1) AS autore_principale";
    }

    // ─── Utilities ────────────────────────────────────────────────────────────

    private function baseUrl(): string
    {
        return \App\Support\HtmlHelper::getBaseUrl();
    }

    /**
     * Resolve the canonical <loc> URL for a book.
     *
     * Prefers the BIBFRAME JSON-LD endpoint (richer linked-data view) only when
     * the bibframe-linked-data plugin is active, since that route is registered
     * exclusively by that plugin. Otherwise falls back to the always-available
     * core book detail URL, so ResourceSync documents never emit <loc> URLs that
     * 404 for harvesters when the optional plugin is not installed/active.
     *
     * The row must carry `autore_principale` (see primaryAuthorSelect()) so
     * the core URL is the canonical one the detail page serves without a 301.
     *
     * @param array<string, mixed> $book
     */
    private function resourceLoc(string $base, array $book): string
    {
        if ($this->bibframeActive()) {
            return $base . '/api/bibframe/book/' . (int) $book['id'];
        }
        // book_path() is host-relative and WITHOUT the base path; $base already
        // carries scheme+host+base path, so the concatenation is absolute.
        return $base . \book_path($book);
    }

    /** MIME type served by the URL returned from resourceLoc(). */
    private function resourceType(): string
    {
        return $this->bibframeActive() ? 'application/ld+json' : 'text/html';
    }

    /**
     * Whether the bibframe-linked-data plugin is installed and active.
     * Cached per request.
     */
    private function bibframeActive(): bool
    {
        if ($this->bibframeActiveCache !== null) {
            return $this->bibframeActiveCache;
        }

        $active = false;
        $stmt = $this->db->prepare(
            "SELECT id FROM plugins WHERE name = 'bibframe-linked-data' AND is_active = 1 LIMIT 1"
        );
        if ($stmt !== false) {
            $stmt->execute();
            $res = $stmt->get_result();
            $active = ($res instanceof \mysqli_result) && $res->num_rows > 0;
            $stmt->close();
        }

        return $this->bibframeActiveCache = $active;
    }

    private function w3cDate(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return gmdate('c');
        }
        $ts = strtotime($mysqlDatetime);
        if ($ts === false) {
            return gmdate('c');
        }
        return gmdate('c', $ts);
    }

    private function xmlResponse(ResponseInterface $response, string $xml): ResponseInterface
    {
        $response->getBody()->write($xml);
        return $response
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('X-Robots-Tag', 'noindex');
    }
}
