<?php
/**
 * API Book Scraper Plugin
 *
 * Plugin per lo scraping di dati libri tramite API esterna personalizzabile.
 * Supporta autenticazione API key e ha priorità più alta di Open Library.
 *
 * @author Pinakes Team
 * @version 1.0.0
 */

use App\Support\Hooks;

class ApiBookScraperPlugin
{
    private const PLUGIN_NAME = 'api-book-scraper';

    private ?\mysqli $db = null;
    /** @phpstan-ignore property.onlyWritten */
    private ?object $hookManager = null;
    private ?int $pluginId = null;

    // Default settings
    private string $apiEndpoint = '';
    private string $apiKey = '';
    private int $timeout = 10;
    private bool $enabled = false;

    /**
     * Costruttore del plugin
     */
    public function __construct(?\mysqli $db = null, ?object $hookManager = null)
    {
        $this->db = $db;
        $this->hookManager = $hookManager;

        // Auto-load plugin ID from database if not set
        // This handles the case when HookManager instantiates the plugin
        if ($this->db && !$this->pluginId) {
            $this->autoLoadPluginId();
        }
    }

    /**
     * Auto-load plugin ID from database by plugin name
     */
    private function autoLoadPluginId(): void
    {
        if (!$this->db) {
            return;
        }

        $stmt = $this->db->prepare("SELECT id FROM plugins WHERE name = ? AND is_active = 1 LIMIT 1");
        if (!$stmt) {
            \App\Support\SecureLogger::error('[ApiBookScraperPlugin] Failed to prepare statement for autoLoadPluginId: ' . $this->db->error);
            return;
        }

        $pluginName = self::PLUGIN_NAME;
        $stmt->bind_param('s', $pluginName);

        if (!$stmt->execute()) {
            \App\Support\SecureLogger::error('[ApiBookScraperPlugin] Failed to execute autoLoadPluginId query: ' . $stmt->error);
            $stmt->close();
            return;
        }

        $result = $stmt->get_result();
        if (!$result) {
            \App\Support\SecureLogger::error('[ApiBookScraperPlugin] Failed to get result in autoLoadPluginId: ' . $stmt->error);
            $stmt->close();
            return;
        }

        if ($row = $result->fetch_assoc()) {
            $this->pluginId = (int)$row['id'];
            $this->loadSettings();
        }

        $stmt->close();
    }

    /**
     * Set the plugin ID (called by PluginManager after installation)
     */
    public function setPluginId(int $pluginId): void
    {
        $this->pluginId = $pluginId;
        $this->loadSettings();
    }

    /**
     * Called when plugin is installed via PluginManager
     */
    public function onInstall(): void
    {
        \App\Support\SecureLogger::debug('[ApiBookScraper] Plugin installed');
        if ($this->pluginId) {
            $this->registerHooks();
        }
    }

    /**
     * Called when plugin is activated via PluginManager
     */
    public function onActivate(): void
    {
        $this->loadSettings();
        $this->registerHooks();
        \App\Support\SecureLogger::debug('[ApiBookScraper] Plugin activated');
    }

    /**
     * Called when plugin is deactivated
     */
    public function onDeactivate(): void
    {
        $this->deleteHooks();
        \App\Support\SecureLogger::debug('[ApiBookScraper] Plugin deactivated');
    }

    /**
     * Called when plugin is uninstalled
     */
    public function onUninstall(): void
    {
        $this->deleteHooks();
        // Opzionale: rimuovi anche le settings
        \App\Support\SecureLogger::debug('[ApiBookScraper] Plugin uninstalled');
    }

