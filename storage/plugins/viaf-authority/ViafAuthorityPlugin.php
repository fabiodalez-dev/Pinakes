<?php

declare(strict_types=1);

namespace App\Plugins\ViafAuthority;

use App\Support\ContentCache;
use App\Support\HookManager;
use App\Support\RateLimiter;
use App\Support\SecureLogger;
use mysqli;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * VIAF + ISNI Authority Control plugin for Pinakes v0.7.4.
 *
 * Endpoints:
 *   GET  /api/viaf/suggest?q=...          — proxies VIAF AutoSuggest (returns viaf_id + isni)
 *   GET  /api/viaf/author/{id}            — retrieves authority data for an author
 *   POST /api/viaf/author/{id}/set        — stores VIAF + ISNI for an author
 *   POST /api/viaf/author/{id}/isni/set   — stores ISNI only for an author
 *
 * VIAF AutoSuggest API: https://viaf.org/viaf/AutoSuggest?query=NAME
 * ISNI SRU API: https://isni.oclc.org/sru/?operation=searchRetrieve&query=pica.nw=NAME
 */
class ViafAuthorityPlugin
{
    /** @var array<string,string> table => idempotent ensure method */
    private const TABLE_ENSURERS = [
        'author_authority_alternates' => 'ensureAlternatesTable',
    ];

    private mysqli $db;
    /** @phpstan-ignore property.onlyWritten */
    private HookManager $hookManager;
    private ?int $pluginId = null;
    /** The Basic header requireAdminOrStaff() authenticated on this request, if any. */
    private ?string $verifiedBasicHeader = null;

    /** VIAF AutoSuggest base URL */
    private const VIAF_SUGGEST_URL = 'https://viaf.org/viaf/AutoSuggest?query=';

    /** Candidate rows scored per reconciliation query (independent of its limit). */
    private const RECONCILE_POOL = 50;

    /** HTTP timeout for external API requests (seconds) */
    private const API_TIMEOUT = 5;

    public function setPluginId(int $pluginId): void
    {
        $this->pluginId = $pluginId;
    }

    public function __construct(mysqli $db, HookManager $hookManager)
    {
        $this->db          = $db;
        $this->hookManager = $hookManager;
    }

    // ── Lifecycle ─────────────────────────────────────────────────────────────

    /**
     * @return array{created:list<string>, failed:list<string>}
     */
    /**
     * Tables this plugin's ensureSchema() always creates. Declared so
     * PluginManager's boot-time self-heal re-runs ensureSchema when any is
     * missing on an already-active plugin (a partial/aborted upgrade). One
     * cheap read-only probe; DDL only runs when a table is actually absent.
     *
     * @return list<string>
     */
    public function expectedTables(): array
    {
        return array_keys(self::TABLE_ENSURERS);
    }

    /**
     * Columns ensureSchemaColumns() adds to the core `autori` table. Declared
     * so the boot-time self-heal re-runs ensureSchema() when an upgrade left
     * any of them missing on an already-active plugin: every query of this
     * plugin selects them, and MYSQLI_REPORT_STRICT turns a missing one into
     * an exception.
     *
     * @return list<array{table:string, column:string}>
     */
    public function expectedColumns(): array
    {
        $out = [];
        foreach (['viaf_id', 'viaf_uri', 'isni_id', 'isni_uri', 'authority_source', 'authority_confidence'] as $column) {
            $out[] = ['table' => 'autori', 'column' => $column];
        }
        return $out;
    }

    public function ensureSchema(): array
    {
        $created = [];
        $failed  = [];

        try {
            $this->ensureSchemaColumns();
            $created[] = 'autori_authority_columns';
        } catch (\Throwable $e) {
            SecureLogger::error('[ViafAuthority] ensureSchemaColumns failed: ' . $e->getMessage());
            $failed[] = 'autori_authority_columns';
        }

        foreach (self::TABLE_ENSURERS as $table => $method) {
            try {
                $this->{$method}();
                $created[] = $table;
            } catch (\Throwable $e) {
                SecureLogger::error("[ViafAuthority] {$method} failed: " . $e->getMessage());
                $failed[] = $table;
            }
        }

        return ['created' => $created, 'failed' => $failed];
    }

