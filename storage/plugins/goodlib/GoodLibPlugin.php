<?php
declare(strict_types=1);

/**
 * GoodLib Plugin — External Sources
 *
 * Adds clickable badges to book detail pages for searching books
 * on the Internet Archive, Z-Library, and Project Gutenberg.
 *
 * Inspired by the GoodLib browser extension.
 *
 * @package Pinakes\Plugins\GoodLib
 * @version 1.0.1
 */
class GoodLibPlugin
{
    private ?\mysqli $db = null;
    private ?object $hookManager = null;
    private int $pluginId = 0;
    /** @var array{archive_enabled: bool, zlib_enabled: bool, gutenberg_enabled: bool, show_frontend: bool, show_admin: bool, archive_domain: string, zlib_domain: string, gutenberg_domain: string}|null */
    private ?array $settingsCache = null;

    /** @var array<string, array{icon: string, url_pattern: string, default_domain: string, mirrors: list<string>}> */
    private const SOURCES = [
        'archive' => [
            'icon' => 'fas fa-book-open',
            'url_pattern' => 'https://%s/search?query=%s',
            'default_domain' => 'archive.org',
            'mirrors' => ['archive.org'],
        ],
        'zlib' => [
            'icon' => 'fas fa-search',
            'url_pattern' => 'https://%s/s/%s',
            'default_domain' => '1lib.sk',
            'mirrors' => ['1lib.sk', 'z-lib.gl', 'z-lib.fm', 'z-library.ec', 'zliba.ru'],
        ],
        'gutenberg' => [
            'icon' => 'fas fa-feather-alt',
            'url_pattern' => 'https://%s/ebooks/search/?query=%s',
            'default_domain' => 'www.gutenberg.org',
            'mirrors' => ['www.gutenberg.org'],
        ],
    ];

    /**
     * Domains that were once a default and no longer serve the source. A
     * stored value equal to one of them (written on activation, not chosen)
     * resolves to the replacement, so existing installs follow the move.
     *
     * @var array<string, array<string, string>>
     */
    public const RETIRED_DOMAINS = [
        'zlib_domain' => ['z-lib.gd' => '1lib.sk'],
    ];

    /**
     * The domain to use for a stored setting: the default when empty, the
     * replacement when it is a retired domain, the stored value otherwise.
     */
    public static function resolveDomain(string $domainKey, ?string $stored): string
    {
        $sourceKey = str_replace('_domain', '', $domainKey);
        $default = self::SOURCES[$sourceKey]['default_domain'] ?? '';
        $stored = strtolower(trim((string) $stored));
        if ($stored === '') {
            return $default;
        }
        return self::RETIRED_DOMAINS[$domainKey][$stored] ?? $stored;
    }

    public function __construct(?\mysqli $db = null, ?object $hookManager = null)
    {
        $this->db = $db;
        $this->hookManager = $hookManager;
    }

    public function setPluginId(int $pluginId): void
    {
        $this->pluginId = $pluginId;
        $this->ensureHooksRegistered();
    }