    /**
     * Register hooks in the database for persistence
     */
    private function registerHooks(): void
    {
        if ($this->db === null || $this->pluginId === null) {
            \App\Support\SecureLogger::warning('[ApiBookScraper] Cannot register hooks: missing DB or plugin ID');
            return;
        }

        // Se il plugin non è abilitato, non registrare gli hooks.
        //
        // DEBUG, not warning: a plugin that is present but not configured is the
        // normal state of every plugin the operator has not set up, and this path
        // is reached on a schedule. On one production install it produced 8.217 of
        // the 15.607 lines in app.log over eight months — more than half the file,
        // for a condition that is not a problem. A warning level that fires
        // continuously trains the reader to skip warnings, which is how the real
        // ones get missed. The genuinely abnormal case above (missing DB or plugin
        // ID) keeps its warning.
        //
        // That argument holds only while the plugin is DISABLED. Enabled with no
        // endpoint or key is a broken configuration the operator chose to turn on
        // and cannot see working — debug is off in production, so it must warn.
        //
        // Every "not usable" branch also removes the hooks an earlier enabled
        // state registered: otherwise disabling the plugin in its settings
        // left scrape.* live (validateIsbn kept widening the ISBN gate). The
        // single DELETE joins saveSettings()' open transaction, so a later
        // failure there still rolls it back; it is never wrapped in its own.
        if (!$this->enabled) {
            \App\Support\SecureLogger::debug('[ApiBookScraper] Plugin not enabled: hooks not registered');
            $this->deleteHooks();
            return;
        }
        if (empty($this->apiEndpoint) || empty($this->apiKey)) {
            \App\Support\SecureLogger::warning('[ApiBookScraper] Plugin enabled but API endpoint or key is missing: hooks not registered');
            $this->deleteHooks();
            return;
        }
        if (!self::isUsableEndpoint($this->apiEndpoint)) {
            \App\Support\SecureLogger::warning('[ApiBookScraper] Plugin enabled but the API endpoint is not a complete https:// URL: hooks not registered');
            $this->deleteHooks();
            return;
        }

        // Priority 2 = second highest (after Scraping Pro)
        // API Book Scraper often has high-res covers from retail sources
        $hooks = [
            ['scrape.sources', 'addApiSource', 2],
            ['scrape.fetch.custom', 'fetchFromApi', 2],
            ['scrape.isbn.validate', 'validateIsbn', 2],
        ];

        // The DELETE + N INSERTs must be atomic: a mid-loop failure must never
        // leave plugin_hooks with a partial subset of the hooks. saveSettings()
        // may already own an outer transaction, so detect it with a savepoint
        // probe and scope this work to a savepoint there; otherwise own a fresh
        // transaction. Nesting begin_transaction() would implicitly commit the
        // caller's transaction, so it must never be nested.
        $inTransaction = $this->hasActiveTransaction();
        $savepoint = 'pinakes_sp_' . bin2hex(random_bytes(6));
        if ($inTransaction) {
            $this->db->query('SAVEPOINT ' . $savepoint);
        } else {
            $this->db->begin_transaction();
        }

        try {
            // Delete existing hooks for this plugin
            $this->deleteHooks();

            foreach ($hooks as [$hookName, $method, $priority]) {
                $stmt = $this->db->prepare(
                    "INSERT INTO plugin_hooks (plugin_id, hook_name, callback_class, callback_method, priority, is_active, created_at)
                     VALUES (?, ?, ?, ?, ?, 1, NOW())"
                );

                if (!$stmt) {
                    throw new \RuntimeException('[ApiBookScraper] prepare() failed for hook ' . $hookName . ': ' . $this->db->error);
                }

                $className = __CLASS__;
                $stmt->bind_param('isssi', $this->pluginId, $hookName, $className, $method, $priority);

                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new \RuntimeException('[ApiBookScraper] hook insert failed for ' . $hookName . ': ' . $err);
                }

                $stmt->close();
            }

            if ($inTransaction) {
                $this->db->query('RELEASE SAVEPOINT ' . $savepoint);
            } else {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($inTransaction) {
                $this->db->query('ROLLBACK TO SAVEPOINT ' . $savepoint);
            } else {
                $this->db->rollback();
            }
            throw $e;
        }

        \App\Support\SecureLogger::debug('[ApiBookScraper] Hooks registered');
    }