    public function onActivate(): void
    {
        $result = $this->ensureSchema();
        if (!empty($result['failed'])) {
            throw new \RuntimeException(
                '[ViafAuthority] Schema activation failed for: ' . implode(', ', $result['failed'])
            );
        }
        $this->db->begin_transaction();
        try {
            $this->registerHookInDb('app.routes.register', 'registerRoutes', 20);
            // Finding #32: surface the VIAF/ISNI endpoints in the author edit UI.
            // Renders the authority widget into the core author form's
            // `author.form.fields` action hook (same hook z39-server uses).
            $this->registerHookInDb('author.form.fields', 'renderAuthorFields', 20);
            // The create form has the panel too; its values are stored once
            // the author row exists (author.created, fired by the core).
            $this->registerHookInDb('author.create.fields', 'renderAuthorFields', 20);
            $this->registerHookInDb('author.created', 'storeAuthorityOnCreate', 20);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function onInstall(): void
    {
        $result = $this->ensureSchema();
        if (!empty($result['failed'])) {
            throw new \RuntimeException(
                '[ViafAuthority] Schema install failed for: ' . implode(', ', $result['failed'])
            );
        }
    }

    public function onDeactivate(): void
    {
        $this->deleteHooksFromDb();
    }

    public function onUninstall(): void
    {
        $this->deleteHooksFromDb();
    }

    // ── Schema ────────────────────────────────────────────────────────────────

    private function ensureSchemaColumns(): void
    {
        $columns = $this->getExistingColumns('autori');

        if (!isset($columns['viaf_id'])) {
            if ($this->db->query("ALTER TABLE autori ADD COLUMN viaf_id VARCHAR(50) DEFAULT NULL AFTER sito_web") === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
            if ($this->db->query("ALTER TABLE autori ADD KEY idx_viaf_id (viaf_id)") === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
        }
        if (!isset($columns['viaf_uri'])) {
            if ($this->db->query("ALTER TABLE autori ADD COLUMN viaf_uri VARCHAR(500) DEFAULT NULL AFTER viaf_id") === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
        }
        if (!isset($columns['isni_id'])) {
            if ($this->db->query("ALTER TABLE autori ADD COLUMN isni_id VARCHAR(16) DEFAULT NULL AFTER viaf_uri") === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
            if ($this->db->query("ALTER TABLE autori ADD UNIQUE KEY uq_isni_id (isni_id)") === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
        }
        if (!isset($columns['isni_uri'])) {
            if ($this->db->query("ALTER TABLE autori ADD COLUMN isni_uri VARCHAR(500) DEFAULT NULL AFTER isni_id") === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
        }
        if (!isset($columns['authority_source'])) {
            if ($this->db->query(
                "ALTER TABLE autori ADD COLUMN authority_source ENUM('manual','viaf','isni','sbn','wikidata') DEFAULT NULL AFTER isni_uri"
            ) === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
        }
        if (!isset($columns['authority_confidence'])) {
            if ($this->db->query(
                "ALTER TABLE autori ADD COLUMN authority_confidence ENUM('exact','probable','candidate','rejected') DEFAULT NULL AFTER authority_source"
            ) === false) {
                throw new \RuntimeException('[ViafAuthority] ensureSchemaColumns: ' . $this->db->error);
            }
        }
    }

    /** @return array<string, true> column name → true */
    private function getExistingColumns(string $table): array
    {
        $res = $this->db->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $this->db->real_escape_string($table) . "'"
        );
        if (!($res instanceof \mysqli_result)) { return []; }
        $cols = [];
        while ($row = $res->fetch_assoc()) {
            $cols[(string) $row['COLUMN_NAME']] = true;
        }
        $res->free();
        return $cols;
    }

    private function ensureAlternatesTable(): void
    {
        if ($this->db->query(
            "CREATE TABLE IF NOT EXISTS author_authority_alternates (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                autore_id    INT NOT NULL,
                source       ENUM('viaf','isni','sbn','wikidata','manual') NOT NULL,
                authority_id VARCHAR(100) NOT NULL,
                label        VARCHAR(255) DEFAULT NULL,
                uri          VARCHAR(255) DEFAULT NULL,
                confidence   ENUM('exact','probable','candidate','rejected') DEFAULT 'candidate',
                payload_json JSON DEFAULT NULL,
                created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_autore_id (autore_id),
                KEY idx_authority (source, authority_id),
                CONSTRAINT fk_author_authority_alternates_autore
                    FOREIGN KEY (autore_id) REFERENCES autori(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ) === false) {
            throw new \RuntimeException('[ViafAuthority] ensureAlternatesTable: ' . $this->db->error);
        }

        $columns = $this->getExistingColumns('author_authority_alternates');
        $addColumn = function (string $name, string $ddl) use ($columns): void {
            if (!isset($columns[$name])) {
                if ($this->db->query("ALTER TABLE author_authority_alternates ADD COLUMN {$ddl}") === false) {
                    throw new \RuntimeException('[ViafAuthority] ensureAlternatesTable: ' . $this->db->error);
                }
            }
        };

        // Older plugin builds created source_code/source_id/source_uri/preferred_form.
        // Keep those columns if present, but make the canonical schema available.
        $addColumn('source', "source ENUM('viaf','isni','sbn','wikidata','manual') NOT NULL DEFAULT 'manual' AFTER autore_id");
        $addColumn('authority_id', "authority_id VARCHAR(100) NOT NULL DEFAULT '' AFTER source");
        $addColumn('label', "label VARCHAR(255) DEFAULT NULL AFTER authority_id");
        $addColumn('uri', "uri VARCHAR(255) DEFAULT NULL AFTER label");
        $addColumn('confidence', "confidence ENUM('exact','probable','candidate','rejected') DEFAULT 'candidate' AFTER uri");
        $addColumn('payload_json', "payload_json JSON DEFAULT NULL AFTER confidence");

        if (isset($columns['source_code']) || isset($columns['source_id'])) {
            $setParts = [];
            if (isset($columns['source_code'])) {
                $setParts[] = "source = CASE
                    WHEN source_code IN ('viaf','isni','sbn','wikidata','manual') THEN source_code
                    ELSE source
                END";
            }
            if (isset($columns['source_id'])) {
                $setParts[] = "authority_id = CASE WHEN authority_id = '' THEN COALESCE(source_id, '') ELSE authority_id END";
            }
            if (isset($columns['source_uri'])) {
                $setParts[] = 'uri = COALESCE(uri, source_uri)';
            }
            if (isset($columns['preferred_form'])) {
                $setParts[] = 'label = COALESCE(label, preferred_form)';
            }
            if ($setParts !== [] &&
                $this->db->query('UPDATE author_authority_alternates SET ' . implode(', ', $setParts)) === false) {
                throw new \RuntimeException('[ViafAuthority] ensureAlternatesTable backfill: ' . $this->db->error);
            }
        }
    }

    // ── Hook registration ─────────────────────────────────────────────────────

    private function registerHookInDb(string $hookName, string $method, int $priority): void
    {
        if ($this->pluginId === null) {
            SecureLogger::warning('[ViafAuthority] pluginId not set; cannot register hook ' . $hookName);
            return;
        }
        $del = $this->db->prepare(
            'DELETE FROM plugin_hooks WHERE plugin_id = ? AND hook_name = ? AND callback_method = ?'
        );
        if ($del !== false) {
            $del->bind_param('iss', $this->pluginId, $hookName, $method);
            $del->execute();
            $del->close();
        }
        $stmt = $this->db->prepare(
            'INSERT INTO plugin_hooks (plugin_id, hook_name, callback_class, callback_method, priority, is_active, created_at)
             VALUES (?, ?, ?, ?, ?, 1, NOW())'
        );
        if ($stmt === false) {
            throw new \RuntimeException('[ViafAuthority] prepare() failed for hook ' . $hookName . ': ' . $this->db->error);
        }
        $class = self::class;
        $stmt->bind_param('isssi', $this->pluginId, $hookName, $class, $method, $priority);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('[ViafAuthority] hook insert failed for ' . $hookName . ': ' . $err);
        }
        $stmt->close();
    }

    private function deleteHooksFromDb(): void
    {
        if ($this->pluginId === null) { return; }
        $stmt = $this->db->prepare('DELETE FROM plugin_hooks WHERE plugin_id = ?');
        if ($stmt === false) { return; }
        $stmt->bind_param('i', $this->pluginId);
        $stmt->execute();
        $stmt->close();
    }

    // ── View hooks ────────────────────────────────────────────────────────────

    /**
     * Hook: author.form.fields — render the VIAF/ISNI authority widget in the
     * author edit form (finding #32). Reuses the existing plugin endpoints
     * (`/api/viaf/suggest` and `/api/viaf/author/{id}/set`); no new endpoints.
     */
    public function renderAuthorFields(?array $autore): void
    {
        $authorId   = is_array($autore) ? (int) ($autore['id'] ?? 0) : 0;
        $authorName = is_array($autore) ? (string) ($autore['nome'] ?? '') : '';
        $viafId     = is_array($autore) ? (string) ($autore['viaf_id'] ?? '') : '';
        $viafUri    = is_array($autore) ? (string) ($autore['viaf_uri'] ?? '') : '';
        $isniId     = is_array($autore) ? (string) ($autore['isni_id'] ?? '') : '';
        if ($viafUri === '' && $viafId !== '') {
            $viafUri = 'https://viaf.org/viaf/' . $viafId;
        }
        $csrf = \App\Support\Csrf::ensureToken();
        include __DIR__ . '/views/author-fields.php';
    }

    // ── Route registration ────────────────────────────────────────────────────

    public function registerRoutes($app): void
    {
        $plugin = $this;

        $app->get('/api/viaf/suggest', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            return $plugin->viafSuggestAction($request, $response);
        });

        $app->get('/api/viaf/author/{id:[0-9]+}', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->getAuthorViafAction($request, $response, $args);
        });

        $app->post('/api/viaf/author/{id:[0-9]+}/set', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->setAuthorViafAction($request, $response, $args);
        });

        // POST /api/viaf/author/{id}/isni/set — store ISNI only
        $app->post('/api/viaf/author/{id:[0-9]+}/isni/set', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->setAuthorIsniAction($request, $response, $args);
        });

        // W3C Reconciliation API (OpenRefine compatible)
        // GET  /admin/api/reconcile → service manifest
        // POST /admin/api/reconcile → batch reconciliation queries
        $app->get('/admin/api/reconcile', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            return $plugin->reconcileAction($request, $response);
        });

        $app->post('/admin/api/reconcile', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            return $plugin->reconcileAction($request, $response);
        });

        $app->get('/admin/api/reconcile/preview', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            return $plugin->reconcilePreviewAction($request, $response);
        });
    }

    // ── Handlers ──────────────────────────────────────────────────────────────

    public function viafSuggestAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff($response, $out, $request)) {
            return $out;
        }