    /**
     * Register hooks only when none are present for this plugin (self-heal).
     * setPluginId() runs on EVERY request via PluginManager::instantiatePlugin,
     * so the previous unconditional registerHooks() re-upserted every hook row
     * on every page view. One cheap COUNT replaces those writes; onActivate()
     * still forces a full re-sync.
     */
    private function ensureHooksRegistered(): void
    {
        if (!$this->db || $this->pluginId === 0) {
            return;
        }

        $stmt = $this->db->prepare("SELECT COUNT(*) AS total FROM plugin_hooks WHERE plugin_id = ?");
        if ($stmt === false) {
            \App\Support\SecureLogger::error('[GoodLib] Hook self-heal count prepare failed', [
                'db_error' => $this->db->error,
            ]);
            return;
        }

        $stmt->bind_param('i', $this->pluginId);
        if ($stmt->execute()) {
            $result = $stmt->get_result();
            if (!$result instanceof \mysqli_result) {
                \App\Support\SecureLogger::error('[GoodLib] Hook self-heal count get_result failed', [
                    'stmt_error' => $stmt->error,
                ]);
                $stmt->close();
                return;
            }
            $row = $result->fetch_assoc();
            if ((int)($row['total'] ?? 0) === 0) {
                // Self-heal path (runs on EVERY request): registerHooks() now
                // throws on a write failure, but a plugin_hooks glitch must not
                // break page bootstrap. Log and continue; onActivate() still
                // propagates so activation surfaces the error.
                try {
                    $this->registerHooks();
                } catch (\Throwable $e) {
                    \App\Support\SecureLogger::error('[GoodLib] Hook self-heal registerHooks failed', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        } else {
            \App\Support\SecureLogger::error('[GoodLib] Hook self-heal count execute failed', [
                'stmt_error' => $stmt->error,
            ]);
        }
        $stmt->close();
    }

    public function onActivate(): void
    {
        $this->registerHooks();

        // Defaults on first activation: Project Gutenberg only, and the links
        // only in the admin. Z-Library is a shadow library: linking it from a
        // public library site is the operator's explicit choice.
        // Only what is not there yet is written: an installation that has part
        // of its settings, or that comes from an older version, keeps them.
        $defaults = [
            'archive_enabled' => '0',
            'zlib_enabled' => '0',
            'gutenberg_enabled' => '1',
            'show_frontend' => '0',
            'show_admin' => '1',
            'zlib_domain' => self::SOURCES['zlib']['default_domain'],
        ];
        foreach ($defaults as $key => $value) {
            if (!$this->addMissingSetting($key, $value)) {
                \App\Support\SecureLogger::error('[GoodLib] Default setting not saved', ['key' => $key]);
            }
        }
    }

    /**
     * Write a default unless the key has a row, whether or not its value can be
     * read (a value encrypted with a lost key is still the operator's). One
     * statement: a choice saved from the settings panel at the same moment is
     * never written over. The defaults are not secrets, so they are stored as
     * they are; reading takes both plain and encrypted values.
     */
    private function addMissingSetting(string $key, string $value): bool
    {
        $this->settingsCache = null;
        if (!$this->db || $this->pluginId === 0) {
            return false;
        }
        try {
            $stmt = $this->db->prepare('
                INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at)
                VALUES (?, ?, ?, 1, NOW())
                ON DUPLICATE KEY UPDATE setting_key = plugin_settings.setting_key
            ');
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('iss', $this->pluginId, $key, $value);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function onDeactivate(): void
    {
        if (!$this->db || $this->pluginId === 0) {
            return;
        }
        $stmt = $this->db->prepare("DELETE FROM plugin_hooks WHERE plugin_id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $this->pluginId);
            $stmt->execute();
            $stmt->close();
        }
    }

    public function onInstall(): void
    {
        // No DB schema needed
    }

    public function onUninstall(): void
    {
        if (!$this->db || $this->pluginId === 0) {
            return;
        }
        $this->onDeactivate();
        $stmt = $this->db->prepare("DELETE FROM plugin_settings WHERE plugin_id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $this->pluginId);
            $stmt->execute();
            $stmt->close();
        }
    }

    // ─── Direct DB helpers for plugin_settings ──────────────────────────

    private function dbGetAllSettings(): array
    {
        if (!$this->db || $this->pluginId === 0) {
            return [];
        }

        // Use PluginManager to read settings (handles decryption transparently)
        if ($this->hookManager !== null) {
            try {
                $pm = new \App\Support\PluginManager($this->db, $this->hookManager);
                return $pm->getSettings($this->pluginId);
            } catch (\Throwable $e) {
                // Fall through to direct DB query
            }
        }

        // Fallback: direct DB query (unencrypted values only)
        $stmt = $this->db->prepare("SELECT setting_key, setting_value FROM plugin_settings WHERE plugin_id = ?");
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $this->pluginId);
        $stmt->execute();
        $result = $stmt->get_result();
        $settings = [];
        while ($row = $result->fetch_assoc()) {
            $val = (string) $row['setting_value'];
            // Skip encrypted values we can't decrypt without PluginManager
            if (str_starts_with($val, 'ENC:')) {
                continue;
            }
            $settings[(string) $row['setting_key']] = $val;
        }
        $stmt->close();
        return $settings;
    }

    private function dbSetSetting(string $key, string $value): bool
    {
        $this->settingsCache = null;
        if (!$this->db || $this->pluginId === 0) {
            return false;
        }

        if ($this->hookManager !== null) {
            try {
                $pm = new \App\Support\PluginManager($this->db, $this->hookManager);
                return $pm->setSetting($this->pluginId, $key, $value, true);
            } catch (\Throwable $e) {
                // Fall back to direct DB write
            }
        }

        $stmt = $this->db->prepare("
            INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at)
            VALUES (?, ?, ?, 1, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('iss', $this->pluginId, $key, $value);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    private static function normalizeDomain(string $value, string $defaultDomain): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return $defaultDomain;
        }

        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://' . $value;
        }

        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }

        $host = strtolower(trim((string) $parts['host']));
        if (
            $host === ''
            || !preg_match(
                '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/i',
                $host
            )
        ) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return $host . $port;
    }

    private static function sourceLabel(string $key): string
    {
        return match ($key) {
            'archive' => __("Internet Archive"),
            'zlib' => __("Z-Library"),
            'gutenberg' => __("Project Gutenberg"),
            default => $key,
        };
    }

    // ─── Hook registration ──────────────────────────────────────────────

    private function registerHooks(): void
    {
        if (!$this->db || $this->pluginId === 0) {
            return;
        }

        $hooks = [
            [
                'hook_name' => 'book.detail.digital_buttons',
                'callback_class' => 'GoodLibPlugin',
                'callback_method' => 'renderFrontendBadges',
                'priority' => 20,
                'is_active' => 1,
            ],
            [
                'hook_name' => 'book.admin.external_links',
                'callback_class' => 'GoodLibPlugin',
                'callback_method' => 'renderAdminBadges',
                'priority' => 10,
                'is_active' => 1,
            ],
        ];

        // Participate in a caller transaction without committing it. The
        // savepoint keeps this hook set atomic even if the caller catches the
        // propagated exception; otherwise this method owns the transaction.
        $ownsTransaction = !$this->hasActiveTransaction();
        $savepoint = 'pinakes_goodlib_hooks_' . $this->pluginId . '_' . bin2hex(random_bytes(6));
        if ($ownsTransaction) {
            if (!$this->db->begin_transaction()) {
                throw new \RuntimeException('Unable to begin GoodLib hook transaction');
            }
        } elseif (!$this->db->query("SAVEPOINT {$savepoint}")) {
            throw new \RuntimeException('Unable to create GoodLib hook savepoint');
        }
        try {
            foreach ($hooks as $hook) {
                $stmt = $this->db->prepare("
                    INSERT INTO plugin_hooks
                    (plugin_id, hook_name, callback_class, callback_method, priority, is_active)
                    VALUES (?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        priority  = VALUES(priority),
                        is_active = VALUES(is_active)
                ");
                if (!$stmt) {
                    throw new \RuntimeException("Hook upsert prepare failed for {$hook['hook_name']}: {$this->db->error}");
                }
                $stmt->bind_param(
                    "isssii",
                    $this->pluginId,
                    $hook['hook_name'],
                    $hook['callback_class'],
                    $hook['callback_method'],
                    $hook['priority'],
                    $hook['is_active']
                );
                if (!$stmt->execute()) {
                    $error = $stmt->error;
                    $stmt->close();
                    throw new \RuntimeException("Hook upsert failed for {$hook['hook_name']}: {$error}");
                }
                $stmt->close();
            }
            if ($ownsTransaction) {
                if (!$this->db->commit()) {
                    throw new \RuntimeException("Hook registration commit failed: {$this->db->error}");
                }
            } else {
                if (!$this->db->query("RELEASE SAVEPOINT {$savepoint}")) {
                    throw new \RuntimeException("Hook registration savepoint release failed: {$this->db->error}");
                }
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction) {
                $this->db->rollback();
            } else {
                $this->db->query("ROLLBACK TO SAVEPOINT {$savepoint}");
                $this->db->query("RELEASE SAVEPOINT {$savepoint}");
            }
            \App\Support\SecureLogger::error('[GoodLib] Hook registration failed, rolled back', [
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Detect both autocommit(false) and an explicit begin_transaction().
     * The latter leaves @@autocommit at 1, so a disposable savepoint probe is
     * required to avoid silently committing the caller's transaction.
     *
     * Contract: a caller that disables autocommit owns the resulting unit of
     * work and must eventually commit or roll it back. Core bootstrap keeps
     * autocommit enabled, so standalone self-heal still owns and commits its
     * transaction; committing an autocommit(false) session here would instead
     * violate deliberate caller transaction boundaries.
     */
    private function hasActiveTransaction(): bool
    {
        $db = $this->db;
        if ($db === null) {
            return false;
        }

        $result = $db->query('SELECT @@autocommit AS ac');
        if ($result instanceof \mysqli_result) {
            $row = $result->fetch_assoc();
            $result->free();
            if ((int)($row['ac'] ?? 1) === 0) {
                return true;
            }
        }

        $probe = 'pinakes_goodlib_probe_' . bin2hex(random_bytes(6));
        $probeCreated = false;
        try {
            if (!$db->query("SAVEPOINT {$probe}")) {
                return false;
            }
            $probeCreated = true;
            if (!$db->query("ROLLBACK TO SAVEPOINT {$probe}")) {
                return false;
            }
            return true;
        } catch (\mysqli_sql_exception) {
            return false;
        } finally {
            if ($probeCreated) {
                try {
                    $db->query("RELEASE SAVEPOINT {$probe}");
                } catch (\mysqli_sql_exception) {
                    // In autocommit mode SAVEPOINT may not persist. Cleanup was
                    // still attempted; there is no caller transaction to alter.
                }
            }
        }
    }

    // ─── Settings ───────────────────────────────────────────────────────

    /**
     * @return array{archive_enabled: bool, zlib_enabled: bool, gutenberg_enabled: bool, show_frontend: bool, show_admin: bool, archive_domain: string, zlib_domain: string, gutenberg_domain: string}
     */
    private function getSettings(): array
    {
        // Read once per request: the book page asks for them several times.
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }
        return $this->settingsCache = $this->loadSettings();
    }

    /**
     * @return array{archive_enabled: bool, zlib_enabled: bool, gutenberg_enabled: bool, show_frontend: bool, show_admin: bool, archive_domain: string, zlib_domain: string, gutenberg_domain: string}
     */
    private function loadSettings(): array
    {
        $defaults = [
            'archive_enabled' => false,
            'zlib_enabled' => false,
            'gutenberg_enabled' => true,
            'show_frontend' => false,
            'show_admin' => true,
            'archive_domain' => self::SOURCES['archive']['default_domain'],
            'zlib_domain' => self::SOURCES['zlib']['default_domain'],
            'gutenberg_domain' => self::SOURCES['gutenberg']['default_domain'],
        ];

        try {
            $all = $this->dbGetAllSettings();
        } catch (\Throwable $e) {
            return $defaults;
        }

        if (empty($all)) {
            return $defaults;
        }

        return [
            'archive_enabled' => ($all['archive_enabled'] ?? '0') === '1',
            'zlib_enabled' => ($all['zlib_enabled'] ?? '0') === '1',
            'gutenberg_enabled' => ($all['gutenberg_enabled'] ?? '1') === '1',
            'show_frontend' => ($all['show_frontend'] ?? '0') === '1',
            'show_admin' => ($all['show_admin'] ?? '1') === '1',
            'archive_domain' => self::SOURCES['archive']['default_domain'],
            'zlib_domain' => self::resolveDomain('zlib_domain', isset($all['zlib_domain']) ? (string) $all['zlib_domain'] : null),
            'gutenberg_domain' => self::SOURCES['gutenberg']['default_domain'],
        ];
    }

    /**
     * Get enabled sources with resolved URLs (domain from settings or default).
     *
     * @return array<string, array{label: string, icon: string, url: string}>
     */
    private function getEnabledSources(): array
    {
        $settings = $this->getSettings();
        $sources = [];

        foreach (self::SOURCES as $key => $source) {
            $settingKey = $key . '_enabled';
            if ($settings[$settingKey]) {
                $domainKey = $key . '_domain';
                $domain = $settings[$domainKey];

                $sources[$key] = [
                    'label' => self::sourceLabel($key),
                    'icon' => $source['icon'],
                    'url' => sprintf($source['url_pattern'], $domain, '%s'),
                ];
            }
        }

        return $sources;
    }

    // ─── Search query builder ───────────────────────────────────────────

    /**
     * Build search query from book data.
     *
     * @return array{query: string, isbn: string} query for title+author search, isbn for ISBN-based search
     */
    private function buildSearchQuery(array $bookData, string $context = 'frontend'): array
    {
        $title = trim((string) ($bookData['titolo'] ?? ''));

        $author = '';
        if ($context === 'admin') {
            $autori = $bookData['autori'] ?? [];
            if (is_array($autori) && !empty($autori)) {
                $author = trim((string) ($autori[0]['nome'] ?? ''));
            }
        } else {
            $author = trim((string) ($bookData['autore_principale'] ?? ''));
        }

        // ISBN for precise search on Z-Library
        // Use ?: (not ??) to fall back on empty string, not just null
        $isbn13 = trim((string) ($bookData['isbn13'] ?? ''));
        $isbn10 = trim((string) ($bookData['isbn10'] ?? ''));
        $isbn = $isbn13 !== '' ? $isbn13 : $isbn10;

        return [
            'query' => trim("$title $author"),
            'isbn' => $isbn,
        ];
    }

    // ─── Renderers ──────────────────────────────────────────────────────

    /**
     * Render badges for frontend book detail.
     * Called via do_action('book.detail.digital_buttons', $book)
     */
    public function renderFrontendBadges(array $book): void
    {
        $settings = $this->getSettings();
        if (!$settings['show_frontend']) {
            return;
        }

        $sources = $this->getEnabledSources();
        if (empty($sources)) {
            return;
        }

        $searchData = $this->buildSearchQuery($book, 'frontend');
        $query = $searchData['query'];
        $isbn = $searchData['isbn'];
        if ($query === '' && $isbn === '') {
            return;
        }

        require __DIR__ . '/views/badges.php';
    }

    /**
     * Render badges for admin book detail (scheda libro).
     * Called via do_action('book.admin.external_links', $libro)
     */
    public function renderAdminBadges(array $libro): void
    {
        $settings = $this->getSettings();
        if (!$settings['show_admin']) {
            return;
        }

        $sources = $this->getEnabledSources();
        if (empty($sources)) {
            return;
        }

        $searchData = $this->buildSearchQuery($libro, 'admin');
        $query = $searchData['query'];
        $isbn = $searchData['isbn'];
        if ($query === '' && $isbn === '') {
            return;
        }

        $context = 'admin';
        require __DIR__ . '/views/badges.php';
    }

    /**
     * Render settings HTML for the plugin admin page.
     */
    public function renderSettingsHtml(): string
    {
        $settings = $this->getSettings();
        ob_start();
        require __DIR__ . '/views/settings.php';
        return ob_get_clean() ?: '';
    }

    /**
     * Save settings from POST data.
     */
    public function saveSettings(array $data): bool
    {
        if (!$this->db || $this->pluginId === 0) {
            return false;
        }

        $allOk = true;

        // Boolean toggles
        $keys = ['archive_enabled', 'zlib_enabled', 'gutenberg_enabled', 'show_frontend', 'show_admin'];
        foreach ($keys as $key) {
            $value = isset($data[$key]) && $data[$key] === '1' ? '1' : '0';
            $allOk = $this->dbSetSetting($key, $value) && $allOk;
        }

        // Domain settings — allow presets and validated custom domains
        $domainKeys = ['zlib_domain'];
        foreach ($domainKeys as $domainKey) {
            if (isset($data[$domainKey])) {
                $sourceKey = str_replace('_domain', '', $domainKey);
                $defaultDomain = self::SOURCES[$sourceKey]['default_domain'] ?? '';
                $domain = self::normalizeDomain((string) $data[$domainKey], $defaultDomain);
                if ($domain !== null) {
                    $allOk = $this->dbSetSetting($domainKey, $domain) && $allOk;
                }
            }
        }

        return $allOk;
    }

    /**
     * Get available mirrors for use in views.
     *
     * @return array<string, list<string>>
     */
    public static function getMirrors(): array
    {
        return [
            'zlib' => self::SOURCES['zlib']['mirrors'],
        ];
    }
}