    /**
     * Whether a transaction is already open on the connection. @@autocommit is
     * unreliable here — it stays 1 after begin_transaction() — so probe with a
     * savepoint instead: outside a transaction the SAVEPOINT is a no-op that
     * autocommit discards, so the following RELEASE cannot find it. Works under
     * both mysqli exception and silent error modes. Unique probe name per call
     * so it can never clobber a caller's own savepoint boundary.
     */
    private function hasActiveTransaction(): bool
    {
        if ($this->db === null) {
            return false;
        }
        $probe = 'pinakes_sp_' . bin2hex(random_bytes(6));
        try {
            if ($this->db->query('SAVEPOINT ' . $probe) === false) {
                return false;
            }
        } catch (\mysqli_sql_exception $e) {
            return false;
        }
        try {
            return $this->db->query('RELEASE SAVEPOINT ' . $probe) !== false;
        } catch (\mysqli_sql_exception $e) {
            return false;
        }
    }

    /**
     * Delete all hooks for this plugin
     */
    private function deleteHooks(): void
    {
        if ($this->db === null || $this->pluginId === null) {
            return;
        }

        $stmt = $this->db->prepare("DELETE FROM plugin_hooks WHERE plugin_id = ?");
        if ($stmt === false) {
            throw new \RuntimeException('[ApiBookScraper] prepare() failed for hook delete: ' . $this->db->error);
        }
        $stmt->bind_param('i', $this->pluginId);
        $ok = $stmt->execute();
        $err = $stmt->error;
        $stmt->close();
        if (!$ok) {
            throw new \RuntimeException('[ApiBookScraper] hook delete failed: ' . $err);
        }
    }

    /**
     * Carica le impostazioni del plugin
     */
    private function loadSettings(): void
    {
        if (!$this->pluginId || !$this->db) {
            return;
        }

        $stmt = $this->db->prepare(
            "SELECT setting_key, setting_value FROM plugin_settings WHERE plugin_id = ?"
        );

        if (!$stmt) {
            return;
        }

        $stmt->bind_param('i', $this->pluginId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $key = $row['setting_key'];
            $value = $this->decryptIfNeeded($row['setting_value']);

            switch ($key) {
                case 'api_endpoint':
                    $this->apiEndpoint = $value;
                    break;
                case 'api_key':
                    $this->apiKey = $value;
                    break;
                case 'timeout':
                    $this->timeout = (int)$value;
                    break;
                case 'enabled':
                    $this->enabled = (bool)$value;
                    break;
            }
        }

        $stmt->close();
    }

    /**
     * The raw secret and the key PluginManager derives from it: values are
     * encrypted with the derived key (sha256 of the secret, as PluginManager
     * does, so the two read each other's values); values written by older
     * versions with the raw secret are still read.
     *
     * @return array{0:string,1:string}|null [derivedKey, rawKey]
     */
    private function encryptionKeys(): ?array
    {
        $raw = $_ENV['PLUGIN_ENCRYPTION_KEY']
            ?? (getenv('PLUGIN_ENCRYPTION_KEY') ?: null)
            ?? $_ENV['APP_KEY']
            ?? (getenv('APP_KEY') ?: null);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        return [hash('sha256', $raw, true), $raw];
    }

    /**
     * Decrypt a value written with the ENC: prefix. Fails closed: when it
     * cannot be decrypted (key rotated or missing) the result is '' and the
     * reason is logged, never the ciphertext, which would otherwise be sent
     * as the X-API-Key header and only surface as a remote HTTP 401.
     */
    private function decryptIfNeeded(string $value): string
    {
        if (strpos($value, 'ENC:') !== 0) {
            return $value;
        }

        $keys = $this->encryptionKeys();
        if ($keys === null) {
            \App\Support\SecureLogger::error('[ApiBookScraper] Encryption key missing (PLUGIN_ENCRYPTION_KEY/APP_KEY): the stored API key cannot be read.');
            return '';
        }

        $decoded = base64_decode(substr($value, 4), true);
        $ivLength = (int) openssl_cipher_iv_length('aes-256-gcm');
        if ($decoded === false || strlen($decoded) <= $ivLength + 16) {
            \App\Support\SecureLogger::error('[ApiBookScraper] Stored API key is not a valid encrypted payload.');
            return '';
        }

        $iv = substr($decoded, 0, $ivLength);
        $tag = substr($decoded, $ivLength, 16);
        $ciphertext = substr($decoded, $ivLength + 16);

        foreach ($keys as $key) {
            $decrypted = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($decrypted !== false) {
                return $decrypted;
            }
        }

        \App\Support\SecureLogger::error('[ApiBookScraper] Stored API key could not be decrypted (encryption key changed?): enter it again in the plugin settings.');
        return '';
    }