        $params = $request->getQueryParams();
        $q = trim((string) ($params['q'] ?? ''));

        if ($q === '') {
            return $this->json($response, ['error' => true, 'message' => __('Parametro q mancante.')], 400);
        }
        if (strlen($q) < 2) {
            return $this->json($response, ['error' => true, 'message' => __('La query deve avere almeno 2 caratteri.')], 400);
        }

        $server = $request->getServerParams();
        $remoteAddr = is_string($server['REMOTE_ADDR'] ?? null) ? (string) $server['REMOTE_ADDR'] : 'unknown';
        if (RateLimiter::isLimited('viaf_suggest:' . RateLimiter::clientKey($remoteAddr), 60, 60)) {
            return $this->json($response, ['error' => true, 'message' => __('Troppe richieste. Riprova più tardi.')], 429);
        }

        $url = self::VIAF_SUGGEST_URL . urlencode($q);
        $res = \App\Support\HttpClient::get($url, [
            'Accept' => 'application/json',
        ], [
            'connect_timeout' => self::API_TIMEOUT,
            'timeout'         => self::API_TIMEOUT + 5,
            'max_redirects'   => 3,
            'verify'          => true,
        ]);
        $raw      = $res['body'];
        $httpCode = $res['status'];

        if (!$res['ok'] || $httpCode < 200 || $httpCode >= 300) {
            SecureLogger::warning('[ViafAuthority] VIAF API unreachable for query: ' . $q);
            return $this->json($response, [
                'error'   => true,
                'message' => __('Servizio VIAF non raggiungibile. Riprova più tardi.'),
            ], 503);
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $this->json($response, ['error' => true, 'message' => __('Risposta VIAF non valida.')], 502);
        }

        $results = [];
        foreach ((array) ($data['result'] ?? []) as $item) {
            if (!is_array($item)) { continue; }
            $viafId = (string) ($item['viafid'] ?? '');
            $term   = (string) ($item['term']   ?? '');
            if ($viafId === '' || $term === '') { continue; }

            // VIAF AutoSuggest returns raw 16-digit ISNI without spaces
            $rawIsni = self::canonicalIsni((string) ($item['isni'] ?? ''));
            $isniId  = ($rawIsni !== '' && self::isValidIsni($rawIsni)) ? $rawIsni : null;
            $isniUri = $isniId !== null ? 'https://isni.org/isni/' . $isniId : null;

            $results[] = [
                'viafid'    => $viafId,
                'name'      => $term,
                'nametype'  => (string) ($item['nametype'] ?? 'unknown'),
                'viafUrl'   => 'https://viaf.org/viaf/' . $viafId,
                'lc'        => (string) ($item['lc']   ?? ''),
                'dnb'       => (string) ($item['dnb']  ?? ''),
                'isni_id'   => $isniId,
                'isni_uri'  => $isniUri,
            ];
        }

        return $this->json($response, ['results' => $results]);
    }

    public function getAuthorViafAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff($response, $out, $request)) {
            return $out;
        }

        $id   = (int) ($args['id'] ?? 0);
        $stmt = $this->db->prepare(
            'SELECT id, nome, viaf_id, viaf_uri, isni_id, isni_uri, authority_source, authority_confidence
               FROM autori WHERE id = ?'
        );
        if ($stmt === false) {
            return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();

        if ($row === null) {
            return $this->json($response, ['error' => true, 'message' => __('Autore non trovato.')], 404);
        }

        $viafId = $row['viaf_id'] !== null ? (string) $row['viaf_id'] : null;
        $isniId = $row['isni_id'] !== null ? (string) $row['isni_id'] : null;

        return $this->json($response, [
            'id'                   => (int) $row['id'],
            'nome'                 => (string) $row['nome'],
            'viaf_id'              => $viafId,
            'viaf_uri'             => $row['viaf_uri'] !== null ? (string) $row['viaf_uri'] : ($viafId !== null ? 'https://viaf.org/viaf/' . $viafId : null),
            'isni_id'              => $isniId,
            'isni_uri'             => $row['isni_uri'] !== null ? (string) $row['isni_uri'] : ($isniId !== null ? 'https://isni.org/isni/' . $isniId : null),
            'authority_source'     => $row['authority_source'],
            'authority_confidence' => $row['authority_confidence'],
        ]);
    }

    public function setAuthorViafAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff($response, $out, $request)) {
            return $out;
        }
        if (!$this->validateCsrf($request)) {
            return $this->json($response, ['error' => true, 'message' => __('Token CSRF non valido.')], 403);
        }

        $body   = (array) ($request->getParsedBody() ?? []);
        $id     = (int) ($args['id'] ?? 0);
        $viafId = trim((string) ($body['viaf_id'] ?? ''));
        $isniRaw = self::canonicalIsni((string) ($body['isni_id'] ?? ''));

        $invalid = self::authorityInputError($viafId, $isniRaw);
        if ($invalid !== null) {
            return $this->json($response, ['error' => true, 'message' => $invalid], 400);
        }

        $viafIdParam  = $viafId !== '' ? $viafId : null;
        $viafUriParam = $viafIdParam !== null ? 'https://viaf.org/viaf/' . $viafIdParam : null;
        $isniIdParam  = $isniRaw !== '' ? $isniRaw : null;
        $isniUriParam = $isniIdParam !== null ? 'https://isni.org/isni/' . $isniIdParam : null;
        if ($viafIdParam !== null) {
            $sourceParam = 'viaf';
            $confParam   = 'exact';
        } elseif ($isniIdParam !== null) {
            $sourceParam = 'isni';
            $confParam   = 'exact';
        } else {
            $sourceParam = null;
            $confParam   = null;
        }

        $stmt = $this->db->prepare(
            'UPDATE autori
                SET viaf_id = ?, viaf_uri = ?, isni_id = ?, isni_uri = ?,
                    authority_source = ?, authority_confidence = ?
              WHERE id = ?'
        );
        if ($stmt === false) {
            return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
        }
        $stmt->bind_param('ssssssi', $viafIdParam, $viafUriParam, $isniIdParam, $isniUriParam, $sourceParam, $confParam, $id);
        try {
            $ok = $stmt->execute();
        } catch (\mysqli_sql_exception $e) {
            $stmt->close();
            return $this->writeFailure($response, $e);
        }
        $affected = $stmt->affected_rows;
        $stmt->close();

        if (!$ok) {
            return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
        }
        if ($affected === 0 && !$this->authorExists($id)) {
            return $this->json($response, ['error' => true, 'message' => __('Autore non trovato.')], 404);
        }
        if ($affected > 0) {
            ContentCache::booksChanged();
        }

        return $this->json($response, [
            'success'  => true,
            'message'  => $viafIdParam !== null ? __('Dati VIAF/ISNI salvati.') : __('Dati VIAF/ISNI rimossi.'),
            'viaf_id'  => $viafIdParam,
            'isni_id'  => $isniIdParam,
        ]);
    }

    public function setAuthorIsniAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff($response, $out, $request)) {
            return $out;
        }
        if (!$this->validateCsrf($request)) {
            return $this->json($response, ['error' => true, 'message' => __('Token CSRF non valido.')], 403);
        }

        $body    = (array) ($request->getParsedBody() ?? []);
        $id      = (int) ($args['id'] ?? 0);
        $isniRaw = self::canonicalIsni((string) ($body['isni_id'] ?? ''));

        if ($isniRaw !== '' && !self::isValidIsni($isniRaw)) {
            return $this->json($response, ['error' => true, 'message' => __('ISNI non valido (check digit errato o formato errato).')], 400);
        }

        $isniIdParam  = $isniRaw !== '' ? $isniRaw : null;
        $isniUriParam = $isniIdParam !== null ? 'https://isni.org/isni/' . $isniIdParam : null;

        // FIX F081: preserve existing VIAF authority assignment when setting/clearing ISNI.
        // The previous code unconditionally rewrote authority_source/authority_confidence,
        // clobbering a prior VIAF assignment on the same author row. Mirror the asymmetric
        // semantics of setAuthorAuthorityAction: VIAF wins over ISNI as the authority source.
        $hasViaf = false;
        $selStmt = $this->db->prepare(
            'SELECT viaf_id, authority_source FROM autori WHERE id = ?'
        );
        if ($selStmt === false) {
            return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
        }
        $selStmt->bind_param('i', $id);
        if (!$selStmt->execute()) {
            $selStmt->close();
            return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
        }
        $existingViafId = null;
        $existingSource = null;
        $selStmt->bind_result($existingViafId, $existingSource);
        $rowFound = $selStmt->fetch();
        $selStmt->close();
        if ($rowFound !== true) {
            return $this->json($response, ['error' => true, 'message' => __('Autore non trovato.')], 404);
        }
        if ($existingViafId !== null && $existingViafId !== '' && $existingSource === 'viaf') {
            $hasViaf = true;
        }

        // FIX F081: branch on existing VIAF state to decide whether to touch authority_source/confidence.
        if ($hasViaf) {
            // Preserve VIAF: only update isni_id / isni_uri, leave authority_source/confidence as-is.
            $stmt = $this->db->prepare(
                'UPDATE autori SET isni_id = ?, isni_uri = ? WHERE id = ?'
            );
            if ($stmt === false) {
                return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
            }
            $stmt->bind_param('ssi', $isniIdParam, $isniUriParam, $id);
        } else {
            $authSource     = $isniIdParam !== null ? 'isni' : null;
            $authConfidence = $isniIdParam !== null ? 'exact' : null;
            $stmt = $this->db->prepare(
                'UPDATE autori SET isni_id = ?, isni_uri = ?, authority_source = ?, authority_confidence = ? WHERE id = ?'
            );
            if ($stmt === false) {
                return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
            }
            $stmt->bind_param('ssssi', $isniIdParam, $isniUriParam, $authSource, $authConfidence, $id);
        }
        try {
            $ok = $stmt->execute();
        } catch (\mysqli_sql_exception $e) {
            $stmt->close();
            return $this->writeFailure($response, $e);
        }
        $affected = $stmt->affected_rows;
        $stmt->close();

        if (!$ok) {
            return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
        }
        if ($affected === 0 && !$this->authorExists($id)) {
            return $this->json($response, ['error' => true, 'message' => __('Autore non trovato.')], 404);
        }
        if ($affected > 0) {
            ContentCache::booksChanged();
        }

        return $this->json($response, [
            'success' => true,
            'message' => $isniIdParam !== null ? __('ISNI salvato.') : __('ISNI rimosso.'),
            'isni_id' => $isniIdParam,
        ]);
    }

    // ── ISNI validation ───────────────────────────────────────────────────────

    /**
     * Validates an ISNI using the MOD 11-2 check digit algorithm (ISO/IEC 7064).
     * Accepts with or without spaces (e.g. "0000000121436345" or "0000 0001 2143 6345").
     */
    /** The reason a VIAF/ISNI pair cannot be stored, or null when it can. */
    private static function authorityInputError(string $viafId, string $isniRaw): ?string
    {
        if ($viafId !== '' && !preg_match('/^\d{1,22}$/', $viafId)) {
            return __('VIAF ID non valido. Deve essere un numero.');
        }
        if ($isniRaw !== '' && !self::isValidIsni($isniRaw)) {
            return __('ISNI non valido (check digit errato o formato errato).');
        }
        return null;
    }

    /**
     * Action `author.created`: store the VIAF/ISNI the create form posted on
     * the author just inserted. The author is kept whatever happens here; a
     * value that cannot be stored is reported to the librarian, never lost
     * silently.
     *
     * @param array<string, mixed> $data the create form's parsed body
     */
    public function storeAuthorityOnCreate(int $authorId, array $data = []): void
    {
        $viafId  = trim((string) ($data['viaf_id'] ?? ''));
        $isniRaw = self::canonicalIsni((string) ($data['isni_id'] ?? ''));
        if ($authorId <= 0 || ($viafId === '' && $isniRaw === '')) {
            return;
        }
        $problem = self::authorityInputError($viafId, $isniRaw);
        if ($problem === null) {
            $viafUri = $viafId !== '' ? 'https://viaf.org/viaf/' . $viafId : null;
            $isniId  = $isniRaw !== '' ? $isniRaw : null;
            $isniUri = $isniId !== null ? 'https://isni.org/isni/' . $isniId : null;
            $viaf    = $viafId !== '' ? $viafId : null;
            $source  = $viaf !== null ? 'viaf' : 'isni';
            $conf    = 'exact';
            try {
                $stmt = $this->db->prepare(
                    'UPDATE autori
                        SET viaf_id = ?, viaf_uri = ?, isni_id = ?, isni_uri = ?,
                            authority_source = ?, authority_confidence = ?
                      WHERE id = ?'
                );
                if ($stmt === false) {
                    throw new \RuntimeException($this->db->error);
                }
                $stmt->bind_param('ssssssi', $viaf, $viafUri, $isniId, $isniUri, $source, $conf, $authorId);
                $stmt->execute();
                $stmt->close();
                ContentCache::booksChanged();
                return;
            } catch (\mysqli_sql_exception $e) {
                $problem = (int) $e->getCode() === 1062
                    ? __('Questo identificativo VIAF/ISNI è già assegnato a un altro autore.')
                    : __('Errore interno.');
                if ((int) $e->getCode() !== 1062) {
                    SecureLogger::error('[ViafAuthority] store on create failed: ' . $e->getMessage());
                }
            } catch (\Throwable $e) {
                SecureLogger::error('[ViafAuthority] store on create failed: ' . $e->getMessage());
                $problem = __('Errore interno.');
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['error_message'] = __("L'autore è stato creato, ma VIAF/ISNI non sono stati salvati:") . ' ' . $problem;
        }
    }

    public static function isValidIsni(string $isni): bool
    {
        $digits = preg_replace('/[\s-]/', '', $isni);
        if ($digits === null || !preg_match('/^\d{15}[\dX]$/i', $digits)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 15; $i++) {
            $sum = ($sum + (int) $digits[$i]) * 2;
        }
        $remainder  = $sum % 11;
        $checkDigit = (12 - $remainder) % 11;
        $expected   = $checkDigit === 10 ? 'X' : (string) $checkDigit;
        return strtoupper($digits[15]) === $expected;
    }

    /**
     * The stored form of an ISNI: the 16-character string, upper-case check
     * character, without the spaces or hyphens people type it with. This is
     * the same normalisation isValidIsni() applies before its check, so a
     * value the validator accepts always fits autori.isni_id VARCHAR(16) and
     * every spelling of one ISNI lands on the same UNIQUE slot and URI.
     * Returns '' for empty input.
     */
    private static function canonicalIsni(string $raw): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', trim($raw)));
    }

    /**
     * Formats a 16-digit ISNI as "XXXX XXXX XXXX XXXX" for display.
     */
    public static function formatIsni(string $isni): string
    {
        $digits = preg_replace('/\s+/', '', $isni) ?? '';
        if (strlen($digits) !== 16) { return $isni; }
        return implode(' ', str_split($digits, 4));
    }

    // ── W3C Reconciliation API ────────────────────────────────────────────────

    /**
     * GET  /admin/api/reconcile → W3C Reconciliation service manifest
     * POST /admin/api/reconcile → batch reconciliation (OpenRefine compatible)
     *
     * Spec: https://reconciliation-api.github.io/specs/latest/
     * No JSONP: this endpoint answers with session/Basic credentials, and a
     * `?callback=` wrapper would let any page read those answers through a
     * <script> tag. Browser clients get CORS instead (see reconcileJson()).
     */
    public function reconcileAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff($response, $out, $request)) {
            return $out;
        }

        $params   = $request->getQueryParams();
        $method   = strtoupper($request->getMethod());

        // GET or POST without queries → return service manifest
        $queriesRaw = '';
        if ($method === 'POST') {
            $body       = (array) ($request->getParsedBody() ?? []);
            $queriesRaw = trim((string) ($body['queries'] ?? $params['queries'] ?? ''));
        } else {
            $queriesRaw = trim((string) ($params['queries'] ?? ''));
        }

        if ($queriesRaw === '') {
            return $this->reconcileManifest($response);
        }

        return $this->reconcileQueries($response, $queriesRaw);
    }

    /**
     * Return the W3C Reconciliation service manifest (JSON).
     */
    private function reconcileManifest(ResponseInterface $response): ResponseInterface
    {
        $base    = absoluteUrl('/');
        $service = rtrim($base, '/') . '/admin/api/reconcile';

        $manifest = [
            'versions'        => ['0.2'],
            'name'            => 'Pinakes Author Reconciliation (VIAF/local)',
            'identifierSpace' => 'http://viaf.org/viaf/',
            'schemaSpace'     => 'http://schema.org/',
            'defaultTypes'    => [
                ['id' => '/authors/viaf', 'name' => 'Autore (VIAF)'],
            ],
            'view'    => ['url' => 'https://viaf.org/viaf/{{id}}'],
            'preview' => ['url' => $service . '/preview?id={{id}}', 'width' => 430, 'height' => 300],
            'suggest' => [
                'entity' => [
                    'service_url'  => rtrim($base, '/'),
                    'service_path' => '/api/viaf/suggest',
                ],
            ],
        ];

        return $this->reconcileJson($response, $manifest);
    }

    public function reconcilePreviewAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        /** @var ResponseInterface|null $out */
        $out = null;
        if (!$this->requireAdminOrStaff($response, $out, $request)) {
            return $out;
        }

        $id = (int) ($request->getQueryParams()['id'] ?? 0);
        if ($id <= 0) {
            $response->getBody()->write('<p>Invalid ID</p>');
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withStatus(400);
        }
        $stmt = $this->db->prepare(
            'SELECT nome, viaf_id, viaf_uri, isni_id FROM autori WHERE id = ?'
        );
        if ($stmt === false) {
            $response->getBody()->write('<p>Database error</p>');
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withStatus(500);
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($row === null) {
            $response->getBody()->write('<p>Author not found</p>');
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withStatus(404);
        }
        $name    = htmlspecialchars((string) $row['nome'], ENT_QUOTES, 'UTF-8');
        $viafId  = htmlspecialchars((string) ($row['viaf_id'] ?? ''), ENT_QUOTES, 'UTF-8');
        $viafUri = htmlspecialchars((string) ($row['viaf_uri'] ?? ''), ENT_QUOTES, 'UTF-8');
        $isniId  = htmlspecialchars((string) ($row['isni_id'] ?? ''), ENT_QUOTES, 'UTF-8');
        $html  = "<!DOCTYPE html><html><head><meta charset='utf-8'>";
        $html .= "<style" . csp_nonce_attr() . ">body{font-family:sans-serif;padding:8px;font-size:13px;}h2{margin:0 0 6px;}p{margin:3px 0;color:#555;}a{color:#1a73e8;}</style></head><body>";
        $html .= "<h2>{$name}</h2>";
        if ($viafId !== '') {
            $html .= "<p>VIAF: <a href='{$viafUri}' target='_blank' rel='noopener noreferrer'>{$viafId}</a></p>";
        }
        if ($isniId !== '') {
            $html .= "<p>ISNI: {$isniId}</p>";
        }
        $html .= "</body></html>";
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Execute batch reconciliation queries and return results.
     *
     * @param string $queriesRaw JSON string: {"q0":{"query":"...","limit":3},...}
     */
    private function reconcileQueries(
        ResponseInterface $response,
        string $queriesRaw
    ): ResponseInterface {
        $queries = json_decode($queriesRaw, true);
        if (!is_array($queries)) {
            return $this->reconcileJson($response, ['error' => 'Invalid queries JSON'], 400);
        }

        $results = [];
        foreach ($queries as $qid => $qdata) {
            if (!is_array($qdata)) { $results[(string) $qid] = ['result' => []]; continue; }
            $queryStr = trim((string) ($qdata['query'] ?? ''));
            // A missing, zero, negative or non-numeric limit means the client
            // gave no usable limit: fall back to the advertised default.
            $limit = (int) ($qdata['limit'] ?? 3);
            if ($limit < 1) {
                $limit = 3;
            }
            $limit = min($limit, 10);
            if ($queryStr === '') { $results[(string) $qid] = ['result' => []]; continue; }
            // One failing query must not take the whole batch down; the log
            // line keeps a failure distinguishable from "no match".
            try {
                $results[(string) $qid] = ['result' => $this->reconcileSearch($queryStr, $limit)];
            } catch (\Throwable $e) {
                SecureLogger::error('[ViafAuthority] reconcile query failed: ' . $e->getMessage());
                $results[(string) $qid] = ['result' => []];
            }
        }

        return $this->reconcileJson($response, $results);
    }

    /**
     * Search local `autori` for matches and score them.
     *
     * Scoring:
     *   100 — exact case-insensitive match
     *    90 — normalised match (accents stripped)
     *    75 — query is a substring of name or name is a substring of query
     *    50–74 — `similar_text()` percentage ≥ 50
     *
     * @return list<array<string, mixed>>
     */
    private function reconcileSearch(string $query, int $limit): array
    {
        $limit = max(1, min($limit, 10));
        // F080: use a non-backslash ESCAPE char ('!') to avoid ambiguity around
        // MySQL string-literal backslash processing and NO_BACKSLASH_ESCAPES sql_mode.
        // ESCAPE expects a single character — passing '!' is unambiguous in every mode.
        $escaped = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $like    = '%' . $escaped . '%';
        // Score a fixed pool of the most promising rows, independent of the
        // caller's limit: the exact (or case/accent-insensitive) match first,
        // then the tightest substring matches. Truncating alphabetically before
        // scoring could drop the exact author from the candidates.
        $pool  = self::RECONCILE_POOL;
        $stmt  = $this->db->prepare(
            "SELECT id, nome, viaf_id, viaf_uri, isni_id
               FROM autori
              WHERE nome LIKE ? ESCAPE '!'
           ORDER BY (nome = ?) DESC, CHAR_LENGTH(nome) ASC, nome ASC
              LIMIT ?"
        );
        if ($stmt === false) { return []; }
        $stmt->bind_param('ssi', $like, $query, $pool);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        if ($res instanceof \mysqli_result) {
            while ($r = $res->fetch_assoc()) { $rows[] = $r; }
            $res->free();
        }
        $stmt->close();

        $qNorm = $this->normalizeForMatch((string) $query);
        $out   = [];
        foreach ($rows as $r) {
            $name   = (string) $r['nome'];
            $nNorm  = $this->normalizeForMatch($name);
            $score  = 0;
            $match  = false;

            if (strcasecmp($query, $name) === 0) {
                $score = 100; $match = true;
            } elseif ($qNorm !== '' && $qNorm === $nNorm) {
                $score = 90; $match = true;
            } elseif (stripos($name, $query) !== false || stripos($query, $name) !== false) {
                $score = 75;
            } else {
                similar_text($qNorm, $nNorm, $pct);
                $score = (int) $pct;
            }

            if ($score < 30) { continue; }

            $viafId = !empty($r['viaf_id']) ? (string) $r['viaf_id'] : null;
            $entry  = [
                'id'    => $viafId ?? ('local:' . $r['id']),
                'name'  => $name,
                'score' => $score,
                'match' => $match,
                'type'  => [['id' => '/authors/viaf', 'name' => 'Autore (VIAF)']],
            ];
            if ($viafId !== null) {
                $entry['uri'] = 'https://viaf.org/viaf/' . $viafId;
            }
            if (!empty($r['isni_id'])) {
                $entry['isni'] = (string) $r['isni_id'];
            }
            $out[] = $entry;
        }

        usort($out, static function (array $a, array $b): int {
            return ($b['score'] <=> $a['score']) ?: strcasecmp((string) $a['name'], (string) $b['name']);
        });
        return array_slice($out, 0, $limit);
    }

    private function normalizeForMatch(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        return preg_replace('/[^a-z0-9 ]/', '', $s) ?? $s;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function reconcileJson(
        ResponseInterface $response,
        array $data,
        int $status = 200
    ): ResponseInterface {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // CORS for browser-based reconciliation clients (OpenRefine). A
        // wildcard origin never carries credentials: a cross-site page that
        // asks for cookies is refused by the browser, and without them it
        // only gets the 403 of an anonymous caller.
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Access-Control-Allow-Origin', '*');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Checks admin/staff access via PHP session or Basic Auth header.
     *
     * @param-out ResponseInterface $out
     */
    private function requireAdminOrStaff(
        ResponseInterface $response,
        ?ResponseInterface &$out,
        ?ServerRequestInterface $request = null
    ): bool {
        $this->verifiedBasicHeader = null;
        // Session-based auth (browser/admin panel)
        // The role is read from the database on this request (fails CLOSED on
        // a lookup error or a demoted/suspended account), never taken from the
        // login-time session snapshot — same contract as AdminAuthMiddleware.
        $user = $_SESSION['user'] ?? null;
        if (is_array($user) && \App\Support\SessionRoleRevalidator::holdsActiveRole(['admin', 'staff'], $this->db)) {
            $out = $response;
            return true;
        }

        // Basic Auth (API scripts / E2E tests)
        if ($request !== null) {
            $authHeader = $request->getHeaderLine('Authorization');
        } else {
            $authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        }
        if (str_starts_with($authHeader, 'Basic ')) {
            // Throttle credential guessing per client IP before any password
            // check (same limits as the resource-sync Basic gate): every
            // attempt counts, a success clears the counter.
            // Keyed on IP AND account (as NCIP): a success clears only that
            // account's counter, never the guesses at another account.
            $server  = $request !== null ? $request->getServerParams() : $_SERVER;
            $ip      = is_string($server['REMOTE_ADDR'] ?? null) ? (string) $server['REMOTE_ADDR'] : 'unknown';
            $decoded = base64_decode(substr($authHeader, 6), true);
            $rlUser  = $decoded !== false ? explode(':', $decoded, 2)[0] : '';
            // Two buckets: per IP+account (cleared by that account's success)
            // and per IP for failures only (never cleared by a success, so
            // spraying many accounts or spellings from one client is capped).
            $rlId    = 'viaf_basic:' . RateLimiter::clientKey($ip) . ':' . RateLimiter::accountKey($rlUser);
            $rlIpId  = 'viaf_basic_fail:' . RateLimiter::clientKey($ip);
            if (RateLimiter::isLimited($rlIpId, 30, 300, false) || RateLimiter::isLimited($rlId, 10, 300)) {
                $out = $this->json($response, ['error' => true, 'message' => __('Troppe richieste. Riprova più tardi.')], 429)
                    ->withHeader('Retry-After', '300');
                return false;
            }

            if ($decoded !== false && str_contains($decoded, ':')) {
                [$email, $pass] = explode(':', $decoded, 2);
                $request ??= \Slim\Psr7\Factory\ServerRequestFactory::createFromGlobals();
                if ($this->authenticateBasic($email, $pass, $request)) {
                    RateLimiter::reset($rlId);
                    // Remembered for validateCsrf() on this same request, so
                    // the CSRF exemption never re-verifies the password
                    // outside these throttles.
                    $this->verifiedBasicHeader = $authHeader;
                    $out = $response;
                    return true;
                }
            }

            RateLimiter::isLimited($rlIpId, 30, 300); // count this failure for the IP

            // Wrong or malformed credentials: RFC 7235 401 with a fresh challenge.
            $out = $this->json($response, ['error' => true, 'message' => __('Accesso negato.')], 401)
                ->withHeader('WWW-Authenticate', 'Basic realm="Pinakes"');
            return false;
        }

        $out = $this->json($response, ['error' => true, 'message' => __('Accesso negato.')], 403);
        return false;
    }

    /**
     * Admin/staff Basic credentials, held to the same gates as the
     * interactive login and NCIP: a verified email and the plugin
     * 'login.validate' hook, on the 'viaf' channel, so a verification plugin
     * cannot be bypassed through these endpoints.
     */
    private function authenticateBasic(string $email, string $pass, ServerRequestInterface $request): bool
    {
        $stmt = $this->db->prepare(
            "SELECT password, tipo_utente, email_verificata FROM utenti
              WHERE email = ? AND stato = 'attivo' AND tipo_utente IN ('admin','staff')
              LIMIT 1"
        );
        if ($stmt === false) { return false; }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($row === null) {
            // Constant-time dummy verify: "no such admin/staff email" must cost
            // the same bcrypt round as "wrong password", or the response time
            // enumerates accounts.
            \App\Support\PasswordTiming::equalize($pass);
            return false;
        }
        if (!password_verify($pass, (string) $row['password'])) {
            return false;
        }
        return (int) ($row['email_verificata'] ?? 0) === 1
            && (bool) \App\Support\Hooks::apply('login.validate', true, [$email, $request, 'viaf']);
    }

    /**
     * Response for a failed authority write. A VIAF/ISNI already assigned to
     * another author hits the UNIQUE key (1062): that is the caller's
     * conflict, answered as JSON 409, never as an HTML 500.
     */
    private function writeFailure(ResponseInterface $response, \mysqli_sql_exception $e): ResponseInterface
    {
        if ((int) $e->getCode() === 1062) {
            return $this->json($response, [
                'error'   => 'duplicate',
                'message' => __('Questo identificativo VIAF/ISNI è già assegnato a un altro autore.'),
            ], 409);
        }
        SecureLogger::error('[ViafAuthority] authority write failed: ' . $e->getMessage());
        return $this->json($response, ['error' => true, 'message' => __('Errore interno.')], 500);
    }

    /**
     * Validates CSRF token from body (csrf_token) or X-CSRF-Token header.
     *
     * F082: Previously this method bypassed CSRF entirely when an
     * `Authorization: Basic` header was present, on the assumption that Basic
     * Auth clients don't ride a session. That bypass is unsafe: browsers attach
     * Basic Auth credentials automatically to same-origin XHR/fetch once the
     * user has authenticated, so a cross-site request can still ship valid
     * credentials with attacker-controlled bodies — i.e. CSRF on write
     * endpoints. CSRF protection is now enforced for all callers, including
     * Basic Auth. **Breaking change for API clients**: Basic Auth requests to
     * mutating endpoints (setAuthorViafAction / setAuthorIsniAction) must now
     * include the CSRF token in the request body (`csrf_token`) or the
     * `X-CSRF-Token` header.
     */
    private function validateCsrf(ServerRequestInterface $request): bool
    {
        // CSRF defends against a browser being tricked into a cross-site request
        // with ambient credentials. Skip CSRF ONLY for a genuinely non-browser,
        // stateless API client — EVERY condition must hold:
        //   - a custom request header (X-Requested-With) is present. Browsers
        //     CANNOT attach a non-safelisted header to a cross-site request
        //     without a CORS preflight the server never grants, so this is a
        //     NON-AMBIENT proof the caller is a real API client, not a forged
        //     cross-site form/navigation. This is the load-bearing check: HTTP
        //     Basic credentials alone are ambient (a browser may auto-resend
        //     cached Basic creds on a cross-site POST), so they cannot be the
        //     sole discriminator.
        //   - no cookies and no session user (a browser CSRF request would carry
        //     the victim's session cookie).
        //   - the Basic credentials genuinely validate server-side.
        $hasApiClientHeader = strcasecmp($request->getHeaderLine('X-Requested-With'), 'XMLHttpRequest') === 0;
        $sessionUser = $_SESSION['user'] ?? null;
        if ($hasApiClientHeader
            && $sessionUser === null
            && empty($request->getCookieParams())
            && $this->hasValidBasicAuth($request)) {
            return true;
        }
        $body  = (array) ($request->getParsedBody() ?? []);
        $token = (string) ($body['csrf_token'] ?? $request->getHeaderLine('X-CSRF-Token'));
        return \App\Support\Csrf::validate($token !== '' ? $token : null);
    }

    /**
     * True only when requireAdminOrStaff() already authenticated this very
     * Authorization: Basic header on this request. Used to decide the CSRF
     * exemption server-side rather than trusting the raw header, without a
     * second password verify (and login.validate run) outside the
     * viaf_basic throttles.
     */
    private function hasValidBasicAuth(ServerRequestInterface $request): bool
    {
        $authHeader = $request->getHeaderLine('Authorization');
        return str_starts_with($authHeader, 'Basic ')
            && $this->verifiedBasicHeader !== null
            && hash_equals($this->verifiedBasicHeader, $authHeader);
    }

    private function authorExists(int $id): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM autori WHERE id = ? LIMIT 1');
        if ($stmt === false) { return false; }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(ResponseInterface $response, array $data, int $status = 200): ResponseInterface
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->getBody()->write((string) $body);
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