    /**
     * Aggiunge API personalizzata alle sorgenti di scraping
     */
    public function addApiSource(array $sources, string $isbn): array
    {
        if (!$this->enabled || empty($this->apiEndpoint)) {
            return $sources;
        }

        // Aggiunge la sorgente in testa all'array (priorità massima)
        array_unshift($sources, [
            'name' => 'Custom API',
            'endpoint' => $this->apiEndpoint,
            'priority' => 3,
            'enabled' => true
        ]);

        return $sources;
    }

    /**
     * Validazione ISBN personalizzata (opzionale)
     */
    public function validateIsbn(bool $isValid, string $isbn): bool
    {
        // The hook row can outlive the enabled state (installs disabled before
        // registerHooks() learned to delete it), so check usability here too:
        // an unusable API must never widen the core ISBN gate.
        if (!$this->isUsable()) {
            return $isValid;
        }
        // The API also answers music barcodes: a checksum-valid UPC-A/EAN-13
        // reaches it. Anything else keeps the core ISBN verdict.
        return $isValid || self::checksumBarcode($isbn) !== null;
    }

    /** Enabled, with an endpoint and key the API can actually be called with. */
    private function isUsable(): bool
    {
        return $this->enabled
            && !empty($this->apiEndpoint)
            && !empty($this->apiKey)
            && self::isUsableEndpoint($this->apiEndpoint);
    }

    /** The digits of a checksum-valid 12/13-digit barcode, otherwise null. */
    private static function checksumBarcode(string $input): ?string
    {
        $digits = preg_replace('/[-\s]/', '', trim($input)) ?? '';
        if (!ctype_digit($digits) || !in_array(strlen($digits), [12, 13], true)) {
            return null;
        }
        $sum = 0;
        for ($i = strlen($digits) - 2, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight) {
            $sum += (int) $digits[$i] * $weight;
        }
        return (10 - $sum % 10) % 10 === (int) substr($digits, -1) ? $digits : null;
    }

    /** @return array{isbn10?: string, isbn13?: string} */
    private static function providerIsbnVariants(array $data): array
    {
        foreach (['isbn13', 'isbn_13', 'isbn10', 'isbn_10'] as $field) {
            $value = $data[$field] ?? null;
            if (is_string($value) || is_int($value)) {
                $variants = \App\Support\IsbnFormatter::bookVariants((string) $value);
                if ($variants !== []) {
                    return $variants;
                }
            }
        }
        return [];
    }

    /**
     * Fetch dati libro da API personalizzata
     *
     * Uses intelligent merging to combine data from custom API with existing data
     * from other sources, filling empty fields without overwriting existing data.
     *
     * @param mixed $existing Previous accumulated result from other plugins
     * @param array $sources List of available sources
     * @param string $isbn ISBN to search for
     * @return array|null Merged book data or previous result if no new data
     */
    public function fetchFromApi($existing, array $sources, string $isbn): ?array
    {
        if (!$this->enabled || empty($this->apiEndpoint) || empty($this->apiKey)) {
            return $existing; // Pass through existing data unchanged
        }

        try {
            $bookData = $this->callApi(self::checksumBarcode($isbn) ?? $isbn);

            if ($bookData) {
                $this->log('info', "Dati recuperati per ISBN: $isbn", ['isbn' => $isbn]);

                // Use BookDataMerger if available, otherwise simple merge
                if (class_exists('\\App\\Support\\BookDataMerger')) {
                    return \App\Support\BookDataMerger::merge($existing, $bookData, 'api-book-scraper');
                }

                // Fallback: simple merge for empty fields only
                if ($existing === null) {
                    return $bookData;
                }

                // Fill empty fields in existing data with API data
                // FIX F027: restore null handling (matches comment intent "fill empty fields")
                // Use array_key_exists so === null branch remains meaningful for PHPStan
                foreach ($bookData as $key => $value) {
                    if (!array_key_exists($key, $existing) || $existing[$key] === '' || $existing[$key] === null) {
                        $existing[$key] = $value;
                    }
                }
                return $existing;
            }

            return $existing; // Pass through existing data unchanged

        } catch (\Throwable $e) {
            $this->log('error', "Errore scraping ISBN $isbn: " . $e->getMessage(), [
                'isbn' => $isbn,
                'error' => $e->getMessage()
            ]);

            Hooks::do('scrape.error', [$e, $isbn, 'custom-api']);
            return $existing; // Pass through existing data unchanged
        }
    }

    /**
     * Effettua la chiamata all'API esterna
     */
    private function callApi(string $isbn): ?array
    {
        if (rtrim($this->apiEndpoint, '/') === \App\Support\DbcCatalogue::ENDPOINT) {
            $record = \App\Support\DbcCatalogue::lookup($isbn, $this->apiKey, $this->timeout);
            return $record === null ? null : $this->mapApiResponse($record, $isbn);
        }

        // Costruisce URL con ISBN
        $url = rtrim($this->apiEndpoint, '/');

        if (strpos($url, '{isbn}') !== false) {
            $url = str_replace('{isbn}', urlencode($isbn), $url);
        } else {
            $separator = strpos($url, '?') !== false ? '&' : '?';
            $url .= $separator . 'isbn=' . urlencode($isbn);
        }

        // An install upgraded with an http:// endpoint still has its hooks in
        // the database: say why the lookup is refused instead of letting it
        // surface as a generic transport failure.
        if (!self::isUsableEndpoint($this->apiEndpoint)) {
            throw new \Exception('Endpoint non HTTPS: la chiave API non viene inviata in chiaro, imposta un indirizzo https://');
        }

        // Chiamata HTTP tramite helper centralizzato (Guzzle). https_only also
        // pins every redirect hop to https: a 30x must not downgrade the scheme
        // and carry X-API-Key over cleartext.
        $res = \App\Support\HttpClient::get($url, [
            'X-API-Key' => $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'Pinakes-API-Scraper/1.0',
        ], [
            'timeout' => $this->timeout,
            'max_redirects' => 3,
            'verify' => true,
            'https_only' => true,
        ]);

        $response = $res['body'];
        $httpCode = $res['status'];

        if (!$res['ok']) {
            // Transport failure (DNS / connection / TLS / timeout). The
            // underlying detail is logged by HttpClient via SecureLogger; the
            // request goes through Guzzle now, so the old "cURL" label was
            // both stale and uninformative.
            throw new \Exception('Richiesta HTTP fallita (timeout o errore di rete)');
        }

        return $this->readApiResponse((int) $httpCode, (string) $response, $isbn);
    }

    /** The book in an answer of the API; null when the API does not know the code. */
    private function readApiResponse(int $httpCode, string $response, string $isbn): ?array
    {
        // "Not found" is an answer, not a failure: the other sources go on.
        if ($httpCode === 404) {
            $this->log('warning', "ISBN non trovato: $isbn", ['isbn' => $isbn]);
            return null;
        }

        if ($httpCode !== 200) {
            throw new \Exception("HTTP $httpCode: Errore chiamata API");
        }

        if (empty($response)) {
            throw new \Exception("Risposta API vuota");
        }

        $jsonData = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception("Errore parsing JSON: " . json_last_error_msg());
        }

        // Decoded, a list is an array too: only the text tells [] from {}.
        if (!is_array($jsonData) || !str_starts_with(ltrim($response), '{')) {
            throw new \Exception('Risposta API non valida: atteso un oggetto JSON');
        }

        return $this->mapApiResponse($jsonData, $isbn);
    }

    /**
     * Mappa la risposta API al formato standard Pinakes
     */
    private function mapApiResponse(array $apiData, string $isbn): ?array
    {
        if (isset($apiData['error']) || (isset($apiData['success']) && !$apiData['success'])) {
            return null;
        }

        $data = $apiData['data'] ?? $apiData;

        // A lookup can be an ISBN-10, an ISBN-13 or a music barcode. Never
        // copy the raw input into isbn13/EAN: an ISBN-10 needs conversion,
        // and UPC/EANs without a Bookland prefix are not book identifiers.
        if (!is_array($data)) {
            return null;
        }
        $variants = self::providerIsbnVariants($data) ?: \App\Support\IsbnFormatter::bookVariants($isbn);
        $providerEan = $data['ean'] ?? null;
        $barcode = is_string($providerEan) || is_int($providerEan) ? self::checksumBarcode((string) $providerEan) : null;

        $mappedData = [
            'title' => $data['title'] ?? $data['titolo'] ?? null,
            'subtitle' => $data['subtitle'] ?? $data['sottotitolo'] ?? null,
            'authors' => $this->parseAuthors($data),
            'publisher' => $data['publisher'] ?? $data['editore'] ?? null,
            'publish_date' => $data['publish_date'] ?? $data['data_pubblicazione'] ?? null,
            'isbn13' => $variants['isbn13'] ?? null,
            'isbn10' => $variants['isbn10'] ?? null,
            'ean' => $barcode ?? $variants['isbn13'] ?? self::checksumBarcode($isbn),
            'pages' => $data['pages'] ?? $data['numero_pagine'] ?? null,
            // No language from the API means unknown, not Italian.
            'language' => $this->languageName($data['language'] ?? $data['lingua'] ?? null),
            'description' => $data['description'] ?? $data['descrizione'] ?? null,
            'cover_url' => $data['cover_url'] ?? $data['copertina_url'] ?? $data['image'] ?? null,
            'series' => $data['series'] ?? $data['collana'] ?? null,
            // The volume number says nothing without its series.
            'numero_serie' => (string) self::text($data['series'] ?? $data['collana'] ?? null) === '' ? null : self::text($data['series_number'] ?? $data['numero_serie'] ?? null),
            'format' => $data['format'] ?? $data['formato'] ?? null,
            'tipo_media' => $data['tipo_media'] ?? null,
            'price' => $data['price'] ?? $data['prezzo'] ?? null,
            'weight' => $data['weight'] ?? $data['peso'] ?? null,
            'dimensions' => $data['dimensions'] ?? $data['dimensioni'] ?? null,
            'genres' => $data['genres'] ?? $data['generi'] ?? [],
            'specialist' => is_array($data['specialist'] ?? null) ? $data['specialist'] : [],
            'subjects' => $data['subjects'] ?? $data['argomenti'] ?? [],
            'author_bio' => $data['author_bio'] ?? $data['biografia_autore'] ?? $data['bio'] ?? null,
            'year' => $data['year'] ?? $data['anno_pubblicazione'] ?? $data['anno'] ?? null,
            'edition' => self::text($data['edition'] ?? $data['edizione'] ?? null),
            'place' => self::text($data['place'] ?? $data['luogo_pubblicazione'] ?? $data['luogo'] ?? null),
            'editor' => $data['editor'] ?? $data['editors'] ?? $data['curatore'] ?? $data['curatori'] ?? null,
            'translator' => self::firstName($data['translator'] ?? $data['traduttore'] ?? null),
            'illustrator' => self::firstName($data['illustrator'] ?? $data['illustratore'] ?? null),
        ];
        // The book form reads `image` and `pubDate`; the API's own names are kept
        // for anything already relying on them.
        $mappedData['image'] = $mappedData['cover_url'];
        $mappedData['pubDate'] = $mappedData['publish_date'];

        $mappedData = array_filter($mappedData, function($value) {
            return $value !== null && $value !== '' && $value !== [];
        });

        return !empty($mappedData) ? $mappedData : null;
    }

    /** A text field as a string: "2" from an edition sent as the number 2. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : null;
    }

    /** The form takes one translator and one illustrator: the first name of a list. */
    private static function firstName(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = array_values(array_filter($value, static fn($n): bool => is_string($n) && trim($n) !== ''))[0] ?? null;
        }
        return is_string($value) ? trim($value) : null;
    }

    /**
     * Parse autori dalla risposta API
     */
    private function parseAuthors(array $data): array
    {
        // One name or a list of them; each name alone or in an object. Names come out,
        // as from the other sources: the merger compares them with theirs.
        foreach (['authors', 'author', 'autori', 'autore'] as $key) {
            $value = $data[$key] ?? null;
            $authors = [];
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $author) {
                $name = is_array($author) ? ($author['name'] ?? $author['nome'] ?? null) : $author;
                if (is_string($name) && trim($name) !== '') {
                    $authors[] = trim($name);
                }
            }
            if ($authors !== []) {
                return $authors;
            }
        }

        return [];
    }

    /**
     * Log eventi plugin
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if (!$this->pluginId || !$this->db) {
            \App\Support\SecureLogger::debug("[ApiBookScraper] $level: $message");
            return;
        }

        $contextJson = json_encode($context);

        $stmt = $this->db->prepare(
            "INSERT INTO plugin_logs (plugin_id, level, message, context, created_at)
             VALUES (?, ?, ?, ?, NOW())"
        );

        if ($stmt) {
            $stmt->bind_param('isss', $this->pluginId, $level, $message, $contextJson);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Whether an endpoint can actually be called.
     *
     * callApi() either substitutes {isbn} or appends ?isbn=, so the URL that
     * gets validated is the one the placeholder will turn into. Only https:
     * every request carries the API key in X-API-Key, which must never travel
     * in cleartext — the README has always promised TLS for this plugin.
     */
    private static function isUsableEndpoint(string $endpoint): bool
    {
        $probe = str_replace('{isbn}', '9780000000000', $endpoint);
        if (filter_var($probe, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($probe, PHP_URL_SCHEME));
        return $scheme === 'https' && (string) parse_url($probe, PHP_URL_HOST) !== '';
    }

    /**
     * Persist plugin settings and re-register hooks accordingly.
     *
     * Rejects enabling the plugin without both a usable endpoint and an effective API key
     * (submitted or previously stored), since registerHooks() would otherwise silently register
     * nothing. Settings replace + hook re-registration run in one transaction, rolled back on any
     * failure so the DB is never left with settings saved but scrape.* hooks missing.
     *
     * @throws \InvalidArgumentException if enabling is requested without a usable endpoint/key
     * @throws \RuntimeException on a database failure (transaction is rolled back first)
     */
    public function saveSettings(array $settings): bool
    {
        if (!$this->pluginId || !$this->db) {
            return false;
        }

        // InvalidArgumentException, not RuntimeException: callers must be able
        // to tell "this input cannot be saved" from a database failure further
        // down, which throws RuntimeException. Its message is the translated
        // reason, meant to be shown as is — the settings page and the plugins
        // list modal both display it, so neither has to guess which rule failed.
        //
        // Reject enabling the plugin with no effective API key. The view's HTML
        // `required` attribute does not protect a hand-built POST: without a key
        // saveSettings would "succeed" while registerHooks() silently registers
        // nothing (its own guard requires a key). An empty submitted key keeps
        // the stored one, so only reject when neither exists.
        $enabledRequested = array_key_exists('enabled', $settings)
            ? (bool) $settings['enabled']
            : $this->enabled;
        $submittedKey = array_key_exists('api_key', $settings)
            ? trim((string) $settings['api_key'])
            : '';
        $effectiveKey = $submittedKey !== '' ? $submittedKey : $this->apiKey;
        if ($enabledRequested && $effectiveKey === '') {
            throw new \InvalidArgumentException(__('Per attivare il plugin servono sia l\'URL dell\'endpoint sia la chiave API.'));
        }
        // Same for the endpoint: registerHooks() needs both, so enabling without
        // one would save successfully and then register nothing.
        $submittedEndpoint = array_key_exists('api_endpoint', $settings)
            ? trim((string) $settings['api_endpoint'])
            : $this->apiEndpoint;
        if ($enabledRequested && $submittedEndpoint === '') {
            throw new \InvalidArgumentException(__('Per attivare il plugin servono sia l\'URL dell\'endpoint sia la chiave API.'));
        }
        // Both settings forms submit the existing endpoint even when disabling.
        // Keep a legacy HTTP value only while disabled and unchanged; enabling
        // or supplying a different non-empty endpoint still requires HTTPS.
        $endpointChanged = $submittedEndpoint !== $this->apiEndpoint;
        if ($submittedEndpoint !== '' && ($endpointChanged || $enabledRequested) && !self::isUsableEndpoint($submittedEndpoint)) {
            throw new \InvalidArgumentException(__('L\'URL dell\'endpoint deve essere un indirizzo https:// completo.'));
        }

        // Wrap the settings replacement AND the hook re-registration in one
        // transaction: if registerHooks() fails after deleteHooks() has run,
        // the whole change must roll back so we never leave the scrape.* hooks
        // missing while reporting success (which would silently stop scraping).
        $this->db->begin_transaction();
        try {
            foreach ($settings as $key => $value) {
                $shouldEncrypt = ($key === 'api_key');
                $finalValue = $shouldEncrypt ? $this->encryptValue($value) : $value;

                // Delete existing
                $deleteStmt = $this->db->prepare(
                    "DELETE FROM plugin_settings WHERE plugin_id = ? AND setting_key = ?"
                );
                if ($deleteStmt === false) {
                    throw new \RuntimeException('[ApiBookScraper] prepare() failed for setting delete ' . $key . ': ' . $this->db->error);
                }
                $deleteStmt->bind_param('is', $this->pluginId, $key);
                $ok = $deleteStmt->execute();
                $err = $deleteStmt->error;
                $deleteStmt->close();
                if (!$ok) {
                    throw new \RuntimeException('[ApiBookScraper] setting delete failed for ' . $key . ': ' . $err);
                }

                // Insert new
                $insertStmt = $this->db->prepare(
                    "INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload)
                     VALUES (?, ?, ?, 1)"
                );
                if ($insertStmt === false) {
                    throw new \RuntimeException('[ApiBookScraper] prepare() failed for setting insert ' . $key . ': ' . $this->db->error);
                }
                $insertStmt->bind_param('iss', $this->pluginId, $key, $finalValue);
                $ok = $insertStmt->execute();
                $err = $insertStmt->error;
                $insertStmt->close();
                if (!$ok) {
                    throw new \RuntimeException('[ApiBookScraper] setting insert failed for ' . $key . ': ' . $err);
                }
            }

            $this->loadSettings();
            // Re-register hooks con nuove impostazioni (throws on any failure)
            $this->registerHooks();

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            // The rollback reverts the DB, but the in-memory properties were
            // already repopulated by loadSettings() from the (uncommitted)
            // transaction. Reload from the now-restored persisted state so the
            // instance/UI never reflect unpersisted values after the failure.
            $this->loadSettings();
            \App\Support\SecureLogger::error('[ApiBookScraper] saveSettings failed, rolled back: ' . $e->getMessage());
            throw $e;
        }

        return true;
    }

    /**
     * Encrypt value with AES-256-GCM
     */
    private function encryptValue(string $value): string
    {
        $keys = $this->encryptionKeys();
        if ($keys === null) {
            return $value;
        }
        $key = $keys[0];

        $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length('aes-256-gcm'));
        $tag = '';

        $encrypted = openssl_encrypt(
            $value,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($encrypted === false) {
            return $value;
        }

        // Combina IV + tag + ciphertext e codifica in base64
        $combined = $iv . $tag . $encrypted;
        return 'ENC:' . base64_encode($combined);
    }

    /**
     * The catalogue's language name for an ISO code ("it" → "Italiano"); a
     * value that is already a name is kept; missing stays null.
     */
    private function languageName(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return \App\Support\LanguageCodes::nameFor($value) ?? trim($value);
    }

    /**
     * Ottiene le impostazioni correnti (per la UI)
     */
    public function getSettings(): array
    {
        return [
            'api_endpoint' => $this->apiEndpoint,
            'api_key' => $this->apiKey ? '••••••••' : '',
            'timeout' => $this->timeout,
            'enabled' => $this->enabled
        ];
    }

    /**
     * Whether this plugin has a dedicated settings page
     */
    public function hasSettingsPage(): bool
    {
        return true;
    }

    /**
     * Get the path to the settings view file
     */
    public function getSettingsViewPath(): string
    {
        return __DIR__ . '/views/settings.php';
    }
}
