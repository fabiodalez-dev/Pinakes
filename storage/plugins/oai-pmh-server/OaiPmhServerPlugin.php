<?php

declare(strict_types=1);

namespace App\Plugins\OaiPmhServer;

/** Thrown when a record cannot be serialised in the requested metadata format. */
class CannotDisseminateFormatException extends \RuntimeException
{
    public function __construct(string $prefix)
    {
        parent::__construct("Format not supported for this record type: {$prefix}");
    }
}

use App\Support\HookManager;
use App\Support\Marc\BookMarcBuilder;
use App\Support\Marc\Iso2709Writer;
use App\Support\Marc\MarcLanguage;
use App\Support\Marc\MarcXmlWriter;
use App\Support\SecureLogger;
use mysqli;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * OAI-PMH 2.0 server plugin for Pinakes — unified books + archives endpoint.
 *
 * Endpoint: GET/POST /oai
 * Supported verbs: Identify, ListMetadataFormats, ListRecords, ListIdentifiers,
 *                  GetRecord, ListSets
 * Metadata formats: oai_dc, marcxml, mods, mag, unimarc
 * Sets: books, archives (only when the archives plugin is active),
 *       periodicals (only when the emeroteca plugin is active)
 * deletedRecord: persistent (tracked via oai_deleted_records +
 *       oai_deleted_periodicals + MySQL triggers). Books and archival units
 *       are soft-deleted (BEFORE UPDATE triggers); periodical mastheads are
 *       hard-deleted by their plugin, so an AFTER DELETE trigger writes their
 *       tombstone. Tombstones are only recorded from the moment the trigger
 *       exists: mastheads deleted BEFORE this plugin version was installed
 *       cannot be reconstructed and stay invisible to harvesters.
 * Resumption tokens: DB-backed with 24h TTL
 *
 * OAI identifier scheme:
 *   books           → oai:{host}:book:{id}
 *   archival units  → oai:{host}:archival_unit:{id}
 *   periodicals     → oai:{host}:periodical:{id}
 */
class OaiPmhServerPlugin
{
    private mysqli $db;
    private HookManager $hookManager;
    private ?int $pluginId = null;

    /** Cached result of the archival_units table existence check. */
    private ?bool $archivalUnitsTableExists = null;

    /**
     * libri columns BookMarcBuilder reads that ListRecords selects only when
     * the database has them: the RDA overrides (0.9.0) and the film fields
     * (#539), which the schema check adds after an update. Null until read.
     *
     * @var list<string>|null
     */
    private ?array $optionalMarcColumns = null;

    /** Cached result of the emeroteca_testate table existence check. */
    private ?bool $periodicalsTableCache = null;

    /**
     * Per-request memoization of isPeriodicalsSetExposed() — same rationale
     * as $ricExposedCache below (ListSets + ListRecords + GetRecord all hit
     * the gate within one OAI request).
     */
    private ?bool $periodicalsExposedCache = null;

    /**
     * FIX F009: per-request memoization of isArchivesSetExposed() result.
     * PluginManager construction + INFORMATION_SCHEMA query are non-trivial;
     * ListMetadataFormats + GetRecord + ListRecords each call this gate, so
     * a typical OAI request fires the same check ≥3 times. The cache is
     * implicitly reset between HTTP requests because a fresh plugin
     * instance is constructed per request.
     */
    private ?bool $ricExposedCache = null;

    /**
     * ", l.col, ..." for the optional MARC columns present in libri, so a
     * book harvested with ListRecords carries the same MARC as with
     * GetRecord (SELECT l.*). Empty when none exists or the lookup fails.
     */
    private function optionalMarcColumnsSql(): string
    {
        if ($this->optionalMarcColumns === null) {
            $wanted = ['rda_content_type', 'rda_media_type', 'rda_carrier_type',
                'durata_minuti', 'interpreti', 'sottotitoli', 'classificazione_eta', 'codice_regione'];
            $present = [];
            $res = $this->db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'libri'");
            if ($res instanceof \mysqli_result) {
                while ($row = $res->fetch_row()) {
                    $present[strtolower((string) $row[0])] = true;
                }
                $res->free();
            }
            $this->optionalMarcColumns = array_values(array_filter($wanted, static fn (string $c): bool => isset($present[$c])));
        }
        return implode('', array_map(static fn (string $c): string => ', l.' . $c, $this->optionalMarcColumns));
    }

    /** Page size for ListRecords / ListIdentifiers */
    private const PAGE_SIZE = 100;

    /** Resumption token TTL in seconds (24 hours) */
    private const TOKEN_TTL = 86400;

    /** MySQL/MariaDB ER_TRG_ALREADY_EXISTS (same code on both servers). */
    private const ER_TRG_ALREADY_EXISTS = 1359;

    /** MARCXchange XML container for UNIMARC records (ISO 25577). */
    private const XLINK_NS    = 'http://www.w3.org/1999/xlink';
    /** NISO Z39.87 data dictionary namespace MAG 2.0.1 imports for image metrics. */
    private const NISO_MAG_NS = 'http://www.niso.org/pdfs/DataDict.pdf';

    /**
     * MAG 2.0.1 (ICCU): the schema's targetNamespace is the historical
     * http://www.iccu.sbn.it/metaAG1.pdf, not a /mag/ path; validators and
     * harvesters (Internet Culturale, MagTeca) match on it. The schema file is
     * metadigit.xsd, linked from ICCU's MAG 2.0.1 page.
     */
    private const MAG_NS = 'http://www.iccu.sbn.it/metaAG1.pdf';
    private const MAG_SCHEMA = 'https://www.iccu.sbn.it/pagine/metadigit.xsd';
    private const NS_MARCXCHANGE = 'info:lc/xmlns/marcxchange-v2';
    private const SCHEMA_MARCXCHANGE = 'http://www.loc.gov/standards/iso25577/marcxchange-2-0.xsd';

    public function setPluginId(int $pluginId): void
    {
        $this->pluginId = $pluginId;
    }

    public function __construct(mysqli $db, HookManager $hookManager)
    {
        $this->db          = $db;
        $this->hookManager = $hookManager;
    }

    public function getHookManager(): HookManager
    {
        return $this->hookManager;
    }

    // ── Lifecycle ─────────────────────────────────────────────────────────────

    public function onActivate(): void
    {
        $result = $this->ensureSchema();
        if (!empty($result['failed'])) {
            throw new \RuntimeException(
                '[OaiPmhServer] Schema activation failed for: ' . implode(', ', $result['failed'])
            );
        }
        $this->db->begin_transaction();
        try {
            $this->registerHookInDb('app.routes.register', 'registerRoutes', 10);
            $this->registerHookInDb('book.form.fields', 'renderBookDigitalAssets', 20);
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
                '[OaiPmhServer] Schema install failed for: ' . implode(', ', $result['failed'])
            );
        }
    }

    public function onDeactivate(): void
    {
        $this->deleteHooksFromDb();
    }

    // FIX F057: previously empty — left orphaned MySQL triggers
    // (trg_libri_soft_delete, trg_archival_soft_delete) on `libri` and
    // `archival_units` which would still fire on every soft-delete, inserting
    // ghost rows into oai_deleted_records even after the plugin was removed.
    //
    // We drop the triggers explicitly. The tracking tables (oai_deleted_records,
    // oai_resumption_tokens) are intentionally KEPT so historic deletion data
    // is preserved across uninstall/reinstall cycles — preserving OAI harvester
    // semantics (deletedRecord: persistent). Reinstalling the plugin will
    // re-create the triggers via ensureSchema()/installTriggers().
    public function onUninstall(): void
    {
        foreach (['trg_libri_soft_delete', 'trg_archival_soft_delete', 'trg_emeroteca_hard_delete'] as $trg) {
            // One at a time: mysqli runs in STRICT mode, so a refused DROP
            // throws, and the first failure must not leave the other triggers
            // installed.
            try {
                $this->db->query("DROP TRIGGER IF EXISTS `{$trg}`");
            } catch (\Throwable $e) {
                SecureLogger::warning(
                    '[OaiPmhServer] onUninstall: DROP TRIGGER failed for ' . $trg
                    . ': ' . $e->getMessage()
                );
            }
        }
    }

    // ── Schema ────────────────────────────────────────────────────────────────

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
        return array_keys(self::schemaSteps());
    }

    /** @return array<string,string> table => CREATE DDL, in dependency order. */
    private static function schemaSteps(): array
    {
        return [
            'oai_deleted_records' => "CREATE TABLE IF NOT EXISTS oai_deleted_records (
                id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                entity_type  ENUM('book','archival_unit') NOT NULL,
                entity_id    BIGINT UNSIGNED NOT NULL,
                oai_id       VARCHAR(255) NOT NULL,
                datestamp    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_entity (entity_type, entity_id),
                KEY idx_datestamp (datestamp),
                KEY idx_oai_id (oai_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // Issue #140 tombstones for periodical mastheads.
            //
            // Why a SECOND table instead of a new value in
            // oai_deleted_records.entity_type? Because that column is an ENUM,
            // and widening an ENUM is an ALTER that nothing would ever run on
            // an install where this plugin is already active: PluginManager's
            // self-heal fires on a MISSING TABLE / COLUMN / FK, never on a
            // changed column TYPE, and the version-bump path executes the
            // plugin's OLD class (stale-class trap documented in
            // PluginManager::bundledSchemaIncomplete). A brand new table IS
            // covered by expectedTables() → the self-heal creates it, and
            // installTriggers() then attaches the AFTER DELETE trigger.
            // Shipping the ENUM route would have produced a trigger that
            // fails with "Data truncated for column entity_type" on exactly
            // the installs that need it most.
            'oai_deleted_periodicals' => "CREATE TABLE IF NOT EXISTS oai_deleted_periodicals (
                id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                entity_id    BIGINT UNSIGNED NOT NULL,
                oai_id       VARCHAR(255) NOT NULL,
                datestamp    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_periodical (entity_id),
                KEY idx_datestamp (datestamp),
                KEY idx_oai_id (oai_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            'oai_resumption_tokens' => "CREATE TABLE IF NOT EXISTS oai_resumption_tokens (
                token      VARCHAR(64) NOT NULL,
                payload    JSON NOT NULL,
                expires_at DATETIME NOT NULL,
                PRIMARY KEY (token),
                KEY idx_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            'mag_project_config' => "CREATE TABLE IF NOT EXISTS mag_project_config (
                id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
                project_code     VARCHAR(64) NOT NULL,
                institution_code VARCHAR(16) NOT NULL DEFAULT 'IT',
                collection_name  VARCHAR(255) NOT NULL DEFAULT '',
                rights_statement VARCHAR(500) NOT NULL DEFAULT 'In Copyright',
                base_url         VARCHAR(500) NOT NULL DEFAULT '',
                created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_project_code (project_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            'digital_assets' => "CREATE TABLE IF NOT EXISTS digital_assets (
                id           INT UNSIGNED      NOT NULL AUTO_INCREMENT,
                libro_id     INT               NOT NULL,
                url          VARCHAR(500)      NOT NULL,
                md5_hash     CHAR(32)          NOT NULL DEFAULT '',
                filesize     BIGINT UNSIGNED   NOT NULL DEFAULT 0,
                image_width  INT UNSIGNED      NOT NULL DEFAULT 0,
                image_height INT UNSIGNED      NOT NULL DEFAULT 0,
                ppi          SMALLINT UNSIGNED NOT NULL DEFAULT 300,
                filetype     VARCHAR(32)       NOT NULL DEFAULT 'PDF',
                created_at   TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at   TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                INDEX idx_libro_id (libro_id),
                CONSTRAINT fk_digital_assets_libro
                    FOREIGN KEY (libro_id) REFERENCES libri(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public function ensureSchema(): array
    {
        $created = [];
        $failed  = [];
        $tables = self::schemaSteps();

        foreach ($tables as $name => $ddl) {
            if ($this->db->query($ddl) === true) {
                $created[] = $name;
            } else {
                SecureLogger::error("[OaiPmhServer] CREATE TABLE {$name} failed: " . $this->db->error);
                $failed[] = $name;
            }
        }

        $this->ensureMagProjectConfigSchema();

        // Migrate oai_resumption_tokens if it still has the old column-per-field schema
        // (pre-payload refactor). Tokens are ephemeral — DROP + recreate is safe.
        $colRes = $this->db->query(
            "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME  = 'oai_resumption_tokens'
                AND COLUMN_NAME = 'payload'"
        );
        $hasPayload = false;
        if ($colRes instanceof \mysqli_result) {
            $colRow = $colRes->fetch_assoc();
            $colRes->free();
            $hasPayload = ((int) ($colRow['c'] ?? 0)) > 0;
        }
        if (!$hasPayload) {
            $this->db->query('DROP TABLE IF EXISTS oai_resumption_tokens');
            $this->db->query($tables['oai_resumption_tokens']);
        }

        // Install triggers for persistent deleted record tracking.
        $this->installTriggers();

        return ['created' => $created, 'failed' => $failed];
    }

    private function ensureMagProjectConfigSchema(): void
    {
        $columns = $this->getExistingColumns('mag_project_config');
        $addColumn = function (string $name, string $ddl) use ($columns): void {
            if (!isset($columns[$name])) {
                $this->db->query("ALTER TABLE mag_project_config ADD COLUMN {$ddl}");
            }
        };

        $addColumn('institution_code', "institution_code VARCHAR(16) NOT NULL DEFAULT 'IT' AFTER project_code");
        $addColumn('collection_name', "collection_name VARCHAR(255) NOT NULL DEFAULT 'Biblioteca Pinakes' AFTER institution_code");
        $addColumn('rights_statement', "rights_statement VARCHAR(500) NOT NULL DEFAULT 'In Copyright' AFTER collection_name");
        $addColumn('base_url', "base_url VARCHAR(500) NOT NULL DEFAULT '' AFTER rights_statement");

        if (isset($columns['collection'])) {
            $this->db->query(
                "UPDATE mag_project_config
                    SET collection_name = collection
                  WHERE collection_name IN ('', 'Biblioteca Pinakes')
                    AND collection <> ''"
            );
        }

        $idx = $this->db->query(
            "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'mag_project_config'
                AND INDEX_NAME = 'uq_project_code'"
        );
        $hasIndex = false;
        if ($idx instanceof \mysqli_result) {
            $row = $idx->fetch_assoc();
            $idx->free();
            $hasIndex = ((int) ($row['c'] ?? 0)) > 0;
        }
        if (!$hasIndex) {
            $this->db->query('ALTER TABLE mag_project_config ADD UNIQUE KEY uq_project_code (project_code)');
        }
    }

    /** @return array<string, true> */
    private function getExistingColumns(string $table): array
    {
        $res = $this->db->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = '" . $this->db->real_escape_string($table) . "'"
        );
        if (!($res instanceof \mysqli_result)) { return []; }
        $columns = [];
        while ($row = $res->fetch_assoc()) {
            $columns[(string) $row['COLUMN_NAME']] = true;
        }
        $res->free();
        return $columns;
    }

    // FIX F058: previously logged-and-continued silently on CREATE TRIGGER
    // failure (e.g. missing TRIGGER privilege on shared hosting like cPanel).
    // The plugin would activate successfully and Identify would advertise
    // deletedRecord: persistent, but soft-deletes wouldn't be tracked → OAI
    // harvesters would never see deletion records and would believe the data
    // is still there, breaking incremental sync.
    //
    // Soft-fallback approach (chosen for compat-friendliness with OAI harvesters):
    // keep installTriggers() non-fatal but track whether the triggers actually
    // got installed. oaiIdentify() inspects this state (via hasActiveTriggers())
    // and downgrades deletedRecord to 'no' when triggers are missing — the
    // OAI-PMH 2.0 spec explicitly allows this value and harvesters handle it
    // gracefully. This matches the existing "table missing" branch which also
    // returns silently.
    //
    // $only restricts the run to the named triggers (the lazy heal in
    // healMissingTriggers() passes just the per-set ones it found missing,
    // so a GET request never drops and re-creates trg_libri_soft_delete).
    // It is restore mode: no DROP TRIGGER is issued and a trigger that
    // already exists (a concurrent request created it first) is left as is
    // and counted as a success. null = all three with DROP + CREATE, the
    // ensureSchema() refresh that deploys a changed trigger body.
    /** @param list<string>|null $only */
    private function installTriggers(?array $only = null): void
    {
        $triggers = [
            'trg_libri_soft_delete' => [
                'table' => 'libri',
                // Table the trigger BODY writes to. A trigger whose target
                // table is missing does not fail at CREATE time — it fails on
                // every DELETE/UPDATE of the watched table, i.e. it breaks
                // another plugin's writes. Never install one blind.
                'requires' => 'oai_deleted_records',
                'timing' => 'BEFORE UPDATE',
                'body' => "IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL THEN
                    INSERT INTO oai_deleted_records (entity_type, entity_id, oai_id, datestamp)
                    VALUES ('book', OLD.id, CONCAT('oai:pinakes:book:', OLD.id), NOW())
                    ON DUPLICATE KEY UPDATE datestamp = NOW();
                END IF",
            ],
            'trg_archival_soft_delete' => [
                'table' => 'archival_units',
                'requires' => 'oai_deleted_records',
                'timing' => 'BEFORE UPDATE',
                'body' => "IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL THEN
                    INSERT INTO oai_deleted_records (entity_type, entity_id, oai_id, datestamp)
                    VALUES ('archival_unit', OLD.id, CONCAT('oai:pinakes:archival_unit:', OLD.id), NOW())
                    ON DUPLICATE KEY UPDATE datestamp = NOW();
                END IF",
            ],
            // Issue #140: emeroteca_testate is HARD-deleted (no deleted_at
            // column, no soft-delete path — PeriodicalAdminController runs a
            // plain DELETE both on destroy and on merge). Identify advertises
            // deletedRecord=persistent for the whole repository, a promise
            // OAI-PMH cannot scope per set, so a masthead that vanished had to
            // become a tombstone or the promise was a lie for every record in
            // the `periodicals` set.
            //
            // AFTER DELETE (not BEFORE UPDATE) and, deliberately, a DB trigger
            // rather than a plugin hook: the emeroteca plugin is owned by
            // someone else and its two delete paths would both have to call in.
            // This mirrors what this plugin already does to `archival_units`,
            // another plugin's table.
            'trg_emeroteca_hard_delete' => [
                'table' => 'emeroteca_testate',
                'requires' => 'oai_deleted_periodicals',
                'timing' => 'AFTER DELETE',
                'body' => "INSERT INTO oai_deleted_periodicals (entity_id, oai_id, datestamp)
                    VALUES (OLD.id, CONCAT('oai:pinakes:periodical:', OLD.id), NOW())
                    ON DUPLICATE KEY UPDATE datestamp = NOW()",
            ],
        ];

        $tableExists = function (string $table): bool {
            $escaped = $this->db->real_escape_string($table);
            $res = $this->db->query(
                "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$escaped}'"
            );
            if (!($res instanceof \mysqli_result)) {
                return false;
            }
            $row = $res->fetch_assoc();
            $res->free();

            return ((int) ($row['c'] ?? 0)) > 0;
        };

        if ($only !== null) {
            $triggers = array_intersect_key($triggers, array_flip($only));
        }

        foreach ($triggers as $name => $def) {
            $table = $this->db->real_escape_string($def['table']);
            // Watched table missing (e.g. archives or emeroteca not installed).
            if (!$tableExists($def['table'])) {
                continue;
            }
            // Target table missing: installing the trigger anyway would make
            // every DELETE/UPDATE on the watched table fail — this plugin
            // would be breaking another plugin's writes.
            if (!$tableExists($def['requires'])) {
                SecureLogger::warning(
                    '[OaiPmhServer] skipping trigger ' . $name . ': target table '
                    . $def['requires'] . ' does not exist'
                );
                continue;
            }

            // The restore path only ever names triggers it found missing.
            // Dropping there could remove the trigger a concurrent request has
            // just created, leaving deletions unrecorded until this request's CREATE lands.
            if ($only === null) {
                try {
                    $this->db->query("DROP TRIGGER IF EXISTS `{$name}`");
                } catch (\mysqli_sql_exception $e) {
                    SecureLogger::warning('[OaiPmhServer] DROP TRIGGER failed for ' . $name . ': ' . $e->getMessage());
                }
            }
            $timing = $def['timing'] === 'AFTER DELETE' ? 'AFTER DELETE' : 'BEFORE UPDATE';
            try {
                $created = $this->db->query(
                    "CREATE TRIGGER `{$name}` {$timing} ON `{$table}`
                     FOR EACH ROW BEGIN {$def['body']}; END"
                );
            } catch (\mysqli_sql_exception $e) {
                // Restore mode lost the race to a concurrent request: the
                // trigger is there, which is all this call wanted.
                if ($only !== null && $e->getCode() === self::ER_TRG_ALREADY_EXISTS) {
                    continue;
                }
                // The soft fallback described above. mysqli runs in STRICT
                // mode, so a refused CREATE TRIGGER (no TRIGGER privilege, or
                // binary logging without SUPER: common on shared hosting)
                // arrives here as an exception, never as a false return.
                // Rethrowing it made ensureSchema() fail, and with it the
                // activation of the whole plugin, on exactly the hosts this
                // fallback exists for.
                SecureLogger::error(
                    '[OaiPmhServer] CREATE TRIGGER ' . $name . ' failed: ' . $e->getMessage()
                    . ' — deleted record tracking inactive; Identify will advertise deletedRecord=no'
                );
                continue;
            }
            if ($created === false) {
                if ($only !== null && $this->db->errno === self::ER_TRG_ALREADY_EXISTS) {
                    continue;
                }
                SecureLogger::error(
                    '[OaiPmhServer] CREATE TRIGGER ' . $name . ' failed: ' . $this->db->error
                    . ' — deleted record tracking inactive; Identify will advertise deletedRecord=no'
                );
            }
        }
        $this->resetTriggerCache();
    }

    /**
     * FIX F058 helper: true when every deletion the repository can expose is
     * actually recorded, i.e. Identify may advertise deletedRecord=persistent.
     *
     * That means the libri trigger AND, for each per-set source currently
     * exposed (archives, periodicals), that set's own trigger. "Any of the
     * three" was not enough: the libri trigger alone kept the promise up while
     * periodical mastheads (hard-deleted) vanished without a tombstone because
     * trg_emeroteca_hard_delete had never been created (Emeroteca enabled
     * after OAI-PMH). healMissingTriggers() installs the per-set triggers
     * lazily, so on a healthy install the two definitions agree; they differ
     * only when a trigger truly cannot be created (no TRIGGER privilege,
     * missing tombstone table), where 'no' is the honest answer. Callers treat
     * false as "reveal no deleted status". Cached per request.
     */
    private ?bool $triggersActiveCache = null;

    /** @var list<string>|null */
    private ?array $installedTriggersCache = null;

    private function hasActiveTriggers(): bool
    {
        if ($this->triggersActiveCache !== null) {
            return $this->triggersActiveCache;
        }
        $installed = $this->installedTriggers();
        $active = in_array('trg_libri_soft_delete', $installed, true)
            && (!$this->isArchivesSetExposed() || in_array('trg_archival_soft_delete', $installed, true))
            && (!$this->isPeriodicalsSetExposed() || in_array('trg_emeroteca_hard_delete', $installed, true));
        $this->triggersActiveCache = $active;
        return $active;
    }

    /**
     * Names of this plugin's deletion triggers present in the current schema
     * (one INFORMATION_SCHEMA query, cached per request).
     *
     * @return list<string>
     */
    private function installedTriggers(): array
    {
        if ($this->installedTriggersCache !== null) {
            return $this->installedTriggersCache;
        }
        $names = [];
        $res = $this->db->query(
            "SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS
              WHERE TRIGGER_SCHEMA = DATABASE()
                AND TRIGGER_NAME IN ('trg_libri_soft_delete', 'trg_archival_soft_delete',
                                     'trg_emeroteca_hard_delete')"
        );
        if ($res instanceof \mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $names[] = (string) $row['TRIGGER_NAME'];
            }
            $res->free();
        }

        return $this->installedTriggersCache = $names;
    }

    private function resetTriggerCache(): void
    {
        $this->installedTriggersCache = null;
        $this->triggersActiveCache = null;
    }

    /**
     * Lazily install the per-set deletion triggers whose watched table
     * appeared after this plugin's ensureSchema() ran.
     *
     * installTriggers() skips a trigger whose watched table is missing, and
     * ensureSchema() is not re-run when Emeroteca or Archives is enabled later
     * (nor when Emeroteca is reinstalled: dropping its table drops the
     * trigger). Every OAI request now checks before answering, so no masthead
     * or archival unit is ever served to a harvester without its deletion
     * being recorded. Rows deleted while the trigger was missing, before this
     * heal ran, left no trace and cannot get a tombstone retroactively.
     *
     * Gated on table existence, not on the owning plugin being active, the
     * same as installTriggers(): a temporarily deactivated Emeroteca must
     * still have its deletions recorded. Never fatal: a failure is logged and
     * the request goes on (Identify then honestly says deletedRecord=no).
     */
    private function healMissingTriggers(): void
    {
        $installed = $this->installedTriggers();
        // No libri trigger = the install cannot create triggers at all (shared
        // hosting without the TRIGGER privilege) or OAI's own schema step has
        // not run. Retrying a failing CREATE TRIGGER on every request would be
        // pure overhead, and Identify already says deletedRecord=no.
        if (!in_array('trg_libri_soft_delete', $installed, true)) {
            return;
        }
        $missing = [];
        if ($this->periodicalsTableExists() && !in_array('trg_emeroteca_hard_delete', $installed, true)) {
            $missing[] = 'trg_emeroteca_hard_delete';
        }
        if ($this->hasArchivalUnitsTable() && !in_array('trg_archival_soft_delete', $installed, true)) {
            $missing[] = 'trg_archival_soft_delete';
        }
        if ($missing === []) {
            return;
        }
        try {
            // ConfigStore sets MYSQLI_REPORT_STRICT: a refused CREATE TRIGGER
            // throws here. A concurrent request that created the trigger first
            // is not an error: installTriggers() treats 'already exists' as
            // done in restore mode and goes on with the next trigger.
            $this->installTriggers($missing);
        } catch (\Throwable $e) {
            SecureLogger::warning(
                '[OaiPmhServer] could not install deletion trigger(s) ' . implode(', ', $missing)
                . ': ' . $e->getMessage()
            );
        }
        $this->resetTriggerCache();
    }

    // ── Hook registration ─────────────────────────────────────────────────────

    private function registerHookInDb(string $hookName, string $method, int $priority): void
    {
        if ($this->pluginId === null) {
            SecureLogger::warning('[OaiPmhServer] pluginId not set; cannot register hook ' . $hookName);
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
            throw new \RuntimeException('[OaiPmhServer] prepare() failed for hook ' . $hookName . ': ' . $this->db->error);
        }
        $callbackClass = 'OaiPmhServerPlugin';
        $stmt->bind_param('isssi', $this->pluginId, $hookName, $callbackClass, $method, $priority);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('[OaiPmhServer] hook insert failed for ' . $hookName . ': ' . $err);
        }
        $stmt->close();
    }

    private function deleteHooksFromDb(): void
    {
        if ($this->pluginId === null) {
            return;
        }
        $stmt = $this->db->prepare('DELETE FROM plugin_hooks WHERE plugin_id = ?');
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('i', $this->pluginId);
        $stmt->execute();
        $stmt->close();
    }

    // ── Route registration ────────────────────────────────────────────────────

    public function registerRoutes($app): void
    {
        $plugin = $this;

        // OAI-PMH 2.0 endpoint — public, no admin auth.
        $app->get('/oai', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            return $plugin->oaiPmhAction($request, $response);
        });

        $app->post('/oai', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($plugin): ResponseInterface {
            return $plugin->oaiPmhAction($request, $response);
        });

        // UNIMARC direct download — admin/staff only.
        $app->get('/admin/books/{id}/unimarc.xml', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->downloadUnimarcXmlAction($request, $response, $args);
        });

        $app->get('/admin/books/{id}/unimarc.mrc', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->downloadUnimarcMrcAction($request, $response, $args);
        });

        // Digital-assets AJAX endpoints — admin/staff only.
        $app->post('/admin/api/books/{id}/digital-assets', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->digitalAssetAddAction($request, $response, $args);
        });

        $app->post('/admin/api/books/{id}/digital-assets/{aid}/delete', function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($plugin): ResponseInterface {
            return $plugin->digitalAssetDeleteAction($request, $response, $args);
        });
    }

    // ── OAI-PMH dispatcher ────────────────────────────────────────────────────

    public function oaiPmhAction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $params = $request->getQueryParams();
        if ($request->getMethod() === 'POST') {
            $body   = (array) ($request->getParsedBody() ?? []);
            $params = array_merge($params, $body);
        }

        // Before answering anything (Identify included): a per-set source
        // enabled after this plugin needs its deletion trigger in place
        // before any of its records can reach a harvester.
        $this->healMissingTriggers();

        // Purge expired tokens probabilistically (1% chance) to avoid per-request overhead.
        if (random_int(0, 99) === 0) {
            $this->purgeExpiredTokens();
        }

        $verb    = (string) ($params['verb'] ?? '');
        $now     = gmdate('Y-m-d\TH:i:s\Z');
        // FIX F059: OAI baseURL must be stable & not Host-header-spoofable —
        // an attacker who can set the HTTP Host header could otherwise inject
        // arbitrary domains into the OAI identifier scheme (oai:{host}:book:{id})
        // and the <baseURL>/<request> response elements, poisoning downstream
        // harvester caches. absoluteUrl() prefers APP_CANONICAL_URL when set;
        // when it isn't, we log a one-shot warning so the operator knows the
        // server is exposed to Host-header spoofing.
        $baseUrl = $this->oaiBaseUrl();
        $host    = parse_url($baseUrl, PHP_URL_HOST) ?: 'localhost';

        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->setIndent(true);
        $xw->startDocument('1.0', 'UTF-8');
        $xw->startElementNs(null, 'OAI-PMH', 'http://www.openarchives.org/OAI/2.0/');
        $xw->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            'http://www.openarchives.org/OAI/2.0/ http://www.openarchives.org/OAI/2.0/OAI-PMH.xsd');

        $xw->writeElement('responseDate', $now);

        static $validVerbs = ['Identify', 'ListMetadataFormats', 'ListRecords',
                               'GetRecord', 'ListIdentifiers', 'ListSets'];
        $verbIsValid   = in_array($verb, $validVerbs, true);
        $argumentError = $verbIsValid ? $this->validateOaiArguments($verb, $params) : null;
        $isErrorResponse = !$verbIsValid || $argumentError !== null;

        $xw->startElement('request');
        if (!$isErrorResponse) {
            if ($verb !== '') { $xw->writeAttribute('verb', $verb); }
            foreach (['metadataPrefix', 'identifier', 'from', 'until', 'set', 'resumptionToken'] as $k) {
                if (!empty($params[$k])) { $xw->writeAttribute($k, (string) $params[$k]); }
            }
        }
        $xw->text($baseUrl);
        $xw->endElement(); // request

        if ($argumentError !== null) {
            [$code, $message] = $argumentError;
            $this->oaiError($xw, $code, $message);
        } else {
            match ($verb) {
                'Identify'            => $this->oaiIdentify($xw, $baseUrl, $host, $now),
                'ListMetadataFormats' => $this->oaiListMetadataFormats($xw, $params, $host),
                'ListRecords'         => $this->oaiListRecords($xw, $params, $host, false),
                'GetRecord'           => $this->oaiGetRecord($xw, $params, $host),
                'ListIdentifiers'     => $this->oaiListRecords($xw, $params, $host, true),
                'ListSets'            => $this->oaiListSets($xw),
                default               => $this->oaiError($xw, 'badVerb',
                    'Value of the verb argument is not a legal OAI-PMH verb, '
                    . 'the verb argument is missing, or the verb argument is repeated.'),
            };
        }

        $xw->endElement(); // OAI-PMH
        $xw->endDocument();

        $response->getBody()->write($xw->outputMemory());
        return $response->withHeader('Content-Type', 'text/xml; charset=utf-8');
    }

    /**
     * FIX F059: Build the OAI baseURL with explicit preference for
     * APP_CANONICAL_URL over Host-header-derived values. absoluteUrl() already
     * does this internally, but OAI-PMH responses are particularly sensitive
     * to host spoofing (the host ends up embedded in oai:{host}:... identifiers
     * that get cached by harvesters worldwide), so we additionally emit a
     * one-shot SecureLogger warning when APP_CANONICAL_URL is unset.
     */
    private function oaiBaseUrl(): string
    {
        $canonical = $_ENV['APP_CANONICAL_URL']
            ?? getenv('APP_CANONICAL_URL') ?: '';
        if (!is_string($canonical) || $canonical === '') {
            static $warned = false;
            if (!$warned) {
                SecureLogger::warning(
                    '[OaiPmhServer] APP_CANONICAL_URL not configured — OAI '
                    . 'baseURL will be derived from the HTTP Host header and '
                    . 'is therefore vulnerable to Host-header spoofing. Set '
                    . 'APP_CANONICAL_URL in .env to pin the OAI identifier scheme.'
                );
                $warned = true;
            }
        }
        return absoluteUrl('/oai');
    }

    /**
     * OAI-PMH requires verb-specific argument validation before dispatch.
     *
     * @param array<string, mixed> $params
     * @return array{0:string,1:string}|null
     */
    private function validateOaiArguments(string $verb, array $params): ?array
    {
        $allowedByVerb = [
            'Identify'            => ['verb'],
            'ListMetadataFormats' => ['verb', 'identifier'],
            'ListSets'            => ['verb', 'resumptionToken'],
            'ListRecords'         => ['verb', 'metadataPrefix', 'from', 'until', 'set', 'resumptionToken'],
            'ListIdentifiers'     => ['verb', 'metadataPrefix', 'from', 'until', 'set', 'resumptionToken'],
            'GetRecord'           => ['verb', 'identifier', 'metadataPrefix'],
        ];

        $allowed = $allowedByVerb[$verb] ?? ['verb'];
        foreach (array_keys($params) as $key) {
            if (!in_array((string) $key, $allowed, true)) {
                return ['badArgument', 'The request includes illegal arguments for this OAI-PMH verb.'];
            }
        }

        if ($verb === 'ListSets' && !empty($params['resumptionToken'])) {
            return ['badResumptionToken', 'This repository does not support resumption tokens for ListSets.'];
        }

        if ($verb === 'GetRecord') {
            if (empty($params['identifier']) || empty($params['metadataPrefix'])) {
                return ['badArgument', 'GetRecord requires identifier and metadataPrefix arguments.'];
            }
        }

        if ($verb === 'ListRecords' || $verb === 'ListIdentifiers') {
            $hasToken = !empty($params['resumptionToken']);
            if ($hasToken) {
                foreach (['metadataPrefix', 'from', 'until', 'set'] as $exclusiveArg) {
                    if (!empty($params[$exclusiveArg])) {
                        return ['badArgument', 'resumptionToken must not be combined with other selective arguments.'];
                    }
                }
            } elseif (empty($params['metadataPrefix'])) {
                return ['badArgument', $verb . ' requires metadataPrefix unless resumptionToken is supplied.'];
            }

            $from = (string) ($params['from'] ?? '');
            $until = (string) ($params['until'] ?? '');
            if ($from !== '' && !$this->isValidOaiDate($from)) {
                return ['badArgument', 'Invalid from date format. Use YYYY-MM-DD or YYYY-MM-DDThh:mm:ssZ.'];
            }
            if ($until !== '' && !$this->isValidOaiDate($until)) {
                return ['badArgument', 'Invalid until date format. Use YYYY-MM-DD or YYYY-MM-DDThh:mm:ssZ.'];
            }
            if ($from !== '' && $until !== '') {
                if ($this->dateGranularity($from) !== $this->dateGranularity($until)) {
                    return ['badArgument', 'from and until must use the same granularity.'];
                }
                if ($this->oaiDateTimestamp($from) > $this->oaiDateTimestamp($until)) {
                    return ['badArgument', 'from must not be later than until.'];
                }
            }
        }

        return null;
    }

    private function isValidOaiDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            [$y, $m, $d] = array_map('intval', explode('-', $value));
            return checkdate($m, $d, $y);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) !== 1) {
            return false;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value);
        return $dt instanceof \DateTimeImmutable
            && $dt->format('Y-m-d\TH:i:s\Z') === $value;
    }

    private function dateGranularity(string $value): string
    {
        return str_contains($value, 'T') ? 'seconds' : 'days';
    }

    /**
     * A validated OAI date (UTC, day or seconds granularity) as a local-time
     * MySQL DATETIME. Day granularity covers the whole UTC day: `from` starts
     * at 00:00:00Z, `until` ends at 23:59:59Z.
     */
    private function oaiDateToLocal(string $value, bool $isUntil): string
    {
        $utcText = strlen($value) === 10
            ? $value . ($isUntil ? ' 23:59:59' : ' 00:00:00')
            : str_replace(['T', 'Z'], [' ', ''], $value);
        $utc = new \DateTimeImmutable($utcText, new \DateTimeZone('UTC'));
        return $utc->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    private function oaiDateTimestamp(string $value): int
    {
        $mysql = str_replace(['T', 'Z'], [' ', ''], $value);
        return strtotime($mysql) ?: 0;
    }

    // ── Identify ──────────────────────────────────────────────────────────────

    /**
     * earliestDatestamp: "the guaranteed lower limit of all datestamps
     * recording changes, modifications, or deletions in the repository"
     * (OAI-PMH 2.0 §4.2).
     *
     * So it is the smallest datestamp any response can carry, deleted headers
     * included, and not the creation date of the oldest live book: a harvester
     * that starts at from=earliestDatestamp would otherwise never be told
     * about a deletion dated before it. Taken from the union the list verbs
     * read, across every set, including titles withdrawn from the catalogue.
     *
     * A static epoch stands in for an empty repository, never the current time.
     */
    private function earliestDatestamp(): string
    {
        $fallback = '1970-01-01T00:00:00Z';

        [$union, $types, $vals] = $this->harvestUnion(
            [
                'book'          => true,
                'archival_unit' => $this->isArchivesSetExposed(),
                'periodical'    => $this->isPeriodicalsSetExposed(),
            ],
            null,
            null
        );
        if ($union === null) {
            return $fallback;
        }

        $stmt = $this->db->prepare("SELECT MIN(_datestamp) AS e FROM ($union) AS _combined");
        if ($stmt === false) {
            return $fallback;
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$vals);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        if (empty($row['e'])) {
            return $fallback;
        }

        // Same local → UTC conversion as recordDatestamp().
        $ts = strtotime((string) $row['e']);
        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : $fallback;
    }

    private function oaiIdentify(\XMLWriter $xw, string $baseUrl, string $host, string $now): void
    {
        $earliest = $this->earliestDatestamp();

        $cfg       = \App\Support\ConfigStore::all();
        $repoName  = trim((string) ($cfg['app']['name'] ?? '')) ?: 'Pinakes';
        $adminMail = trim((string) ($cfg['mail']['from_email'] ?? '')) ?: 'admin@localhost';

        $xw->startElement('Identify');
        $xw->writeElement('repositoryName', $repoName . ' — ' . __('Catalogo della biblioteca'));
        $xw->writeElement('baseURL', $baseUrl);
        $xw->writeElement('protocolVersion', '2.0');
        $xw->writeElement('adminEmail', $adminMail);
        $xw->writeElement('earliestDatestamp', $earliest);
        // FIX F058: only advertise persistent deletion tracking when the
        // underlying triggers are actually installed. On hosts where TRIGGER
        // privilege is missing (shared cPanel/etc.) we downgrade to 'no' so
        // harvesters don't expect tombstones we cannot supply.
        $xw->writeElement('deletedRecord', $this->hasActiveTriggers() ? 'persistent' : 'no');
        $xw->writeElement('granularity', 'YYYY-MM-DDThh:mm:ssZ');

        // oai-identifier description (OAI Implementation Guidelines §2.1)
        $xw->startElement('description');
        $xw->startElementNs(null, 'oai-identifier', 'http://www.openarchives.org/OAI/2.0/oai-identifier');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            'http://www.openarchives.org/OAI/2.0/oai-identifier ' .
            'http://www.openarchives.org/OAI/2.0/oai-identifier.xsd');
        $xw->writeElement('scheme', 'oai');
        $xw->writeElement('repositoryIdentifier', $host);
        $xw->writeElement('delimiter', ':');
        $xw->writeElement('sampleIdentifier', 'oai:' . $host . ':book:1');
        $xw->endElement(); // oai-identifier
        $xw->endElement(); // description

        $xw->endElement(); // Identify
    }

    // ── ListMetadataFormats ───────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $params
     */
    private function oaiListMetadataFormats(\XMLWriter $xw, array $params, string $host): void
    {
        $identifier = (string) ($params['identifier'] ?? '');
        $entityType = null; // null = no identifier filter; 'book' or 'archival_unit'
        if ($identifier !== '') {
            // Validate identifier refers to a known item (book or archival_unit).
            // A deleted record still exists for OAI-PMH (persistent deletion
            // tracking): its formats are listed, never idDoesNotExist.
            $resolved = $this->resolveIdentifier($identifier, $host)
                ?? $this->resolveDeletedIdentifier($identifier, $host);
            if ($resolved === null) {
                $this->oaiError($xw, 'idDoesNotExist',
                    'The value of the identifier argument is unknown or illegal in this repository.');
                return;
            }
            $entityType = (string) ($resolved['_entity'] ?? 'book');
        }

        // Phase 6: `ric-o` is only meaningful when the Archives plugin
        // is active AND the archival_units table exists — same gate as
        // the `archives` setSpec. If the gate is closed we strip the
        // format from the discovery response entirely so harvesters
        // don't probe an endpoint that will respond cannotDisseminate.
        $ricExposed = $this->isArchivesSetExposed();

        $xw->startElement('ListMetadataFormats');

        foreach ($this->metadataFormats() as $fmt) {
            // Global gate: ric-o is only advertised when the archives
            // set is exposed. Applies regardless of identifier — a
            // closed gate must never leak the format on discovery,
            // even for an archival_unit identifier (the GetRecord /
            // ListRecords paths would otherwise respond
            // cannotDisseminateFormat after announcing it here).
            if ($fmt['prefix'] === 'ric-o' && !$ricExposed) {
                continue;
            }
            // archival_unit records support oai_dc and (when archives is
            // active) ric-o. All other formats are book-only.
            if ($entityType === 'archival_unit'
                && $fmt['prefix'] !== 'oai_dc'
                && $fmt['prefix'] !== 'ric-o') {
                continue;
            }
            // Inverse: book identifiers MUST NOT advertise ric-o.
            if ($entityType === 'book' && $fmt['prefix'] === 'ric-o') {
                continue;
            }
            // Issue #140: periodical mastheads are oai_dc-only; advertising
            // anything else here would be answered with cannotDisseminateFormat.
            if ($entityType === 'periodical' && $fmt['prefix'] !== 'oai_dc') {
                continue;
            }
            $xw->startElement('metadataFormat');
            $xw->writeElement('metadataPrefix', $fmt['prefix']);
            $xw->writeElement('schema', $fmt['schema']);
            $xw->writeElement('metadataNamespace', $fmt['namespace']);
            $xw->endElement();
        }

        $xw->endElement(); // ListMetadataFormats
    }

    /**
     * @return list<array{prefix:string, schema:string, namespace:string}>
     */
    private function metadataFormats(): array
    {
        return [
            [
                'prefix'    => 'oai_dc',
                'schema'    => 'http://www.openarchives.org/OAI/2.0/oai_dc.xsd',
                'namespace' => 'http://www.openarchives.org/OAI/2.0/oai_dc/',
            ],
            [
                'prefix'    => 'marcxml',
                'schema'    => 'http://www.loc.gov/standards/marcxml/schema/MARC21slim.xsd',
                'namespace' => 'http://www.loc.gov/MARC21/slim',
            ],
            [
                'prefix'    => 'mods',
                'schema'    => 'http://www.loc.gov/standards/mods/v3/mods-3-7.xsd',
                'namespace' => 'http://www.loc.gov/mods/v3',
            ],
            [
                'prefix'    => 'mag',
                'schema'    => self::MAG_SCHEMA,
                'namespace' => self::MAG_NS,
            ],
            [
                'prefix'    => 'unimarc',
                'schema'    => self::SCHEMA_MARCXCHANGE,
                'namespace' => self::NS_MARCXCHANGE,
            ],
            // Phase 6 (v0.7.12): RiC-O is exposed as a metadataPrefix for
            // archival_unit records. The schema URL is the ICA-hosted
            // OWL ontology document; clients perform shape validation
            // out-of-band since RDF/XML is not XSD-validatable.
            [
                'prefix'    => 'ric-o',
                'schema'    => 'https://www.ica.org/standards/RiC/RiC-O_v1-0.rdf',
                'namespace' => 'https://www.ica.org/standards/RiC/ontology#',
            ],
        ];
    }

    // ── ListSets ──────────────────────────────────────────────────────────────

    private function oaiListSets(\XMLWriter $xw): void
    {
        $xw->startElement('ListSets');

        $xw->startElement('set');
        $xw->writeElement('setSpec', 'books');
        $xw->writeElement('setName', __('Biblioteca — Catalogo libri'));
        $xw->endElement();

        // FIX F060: previously advertised the `archives` setSpec based solely
        // on archival_units TABLE existence, but the table persists across
        // archives-plugin deactivate cycles (drop-on-uninstall only). That
        // meant we'd advertise an empty set to harvesters whenever the plugin
        // was deactivated-but-not-uninstalled, breaking OAI consumers that
        // route harvest jobs by setSpec. Now we require BOTH the plugin to
        // be active AND the table to exist (the AND keeps us defensive
        // against fresh-activate races where the plugin row is flipped before
        // its schema is ready).
        if ($this->isArchivesSetExposed()) {
            $xw->startElement('set');
            $xw->writeElement('setSpec', 'archives');
            $xw->writeElement('setName', __('Archivio — Unità archivistiche'));
            $xw->endElement();
        }

        // Issue #140: periodical mastheads (emeroteca_testate) are exposed as
        // their own set so SBN/discovery harvesters can pick up ISSN-bearing
        // serials, which the books set structurally cannot carry. Same
        // plugin-active AND table-exists gate as `archives`: when the
        // Emeroteca plugin is absent or deactivated the set simply does not
        // appear (no empty set advertised to harvesters).
        if ($this->isPeriodicalsSetExposed()) {
            $xw->startElement('set');
            $xw->writeElement('setSpec', 'periodicals');
            $xw->writeElement('setName', __('Emeroteca — Testate periodiche'));
            $xw->endElement();
        }

        $xw->endElement(); // ListSets
    }

    /**
     * Issue #140 gate: `periodicals` setSpec exposure. Mirrors
     * isArchivesSetExposed() exactly — the Emeroteca plugin must be ACTIVE
     * and emeroteca_testate must exist. On PluginManager failure we degrade
     * to the table-existence check so an in-flight upgrade cannot break OAI.
     */
    private function isPeriodicalsSetExposed(): bool
    {
        if ($this->periodicalsExposedCache !== null) {
            return $this->periodicalsExposedCache;
        }

        $pluginActive = null;
        try {
            $pm = new \App\Support\PluginManager($this->db, $this->hookManager);
            $pluginActive = $pm->isActive('emeroteca');
        } catch (\Throwable $e) {
            SecureLogger::warning(
                '[OaiPmhServer] PluginManager::isActive(emeroteca) failed, '
                . 'falling back to table-existence check: ' . $e->getMessage()
            );
        }

        $tableExists = $this->periodicalsTableExists();

        if ($pluginActive === null) {
            $this->periodicalsExposedCache = $tableExists;
            return $tableExists;
        }
        $this->periodicalsExposedCache = $pluginActive && $tableExists;

        return $this->periodicalsExposedCache;
    }

    /** Cached INFORMATION_SCHEMA probe for emeroteca_testate. */
    private function periodicalsTableExists(): bool
    {
        if ($this->periodicalsTableCache !== null) {
            return $this->periodicalsTableCache;
        }
        $exists = false;
        $chk = $this->db->query(
            "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'emeroteca_testate'"
        );
        if ($chk instanceof \mysqli_result) {
            $row = $chk->fetch_assoc();
            $chk->free();
            $exists = ((int) ($row['c'] ?? 0)) > 0;
        }

        return $this->periodicalsTableCache = $exists;
    }

    /** setSpec advertised in record headers for one internal entity name. */
    private function setSpecForEntity(string $entity): string
    {
        return match ($entity) {
            'archival_unit' => 'archives',
            'periodical'    => 'periodicals',
            default         => 'books',
        };
    }

    /**
     * FIX F060 helper: archives setSpec exposure gate.
     * Plugin-active check uses PluginManager::isActive() (per-process cached).
     * If the PluginManager construction fails for any reason (DI edge cases
     * during install/upgrade) we fall back to the table-existence check so
     * we don't break OAI mid-upgrade.
     */
    private function isArchivesSetExposed(): bool
    {
        // FIX F009: per-request memoization. ListMetadataFormats +
        // GetRecord + ListRecords all call this gate within a single
        // OAI request; without caching that's ≥3 PluginManager
        // constructions + ≥3 I_S queries per request. Cache is reset
        // by virtue of new plugin instance per HTTP request.
        if ($this->ricExposedCache !== null) {
            return $this->ricExposedCache;
        }

        $pluginActive = null;
        try {
            $pm = new \App\Support\PluginManager($this->db, $this->hookManager);
            $pluginActive = $pm->isActive('archives');
        } catch (\Throwable $e) {
            SecureLogger::warning(
                '[OaiPmhServer] PluginManager::isActive(archives) failed, '
                . 'falling back to table-existence check: ' . $e->getMessage()
            );
        }

        $tableExists = false;
        $chk = $this->db->query(
            "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'archival_units'"
        );
        if ($chk instanceof \mysqli_result) {
            $row = $chk->fetch_assoc();
            $chk->free();
            $tableExists = ((int) ($row['c'] ?? 0)) > 0;
        }

        // If we couldn't read plugin state, defer to legacy behavior (table-only).
        if ($pluginActive === null) {
            $this->ricExposedCache = $tableExists;
            return $tableExists;
        }
        $this->ricExposedCache = $pluginActive && $tableExists;
        return $this->ricExposedCache;
    }

    // ── ListRecords / ListIdentifiers ─────────────────────────────────────────

    /**
     * @param array<string, mixed> $params
     */
    private function oaiListRecords(
        \XMLWriter $xw,
        array $params,
        string $host,
        bool $identifiersOnly
    ): void {
        $metadataPrefix = (string) ($params['metadataPrefix'] ?? '');
        $from           = (string) ($params['from']           ?? '');
        $until          = (string) ($params['until']          ?? '');
        $set            = (string) ($params['set']            ?? '');
        $tokenStr       = (string) ($params['resumptionToken'] ?? '');

        // Resumption token overrides all other params.
        $tokenComposition = null;
        if ($tokenStr !== '') {
            $payload = $this->loadResumptionToken($tokenStr);
            if ($payload === null) {
                $this->oaiError($xw, 'badResumptionToken',
                    'The value of the resumptionToken argument is invalid or expired.');
                return;
            }
            $metadataPrefix   = $payload['metadataPrefix'];
            $from             = $payload['from'];
            $until            = $payload['until'];
            $set              = $payload['set'];
            $cursor           = $payload['cursor'];
            $tokenComposition = $payload['composition'];
        } else {
            $cursor = 0;
        }

        $validPrefixes = ['oai_dc', 'marcxml', 'mods', 'mag', 'unimarc', 'ric-o'];
        if ($metadataPrefix === '' || !in_array($metadataPrefix, $validPrefixes, true)) {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The metadata format identified by the value given for the metadataPrefix '
                . 'argument is not supported by the item or by the repository.');
            return;
        }

        // Phase 6: `ric-o` is only meaningful when the Archives plugin
        // is installed AND has opted in to OAI exposure. Without this
        // gate, callers could request `metadataPrefix=ric-o` against a
        // repository that doesn't advertise the format in
        // ListMetadataFormats — a contract violation that could leak
        // (or crash on) archival entities the operator never wired up.
        if ($metadataPrefix === 'ric-o' && !$this->isArchivesSetExposed()) {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'metadataPrefix=ric-o is not available — archives module is not exposed.');
            return;
        }

        // `periodicals` is only a legal set while the Emeroteca bridge is
        // exposed; otherwise it falls through to noRecordsMatch exactly like
        // any other unknown setSpec.
        // Same rule for `archives`: legal only while the Archives plugin is
        // active (ListSets advertises it under the same gate).
        $validSets = ['', 'books'];
        if ($this->isArchivesSetExposed()) {
            $validSets[] = 'archives';
        }
        if ($this->isPeriodicalsSetExposed()) {
            $validSets[] = 'periodicals';
        }
        if (!in_array($set, $validSets, true)) {
            $this->oaiError($xw, 'noRecordsMatch',
                'No records match the specified set.');
            return;
        }

        if ($from !== '' && !$this->isValidOaiDate($from)) {
            $this->oaiError($xw, 'badArgument', 'Invalid from date format. Use YYYY-MM-DD or YYYY-MM-DDThh:mm:ssZ.');
            return;
        }
        if ($until !== '' && !$this->isValidOaiDate($until)) {
            $this->oaiError($xw, 'badArgument', 'Invalid until date format. Use YYYY-MM-DD or YYYY-MM-DDThh:mm:ssZ.');
            return;
        }
        if ($from !== '' && $until !== '' && $this->oaiDateTimestamp($from) > $this->oaiDateTimestamp($until)) {
            $this->oaiError($xw, 'badArgument', 'from must not be later than until.');
            return;
        }

        if ($set === 'archives' && $metadataPrefix !== 'oai_dc' && $metadataPrefix !== 'ric-o') {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The requested metadataPrefix is not supported for archival_unit records in this repository.');
            return;
        }
        // ric-o on the books set is meaningless — agents/units are archival entities.
        if ($set === 'books' && $metadataPrefix === 'ric-o') {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'metadataPrefix=ric-o is only available for archival_unit records (set=archives).');
            return;
        }
        // Periodical mastheads are disseminated as Dublin Core only: the
        // MARC/UNIMARC/MODS/MAG writers here are monograph-shaped (book row
        // columns) and MAG describes digitised objects.
        if ($set === 'periodicals' && $metadataPrefix !== 'oai_dc') {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The requested metadataPrefix is not supported for periodical records in this repository.');
            return;
        }

        // Normalise the UTC OAI dates to the local-time DATETIME the columns
        // hold (datestamps are emitted local → UTC by recordDatestamp(), so
        // the bound must make the opposite trip). Date-only values expand to
        // the inclusive UTC day boundaries first.
        $fromMysql  = $from !== '' ? $this->oaiDateToLocal($from, false) : null;
        $untilMysql = $until !== '' ? $this->oaiDateToLocal($until, true) : null;

        // Build the combined result set: active records + persistent deletions.
        // Non-DC formats are only available for book records on the unified endpoint.
        // ric-o is archival_unit-only; oai_dc is the only book/archives
        // shared format. For everything else default to the books set
        // when no explicit set was supplied.
        if ($set === '') {
            if ($metadataPrefix === 'ric-o') {
                $fetchSet = 'archives';
            } elseif ($metadataPrefix === 'oai_dc') {
                $fetchSet = '';
            } else {
                $fetchSet = 'books';
            }
        } else {
            $fetchSet = $set;
        }

        // FIX (issue #140 review): a resumption token is an OFFSET into a UNION
        // whose arms are decided by plugin-activation gates at request time.
        // Activating or deactivating Emeroteca/Archives between two pages moves
        // rows across the offset boundary and silently drops everything that
        // crossed it. Bind the token to the composition it was minted against
        // and refuse it when they disagree — the harvester restarts and gets a
        // complete harvest instead of a quietly incomplete one.
        $composition = $this->harvestComposition($fetchSet, $metadataPrefix);
        if ($tokenComposition !== null && $tokenComposition !== $composition) {
            $this->oaiError($xw, 'badResumptionToken',
                'The resumptionToken was issued against a different repository composition '
                . '(a content module was activated or deactivated during the harvest). '
                . 'Restart the harvest to obtain a complete result.');
            return;
        }

        $records = $this->fetchRecordsPage(
            $fetchSet,
            $fromMysql,
            $untilMysql,
            $cursor,
            self::PAGE_SIZE + 1,
            $metadataPrefix
        );

        // Determine whether there's a next page.
        $hasMore = count($records) > self::PAGE_SIZE;
        if ($hasMore) {
            array_pop($records);
        }

        if (empty($records) && $cursor === 0) {
            $this->oaiError($xw, 'noRecordsMatch',
                'The combination of the values of the from, until, set, and metadataPrefix arguments '
                . 'results in an empty list.');
            return;
        }

        // FIX (issue #140 review): records are rendered into a per-record
        // buffer and only merged into the response once they are complete.
        // A record whose metadata writer throws is discarded WHOLE — the old
        // code tried to unwind a half-open <metadata>/<record> with two
        // best-effort endElement() calls, which is guesswork about XMLWriter's
        // internal depth. It also lets us count what actually got emitted:
        // <ListRecords> with a resumptionToken and zero <record> children is
        // rejected by the OAI-PMH XSD (record has minOccurs=1), and strict
        // harvesters abort on it.
        $renderPage = function (array $records) use ($metadataPrefix, $host, $identifiersOnly): array {
            $xml     = '';
            $emitted = 0;
            foreach ($records as $rec) {
                $rw = new \XMLWriter();
                $rw->openMemory();
                $rw->setIndent(true);

                $isDeleted = ($rec['_status'] === 'deleted');
                if (!$identifiersOnly) {
                    $rw->startElement('record');
                }
                $rw->startElement('header');
                if ($isDeleted) {
                    $rw->writeAttribute('status', 'deleted');
                }
                $rw->writeElement('identifier', $this->buildOaiId($rec, $host));
                $rw->writeElement('datestamp', $this->recordDatestamp($rec));
                if (!$isDeleted) {
                    // Emit setSpec only for active records.
                    $rw->writeElement('setSpec', $this->setSpecForEntity((string) $rec['_entity']));
                }
                $rw->endElement(); // header

                if (!$identifiersOnly && !$isDeleted) {
                    try {
                        $rw->startElement('metadata');
                        $this->writeMetadata($rw, $rec, $metadataPrefix, $host);
                        $rw->endElement(); // metadata
                    } catch (CannotDisseminateFormatException $e) {
                        // This record type doesn't support the requested format.
                        // harvestArms() is supposed to keep such a record out of
                        // the page entirely, so reaching here means the arm
                        // policy and the writers disagree: log it, drop the
                        // partial buffer, move on.
                        \App\Support\SecureLogger::warning('OAI-PMH skipped record: format not disseminable', [
                            'metadataPrefix' => $metadataPrefix,
                            'entity'         => $rec['_entity'] ?? null,
                            'id'             => $rec['id'] ?? null,
                        ]);
                        continue;
                    } catch (\Throwable $e) {
                        \App\Support\SecureLogger::warning('OAI-PMH skipped malformed record metadata', [
                            'metadataPrefix' => $metadataPrefix,
                            'entity' => $rec['_entity'] ?? null,
                            'id' => $rec['id'] ?? null,
                            'error' => $e->getMessage(),
                        ]);
                        continue;
                    }
                }

                if (!$identifiersOnly) {
                    $rw->endElement(); // record
                }

                $xml .= $rw->outputMemory();
                $emitted++;
            }

            return [$xml, $emitted];
        };

        [$recordsXml, $emitted] = $renderPage($records);

        // Every record on this page was unrenderable. Rather than emit a page
        // that no XSD-validating harvester will accept, walk forward until a
        // disseminable record or the actual end. An arbitrary cutoff would
        // falsely signal exhaustion and hide all subsequent valid records.
        while ($emitted === 0 && $hasMore) {
            $cursor += self::PAGE_SIZE;
            $records = $this->fetchRecordsPage(
                $fetchSet,
                $fromMysql,
                $untilMysql,
                $cursor,
                self::PAGE_SIZE + 1,
                $metadataPrefix
            );
            $hasMore = count($records) > self::PAGE_SIZE;
            if ($hasMore) {
                array_pop($records);
            }
            [$recordsXml, $emitted] = $renderPage($records);
        }

        if ($emitted === 0) {
            \App\Support\SecureLogger::warning('OAI-PMH: no disseminable record on this page', [
                'metadataPrefix' => $metadataPrefix,
                'set'            => $fetchSet,
                'cursor'         => $cursor,
            ]);
            $this->oaiError($xw, 'noRecordsMatch',
                'The combination of the values of the from, until, set, and metadataPrefix arguments '
                . 'results in an empty list.');
            return;
        }

        $verbElement = $identifiersOnly ? 'ListIdentifiers' : 'ListRecords';
        $xw->startElement($verbElement);
        $xw->writeRaw($recordsXml);

        // Resumption token — always emit the element with cursor + expirationDate,
        // even on the last page (empty text content when no more pages).
        $nextCursor = $cursor + self::PAGE_SIZE;
        $xw->startElement('resumptionToken');
        $xw->writeAttribute('expirationDate', gmdate('Y-m-d\TH:i:s\Z', time() + self::TOKEN_TTL));
        $xw->writeAttribute('cursor', (string) $cursor);
        if ($hasMore) {
            $newToken = $this->saveResumptionToken(
                $metadataPrefix,
                $from,
                $until,
                $set,
                $nextCursor,
                $composition
            );
            $xw->text($newToken);
        }
        $xw->endElement(); // resumptionToken

        $xw->endElement(); // ListRecords / ListIdentifiers
    }

    // ── GetRecord ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $params
     */
    private function oaiGetRecord(\XMLWriter $xw, array $params, string $host): void
    {
        $identifier     = (string) ($params['identifier']     ?? '');
        $metadataPrefix = (string) ($params['metadataPrefix'] ?? '');

        if ($identifier === '' || $metadataPrefix === '') {
            $this->oaiError($xw, 'badArgument',
                'The request includes illegal arguments, is missing required arguments, '
                . 'includes a repeated argument, or values for arguments have an illegal syntax.');
            return;
        }

        $validPrefixes = ['oai_dc', 'marcxml', 'mods', 'mag', 'unimarc', 'ric-o'];
        if (!in_array($metadataPrefix, $validPrefixes, true)) {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The metadata format identified by the value given for the metadataPrefix '
                . 'argument is not supported by the item or by the repository.');
            return;
        }

        // Phase 6: `ric-o` requires the Archives plugin to be installed
        // and exposed via OAI. Gate identical to oaiListRecords —
        // refuse the format upfront rather than risk leaking archival
        // entities that the operator hasn't chosen to publish.
        if ($metadataPrefix === 'ric-o' && !$this->isArchivesSetExposed()) {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'metadataPrefix=ric-o is not available — archives module is not exposed.');
            return;
        }

        $rec = $this->resolveIdentifier($identifier, $host);
        if ($rec === null) {
            // Check if it's a deleted record.
            $rec = $this->resolveDeletedIdentifier($identifier, $host);
        }
        // One deleted-header writer for both sources: a tombstone table row and
        // a book withdrawn by the desiderata flag (which resolveIdentifier()
        // reports with _status = 'deleted') produce the same answer.
        if ($rec !== null && ($rec['_status'] ?? '') === 'deleted') {
            $xw->startElement('GetRecord');
            $xw->startElement('record');
            $xw->startElement('header');
            $xw->writeAttribute('status', 'deleted');
            $xw->writeElement('identifier', $identifier);
            $xw->writeElement('datestamp', $this->recordDatestamp($rec));
            $xw->endElement(); // header
            $xw->endElement(); // record
            $xw->endElement(); // GetRecord
            return;
        }
        if ($rec === null) {
            $this->oaiError($xw, 'idDoesNotExist',
                'The value of the identifier argument is unknown or illegal in this repository.');
            return;
        }

        if ($rec['_entity'] === 'archival_unit'
            && $metadataPrefix !== 'oai_dc'
            && $metadataPrefix !== 'ric-o') {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The requested metadataPrefix is not supported for archival_unit records in this repository.');
            return;
        }
        if ($rec['_entity'] === 'book' && $metadataPrefix === 'ric-o') {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'metadataPrefix=ric-o is only available for archival_unit records.');
            return;
        }
        if ($rec['_entity'] === 'periodical' && $metadataPrefix !== 'oai_dc') {
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The requested metadataPrefix is not supported for periodical records in this repository.');
            return;
        }

        $datestamp = $this->recordDatestamp($rec);

        $xw->startElement('GetRecord');
        $xw->startElement('record');
        $xw->startElement('header');
        $xw->writeElement('identifier', $identifier);
        $xw->writeElement('datestamp', $datestamp);
        $xw->writeElement('setSpec', $this->setSpecForEntity((string) $rec['_entity']));
        $xw->endElement(); // header

        try {
            $xw->startElement('metadata');
            $this->writeMetadata($xw, $rec, $metadataPrefix, $host);
            $xw->endElement(); // metadata
        } catch (CannotDisseminateFormatException $e) {
            // FIX (CR full review): close the still-open <metadata>,
            // <record> and <GetRecord> elements before emitting the
            // top-level <error>. Without this the response is not
            // well-formed XML when CannotDisseminateFormatException
            // fires after startElement('metadata') has already opened
            // the inner subtree.
            try { $xw->endElement(); } catch (\Throwable $ignored) {} // metadata
            try { $xw->endElement(); } catch (\Throwable $ignored) {} // record
            try { $xw->endElement(); } catch (\Throwable $ignored) {} // GetRecord
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'The requested metadataPrefix is not supported for this record type.');
            return;
        } catch (\Throwable $e) {
            // FIX (L1-F5 / OAI sibling): symmetrical generic-Throwable
            // catch matching oaiListRecords (line ~1108). Any unexpected
            // error inside writeMetadata (UTF-8 XMLWriter error,
            // RuntimeException from RicJsonLdBuilder, etc.) would
            // otherwise propagate with <metadata>/<record>/<GetRecord>
            // half-open, breaking the response. Mirror the close sequence
            // and surface as cannotDisseminateFormat so the harvester
            // can recover.
            \App\Support\SecureLogger::warning('OAI-PMH GetRecord writeMetadata threw', [
                'metadataPrefix' => $metadataPrefix,
                'entity'         => $rec['_entity'] ?? null,
                'id'             => $rec['id'] ?? null,
                'error'          => $e->getMessage(),
            ]);
            try { $xw->endElement(); } catch (\Throwable $ignored) {} // metadata
            try { $xw->endElement(); } catch (\Throwable $ignored) {} // record
            try { $xw->endElement(); } catch (\Throwable $ignored) {} // GetRecord
            $this->oaiError($xw, 'cannotDisseminateFormat',
                'Internal error rendering metadata for this record.');
            return;
        }

        $xw->endElement(); // record
        $xw->endElement(); // GetRecord
    }

    // ── Metadata format dispatcher ────────────────────────────────────────────

    /**
     * @param array<string, mixed> $rec
     */
    private function writeMetadata(\XMLWriter $xw, array $rec, string $metadataPrefix, string $host = 'localhost'): void
    {
        if ($rec['_entity'] === 'archival_unit') {
            $this->writeArchivalUnitMetadata($xw, $rec, $metadataPrefix, $host);
            return;
        }

        if ($rec['_entity'] === 'periodical') {
            $this->writePeriodicalMetadata($xw, $rec, $metadataPrefix, $host);
            return;
        }

        // Books — use pre-fetched related data when available (batch path from fetchRecordsPage),
        // otherwise fall back to individual queries (GetRecord / direct download paths).
        $bookId    = (int) $rec['id'];
        $authors   = array_key_exists('_authors', $rec)
            ? (array) $rec['_authors']
            : $this->fetchAuthorsForBook($bookId);
        // Multi-publisher (issue #143): a list of publishers, ordered. Falls back
        // to the single primary publisher (editore_id) on pre-#143 data.
        $publishers = array_key_exists('_publishers', $rec) && is_array($rec['_publishers'])
            ? $rec['_publishers']
            : $this->fetchPublishersForBook($bookId, !empty($rec['editore_id']) ? (int) $rec['editore_id'] : null);
        $genre     = array_key_exists('_genre', $rec)
            ? (is_array($rec['_genre']) ? $rec['_genre'] : null)
            : (!empty($rec['genere_id']) ? $this->fetchGenre((int) $rec['genere_id']) : null);

        match ($metadataPrefix) {
            'oai_dc'  => $this->writeBookOaiDc($xw, $rec, $authors, $publishers, $genre, $host),
            'marcxml' => $this->writeBookMarcXml($xw, $rec, $authors, $publishers, $genre),
            'mods'    => $this->writeBookMods($xw, $rec, $authors, $publishers, $genre),
            'mag'     => $this->writeBookMag($xw, $rec, $authors, $publishers, $genre),
            'unimarc' => $this->writeBookUnimarc($xw, $rec, $authors, $publishers, $genre),
            default   => null,
        };
    }

    // ── oai_dc for books ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>             $row
     * @param list<array<string, mixed>>        $authors
     * @param list<array<string, mixed>>        $publishers
     * @param array<string, mixed>|null         $genre
     */
    private function writeBookOaiDc(
        \XMLWriter $xw,
        array $row,
        array $authors,
        array $publishers,
        ?array $genre,
        string $host = 'localhost'
    ): void {
        $xw->startElementNs('oai_dc', 'dc', 'http://www.openarchives.org/OAI/2.0/oai_dc/');
        $xw->writeAttributeNs('xmlns', 'dc', null, 'http://purl.org/dc/elements/1.1/');
        $xw->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            'http://www.openarchives.org/OAI/2.0/oai_dc/ http://www.openarchives.org/OAI/2.0/oai_dc.xsd');

        // dc:title
        $title = (string) ($row['titolo'] ?? '');
        if (!empty($row['sottotitolo'])) {
            $title .= ' : ' . (string) $row['sottotitolo'];
        }
        $xw->writeElementNs('dc', 'title', null, $title);

        // Creators and other contributors have distinct Dublin Core semantics.
        foreach ($authors as $a) {
            $role = (string) ($a['ruolo'] ?? '');
            $element = in_array($role, ['principale', 'co-autore'], true) ? 'creator' : 'contributor';
            $xw->writeElementNs('dc', $element, null, (string) $a['nome']);
        }

        // dc:subject (genre + keywords)
        if ($genre !== null && !empty($genre['nome'])) {
            $xw->writeElementNs('dc', 'subject', null, (string) $genre['nome']);
        }
        if (!empty($row['parole_chiave'])) {
            foreach (explode(',', (string) $row['parole_chiave']) as $kw) {
                $kw = trim($kw);
                if ($kw !== '') { $xw->writeElementNs('dc', 'subject', null, $kw); }
            }
        }

        // dc:description
        $desc = !empty($row['descrizione_plain']) ? $row['descrizione_plain'] : ($row['descrizione'] ?? '');
        if ($desc !== '') {
            $xw->writeElementNs('dc', 'description', null, strip_tags((string) $desc));
        }

        // dc:publisher — repeatable in Dublin Core (one element per publisher).
        foreach ($publishers as $pub) {
            if (!empty($pub['nome'])) {
                $xw->writeElementNs('dc', 'publisher', null, (string) $pub['nome']);
            }
        }

        // Legacy safety-net columns are exported only when that role has not
        // already been represented by an entity above.
        $entityRoles = array_map(static fn (array $a): string => (string) ($a['ruolo'] ?? ''), $authors);
        foreach (['traduttore', 'illustratore', 'curatore'] as $col) {
            if (!empty($row[$col]) && !in_array($col, $entityRoles, true)) {
                $xw->writeElementNs('dc', 'contributor', null, (string) $row[$col]);
            }
        }

        // dc:date
        if (!empty($row['anno_pubblicazione'])) {
            $xw->writeElementNs('dc', 'date', null, (string) $row['anno_pubblicazione']);
        }

        // dc:type — DCMI Type Vocabulary term for the media type
        $xw->writeElementNs('dc', 'type', null, $this->dcmiType((string) ($row['tipo_media'] ?? 'libro')));

        // dc:format
        if (!empty($row['formato'])) {
            $xw->writeElementNs('dc', 'format', null, (string) $row['formato']);
        }

        // dc:identifier — OAI identifier first, then all available ISBNs/EAN
        $xw->writeElementNs('dc', 'identifier', null, 'oai:' . $host . ':book:' . $row['id']);
        foreach (['isbn13', 'isbn10', 'ean'] as $col) {
            if (!empty($row[$col])) {
                $xw->writeElementNs('dc', 'identifier', null, (string) $row[$col]);
            }
        }

        // dc:language — ISO 639-2 code per language (free text kept when unknown)
        foreach ($this->languageList((string) ($row['lingua'] ?? '')) as $language) {
            $xw->writeElementNs('dc', 'language', null, $this->languageCode($language) ?? $language);
        }

        $xw->endElement(); // oai_dc:dc
    }

    // ── MARCXML for books ─────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>             $row
     * @param list<array<string, mixed>>        $authors
     * @param list<array<string, mixed>>        $publishers
     * @param array<string, mixed>|null         $genre
     */
    private function writeBookMarcXml(
        \XMLWriter $xw,
        array $row,
        array $authors,
        array $publishers,
        ?array $genre
    ): void {
        // The MARC 21 record itself comes from the shared builder, which the
        // bulk MARC export also uses (App\Support\Marc\BookMarcBuilder).
        $record = BookMarcBuilder::marc21($row, $authors, $publishers, $genre);

        $xw->startElementNs(null, 'record', MarcXmlWriter::NS_MARC21);
        // Declared on the record itself, as oai_dc and UNIMARC do: the record
        // stays a valid document when a harvester lifts it out of the envelope.
        $xw->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            MarcXmlWriter::NS_MARC21 . ' ' . MarcXmlWriter::SCHEMA_MARC21);
        $xw->writeElement('leader', $record->leader());
        MarcXmlWriter::writeFields($xw, $record);
        $xw->endElement(); // record
    }

    // ── UNIMARC for books ─────────────────────────────────────────────────────

    /**
     * UNIMARC/XML serialisation using the MARCXchange XML container.
     * Field codes follow the UNIMARC Bibliographic format (IFLA 2008).
     *
     * @param array<string, mixed>             $row
     * @param list<array<string, mixed>>        $authors
     * @param list<array<string, mixed>>        $publishers
     * @param array<string, mixed>|null         $genre
     */
    private function writeBookUnimarc(
        \XMLWriter $xw,
        array $row,
        array $authors,
        array $publishers,
        ?array $genre
    ): void {
        $xw->startElementNs(null, 'record', self::NS_MARCXCHANGE);
        // FIX (CR confirm): declare the `xsi` namespace before using
        // `xsi:schemaLocation`. In the OAI dissemination path the
        // OAI envelope already declares xmlns:xsi on <OAI-PMH>, but
        // the standalone /admin/books/{id}/unimarc.xml download
        // emits <record> as the document root, so without this
        // attribute the xsi:schemaLocation prefix is unbound.
        $xw->writeAttributeNs('xmlns', 'xsi', null,
            'http://www.w3.org/2001/XMLSchema-instance');
        $xw->writeAttribute('type', 'Bibliographic');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            self::NS_MARCXCHANGE . ' ' . self::SCHEMA_MARCXCHANGE);

        $record = BookMarcBuilder::unimarc($row, $authors, $publishers, $genre);
        $xw->writeElement('leader', $record->leader());
        MarcXmlWriter::writeFields($xw, $record);

        $xw->endElement(); // record
    }

    // ── MODS 3.7 for books ────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>             $row
     * @param list<array<string, mixed>>        $authors
     * @param list<array<string, mixed>>        $publishers
     * @param array<string, mixed>|null         $genre
     */
    private function writeBookMods(
        \XMLWriter $xw,
        array $row,
        array $authors,
        array $publishers,
        ?array $genre
    ): void {
        $xw->startElementNs(null, 'mods', 'http://www.loc.gov/mods/v3');
        $xw->writeAttribute('version', '3.7');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            'http://www.loc.gov/mods/v3 http://www.loc.gov/standards/mods/v3/mods-3-7.xsd');

        // titleInfo
        $xw->startElement('titleInfo');
        $xw->writeElement('title', (string) ($row['titolo'] ?? ''));
        if (!empty($row['sottotitolo'])) {
            $xw->writeElement('subTitle', (string) $row['sottotitolo']);
        }
        $xw->endElement();

        // Names retain the entity role instead of promoting every contributor
        // to an author.
        foreach ($authors as $a) {
            $role = match ((string) ($a['ruolo'] ?? '')) {
                'traduttore' => 'translator',
                'illustratore' => 'illustrator',
                'curatore' => 'editor',
                'colorista' => 'colorist',
                default => 'author',
            };
            $xw->startElement('name');
            $xw->writeAttribute('type', 'personal');
            // namePart@type only allows date|family|given|termsOfAddress:
            // a stored "Surname, Forename" splits into family/given, any
            // other form stays a single untyped namePart.
            $nameParts = explode(',', (string) $a['nome'], 2);
            if (count($nameParts) === 2 && trim($nameParts[0]) !== '' && trim($nameParts[1]) !== '') {
                $xw->startElement('namePart');
                $xw->writeAttribute('type', 'family');
                $xw->text(trim($nameParts[0]));
                $xw->endElement();
                $xw->startElement('namePart');
                $xw->writeAttribute('type', 'given');
                $xw->text(trim($nameParts[1]));
                $xw->endElement();
            } else {
                $xw->writeElement('namePart', (string) $a['nome']);
            }
            $xw->startElement('role');
            $xw->startElement('roleTerm');
            $xw->writeAttribute('type', 'text');
            $xw->writeAttribute('authority', 'marcrelator');
            $xw->text($role);
            $xw->endElement();
            $xw->endElement(); // role
            $xw->endElement(); // name
        }

        // Additional contributors
        $contribs = [
            ['traduttore', 'translator'],
            ['illustratore', 'illustrator'],
            ['curatore', 'editor'],
        ];
        $entityRoles = array_map(static fn (array $a): string => (string) ($a['ruolo'] ?? ''), $authors);
        foreach ($contribs as [$col, $role]) {
            if (!empty($row[$col]) && !in_array($col, $entityRoles, true)) {
                $xw->startElement('name');
                $xw->writeAttribute('type', 'personal');
                $xw->writeElement('displayForm', (string) $row[$col]);
                $xw->startElement('role');
                $xw->startElement('roleTerm');
                $xw->writeAttribute('type', 'text');
                $xw->writeAttribute('authority', 'marcrelator');
                $xw->text($role);
                $xw->endElement();
                $xw->endElement(); // role
                $xw->endElement(); // name
            }
        }

        // typeOfResource
        $xw->writeElement('typeOfResource', 'text');

        // originInfo — MODS allows multiple <publisher> elements.
        $xw->startElement('originInfo');
        foreach ($publishers as $pub) {
            if (!empty($pub['nome'])) {
                $xw->writeElement('publisher', (string) $pub['nome']);
            }
        }
        if (!empty($row['anno_pubblicazione'])) {
            $xw->startElement('dateIssued');
            $xw->writeAttribute('encoding', 'w3cdtf');
            $xw->text((string) $row['anno_pubblicazione']);
            $xw->endElement();
        }
        if (!empty($row['edizione'])) {
            $xw->writeElement('edition', (string) $row['edizione']);
        }
        $xw->endElement(); // originInfo

        // language
        if (!empty($row['lingua'])) {
            $xw->startElement('language');
            $xw->startElement('languageTerm');
            $xw->writeAttribute('type', 'text');
            $xw->text((string) $row['lingua']);
            $xw->endElement();
            $xw->endElement();
        }

        // physicalDescription
        $xw->startElement('physicalDescription');
        if (!empty($row['formato'])) {
            $xw->writeElement('form', (string) $row['formato']);
        }
        if (!empty($row['numero_pagine'])) {
            $xw->writeElement('extent', (string) $row['numero_pagine'] . ' pages');
        }
        $xw->endElement();

        // abstract
        $desc = !empty($row['descrizione_plain']) ? $row['descrizione_plain'] : ($row['descrizione'] ?? '');
        if ($desc !== '') {
            $xw->writeElement('abstract', strip_tags((string) $desc));
        }

        // subject (genre)
        if ($genre !== null && !empty($genre['nome'])) {
            $xw->startElement('subject');
            $xw->writeElement('topic', (string) $genre['nome']);
            $xw->endElement();
        }

        // subject (keywords)
        if (!empty($row['parole_chiave'])) {
            foreach (explode(',', (string) $row['parole_chiave']) as $kw) {
                $kw = trim($kw);
                if ($kw !== '') {
                    $xw->startElement('subject');
                    $xw->writeElement('topic', $kw);
                    $xw->endElement();
                }
            }
        }

        // classification — Dewey
        if (!empty($row['classificazione_dewey'])) {
            $xw->startElement('classification');
            $xw->writeAttribute('authority', 'ddc');
            $xw->text((string) $row['classificazione_dewey']);
            $xw->endElement();
        }

        // relatedItem — series
        if (!empty($row['collana'])) {
            $xw->startElement('relatedItem');
            $xw->writeAttribute('type', 'series');
            $xw->startElement('titleInfo');
            $xw->writeElement('title', (string) $row['collana']);
            $xw->endElement();
            $xw->endElement();
        }

        // identifier — ISBN, ISSN, EAN
        foreach (['isbn13' => 'isbn', 'isbn10' => 'isbn', 'issn' => 'issn', 'ean' => 'ean'] as $col => $type) {
            if (!empty($row[$col])) {
                $xw->startElement('identifier');
                $xw->writeAttribute('type', $type);
                $xw->text((string) $row[$col]);
                $xw->endElement();
            }
        }

        // recordInfo
        $xw->startElement('recordInfo');
        $xw->writeElement('recordContentSource', 'IT-Pinakes');
        $ts = strtotime((string) ($row['created_at'] ?? 'now')) ?: time();
        $xw->startElement('recordCreationDate');
        $xw->writeAttribute('encoding', 'w3cdtf');
        $xw->text(gmdate('Y-m-d', $ts));
        $xw->endElement();
        $xw->endElement(); // recordInfo

        $xw->endElement(); // mods
    }

    // ── MAG 2.0.1 for books ───────────────────────────────────────────────────

    /**
     * MAG 2.0.1 (Metadati Amministrativi e Gestionali) — ICCU standard.
     * Primarily designed for digitized materials; for physical books, emits the
     * <bib> section only. When digital assets exist (file_url), the <img>/<doc>
     * section is included.
     *
     * @param array<string, mixed>             $row
     * @param list<array<string, mixed>>        $authors
     * @param list<array<string, mixed>>        $publishers
     * @param array<string, mixed>|null         $genre
     */
    private function writeBookMag(
        \XMLWriter $xw,
        array $row,
        array $authors,
        array $publishers,
        ?array $genre
    ): void {
        $magNs     = self::MAG_NS;
        $dcNs      = 'http://purl.org/dc/elements/1.1/';
        $magSchema = self::MAG_SCHEMA;

        // Use pre-fetched MAG project config when available (batch path), else fetch once.
        $magCfg = (array_key_exists('_mag_config', $row) && is_array($row['_mag_config']) && !empty($row['_mag_config']))
            ? $row['_mag_config']
            : $this->fetchMagProjectConfig();

        $xw->startElementNs(null, 'metadigit', $magNs);
        $xw->writeAttributeNs('xmlns', 'dc', null, $dcNs);
        $xw->writeAttributeNs('xmlns', 'xlink', null, self::XLINK_NS);
        $xw->writeAttributeNs('xmlns', 'niso', null, self::NISO_MAG_NS);
        $xw->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null, $magNs . ' ' . $magSchema);
        $xw->writeAttribute('version', '2.0.1');

        // Digital object: prefer the pre-fetched asset (avoids N+1 on list
        // verbs), else one query (GetRecord / direct MAG download); a bare
        // libri.file_url is the legacy fallback.
        if (array_key_exists('_digital_asset', $row)) {
            $preAsset = $row['_digital_asset'];
            $asset = is_array($preAsset) ? $preAsset : null;
        } else {
            $asset = $this->fetchDigitalAsset((int) $row['id']);
        }
        if ($asset === null && !empty($row['file_url'])) {
            $asset = ['url' => (string) $row['file_url'], 'filetype' => 'PDF'];
        }
        // Harvesters are anonymous: a Digital Library file they may not open is left out (issue #480).
        if ($asset !== null && \App\Support\DigitalAccess::anonymousUrl((string) ($asset['url'] ?? ''), $this->db, (int) $row['id']) === null) {
            $asset = null;
        }

        // ── <gen> — General metadata (MAG 2.0.1: stprog, collection?, agency,
        // access_rights, completeness). stprog/collection are URIs; a plain
        // project code or collection name is kept as a comment.
        $projectCode    = trim((string) ($magCfg['project_code'] ?? ''));
        $collectionName = trim((string) ($magCfg['collection_name'] ?? ''));
        $baseCfgUrl     = trim((string) ($magCfg['base_url'] ?? ''));
        $rights         = trim((string) ($magCfg['rights_statement'] ?? ''));
        $xw->startElement('gen');
        if ($projectCode !== '' && !$this->isAbsoluteUri($projectCode)) {
            $xw->writeComment(' project: ' . str_replace('--', '- -', $projectCode) . ' ');
        }
        $xw->writeElement('stprog', $this->isAbsoluteUri($projectCode)
            ? $projectCode
            : ($this->isAbsoluteUri($baseCfgUrl) ? $baseCfgUrl : absoluteUrl('/')));
        if ($this->isAbsoluteUri($collectionName)) {
            $xw->writeElement('collection', $collectionName);
        } elseif ($collectionName !== '') {
            $xw->writeComment(' collection: ' . str_replace('--', '- -', $collectionName) . ' ');
        }
        $xw->writeElement('agency', (string) ($magCfg['institution_code'] ?? 'IT-UNKNOWN'));
        // 1 = public use, 0 = use restricted to the institution.
        $xw->writeElement('access_rights', $this->isOpenRights($rights) ? '1' : '0');
        // 0 = complete digitisation, 1 = incomplete (no digital object yet).
        $xw->writeElement('completeness', $asset !== null ? '0' : '1');
        $xw->endElement(); // gen

        // ── <bib> — Bibliographic metadata: @level and Dublin Core only, in
        // the order of the MAG schema's bib sequence.
        $xw->startElement('bib');
        $xw->writeAttribute('level', $this->isSerialRecord($row) ? 's' : 'm');

        $identifiers = [];
        foreach (['isbn13', 'isbn10'] as $col) {
            if (!empty($row[$col])) {
                $identifiers[] = (string) $row[$col];
            }
        }
        $identifiers[] = (string) ($row['id'] ?? '');
        foreach ($identifiers as $identifier) {
            $xw->writeElementNs('dc', 'identifier', null, $identifier);
        }

        // Dublin Core title.
        $title = (string) ($row['titolo'] ?? '');
        if (!empty($row['sottotitolo'])) {
            $title .= ': ' . (string) $row['sottotitolo'];
        }
        $xw->writeElementNs('dc', 'title', null, $title);

        // Preserve creator/contributor semantics in the embedded Dublin Core.
        $contributors = [];
        foreach ($authors as $a) {
            $role = (string) ($a['ruolo'] ?? '');
            if (in_array($role, ['principale', 'co-autore'], true)) {
                $xw->writeElementNs('dc', 'creator', null, (string) $a['nome']);
            } else {
                $contributors[] = (string) $a['nome'];
            }
        }

        foreach ($publishers as $pub) {
            if (!empty($pub['nome'])) {
                $xw->writeElementNs('dc', 'publisher', null, (string) $pub['nome']);
            }
        }

        if ($genre !== null && !empty($genre['nome'])) {
            $xw->writeElementNs('dc', 'subject', null, (string) $genre['nome']);
        }

        $desc = !empty($row['descrizione_plain']) ? $row['descrizione_plain'] : ($row['descrizione'] ?? '');
        if ($desc !== '') {
            $xw->writeElementNs('dc', 'description', null, strip_tags((string) $desc));
        }

        // Fallback for contributors still held on the legacy free-text columns
        // (not yet promoted to entities by the backfill) — mirrors oai_dc/marcxml
        // so the MAG Dublin Core sub-record doesn't drop them mid-migration.
        $entityRoles = array_map(static fn (array $a): string => (string) ($a['ruolo'] ?? ''), $authors);
        foreach (['traduttore', 'illustratore', 'curatore'] as $col) {
            if (!empty($row[$col]) && !in_array($col, $entityRoles, true)) {
                $contributors[] = (string) $row[$col];
            }
        }
        foreach ($contributors as $contributor) {
            $xw->writeElementNs('dc', 'contributor', null, $contributor);
        }

        if (!empty($row['anno_pubblicazione'])) {
            $xw->writeElementNs('dc', 'date', null, (string) $row['anno_pubblicazione']);
        }

        $xw->writeElementNs('dc', 'type', null, $this->dcmiType((string) ($row['tipo_media'] ?? 'libro')));

        $xw->writeElementNs('dc', 'format', null, (string) ($row['formato'] ?? 'text'));

        foreach ($this->languageList((string) ($row['lingua'] ?? '')) as $language) {
            $xw->writeElementNs('dc', 'language', null, $this->languageCode($language) ?? $language);
        }

        // Place of publication as printed: the spatial coverage of the edition.
        if (!empty($row['luogo_pubblicazione'])) {
            $xw->writeElementNs('dc', 'coverage', null, (string) $row['luogo_pubblicazione']);
        }

        if ($rights !== '') {
            $xw->writeElementNs('dc', 'rights', null, $rights);
        }

        $xw->endElement(); // bib

        // ── <img>/<doc> — the digital file (sequence_number, nomenclature,
        // file@xlink:href, md5, filesize, then the type-specific metrics and
        // format). Images go to <img>, every other file type to <doc>.
        if ($asset !== null) {
            $baseUrl = $baseCfgUrl !== '' ? rtrim($baseCfgUrl, '/') : '';
            $fileUrl = (string) ($asset['url'] ?? '');
            if (!preg_match('/^https?:\/\//', $fileUrl) && $baseUrl !== '') {
                $fileUrl = $baseUrl . '/' . ltrim($fileUrl, '/');
            }
            [$formatName, $mime] = $this->magFileFormat((string) ($asset['filetype'] ?? 'PDF'));
            $isImage = str_starts_with($mime, 'image/');
            $md5     = strtolower(trim((string) ($asset['md5_hash'] ?? '')));
            $size    = (int) ($asset['filesize'] ?? 0);

            $xw->startElement($isImage ? 'img' : 'doc');
            $xw->writeElement('sequence_number', '1');
            $nomenclature = basename((string) (parse_url($fileUrl, PHP_URL_PATH) ?: $fileUrl));
            $xw->writeElement('nomenclature', $nomenclature !== '' ? $nomenclature : $title);
            $xw->startElement('file');
            $xw->writeAttributeNs('xlink', 'href', null, $fileUrl);
            $xw->endElement(); // file
            if (preg_match('/^[0-9a-f]{32}$/', $md5) === 1) {
                $xw->writeElement('md5', $md5);
            }
            if ($size > 0) {
                $xw->writeElement('filesize', (string) $size);
            }
            if ($isImage) {
                $width  = (int) ($asset['image_width'] ?? 0);
                $height = (int) ($asset['image_height'] ?? 0);
                if ($width > 0 && $height > 0) {
                    $xw->startElement('image_dimensions');
                    $xw->writeElementNs('niso', 'imagelength', null, (string) $height);
                    $xw->writeElementNs('niso', 'imagewidth', null, (string) $width);
                    $xw->endElement(); // image_dimensions
                }
                if ((int) ($asset['ppi'] ?? 0) > 0) {
                    $xw->writeElement('ppi', (string) (int) $asset['ppi']);
                }
            }
            $xw->startElement('format');
            $xw->writeElement('name', $formatName);
            $xw->writeElement('mime', $mime);
            $xw->endElement(); // format
            $xw->endElement(); // img / doc
        }

        $xw->endElement(); // metadigit
    }

    /** True for an absolute URI (scheme:...), the shape MAG's anyURI fields expect here. */
    private function isAbsoluteUri(string $value): bool
    {
        return preg_match('/^[a-z][a-z0-9+.-]*:\S+$/i', $value) === 1;
    }

    /** Whether a rights statement grants public use (MAG gen/access_rights = 1). */
    private function isOpenRights(string $rights): bool
    {
        $r = strtolower($rights);
        foreach (['public domain', 'pubblico dominio', 'no copyright', 'creativecommons.org', 'cc0', 'cc by', 'cc-by'] as $open) {
            if (str_contains($r, $open)) {
                return true;
            }
        }
        return false;
    }

    /**
     * MAG format/name and format/mime for a digital_assets.filetype value.
     *
     * @return array{0: string, 1: string}
     */
    private function magFileFormat(string $filetype): array
    {
        return match (strtoupper(trim($filetype))) {
            'JPG', 'JPEG' => ['JPG', 'image/jpeg'],
            'TIF', 'TIFF' => ['TIF', 'image/tiff'],
            'PNG'         => ['PNG', 'image/png'],
            'GIF'         => ['GIF', 'image/gif'],
            'JP2'         => ['JP2', 'image/jp2'],
            'EPUB'        => ['EPUB', 'application/epub+zip'],
            'DJVU'        => ['DJVU', 'image/vnd.djvu'],
            'TXT'         => ['TXT', 'text/plain'],
            'XML'         => ['XML', 'text/xml'],
            'HTML', 'HTM' => ['HTML', 'text/html'],
            default       => ['PDF', 'application/pdf'],
        };
    }

    // ── Archival unit metadata (delegates to archives plugin formats) ─────────

    /**
     * @param array<string, mixed> $rec
     */
    private function writeArchivalUnitMetadata(\XMLWriter $xw, array $rec, string $metadataPrefix, string $host = 'localhost'): void
    {
        // For archival units, we produce minimal DC output here AND, since
        // v0.7.12, full RiC-O RDF/XML via the writeArchivalUnitRicO()
        // branch below when metadataPrefix=ric-o. (FIX F024: prior comment
        // suggested only the archives plugin's own /archives/oai endpoint
        // exposed richer formats; that is now also true of this one for
        // ric-o.)
        if ($metadataPrefix === 'oai_dc') {
            $xw->startElementNs('oai_dc', 'dc', 'http://www.openarchives.org/OAI/2.0/oai_dc/');
            $xw->writeAttributeNs('xmlns', 'dc', null, 'http://purl.org/dc/elements/1.1/');
            $xw->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
            $xw->writeAttributeNs('xsi', 'schemaLocation', null,
                'http://www.openarchives.org/OAI/2.0/oai_dc/ http://www.openarchives.org/OAI/2.0/oai_dc.xsd');

            $xw->writeElementNs('dc', 'title', null, (string) ($rec['constructed_title'] ?? $rec['formal_title'] ?? ''));
            // DCMI Type: an aggregation level (fonds, series, ...) is a
            // Collection; a single file or item is described as Text.
            $level = strtolower((string) ($rec['level'] ?? 'fonds'));
            $xw->writeElementNs('dc', 'type', null, in_array($level, ['file', 'item'], true) ? 'Text' : 'Collection');
            if (!empty($rec['reference_code'])) {
                $xw->writeElementNs('dc', 'identifier', null, (string) $rec['reference_code']);
            }
            if (!empty($rec['scope_content'])) {
                $xw->writeElementNs('dc', 'description', null, strip_tags((string) $rec['scope_content']));
            }
            if (!empty($rec['language_codes'])) {
                $xw->writeElementNs('dc', 'language', null, (string) $rec['language_codes']);
            }

            $xw->endElement(); // oai_dc:dc
            return;
        }

        // Phase 6 (v0.7.12): RiC-O as RDF/XML for archival units.
        if ($metadataPrefix === 'ric-o') {
            $this->writeArchivalUnitRicO($xw, $rec, $host);
            return;
        }

        // Non-supported formats fall through to cannotDisseminateFormat.
        throw new CannotDisseminateFormatException($metadataPrefix);
    }

    /**
     * Phase 6: emit a RiC-O RDF/XML payload for one archival_unit row.
     *
     * Delegates the JSON-LD shape to the Archives plugin's
     * RicJsonLdBuilder (single source of truth for ICA semantics) and
     * canonicalises it to RDF/XML through the builder's serialiser.
     *
     * Per-record cost: 3 short prepared queries (authorities + direct
     * children + linked activities) plus the in-memory tree walk. We
     * re-issue the queries per-record rather than batching because
     * OAI-PMH `ric-o` harvests are expected to be small (one fonds
     * tree at a time, typically).
     *
     * @param array<string, mixed> $rec
     */
    private function writeArchivalUnitRicO(\XMLWriter $xw, array $rec, string $host = 'localhost'): void
    {
        $unitId = (int) ($rec['id'] ?? 0);
        if ($unitId <= 0) {
            throw new CannotDisseminateFormatException('ric-o');
        }

        $builderClass = '\\App\\Plugins\\Archives\\RicJsonLdBuilder';
        if (!class_exists($builderClass, false)) {
            $builderFile = dirname(__DIR__) . '/archives/RicJsonLdBuilder.php';
            if (!is_file($builderFile)) {
                throw new CannotDisseminateFormatException('ric-o');
            }
            require_once $builderFile;
        }

        $authorities = $this->fetchAuthoritiesForArchivalUnitRic($unitId);
        $children    = $this->fetchDirectChildrenForRic($unitId);
        $activities  = $this->fetchActivitiesForUnitRic($unitId);

        // Use absoluteUrl() when available; otherwise build from the OAI request
        // host so rdf:about attributes are always absolute IRIs (RDF clients
        // resolve relative URIs against the harvester's POV otherwise).
        $baseUrl = function_exists('absoluteUrl')
            ? rtrim((string) \absoluteUrl(''), '/')
            : '';
        if ($baseUrl === '' && $host !== '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $baseUrl = $scheme . '://' . $host;
        }
        // F042: prefer the installation-wide locale (same source the main
        // Archives plugin uses) over the unreliable APP_LOCALE env var,
        // which is rarely set under FPM. Fall through to getenv when the
        // I18n class is not loaded in this scope (plugin loaded in
        // isolation, e.g. from a bare CLI harvester).
        $locale = class_exists('\\App\\Support\\I18n')
            ? (string) (\App\Support\I18n::getInstallationLocale() ?: 'it')
            : (getenv('APP_LOCALE') ?: 'it');

        /** @var \App\Plugins\Archives\RicJsonLdBuilder $builder */
        $builder = new $builderClass($baseUrl, $locale);
        $doc     = $builder->buildUnit($rec, $authorities, $children, $activities);

        $xw->startElementNs('rdf', 'RDF', 'http://www.w3.org/1999/02/22-rdf-syntax-ns#');
        $xw->writeAttributeNs('xmlns', 'rdfs', null, $builderClass::NS_RDFS);
        $xw->writeAttributeNs('xmlns', 'xsd',  null, $builderClass::NS_XSD);
        $xw->writeAttributeNs('xmlns', 'owl',  null, $builderClass::NS_OWL);
        $xw->writeAttributeNs('xmlns', 'ric',  null, $builderClass::NS_RIC);

        $builder->serializeToRdfXml($doc, $xw);

        $xw->endElement(); // rdf:RDF
    }

    /**
     * Load Phase 2 authority rows linked to an archival unit, in the
     * shape RicJsonLdBuilder::buildUnit expects (id, type, authorised_form,
     * dates_of_existence, role). Returns [] on any error — the surrounding
     * caller will simply emit a unit with no agent relations rather than
     * failing the whole OAI response.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAuthoritiesForArchivalUnitRic(int $unitId): array
    {
        // NOTE: link table is `archival_unit_authority` (singular) — same
        // shape ArchivesPlugin::fetchAuthoritiesForArchivalUnit uses.
        $sql = "SELECT a.id, a.type, a.authorised_form, a.dates_of_existence, l.role
                  FROM archival_unit_authority l
                  JOIN authority_records a ON a.id = l.authority_id
                 WHERE l.archival_unit_id = ?
                   AND a.deleted_at IS NULL
                 ORDER BY l.role, a.authorised_form";
        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $unitId);
        if (!$stmt->execute()) {
            $stmt->close();
            return [];
        }
        $res = $stmt->get_result();
        $rows = $res instanceof \mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    /**
     * Load direct children of an archival_unit for inclusion as
     * ric:hasOrHadPart references. We only need id+level+titles —
     * the children themselves serve their own OAI record on harvest.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchDirectChildrenForRic(int $unitId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, level, constructed_title, formal_title
               FROM archival_units
              WHERE parent_id = ? AND deleted_at IS NULL' . $this->archivalPublishedSql() . '
              ORDER BY reference_code'
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $unitId);
        if (!$stmt->execute()) {
            $stmt->close();
            return [];
        }
        $res = $stmt->get_result();
        $rows = $res instanceof \mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    /**
     * F022 (Phase 8): load RiC-CM Phase 3 activity links for one
     * archival unit, in the shape RicJsonLdBuilder::buildUnit expects
     * (activity_id, ric_predicate, title, activity_type, date_start,
     * date_end). Same silent-degrade contract as the other fetch
     * helpers in this plugin: errors / missing link table return [].
     *
     * Mirrors ArchivesPlugin::fetchActivitiesForUnit() (which throws
     * on persistence error). The OAI surface stays soft-failing so a
     * Phase-3 schema gap on a partially-upgraded install never
     * shipwrecks a whole harvest response.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchActivitiesForUnitRic(int $unitId): array
    {
        $sql = "SELECT a.id AS activity_id, l.ric_predicate, a.title, a.activity_type, a.date_start, a.date_end
                  FROM archive_unit_activities l
                  JOIN archive_activities a ON a.id = l.activity_id
                 WHERE l.unit_id = ?
                   AND a.deleted_at IS NULL
                 ORDER BY a.title";
        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $unitId);
        if (!$stmt->execute()) {
            $stmt->close();
            return [];
        }
        $res = $stmt->get_result();
        $rows = $res instanceof \mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    // ── Periodical (emeroteca_testate) metadata ───────────────────────────────

    /**
     * Issue #140: dispatcher for periodical mastheads. Only oai_dc is
     * disseminable — every other writer in this class is monograph-shaped —
     * so anything else raises cannotDisseminateFormat, consistently with the
     * upfront gates in oaiListRecords()/oaiGetRecord().
     *
     * @param array<string, mixed> $rec
     */
    private function writePeriodicalMetadata(
        \XMLWriter $xw,
        array $rec,
        string $metadataPrefix,
        string $host = 'localhost'
    ): void {
        if ($metadataPrefix !== 'oai_dc') {
            throw new CannotDisseminateFormatException($metadataPrefix);
        }

        // Batch path pre-attaches the related rows; GetRecord resolves a bare
        // testata row and falls back to the single-row fetchers (same
        // pre-fetch/fallback contract books use in writeMetadata()).
        $publisher = array_key_exists('_publisher', $rec)
            ? (is_array($rec['_publisher']) ? $rec['_publisher'] : null)
            : (!empty($rec['editore_id']) ? $this->fetchPublisher((int) $rec['editore_id']) : null);
        $genre = array_key_exists('_genre', $rec)
            ? (is_array($rec['_genre']) ? $rec['_genre'] : null)
            : (!empty($rec['genere_id']) ? $this->fetchGenre((int) $rec['genere_id']) : null);

        $this->writePeriodicalOaiDc($xw, $rec, $publisher, $genre, $host);
    }

    /**
     * Dublin Core for one periodical masthead.
     *
     * Field map (emeroteca_testate → oai_dc):
     *   titolo [+ ' : ' sottotitolo]        → dc:title
     *   descrizione                          → dc:description (tags stripped)
     *   issn / e_issn / issn_l               → dc:identifier (urn:ISSN:…)
     *   public masthead URL                  → dc:identifier
     *   OAI identifier                       → dc:identifier
     *   editori.nome (editore_id)            → dc:publisher
     *   lingua                               → dc:language
     *   tipo (+ constant 'Periodical')       → dc:type
     *   anno_inizio[-anno_fine]              → dc:date
     *   luogo_pubblicazione                  → dc:coverage
     *   generi.nome (genere_id)              → dc:subject
     *   periodicita                          → dc:description (frequency note)
     *
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $publisher
     * @param array<string, mixed>|null $genre
     */
    private function writePeriodicalOaiDc(
        \XMLWriter $xw,
        array $row,
        ?array $publisher,
        ?array $genre,
        string $host = 'localhost'
    ): void {
        $xw->startElementNs('oai_dc', 'dc', 'http://www.openarchives.org/OAI/2.0/oai_dc/');
        $xw->writeAttributeNs('xmlns', 'dc', null, 'http://purl.org/dc/elements/1.1/');
        $xw->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
        $xw->writeAttributeNs('xsi', 'schemaLocation', null,
            'http://www.openarchives.org/OAI/2.0/oai_dc/ http://www.openarchives.org/OAI/2.0/oai_dc.xsd');

        // dc:title — subtitle joined ISBD-style, exactly like books.
        $title = (string) ($row['titolo'] ?? '');
        if (!empty($row['sottotitolo'])) {
            $title .= ' : ' . (string) $row['sottotitolo'];
        }
        $xw->writeElementNs('dc', 'title', null, $title);

        // dc:subject — the classification genre, when linked.
        if ($genre !== null && !empty($genre['nome'])) {
            $xw->writeElementNs('dc', 'subject', null, (string) $genre['nome']);
        }

        // dc:description — free text first, then the frequency note.
        if (!empty($row['descrizione'])) {
            $xw->writeElementNs('dc', 'description', null, strip_tags((string) $row['descrizione']));
        }
        if (!empty($row['periodicita'])) {
            $xw->writeElementNs('dc', 'description', null, 'Periodicity: ' . (string) $row['periodicita']);
        }

        // dc:publisher
        if ($publisher !== null && !empty($publisher['nome'])) {
            $xw->writeElementNs('dc', 'publisher', null, (string) $publisher['nome']);
        }

        // dc:date — the run of the title. Open-ended runs keep the trailing
        // separator so a harvester can tell "1950-" from a single-year run.
        $start = trim((string) ($row['anno_inizio'] ?? ''));
        $end   = trim((string) ($row['anno_fine'] ?? ''));
        if ($start !== '') {
            $xw->writeElementNs('dc', 'date', null, $end !== '' ? $start . '-' . $end : $start . '-');
        } elseif ($end !== '') {
            $xw->writeElementNs('dc', 'date', null, '-' . $end);
        }

        // dc:type — generic serial type first (harvester-facing), then the
        // local flavour (rivista / giornale / magazine / bollettino / fanzine).
        $xw->writeElementNs('dc', 'type', null, 'Text'); // DCMI Type Vocabulary
        $xw->writeElementNs('dc', 'type', null, 'Periodical');
        $tipo = trim((string) ($row['tipo'] ?? ''));
        if ($tipo !== '') {
            $xw->writeElementNs('dc', 'type', null, ucfirst($tipo));
        }

        // dc:identifier — OAI id, then every ISSN flavour as a URN, then the
        // absolute public URL of the masthead page.
        $xw->writeElementNs('dc', 'identifier', null,
            'oai:' . $host . ':periodical:' . (string) ($row['id'] ?? ''));
        $seenIssn = [];
        foreach (['issn', 'e_issn', 'issn_l'] as $col) {
            $issn = strtoupper(trim((string) ($row[$col] ?? '')));
            if ($issn === '' || isset($seenIssn[$issn])) {
                continue;
            }
            $seenIssn[$issn] = true;
            $xw->writeElementNs('dc', 'identifier', null, 'urn:ISSN:' . $issn);
        }
        $publicUrl = $this->periodicalPublicUrl((int) ($row['id'] ?? 0), $host);
        if ($publicUrl !== '') {
            $xw->writeElementNs('dc', 'identifier', null, $publicUrl);
        }

        // dc:language
        if (!empty($row['lingua'])) {
            $xw->writeElementNs('dc', 'language', null, (string) $row['lingua']);
        }

        // dc:coverage — place of publication.
        if (!empty($row['luogo_pubblicazione'])) {
            $xw->writeElementNs('dc', 'coverage', null, (string) $row['luogo_pubblicazione']);
        }

        $xw->endElement(); // oai_dc:dc
    }

    /**
     * Absolute URL of the public masthead page (/emeroteca/{id}, localized). Prefers
     * absoluteUrl() (canonical base, same source the RiC-O writer uses) and
     * degrades to the OAI request host when the helper is unavailable
     * (plugin loaded standalone, e.g. from a bare CLI harvester).
     */
    private function periodicalPublicUrl(int $id, string $host): string
    {
        if ($id <= 0) {
            return '';
        }
        // The section's localized base ('periodicals' route key); the
        // historical /emeroteca still answers when the core is not loaded.
        $section = class_exists(\App\Support\RouteTranslator::class)
            ? \App\Support\RouteTranslator::route('periodicals')
            : '/emeroteca';
        if (function_exists('absoluteUrl')) {
            $url = (string) \absoluteUrl($section . '/' . $id);
            if ($url !== '') {
                return $url;
            }
        }
        if ($host === '') {
            return '';
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';

        return $scheme . '://' . $host . $section . '/' . $id;
    }

    // ── Identifier resolution ─────────────────────────────────────────────────

    /**
     * Resolve OAI identifier to a DB row. Returns null if not found.
     * Accepts:
     *   oai:{host}:book:{id}
     *   oai:{host}:archival_unit:{id}
     *   oai:{host}:periodical:{id}
     *   oai:pinakes:book:{id}         (canonical fallback)
     *   oai:pinakes:archival_unit:{id}
     *   oai:pinakes:periodical:{id}
     *
     * @return array<string, mixed>|null
     */
    private function resolveIdentifier(string $identifier, string $host): ?array
    {
        // Try book pattern.
        if (preg_match('/^oai:(?:pinakes|' . preg_quote($host, '/') . '):book:(\d+)$/i', $identifier, $m)) {
            $id   = (int) $m[1];
            // A requested book (desiderata) is not a holding and must not
            // resolve as one, so it is excluded here. It is not simply unknown
            // either: see the de-listing branch below, which answers a deleted
            // header instead of idDoesNotExist when the repository is allowed
            // to report deletions at all.
            $stmt = $this->db->prepare(
                'SELECT l.*
                   FROM libri l
                  WHERE l.id = ? AND l.deleted_at IS NULL AND ' . \App\Support\BookVisibility::catalogue($this->db, 'l')
            );
            if ($stmt === false) { return null; }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
            $stmt->close();
            if ($row !== null) {
                $row['_entity'] = 'book';
                $row['_status'] = 'active';
                return $row;
            }

            // Still here, still flagged: the record was withdrawn from the
            // holdings rather than never existing. Answering idDoesNotExist
            // would tell a harvester that already holds it to keep its stale
            // copy; a deleted header tells it to drop the record, which is the
            // truth. ONE row, deliberately: a book that was flagged AND then
            // soft-deleted does not match here (deleted_at IS NOT NULL) and
            // falls through to resolveDeletedIdentifier()'s real tombstone, so
            // GetRecord can never produce two conflicting resolutions.
            //
            // Gated on hasActiveTriggers() for the same conformance reason as
            // the de-listing arm in harvestUnion(): without them Identify
            // advertises deletedRecord='no', and a repository at that level may
            // not reveal a deleted status in any response. There it falls back
            // to idDoesNotExist, which is what this method answered before.
            if (!$this->hasActiveTriggers()) { return null; }
            $stmt = $this->db->prepare(
                'SELECT l.id, l.updated_at
                   FROM libri l
                  WHERE l.id = ? AND l.deleted_at IS NULL AND '
                . \App\Support\BookVisibility::delisted($this->db, 'l')
                // Same pairing as the ListIdentifiers/ListRecords arm: a
                // record born as a request was never handed to anyone, so
                // answering "deleted" for it both misstates the protocol and
                // confirms a wish-list id to whoever guessed it. Without this
                // the two responses would disagree about the same identifier.
                . ' AND ' . \App\Support\BookVisibility::everCatalogued($this->db, 'l')
            );
            if ($stmt === false) { return null; }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
            $stmt->close();
            if ($row !== null) {
                return [
                    '_entity'    => 'book',
                    '_status'    => 'deleted',
                    'entity_id'  => (int) $row['id'],
                    'datestamp'  => $row['updated_at'],
                    '_datestamp' => $row['updated_at'],
                ];
            }
        }

        // Try archival_unit pattern. Resolvable only while Archives is
        // exposed (same gate as the periodical branch below), so GetRecord
        // cannot harvest a deactivated plugin's units record by record.
        if (preg_match('/^oai:(?:pinakes|' . preg_quote($host, '/') . '):archival_unit:(\d+)$/i', $identifier, $m)
            && $this->isArchivesSetExposed()
        ) {
            $id   = (int) $m[1];
            $stmt = $this->db->prepare('SELECT * FROM archival_units WHERE id = ? AND deleted_at IS NULL');
            if (!$stmt) { return null; }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $stmt->close();
            if (!($res instanceof \mysqli_result)) { return null; }
            $row = $res->fetch_assoc();
            $res->free();
            if ($row !== null) {
                // Off the site (Archives' "published" flag): it does not exist
                // for a harvester. Not a deletion: nothing records whether it
                // was ever public, and deletedRecord may be "no" here.
                if ($this->archivalPublishedSql() !== '' && (int) ($row['published'] ?? 1) !== 1) {
                    return null;
                }
                $row['_entity'] = 'archival_unit';
                $row['_status'] = 'active';
                return $row;
            }
        }

        // Try periodical masthead pattern (issue #140). Resolvable only while
        // the Emeroteca bridge is exposed, so a deactivated plugin cannot be
        // harvested record-by-record through GetRecord.
        if (preg_match('/^oai:(?:pinakes|' . preg_quote($host, '/') . '):periodical:(\d+)$/i', $identifier, $m)
            && $this->isPeriodicalsSetExposed()
        ) {
            $id   = (int) $m[1];
            $stmt = $this->db->prepare(
                'SELECT id, titolo, sottotitolo, issn, e_issn, issn_l, editore_id,
                        luogo_pubblicazione, lingua, periodicita, tipo,
                        anno_inizio, anno_fine, genere_id, descrizione,
                        stato_raccolta, created_at, updated_at
                   FROM emeroteca_testate WHERE id = ?'
            );
            if ($stmt === false) { return null; }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
            $stmt->close();
            if ($row !== null) {
                $row['_entity'] = 'periodical';
                $row['_status'] = 'active';
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveDeletedIdentifier(string $identifier, string $host): ?array
    {
        // Same §2.5.1 rule as the de-listing branch of resolveIdentifier():
        // while Identify advertises deletedRecord=no no response may carry a
        // deleted status, so a tombstoned id answers idDoesNotExist.
        if (!$this->hasActiveTriggers()) {
            return null;
        }
        // Parse entity_type + entity_id from the identifier so the lookup is
        // host-independent: the trigger stores oai:pinakes:book:{id} but requests
        // arrive with oai:{realhost}:book:{id} — matching by entity fields avoids
        // the mismatch.
        $hostPat = preg_quote($host, '/');
        if (preg_match('/^oai:(?:pinakes|' . $hostPat . '):book:(\d+)$/i', $identifier, $m)) {
            $entityType = 'book';
            $entityId   = (int) $m[1];
        } elseif (preg_match('/^oai:(?:pinakes|' . $hostPat . '):archival_unit:(\d+)$/i', $identifier, $m)) {
            // Deletion history follows the same exposure gate as the record.
            if (!$this->isArchivesSetExposed()) {
                return null;
            }
            $entityType = 'archival_unit';
            $entityId   = (int) $m[1];
        } elseif (preg_match('/^oai:(?:pinakes|' . $hostPat . '):periodical:(\d+)$/i', $identifier, $m)) {
            // Masthead tombstones live in their own table (hard delete).
            // Gated on exposure exactly like the active lookup: a deactivated
            // Emeroteca must not leak deletion history either.
            if (!$this->isPeriodicalsSetExposed() || !$this->hasPeriodicalTombstoneTable()) {
                return null;
            }
            $periodicalId = (int) $m[1];
            $stmt = $this->db->prepare(
                'SELECT id, entity_id, oai_id, datestamp FROM oai_deleted_periodicals WHERE entity_id = ?'
            );
            if ($stmt === false) { return null; }
            $stmt->bind_param('i', $periodicalId);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
            $stmt->close();
            if ($row === null) { return null; }
            $row['_entity'] = 'periodical';
            $row['_status'] = 'deleted';

            return $row;
        } else {
            return null;
        }

        // The soft-delete trigger records EVERY book, including a request that
        // was never in the catalogue, so a deletion is answered here only for a
        // record a harvester could actually have received — the same rule the
        // ListIdentifiers/ListRecords arm applies (see neverPublishedGuard()).
        // CI-SOFT-DELETE-EXEMPT: a tombstone is by definition about a soft-deleted libri row.
        $stmt = $this->db->prepare(
            'SELECT * FROM oai_deleted_records d WHERE d.entity_type = ? AND d.entity_id = ? AND ' . $this->neverPublishedGuard('d')
        );
        if ($stmt === false) { return null; }
        $stmt->bind_param('si', $entityType, $entityId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();

        if ($row !== null) {
            $row['_entity'] = (string) $row['entity_type'];
            $row['_status'] = 'deleted';
            return $row;
        }

        return null;
    }

    // ── Record page fetcher ───────────────────────────────────────────────────

    /** Cached INFORMATION_SCHEMA probe for the periodical tombstone table. */
    private ?bool $periodicalTombstoneTableCache = null;

    private function hasPeriodicalTombstoneTable(): bool
    {
        if ($this->periodicalTombstoneTableCache !== null) {
            return $this->periodicalTombstoneTableCache;
        }
        $exists = false;
        $r = $this->db->query(
            "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oai_deleted_periodicals'"
        );
        if ($r instanceof \mysqli_result) {
            $exists = ((int) ($r->fetch_assoc()['c'] ?? 0)) > 0;
            $r->free();
        }

        return $this->periodicalTombstoneTableCache = $exists;
    }

    /** Cached probe for archival_units.published (Archives 1.5.2+). */
    private ?bool $archivalPublishedColumnExists = null;

    /**
     * SQL that keeps only the archival units published on the site, or ''
     * when the installed Archives version has no publication flag yet.
     */
    private function archivalPublishedSql(string $alias = ''): string
    {
        if ($this->archivalPublishedColumnExists === null) {
            $exists = false;
            if ($this->hasArchivalUnitsTable()) {
                $r = $this->db->query(
                    "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'archival_units' AND COLUMN_NAME = 'published'"
                );
                $exists = $r instanceof \mysqli_result && ((int) ($r->fetch_assoc()['c'] ?? 0)) > 0;
                if ($r instanceof \mysqli_result) { $r->free(); }
            }
            $this->archivalPublishedColumnExists = $exists;
        }
        return $this->archivalPublishedColumnExists ? ' AND ' . $alias . 'published = 1' : '';
    }

    /** Cached INFORMATION_SCHEMA probe for archival_units. */
    private function hasArchivalUnitsTable(): bool
    {
        if ($this->archivalUnitsTableExists === null) {
            $r = $this->db->query(
                "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'archival_units'"
            );
            $this->archivalUnitsTableExists = $r instanceof \mysqli_result
                && ((int) ($r->fetch_assoc()['c'] ?? 0)) > 0;
            if ($r instanceof \mysqli_result) { $r->free(); }
        }

        return $this->archivalUnitsTableExists;
    }

    /**
     * Which entity arms take part in a harvest, given the (already resolved)
     * fetch set and the requested metadataPrefix.
     *
     * The metadataPrefix is part of the answer, not decoration: an arm whose
     * records cannot be disseminated in the requested format would enter the
     * UNION, reach writeMetadata(), throw CannotDisseminateFormatException and
     * be skipped one by one — and because the page is ordered by datestamp,
     * records inserted in the same session cluster together, so a whole page
     * could end up containing nothing but skipped records. That yields a
     * <ListRecords> with a resumptionToken and zero <record> children, which
     * the OAI-PMH XSD rejects (record has minOccurs=1).
     *
     * oaiListRecords() already resolves set='' to 'books' for the
     * monograph-only formats before calling in, so today no such arm can
     * enter; deciding it HERE means a future change to that mapping cannot
     * silently reintroduce the empty page.
     *
     * This method is also the single source of truth for the resumption-token
     * composition marker (see harvestComposition()).
     *
     * @return array{book:bool, archival_unit:bool, periodical:bool}
     */
    private function harvestArms(string $set, string $metadataPrefix): array
    {
        $unqualified = ($set === '');

        return [
            // Books carry every format except ric-o.
            'book' => ($unqualified || $set === 'books') && $metadataPrefix !== 'ric-o',
            // Archival units are oai_dc + ric-o only, and only while Archives
            // is exposed: a deactivated plugin keeps its tables, and its
            // records must not stay harvestable through the oai_dc arm.
            'archival_unit' => ($unqualified || $set === 'archives')
                && ($metadataPrefix === 'oai_dc' || $metadataPrefix === 'ric-o')
                && $this->isArchivesSetExposed(),
            // Mastheads are oai_dc only, and only while Emeroteca is exposed.
            'periodical' => ($set === 'periodicals' || ($unqualified && $metadataPrefix === 'oai_dc'))
                && $this->isPeriodicalsSetExposed(),
        ];
    }

    /**
     * Fingerprint of the UNION composition a resumption token was minted
     * against (issue #140 review).
     *
     * Paging is LIMIT/OFFSET over a UNION whose arms are decided at request
     * time by plugin activation gates. Activating (or deactivating) Emeroteca
     * or Archives mid-harvest therefore inserts or removes rows *before* the
     * harvester's current offset, and every record shifted across that
     * boundary is skipped — permanently, because an incremental harvester
     * never asks for those datestamps again. Nothing in the payload used to
     * tie a token to the shape of the result set it was computed on.
     *
     * The marker is stored in the token and re-derived on resume; a mismatch
     * is answered with badResumptionToken, which makes the harvester restart
     * the harvest (correct, complete data) instead of silently losing records.
     */
    private function harvestComposition(string $set, string $metadataPrefix): string
    {
        $arms  = $this->harvestArms($set, $metadataPrefix);
        $parts = [];
        foreach ($arms as $arm => $enabled) {
            if (!$enabled) {
                continue;
            }
            // The archives arm only really contributes rows when its table is
            // present, and that too can appear mid-harvest (archives installed).
            if ($arm === 'archival_unit' && !$this->hasArchivalUnitsTable()) {
                continue;
            }
            $parts[] = $arm;
        }

        // The books arm carries a second, de-listing tombstone arm, and that one
        // only exists while libri.is_desiderata does. Installing the desiderata
        // plugin mid-harvest therefore inserts rows before the harvester's
        // offset exactly the way activating Emeroteca does, so it belongs in the
        // marker: a token minted before it is refused, and the harvester
        // restarts instead of losing whatever crossed the boundary.
        //
        // The marker also names the reach of that arm. Until 0.9.7-beta.1 it
        // only listed the withdrawals of the last 30 or 90 days ("book_delisted");
        // it now lists them all, so an older withdrawal sorts before the
        // offset of a token minted on the bounded arm. That token is refused
        // like any other minted on a different union.
        if ($arms['book'] && $this->hasActiveTriggers() && \App\Support\BookVisibility::hasDesiderata($this->db)) {
            $parts[] = 'book_delisted_unbounded';
        }

        // The tombstone arms leave the union while the triggers are not all
        // active (harvestUnion()), so a token minted on the other shape must
        // be refused. A negative marker on purpose: tokens minted on a healthy
        // install keep their fingerprint, so this change does not invalidate
        // harvests in flight across the upgrade.
        if (!$this->hasActiveTriggers()) {
            $parts[] = 'no_tombstones';
        }

        return implode('|', $parts);
    }

    /**
     * Fetch up to $limit records (active + deleted) for the given set/date range.
     * Returns rows with _entity (book|archival_unit) and _status (active|deleted).
     *
     * Uses a UNION ALL subquery with DB-level LIMIT/OFFSET so only the requested
     * page is loaded — avoids fetching the entire repository into PHP memory.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchRecordsPage(
        string $set,
        ?string $fromMysql,
        ?string $untilMysql,
        int $cursor,
        int $limit,
        string $metadataPrefix
    ): array {
        [$union, $types, $vals] = $this->harvestUnion(
            $this->harvestArms($set, $metadataPrefix),
            $fromMysql,
            $untilMysql
        );
        if ($union === null) {
            return [];
        }

        // UNION ALL with DB-level ORDER + LIMIT + OFFSET. Paging needs nothing
        // else from the new arm: the cursor is a plain OFFSET into this ordered
        // union and PAGE_SIZE + 1 still decides hasMore, so the extra rows are
        // counted by the same arithmetic as every other arm and no separate
        // total is kept anywhere.
        $pageSql = "SELECT _id, _entity, _status, _datestamp, _source FROM ($union) AS _combined"
            . " ORDER BY _datestamp, _id, _entity, _status, _source LIMIT ? OFFSET ?";
        $types  .= 'ii';
        $vals[]  = $limit;
        $vals[]  = $cursor;

        $pageRefs = [];
        $stmt = $this->db->prepare($pageSql);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$vals);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res instanceof \mysqli_result) {
                while ($r = $res->fetch_assoc()) { $pageRefs[] = $r; }
                $res->free();
            }
            $stmt->close();
        }

        if (empty($pageRefs)) {
            return [];
        }

        return $this->hydrateRecordsPage($pageRefs);
    }

    /**
     * The UNION ALL of every record reference (live and deleted) the given
     * arms can put in a response, optionally narrowed to a datestamp window.
     *
     * One builder for two readers, on purpose: ListIdentifiers/ListRecords
     * page through it, and Identify takes its MIN(_datestamp) as
     * earliestDatestamp. The datestamp columns and the visibility filters are
     * therefore the same by construction, and an arm added here later takes
     * part in the earliest-datestamp contract without anyone remembering to
     * mirror it.
     *
     * @param array{book:bool, archival_unit:bool, periodical:bool} $arms
     * @return array{0:?string, 1:string, 2:list<string>} the SQL (null when no
     *         arm applies), then the bind types and values of its placeholders
     */
    private function harvestUnion(array $arms, ?string $fromMysql, ?string $untilMysql): array
    {
        $doBooks    = $arms['book'];
        $doArchives = $arms['archival_unit'];
        $doPeriodicals = $arms['periodical'];
        $auExists   = $doArchives && $this->hasArchivalUnitsTable();
        // Every arm that selects 'deleted' AS _status is gated on this, for
        // OAI-PMH 2.0 §2.5.1 conformance (see the de-listing arm below).
        $revealDeleted = $this->hasActiveTriggers();

        // Build UNION ALL parts for page identifiers only.
        // Each part returns: _id INT, _entity VARCHAR, _status VARCHAR,
        // _datestamp DATETIME, _source VARCHAR.
        //
        // _source names the TABLE _id belongs to, and it is not decoration: the
        // batch-detail step below looks deleted rows up by primary key, and the
        // two tombstone tables plus `libri` have overlapping auto-increment ids.
        // A de-listed book enters this union as a deleted row whose _id is a
        // `libri` id; resolving it against oai_deleted_records would emit a
        // header for an unrelated record — corruption, not an omission.
        $parts = [];
        $types = '';
        $vals  = [];

        if ($doBooks) {
            $w = ['l.deleted_at IS NULL'];
            // A requested book (desiderata) is not a holding: it must never be
            // listed to a harvester, whatever the set or date window.
            $w[] = \App\Support\BookVisibility::catalogue($this->db, 'l');
            if ($fromMysql !== null)  { $w[] = 'l.updated_at >= ?'; $types .= 's'; $vals[] = $fromMysql; }
            if ($untilMysql !== null) { $w[] = 'l.updated_at <= ?'; $types .= 's'; $vals[] = $untilMysql; }
            // CI-SOFT-DELETE-EXEMPT: $w is initialized for this UNION arm with l.deleted_at IS NULL.
            $parts[] = 'SELECT l.id AS _id, \'book\' AS _entity, \'active\' AS _status, l.updated_at AS _datestamp,'
                . ' \'libri\' AS _source'
                . ' FROM libri l WHERE ' . implode(' AND ', $w);

            // DE-LISTING TOMBSTONES. Flagging an already-harvested book as
            // wanted withdraws it from the holdings: the row stays, but it stops
            // being published. Without this arm the record simply never comes up
            // again and every remote catalogue keeps a stale copy forever — the
            // same failure the plugin already fixed for hard-deleted mastheads.
            //
            // Dated by updated_at, which the flag write bumps, so un-flagging
            // self-heals: the row reappears in the active arm at a newer
            // datestamp and this arm stops matching it. Currently-unflagged rows
            // are excluded, so one id is never both active and deleted in a
            // single response.
            //
            // With persistent deletions, these headers remain harvestable
            // for every requested range that includes their datestamp.
            //
            // Gated on hasActiveTriggers() for conformance, not for capability:
            // this arm derives its tombstones from libri directly and would work
            // without them, but oaiIdentify() advertises deletedRecord='no' when
            // the triggers are absent (shared hosting with no TRIGGER privilege),
            // and OAI-PMH 2.0 §2.5.1 forbids revealing a deleted status at that
            // level. Every tombstone arm below is gated the same way: the
            // tombstone tables can hold rows while Identify says
            // deletedRecord=no (one per-set trigger cannot be installed while
            // the libri one keeps writing, or the triggers were lost after
            // tombstones had been recorded).
            if ($revealDeleted) {
            $delisted = \App\Support\BookVisibility::delisted($this->db, 'l');
            // Both halves, and the second is not redundant. "Wanted" alone
            // tombstones a record that was BORN a request and therefore never
            // reached a harvester at all — a deletion for something nobody was
            // ever given, which also hands anonymous harvesters the ids and
            // timestamps of the library's wish list. Only a row that was once
            // in the catalogue can have been withdrawn from it.
            $w = ['l.deleted_at IS NULL', $delisted, \App\Support\BookVisibility::everCatalogued($this->db, 'l')];
            if ($fromMysql !== null)  { $w[] = 'l.updated_at >= ?'; $types .= 's'; $vals[] = $fromMysql; }
            if ($untilMysql !== null) { $w[] = 'l.updated_at <= ?'; $types .= 's'; $vals[] = $untilMysql; }
            // CI-SOFT-DELETE-EXEMPT: $w is initialized for this UNION arm with l.deleted_at IS NULL.
            $parts[] = 'SELECT l.id AS _id, \'book\' AS _entity, \'deleted\' AS _status, l.updated_at AS _datestamp,'
                . ' \'libri\' AS _source'
                . ' FROM libri l WHERE ' . implode(' AND ', $w);
            }
        }

        if ($doArchives && $auExists) {
            $w = ['deleted_at IS NULL'];
            if ($fromMysql !== null)  { $w[] = 'updated_at >= ?'; $types .= 's'; $vals[] = $fromMysql; }
            if ($untilMysql !== null) { $w[] = 'updated_at <= ?'; $types .= 's'; $vals[] = $untilMysql; }
            // Only units published on the site are harvestable. An
            // unpublished one is left out, never reported as deleted: nothing
            // records whether it was ever public (a draft never was), and
            // without the tombstone triggers Identify says deletedRecord=no.
            $publishedOnly = $this->archivalPublishedSql();
            if ($publishedOnly !== '') {
                $w[] = ltrim(substr($publishedOnly, 5));
            }
            $parts[] = 'SELECT id AS _id, \'archival_unit\' AS _entity, \'active\' AS _status, updated_at AS _datestamp,'
                . ' \'archival_units\' AS _source'
                . ' FROM archival_units WHERE ' . implode(' AND ', $w);
        }

        if ($doPeriodicals) {
            $w = [];
            if ($fromMysql !== null)  { $w[] = 'updated_at >= ?'; $types .= 's'; $vals[] = $fromMysql; }
            if ($untilMysql !== null) { $w[] = 'updated_at <= ?'; $types .= 's'; $vals[] = $untilMysql; }
            $parts[] = 'SELECT id AS _id, \'periodical\' AS _entity, \'active\' AS _status, updated_at AS _datestamp,'
                . ' \'emeroteca_testate\' AS _source'
                . ' FROM emeroteca_testate'
                . ($w !== [] ? ' WHERE ' . implode(' AND ', $w) : '');

            // Mastheads are hard-deleted, so their tombstones live in their own
            // table (see schemaSteps()) and are unioned in separately. Probed,
            // never assumed: the table arrives with this plugin version and
            // PluginManager's self-heal may not have created it yet — a missing
            // table must degrade to "no periodical tombstones", never break the
            // whole ListRecords query.
            if ($revealDeleted && $this->hasPeriodicalTombstoneTable()) {
                $delW = [];
                if ($fromMysql !== null)  { $delW[] = 'datestamp >= ?'; $types .= 's'; $vals[] = $fromMysql; }
                if ($untilMysql !== null) { $delW[] = 'datestamp <= ?'; $types .= 's'; $vals[] = $untilMysql; }
                $parts[] = "SELECT id AS _id, 'periodical' AS _entity, 'deleted' AS _status, datestamp AS _datestamp,"
                    . " 'oai_deleted_periodicals' AS _source"
                    . ' FROM oai_deleted_periodicals'
                    . ($delW !== [] ? ' WHERE ' . implode(' AND ', $delW) : '');
            }
        }

        // Deletion tombstones only cover the entity types the requested set
        // actually contains. A set that tracks no deletions at all must NOT
        // pull in the whole tombstone table — hence the explicit allow-list.
        $delTypes = [];
        if ($doBooks)    { $delTypes[] = 'book'; }
        if ($doArchives) { $delTypes[] = 'archival_unit'; }
        if ($revealDeleted && $delTypes !== []) {
            $delW = [];
            // FIX (issue #140 review): the filter used to be applied only when
            // exactly ONE type was allowed, on the assumption that "two types"
            // meant "all types". That held while the ENUM had two values; it is
            // an accident waiting to happen, so the IN() list is now always
            // emitted. Values come from the fixed allow-list above, never from
            // input.
            $delW[] = "entity_type IN ('" . implode("','", $delTypes) . "')";
            $delW[] = $this->neverPublishedGuard('oai_deleted_records');
            if ($fromMysql !== null)  { $delW[] = 'datestamp >= ?'; $types .= 's'; $vals[] = $fromMysql; }
            if ($untilMysql !== null) { $delW[] = 'datestamp <= ?'; $types .= 's'; $vals[] = $untilMysql; }
            // CI-SOFT-DELETE-EXEMPT: the libri subquery in neverPublishedGuard() targets soft-deleted rows by design.
            $parts[] = "SELECT id AS _id, entity_type AS _entity, 'deleted' AS _status, datestamp AS _datestamp,"
                . " 'oai_deleted_records' AS _source"
                . " FROM oai_deleted_records WHERE " . implode(' AND ', $delW);
        }

        if ($parts === []) {
            return [null, '', []];
        }

        return [implode(' UNION ALL ', $parts), $types, $vals];
    }

    /**
     * Turn a page of record references (harvestUnion() rows) into the full
     * rows the header and metadata writers expect, in the same order.
     *
     * @param list<array<string, mixed>> $pageRefs
     * @return list<array<string, mixed>>
     */
    private function hydrateRecordsPage(array $pageRefs): array
    {
        // Batch-fetch full book rows for the page.
        $bookMap = [];
        $bookIds = array_values(array_map(
            fn($r) => (int) $r['_id'],
            array_filter($pageRefs, fn($r) => $r['_entity'] === 'book' && $r['_status'] === 'active')
        ));
        if (!empty($bookIds)) {
            $ph  = implode(',', array_fill(0, count($bookIds), '?'));
            $sql = "SELECT l.id, l.titolo, l.sottotitolo, l.anno_pubblicazione, l.lingua,
                           l.isbn13, l.isbn10, l.ean, l.issn, l.editore_id, l.genere_id,
                           l.sottogenere_id, l.numero_pagine, l.formato, l.tipo_media,
                           l.descrizione, l.descrizione_plain, l.parole_chiave,
                           l.traduttore, l.illustratore, l.curatore, l.collana,
                           l.numero_serie, l.classificazione_dewey, l.file_url,
                           l.edizione, l.luogo_pubblicazione, l.dimensioni,
                           l.created_at, l.updated_at" . $this->optionalMarcColumnsSql() . "
                      FROM libri l WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($this->db, 'l') . " AND l.id IN ($ph)";
            $stmt = $this->db->prepare($sql);
            if ($stmt !== false) {
                $stmt->bind_param(str_repeat('i', count($bookIds)), ...$bookIds);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res instanceof \mysqli_result) {
                    while ($r = $res->fetch_assoc()) { $bookMap[(int) $r['id']] = $r; }
                    $res->free();
                }
                $stmt->close();
            }
        }

        // Batch-fetch full archival_unit rows for the page.
        $auMap = [];
        $auIds = array_values(array_map(
            fn($r) => (int) $r['_id'],
            array_filter($pageRefs, fn($r) => $r['_entity'] === 'archival_unit' && $r['_status'] === 'active')
        ));
        if (!empty($auIds)) {
            $ph  = implode(',', array_fill(0, count($auIds), '?'));
            // Explicit column list (more reviewable than SELECT *) covering
            // every field RicJsonLdBuilder::buildUnit() reads. Missing any of
            // these columns would silently degrade the RiC-O JSON-LD output
            // for OAI-PMH ListRecords pages (e.g. empty extent, history,
            // dates, locations, rights, ARK).
            $sql = "SELECT id, level, parent_id,
                           reference_code, constructed_title, formal_title,
                           scope_content, archival_history, extent,
                           date_start, date_end,
                           physical_location, language_codes,
                           rights_statement_url, ark_identifier,
                           created_at, updated_at
                      FROM archival_units WHERE deleted_at IS NULL AND id IN ($ph)";
            $stmt = $this->db->prepare($sql);
            if ($stmt !== false) {
                $stmt->bind_param(str_repeat('i', count($auIds)), ...$auIds);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res instanceof \mysqli_result) {
                    while ($r = $res->fetch_assoc()) { $auMap[(int) $r['id']] = $r; }
                    $res->free();
                }
                $stmt->close();
            }
        }

        // Batch-fetch full periodical masthead rows for the page (issue #140).
        $perMap = [];
        $perIds = array_values(array_map(
            fn($r) => (int) $r['_id'],
            array_filter($pageRefs, fn($r) => $r['_entity'] === 'periodical' && $r['_status'] === 'active')
        ));
        if (!empty($perIds)) {
            $ph  = implode(',', array_fill(0, count($perIds), '?'));
            $sql = "SELECT id, titolo, sottotitolo, issn, e_issn, issn_l, editore_id,
                           luogo_pubblicazione, lingua, periodicita, tipo,
                           anno_inizio, anno_fine, genere_id, descrizione,
                           stato_raccolta, created_at, updated_at
                      FROM emeroteca_testate WHERE id IN ($ph)";
            $stmt = $this->db->prepare($sql);
            if ($stmt !== false) {
                $stmt->bind_param(str_repeat('i', count($perIds)), ...$perIds);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res instanceof \mysqli_result) {
                    while ($r = $res->fetch_assoc()) { $perMap[(int) $r['id']] = $r; }
                    $res->free();
                }
                $stmt->close();
            }
        }

        // Batch-fetch deleted record details. Two tombstone tables now feed the
        // union, and their auto-increment ids overlap, so the maps are kept
        // apart and the assembly loop picks by _entity.
        $delMap    = [];
        $perDelMap = [];
        // Selected by _source, not by _entity: a de-listed book is also a
        // deleted, non-periodical row, but its _id is a `libri` id and looking
        // it up here would resolve an unrelated tombstone.
        $delIds = array_values(array_map(
            fn($r) => (int) $r['_id'],
            array_filter(
                $pageRefs,
                fn($r) => $r['_status'] === 'deleted' && ($r['_source'] ?? '') === 'oai_deleted_records'
            )
        ));
        if (!empty($delIds)) {
            $ph  = implode(',', array_fill(0, count($delIds), '?'));
            $sql = "SELECT id, entity_type AS _entity, entity_id, oai_id,
                           datestamp, datestamp AS _datestamp, 'deleted' AS _status
                      FROM oai_deleted_records WHERE id IN ($ph)";
            $stmt = $this->db->prepare($sql);
            if ($stmt !== false) {
                $stmt->bind_param(str_repeat('i', count($delIds)), ...$delIds);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res instanceof \mysqli_result) {
                    while ($r = $res->fetch_assoc()) { $delMap[(int) $r['id']] = $r; }
                    $res->free();
                }
                $stmt->close();
            }
        }

        $perDelIds = array_values(array_map(
            fn($r) => (int) $r['_id'],
            array_filter(
                $pageRefs,
                fn($r) => $r['_status'] === 'deleted' && ($r['_source'] ?? '') === 'oai_deleted_periodicals'
            )
        ));
        if (!empty($perDelIds)) {
            $ph  = implode(',', array_fill(0, count($perDelIds), '?'));
            $sql = "SELECT id, 'periodical' AS _entity, entity_id, oai_id,
                           datestamp, datestamp AS _datestamp, 'deleted' AS _status
                      FROM oai_deleted_periodicals WHERE id IN ($ph)";
            $stmt = $this->db->prepare($sql);
            if ($stmt !== false) {
                $stmt->bind_param(str_repeat('i', count($perDelIds)), ...$perDelIds);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res instanceof \mysqli_result) {
                    while ($r = $res->fetch_assoc()) { $perDelMap[(int) $r['id']] = $r; }
                    $res->free();
                }
                $stmt->close();
            }
        }

        // ── Batch-fetch related data for all book records on this page ─────────
        $authorsMap  = [];
        $publisherMap = [];
        $publishersByBook = []; // issue #143: all publishers per book (ordered)
        $genreMap    = [];

        if (!empty($bookIds)) {
            $ph    = implode(',', array_fill(0, count($bookIds), '?'));
            $types = str_repeat('i', count($bookIds));

            // Batch authors
            $stmtA = $this->db->prepare(
                "SELECT la.libro_id, a.nome, la.ruolo, la.ordine_credito
                   FROM libri_autori la
                   JOIN autori a ON a.id = la.autore_id
                  WHERE la.libro_id IN ($ph)
                  ORDER BY la.libro_id,
                           CASE la.ruolo WHEN 'principale' THEN 0 WHEN 'co-autore' THEN 1 ELSE 2 END,
                           la.ordine_credito IS NULL, la.ordine_credito, a.nome"
            );
            if ($stmtA !== false) {
                $stmtA->bind_param($types, ...$bookIds);
                $stmtA->execute();
                $resA = $stmtA->get_result();
                if ($resA instanceof \mysqli_result) {
                    while ($rowA = $resA->fetch_assoc()) {
                        $authorsMap[(int) $rowA['libro_id']][] = $rowA;
                    }
                    $resA->free();
                }
                $stmtA->close();
            }

            // Batch publishers
            $publisherIds = array_values(array_filter(array_unique(
                array_map(fn($bm) => (int) ($bm['editore_id'] ?? 0), $bookMap)
            )));
            if (!empty($publisherIds)) {
                $ph2   = implode(',', array_fill(0, count($publisherIds), '?'));
                $types2 = str_repeat('i', count($publisherIds));
                $stmtP = $this->db->prepare("SELECT id, nome FROM editori WHERE id IN ($ph2)");
                if ($stmtP !== false) {
                    $stmtP->bind_param($types2, ...$publisherIds);
                    $stmtP->execute();
                    $resP = $stmtP->get_result();
                    if ($resP instanceof \mysqli_result) {
                        while ($rowP = $resP->fetch_assoc()) {
                            $publisherMap[(int) $rowP['id']] = $rowP;
                        }
                        $resP->free();
                    }
                    $stmtP->close();
                }
            }

            // Batch ALL publishers per book (issue #143) from the junction.
            // Guarded: prepare() returns false on installs predating libri_editori.
            $stmtPB = $this->db->prepare(
                "SELECT le.libro_id, e.id, e.nome
                   FROM libri_editori le JOIN editori e ON e.id = le.editore_id
                  WHERE le.libro_id IN ($ph)
                  ORDER BY le.libro_id, le.ordine, e.nome"
            );
            if ($stmtPB !== false) {
                $stmtPB->bind_param($types, ...$bookIds);
                $stmtPB->execute();
                $resPB = $stmtPB->get_result();
                if ($resPB instanceof \mysqli_result) {
                    while ($rowPB = $resPB->fetch_assoc()) {
                        $publishersByBook[(int) $rowPB['libro_id']][] = ['id' => $rowPB['id'], 'nome' => $rowPB['nome']];
                    }
                    $resPB->free();
                }
                $stmtPB->close();
            }

            // Batch genres
            $genreIds = array_values(array_filter(array_unique(
                array_map(fn($bm) => (int) ($bm['genere_id'] ?? 0), $bookMap)
            )));
            if (!empty($genreIds)) {
                $ph3   = implode(',', array_fill(0, count($genreIds), '?'));
                $types3 = str_repeat('i', count($genreIds));
                $stmtG = $this->db->prepare("SELECT id, nome FROM generi WHERE id IN ($ph3)");
                if ($stmtG !== false) {
                    $stmtG->bind_param($types3, ...$genreIds);
                    $stmtG->execute();
                    $resG = $stmtG->get_result();
                    if ($resG instanceof \mysqli_result) {
                        while ($rowG = $resG->fetch_assoc()) {
                            $genreMap[(int) $rowG['id']] = $rowG;
                        }
                        $resG->free();
                    }
                    $stmtG->close();
                }
            }
        }

        // ── Batch-fetch related data for the periodical rows on this page ──────
        // (issue #140) Same N+1 avoidance the book arm does: one query for the
        // publishers and one for the genres referenced by the page's mastheads.
        $perPublisherMap = [];
        $perGenreMap     = [];
        if ($perMap !== []) {
            $perPublisherIds = array_values(array_filter(array_unique(
                array_map(fn($pm) => (int) ($pm['editore_id'] ?? 0), $perMap)
            )));
            if (!empty($perPublisherIds)) {
                $phP = implode(',', array_fill(0, count($perPublisherIds), '?'));
                $stmtPP = $this->db->prepare("SELECT id, nome FROM editori WHERE id IN ($phP)");
                if ($stmtPP !== false) {
                    $stmtPP->bind_param(str_repeat('i', count($perPublisherIds)), ...$perPublisherIds);
                    $stmtPP->execute();
                    $resPP = $stmtPP->get_result();
                    if ($resPP instanceof \mysqli_result) {
                        while ($rowPP = $resPP->fetch_assoc()) {
                            $perPublisherMap[(int) $rowPP['id']] = $rowPP;
                        }
                        $resPP->free();
                    }
                    $stmtPP->close();
                }
            }

            $perGenreIds = array_values(array_filter(array_unique(
                array_map(fn($pm) => (int) ($pm['genere_id'] ?? 0), $perMap)
            )));
            if (!empty($perGenreIds)) {
                $phG = implode(',', array_fill(0, count($perGenreIds), '?'));
                $stmtPG = $this->db->prepare("SELECT id, nome FROM generi WHERE id IN ($phG)");
                if ($stmtPG !== false) {
                    $stmtPG->bind_param(str_repeat('i', count($perGenreIds)), ...$perGenreIds);
                    $stmtPG->execute();
                    $resPG = $stmtPG->get_result();
                    if ($resPG instanceof \mysqli_result) {
                        while ($rowPG = $resPG->fetch_assoc()) {
                            $perGenreMap[(int) $rowPG['id']] = $rowPG;
                        }
                        $resPG->free();
                    }
                    $stmtPG->close();
                }
            }
        }

        // Batch-fetch digital_assets for all books on this page to avoid N+1 in writeBookMag().
        // ORDER BY libro_id, id + first-wins replicates fetchDigitalAsset's ORDER BY id LIMIT 1.
        $assetMap = [];
        if (!empty($bookIds)) {
            $ph4    = implode(',', array_fill(0, count($bookIds), '?'));
            $types4 = str_repeat('i', count($bookIds));
            $stmtA  = $this->db->prepare(
                "SELECT libro_id, url, md5_hash, filesize, image_width, image_height, ppi, filetype
                   FROM digital_assets WHERE libro_id IN ($ph4) ORDER BY libro_id, id"
            );
            if ($stmtA !== false) {
                $stmtA->bind_param($types4, ...$bookIds);
                $stmtA->execute();
                $resA = $stmtA->get_result();
                if ($resA instanceof \mysqli_result) {
                    while ($rowA = $resA->fetch_assoc()) {
                        $lid = (int) $rowA['libro_id'];
                        // First-wins: keep only the row with the smallest id per libro_id.
                        if (!isset($assetMap[$lid])) {
                            $assetMap[$lid] = $rowA;
                        }
                    }
                    $resA->free();
                }
                $stmtA->close();
            }
        }

        // Fetch MAG config once for the whole page (used by writeBookMag).
        $magConfig = !empty($bookIds) ? $this->fetchMagProjectConfig() : [];

        // Reassemble page in UNION order.
        $result = [];
        foreach ($pageRefs as $ref) {
            $id = (int) $ref['_id'];
            $source = (string) ($ref['_source'] ?? '');
            if ($ref['_status'] === 'deleted' && $source === 'libri') {
                // De-listed book: the tombstone has no row of its own. Built
                // here from the union reference, with entity_id carrying the
                // `libri` id buildOaiId() reads for a deleted record — the same
                // shape a tombstone table row arrives in.
                $result[] = [
                    '_entity'    => 'book',
                    '_status'    => 'deleted',
                    'entity_id'  => $id,
                    'datestamp'  => $ref['_datestamp'],
                    '_datestamp' => $ref['_datestamp'],
                ];
            } elseif ($ref['_status'] === 'deleted') {
                $tomb = $source === 'oai_deleted_periodicals'
                    ? ($perDelMap[$id] ?? null)
                    : ($delMap[$id] ?? null);
                if ($tomb !== null) { $result[] = $tomb; }
            } elseif ($ref['_entity'] === 'book' && isset($bookMap[$id])) {
                $row = $bookMap[$id];
                $row['_entity']    = 'book';
                $row['_status']    = 'active';
                $row['_datestamp'] = $row['updated_at'];
                // Attach pre-fetched related data to avoid N+1 queries in writeMetadata().
                $row['_authors']   = $authorsMap[$id] ?? [];
                $pbPrimary = $publisherMap[(int) ($row['editore_id'] ?? 0)] ?? null;
                $row['_publisher'] = $pbPrimary; // kept for back-compat
                $row['_publishers'] = $publishersByBook[$id]
                    ?? ($pbPrimary !== null ? [$pbPrimary] : []);
                $row['_genre']     = $genreMap[(int) ($row['genere_id'] ?? 0)] ?? null;
                $row['_mag_config'] = $magConfig;
                $row['_digital_asset'] = $assetMap[$id] ?? null;
                $result[] = $row;
            } elseif ($ref['_entity'] === 'archival_unit' && isset($auMap[$id])) {
                $row = $auMap[$id];
                $row['_entity']    = 'archival_unit';
                $row['_status']    = 'active';
                $row['_datestamp'] = $row['updated_at'];
                $result[] = $row;
            } elseif ($ref['_entity'] === 'periodical' && isset($perMap[$id])) {
                $row = $perMap[$id];
                $row['_entity']    = 'periodical';
                $row['_status']    = 'active';
                $row['_datestamp'] = $row['updated_at'];
                $row['_publisher'] = $perPublisherMap[(int) ($row['editore_id'] ?? 0)] ?? null;
                $row['_genre']     = $perGenreMap[(int) ($row['genere_id'] ?? 0)] ?? null;
                $result[] = $row;
            }
        }

        return $result;
    }

    // ── Resumption token management ───────────────────────────────────────────

    private function saveResumptionToken(
        string $metadataPrefix,
        string $from,
        string $until,
        string $set,
        int $cursor,
        string $composition
    ): string {
        $token   = bin2hex(random_bytes(24));
        $payload = json_encode([
            'metadataPrefix' => $metadataPrefix,
            'from'           => $from,
            'until'          => $until,
            'set'            => $set,
            'cursor'         => $cursor,
            // Which UNION arms the cursor was computed against — see
            // harvestComposition(). Without it, OFFSET paging silently skips
            // records when a content module is toggled mid-harvest.
            'composition'    => $composition,
        ], JSON_UNESCAPED_SLASHES);
        // FIX F063: previously computed `expires_at` with PHP `date(time()+TTL)`
        // (server local TZ from date.timezone), but loadResumptionToken()
        // compares against MySQL `NOW()` (MySQL session TZ). When PHP and MySQL
        // ran in different time zones (common on shared hosting: PHP=Europe/Rome
        // server-side default, MySQL=UTC), a freshly-minted token could already
        // appear expired or live for the wrong duration → spurious
        // badResumptionToken errors mid-harvest.
        //
        // Solution: compute the expiry in MySQL itself using
        // DATE_ADD(NOW(), INTERVAL ? SECOND) so the TZ is whatever NOW() is —
        // identical to the comparison side in loadResumptionToken().
        $ttl = self::TOKEN_TTL;

        $stmt = $this->db->prepare(
            'INSERT INTO oai_resumption_tokens (token, payload, expires_at) '
            . 'VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))'
        );
        if ($stmt === false) {
            SecureLogger::error('[OaiPmhServer] saveResumptionToken prepare() failed: ' . $this->db->error);
            return $token;
        }
        $stmt->bind_param('ssi', $token, $payload, $ttl);
        if (!$stmt->execute()) {
            SecureLogger::error('[OaiPmhServer] saveResumptionToken INSERT failed: ' . $stmt->error);
        }
        $stmt->close();

        return $token;
    }

    /**
     * @return array{metadataPrefix:string, from:string, until:string, set:string, cursor:int, composition:string}|null
     */
    private function loadResumptionToken(string $token): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT payload FROM oai_resumption_tokens WHERE token = ? AND expires_at > NOW()'
        );
        if ($stmt === false) { return null; }
        $stmt->bind_param('s', $token);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();

        if ($row === null || empty($row['payload'])) { return null; }

        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload)) { return null; }

        return [
            'metadataPrefix' => (string) ($payload['metadataPrefix'] ?? 'oai_dc'),
            'from'           => (string) ($payload['from'] ?? ''),
            'until'          => (string) ($payload['until'] ?? ''),
            'set'            => (string) ($payload['set'] ?? ''),
            'cursor'         => max(0, (int) ($payload['cursor'] ?? 0)),
            // A token minted before the composition marker existed carries no
            // guarantee at all, so it is deliberately mapped to a value that
            // can never match a freshly derived composition (which is a
            // '|'-joined list of arm names, never '?'). Such a token is
            // answered with badResumptionToken and the harvest restarts —
            // the safe outcome for the at most 24h of in-flight tokens that
            // straddle an upgrade.
            'composition'    => isset($payload['composition'])
                ? (string) $payload['composition']
                : '?legacy',
        ];
    }

    private function purgeExpiredTokens(): void
    {
        $this->db->query("DELETE FROM oai_resumption_tokens WHERE expires_at < NOW()");
    }

    // ── Related data fetchers ─────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAuthorsForBook(int $bookId): array
    {
        $stmt = $this->db->prepare(
            'SELECT a.nome, la.ruolo, la.ordine_credito
               FROM libri_autori la
               JOIN autori a ON a.id = la.autore_id
              WHERE la.libro_id = ?
              ORDER BY CASE la.ruolo WHEN \'principale\' THEN 0 WHEN \'co-autore\' THEN 1 ELSE 2 END,
                       la.ordine_credito IS NULL, la.ordine_credito, a.nome'
        );
        if ($stmt === false) { return []; }
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        if ($res instanceof \mysqli_result) {
            while ($r = $res->fetch_assoc()) { $out[] = $r; }
            $res->free();
        }
        $stmt->close();
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPublisher(int $editorId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, nome FROM editori WHERE id = ?');
        if ($stmt === false) { return null; }
        $stmt->bind_param('i', $editorId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        return $row;
    }

    /**
     * All publishers for a book (issue #143), ordered. Falls back to the single
     * primary publisher (editore_id) when the libri_editori junction is empty or
     * absent (installs predating the multi-publisher migration).
     *
     * @return list<array<string, mixed>>
     */
    private function fetchPublishersForBook(int $bookId, ?int $primaryEditoreId): array
    {
        $out = [];
        $stmt = $this->db->prepare(
            'SELECT e.id, e.nome
               FROM libri_editori le
               JOIN editori e ON e.id = le.editore_id
              WHERE le.libro_id = ?
              ORDER BY le.ordine, e.nome'
        );
        if ($stmt !== false) {
            $stmt->bind_param('i', $bookId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res instanceof \mysqli_result) {
                while ($r = $res->fetch_assoc()) { $out[] = $r; }
                $res->free();
            }
            $stmt->close();
        }
        if ($out === [] && $primaryEditoreId !== null && $primaryEditoreId > 0) {
            $single = $this->fetchPublisher($primaryEditoreId);
            if ($single !== null) { $out[] = $single; }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchGenre(int $genreId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, nome FROM generi WHERE id = ?');
        if ($stmt === false) { return null; }
        $stmt->bind_param('i', $genreId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchMagProjectConfig(): array
    {
        $res = $this->db->query('SELECT * FROM mag_project_config ORDER BY id LIMIT 1');
        if ($res instanceof \mysqli_result) {
            $row = $res->fetch_assoc();
            $res->free();
            if ($row !== null) { return $row; }
        }
        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchDigitalAsset(int $bookId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT url, md5_hash, filesize, image_width, image_height, ppi, filetype
               FROM digital_assets WHERE libro_id = ? ORDER BY id LIMIT 1'
        );
        if ($stmt === false) { return null; }
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        return is_array($row) ? $row : null;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $rec
     */
    private function buildOaiId(array $rec, string $host): string
    {
        $entity = match ($rec['_entity']) {
            'archival_unit' => 'archival_unit',
            'periodical'    => 'periodical',
            default         => 'book',
        };
        // For deleted records use entity_id (stored by trigger); for active records use id.
        // Both use the same host-based namespace for OAI identifier consistency.
        $recId = $rec['_status'] === 'deleted'
            ? (string) ($rec['entity_id'] ?? '')
            : (string) ($rec['id'] ?? '');
        return 'oai:' . $host . ':' . $entity . ':' . $recId;
    }

    /**
     * @param array<string, mixed> $rec
     */
    private function recordDatestamp(array $rec): string
    {
        $raw = (string) ($rec['_datestamp'] ?? $rec['updated_at'] ?? $rec['datestamp'] ?? '');
        if ($raw === '') { return gmdate('Y-m-d\TH:i:s\Z'); }
        $ts = strtotime($raw);
        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : gmdate('Y-m-d\TH:i:s\Z');
    }

    /**
     * ISO 639-2/B code for one stored language (Italian/English/native name,
     * ISO 639-1 or 639-2 code), or null when it is not recognised.
     */
    private function languageCode(string $lang): ?string
    {
        return MarcLanguage::codeFor($lang);
    }

    /**
     * The individual languages of a stored lingua value ("italiano, inglese").
     *
     * @return list<string>
     */
    private function languageList(string $lang): array
    {
        return MarcLanguage::listOf($lang);
    }

    /** DCMI Type Vocabulary term for a libri.tipo_media value. */
    private function dcmiType(string $tipoMedia): string
    {
        return match (strtolower(trim($tipoMedia))) {
            'audiolibro', 'disco', 'cd', 'audio', 'vinile' => 'Sound',
            'dvd', 'video', 'bluray', 'blu-ray'            => 'MovingImage',
            'immagine', 'image', 'foto', 'stampa'          => 'Image',
            'fondo', 'collection'                          => 'Collection',
            default                                        => 'Text',
        };
    }

    /** Whether a libri row describes a serial (MARC bibliographic level 's'). */
    private function isSerialRecord(array $row): bool
    {
        return in_array(strtolower((string) ($row['tipo_media'] ?? '')), ['periodical', 'serial', 'periodico', 'rivista'], true);
    }

    private function oaiError(\XMLWriter $xw, string $code, string $message): void
    {
        $xw->startElement('error');
        $xw->writeAttribute('code', $code);
        $xw->text($message);
        $xw->endElement();
    }

    // ── UNIMARC direct download endpoints ────────────────────────────────────

    /**
     * GET /admin/books/{id}/unimarc.xml
     *
     * Returns the UNIMARC/XML record as a standalone downloadable file.
     *
     * @param array<string, string> $args
     */
    public function downloadUnimarcXmlAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $out = null;
        if (!$this->requireAdminForDownload($response, $out, $request)) {
            return $out;
        }

        $id  = (int) ($args['id'] ?? 0);
        $row = $this->fetchBookById($id);
        if ($row === null) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Book not found']));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }

        $authors    = $this->fetchAuthorsForBook($id);
        $publishers = $this->fetchPublishersForBook($id, !empty($row['editore_id']) ? (int) $row['editore_id'] : null);
        $genre      = !empty($row['genere_id'])  ? $this->fetchGenre((int) $row['genere_id'])     : null;

        $xw = new \XMLWriter();
        $xw->openMemory();
        $xw->startDocument('1.0', 'UTF-8');
        $this->writeBookUnimarc($xw, $row, $authors, $publishers, $genre);
        $xw->endDocument();
        $xml = $xw->outputMemory();

        $filename = 'unimarc-' . $id . '.xml';
        $response->getBody()->write($xml);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /**
     * GET /admin/books/{id}/unimarc.mrc
     *
     * Returns the UNIMARC record in ISO 2709 binary format.
     *
     * @param array<string, string> $args
     */
    public function downloadUnimarcMrcAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $out = null;
        if (!$this->requireAdminForDownload($response, $out, $request)) {
            return $out;
        }

        $id  = (int) ($args['id'] ?? 0);
        $row = $this->fetchBookById($id);
        if ($row === null) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Book not found']));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }

        $authors    = $this->fetchAuthorsForBook($id);
        $publishers = $this->fetchPublishersForBook($id, !empty($row['editore_id']) ? (int) $row['editore_id'] : null);
        $genre      = !empty($row['genere_id'])  ? $this->fetchGenre((int) $row['genere_id'])     : null;

        return $this->unimarcMrcResponse($response, $id, $row, $authors, $publishers, $genre);
    }

    /**
     * The ISO 2709 download response of one book. A record that had to be
     * shortened or reduced to fit 99,999 bytes, or a field cut to the
     * 9,999-byte field limit, is still a 200 with the file, but says so: in
     * the X-Pinakes-Record-Fit header (shortened / reduced), in
     * X-Pinakes-Fields-Cut (how many fields), and in the log, as the bulk
     * MARC export logs it, so no metadata is lost silently.
     *
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $authors
     * @param list<array<string, mixed>> $publishers
     * @param array<string, mixed>|null  $genre
     */
    private function unimarcMrcResponse(ResponseInterface $response, int $id, array $row, array $authors, array $publishers, ?array $genre): ResponseInterface
    {
        $level = 'full';
        $cuts = [];
        try {
            $binary = $this->bookToFittingIso2709($row, $authors, $publishers, $genre, $level, $cuts);
        } catch (\OverflowException $e) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Record too long for ISO 2709: ' . $e->getMessage()]));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json');
        }
        $filename = 'unimarc-' . $id . '.mrc';

        $response->getBody()->write($binary);
        $response = $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/marc')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        if ($level !== 'full') {
            \App\Support\SecureLogger::warning('[OAI-PMH] UNIMARC download over the ISO 2709 limit, sent ' . ($level === 'shortened' ? 'with long texts shortened' : 'as a reduced record'), ['book_id' => $id]);
            $response = $response->withHeader('X-Pinakes-Record-Fit', (string) $level);
        }
        foreach ($cuts as $cut) {
            \App\Support\SecureLogger::warning('[OAI-PMH] UNIMARC download field cut to the ISO 2709 field limit', ['book_id' => $id, 'detail' => $cut]);
        }
        if ($cuts !== []) {
            $response = $response->withHeader('X-Pinakes-Fields-Cut', (string) count($cuts));
        }
        return $response;
    }

    /**
     * Require admin or staff via session or HTTP Basic Auth.
     *
     * RFC 7235 compliant: missing or invalid credentials answer 401 with a
     * WWW-Authenticate challenge; more than 10 Basic attempts per IP in
     * 300 s answer 429 (Retry-After) before the password is even checked.
     *
     * @param ResponseInterface       $response template response
     * @param ResponseInterface|null  &$out     set to 401 or 429 on failure
     * @param ServerRequestInterface|null $request used for Basic Auth header
     */
    private function requireAdminForDownload(
        ResponseInterface $response,
        ?ResponseInterface &$out,
        ?ServerRequestInterface $request = null
    ): bool {
        if ($this->requireAdminOrStaff()) {
            return true;
        }

        $auth = $request !== null ? $request->getHeaderLine('Authorization') : '';
        if ($request !== null && $auth !== '' && str_starts_with($auth, 'Basic ')) {
            // Throttle credential guessing per client IP AND account, checked
            // BEFORE the password (same 10 attempts / 300 s as the ResourceSync
            // gate and the mobile login): every attempt counts toward the
            // limit, and a success clears only that account's counter — a
            // staff login can no longer wipe the counter of guesses at another
            // account from the same IP (same key shape as NCIP).
            $ip      = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
            $decoded = base64_decode(substr($auth, 6), true);
            $parts   = $decoded !== false ? explode(':', $decoded, 2) : [];
            // Plus a failures-only bucket per IP that no success clears, so
            // spraying many accounts (or spellings of one) is capped too.
            $rlId    = 'oai_unimarc_basic:' . \App\Support\RateLimiter::clientKey($ip) . ':' . \App\Support\RateLimiter::accountKey($parts[0] ?? '');
            $rlIpId  = 'oai_unimarc_basic_fail:' . \App\Support\RateLimiter::clientKey($ip);
            if (\App\Support\RateLimiter::isLimited($rlIpId, 30, 300, false) || \App\Support\RateLimiter::isLimited($rlId, 10, 300)) {
                $out = $response->withStatus(429)->withHeader('Retry-After', '300');
                return false;
            }
            if (count($parts) === 2 && $this->authenticateBasicOai($parts[0], $parts[1], $request)) {
                \App\Support\RateLimiter::reset($rlId);
                return true;
            }
            \App\Support\RateLimiter::isLimited($rlIpId, 30, 300); // count this failure for the IP
        }

        // Missing or invalid credentials — challenge the client (RFC 7235 §3.1)
        $out = $response->withStatus(401)->withHeader('WWW-Authenticate', 'Basic realm="OAI-PMH"');
        return false;
    }

    /**
     * Admin/staff Basic credentials, held to the same gates as the
     * interactive login and NCIP: a verified email and the plugin
     * 'login.validate' hook (2FA, allow-lists...), on the 'oai-pmh' channel,
     * so a verification plugin cannot be bypassed through this endpoint.
     */
    private function authenticateBasicOai(string $email, string $pass, ServerRequestInterface $request): bool
    {
        $stmt = $this->db->prepare(
            "SELECT password, email_verificata FROM utenti WHERE email = ? AND stato = 'attivo'
             AND tipo_utente IN ('admin','staff') LIMIT 1"
        );
        if ($stmt === false) { return false; }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $res  = $stmt->get_result();
        $row  = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($row === null) {
            // Constant-time dummy verify: an unknown admin/staff email costs
            // the same bcrypt work as a wrong password (no enumeration oracle).
            \App\Support\PasswordTiming::equalize($pass);
            return false;
        }
        if (!password_verify($pass, (string) $row['password'])) {
            return false;
        }
        return (int) ($row['email_verificata'] ?? 0) === 1
            && (bool) \App\Support\Hooks::apply('login.validate', true, [$email, $request, 'oai-pmh']);
    }

    /**
     * Fetch a single active book row from `libri`.
     *
     * @return array<string, mixed>|null
     */
    private function fetchBookById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1'
        );
        if ($stmt === false) { return null; }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res instanceof \mysqli_result) ? $res->fetch_assoc() : null;
        $stmt->close();
        return $row;
    }

    /**
     * The ISO 2709 download of one book, always within the 99,999-byte
     * limit when the bulk MARC export can fit it: the full record, else the
     * long free texts shortened, else the reduced record the bulk export
     * falls back to (short texts, at most 20 authors and 5 publishers). The
     * record stays the plain one (not extended), as the download always was.
     * $level says which record was written (full, shortened, reduced) and
     * $cuts lists the fields of that record cut to the 9,999-byte limit.
     *
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $authors
     * @param list<array<string, mixed>> $publishers
     * @param array<string, mixed>|null  $genre
     * @param list<string>               $cuts
     * @throws \OverflowException when even the reduced record does not fit
     */
    private function bookToFittingIso2709(array $row, array $authors, array $publishers, ?array $genre, string &$level = '', array &$cuts = []): string
    {
        $export = \App\Controllers\MarcExportController::class;
        $attempts = [
            'full' => [$row, $authors, $publishers],
            'shortened' => [$export::shortenTexts($row), $authors, $publishers],
            'reduced' => [$export::shortenTexts($row, $export::REDUCED_TEXT_LENGTH), array_slice($authors, 0, $export::REDUCED_AUTHORS), array_slice($publishers, 0, $export::REDUCED_PUBLISHERS)],
        ];
        $reduced = array_pop($attempts);
        foreach ($attempts as $name => [$r, $a, $p]) {
            try {
                $notes = [];
                $bytes = $this->bookToIso2709($r, $a, $p, $genre, $notes);
                $level = $name;
                $cuts = $notes;
                return $bytes;
            } catch (\OverflowException) {
                continue;
            }
        }
        // The reduced record is the last attempt: its overflow is the caller's.
        [$r, $a, $p] = $reduced;
        $notes = [];
        $bytes = $this->bookToIso2709($r, $a, $p, $genre, $notes);
        $level = 'reduced';
        $cuts = $notes;
        return $bytes;
    }

    /**
     * Serialize a book record to an ISO 2709 binary UNIMARC record.
     *
     * Structure: Leader(24) + Directory(12 per field + FT) + Fields(each ends FT) + RT
     *
     * @param array<string, mixed>             $row
     * @param list<array<string, mixed>>        $authors
     * @param list<array<string, mixed>>        $publishers
     * @param array<string, mixed>|null         $genre
     * @param list<string>                      $cuts the fields cut to the 9,999-byte field limit
     */
    private function bookToIso2709(
        array $row,
        array $authors,
        array $publishers,
        ?array $genre,
        array &$cuts = []
    ): string {
        // Same record as the MARCXchange download, serialized by the shared
        // ISO 2709 writer: leader length (00-04) and base address (12-16)
        // filled in, every other leader position as the template says.
        $notes = [];
        $bytes = Iso2709Writer::serialize(BookMarcBuilder::unimarc($row, $authors, $publishers, $genre), $notes);
        $cuts = $notes ?? [];
        return $bytes;
    }

    // ── Digital-assets admin UI ───────────────────────────────────────────────

    /**
     * Hook: book.form.fields — injects MAG digital-assets section into book edit form.
     *
     * @param array<string,mixed>|null $book
     * @param int|null                 $bookId
     */
    public function renderBookDigitalAssets(?array $book, ?int $bookId): void
    {
        if ($bookId === null) {
            return;
        }

        $assets = [];
        $stmt = $this->db->prepare(
            'SELECT id, url, filetype, md5_hash, filesize, image_width, image_height, ppi
               FROM digital_assets WHERE libro_id = ? ORDER BY id'
        );
        if ($stmt) {
            $stmt->bind_param('i', $bookId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $assets[] = $row;
            }
            $stmt->close();
        }

        $csrfToken = \App\Support\Csrf::ensureToken();
        include __DIR__ . '/views/book-digital-assets.php';
    }

    /**
     * AJAX: POST /admin/api/books/{id}/digital-assets — add a digital asset.
     *
     * @param array<string,string> $args
     */
    public function digitalAssetAddAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff()) {
            return $this->jsonError($response, 'Unauthorized', 403);
        }

        $body  = (string) $request->getBody();
        $data  = (array) (json_decode($body, true) ?? []);
        $token = (string) ($data['csrf_token'] ?? '');
        if (!\App\Support\Csrf::validate($token)) {
            return $this->jsonError($response, 'Token CSRF non valido.');
        }

        $bookId = (int) ($args['id'] ?? 0);
        if ($bookId <= 0) {
            return $this->jsonError($response, 'ID libro non valido.');
        }

        $url      = trim((string) ($data['url'] ?? ''));
        $filetype = trim((string) ($data['filetype'] ?? 'PDF'));
        $md5      = trim((string) ($data['md5_hash'] ?? ''));
        $filesize = max(0, (int) ($data['filesize'] ?? 0));
        $width    = max(0, (int) ($data['image_width'] ?? 0));
        $height   = max(0, (int) ($data['image_height'] ?? 0));
        $ppi      = max(0, (int) ($data['ppi'] ?? 0));

        if ($url === '') {
            return $this->jsonError($response, 'URL obbligatorio.');
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return $this->jsonError($response, 'URL non valido.');
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $this->jsonError($response, 'Solo URL http/https consentiti.');
        }
        $allowedTypes = ['PDF', 'TIFF', 'JPEG', 'PNG', 'EPUB'];
        if (!in_array(strtoupper($filetype), $allowedTypes, true)) {
            $filetype = 'PDF';
        } else {
            $filetype = strtoupper($filetype);
        }
        if ($md5 !== '' && !preg_match('/^[0-9a-f]{32}$/i', $md5)) {
            return $this->jsonError($response, 'MD5 hash non valido (32 caratteri esadecimali).');
        }

        // Verify the book exists and is not soft-deleted.
        $chk = $this->db->prepare('SELECT 1 FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        if (!$chk) {
            return $this->jsonError($response, 'Errore database.');
        }
        $chk->bind_param('i', $bookId);
        $chk->execute();
        $chk->store_result();
        if ($chk->num_rows === 0) {
            $chk->close();
            return $this->jsonError($response, 'Libro non trovato.', 404);
        }
        $chk->close();

        $stmt = $this->db->prepare(
            'INSERT INTO digital_assets
             (libro_id, url, filetype, md5_hash, filesize, image_width, image_height, ppi, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        if ($stmt === false) {
            return $this->jsonError($response, 'Errore database.');
        }
        // FIX F067: bind_param type string corrected from 'issssiii' to 'isssiiii' to match arg order (i,s,s,s,i,i,i,i)
        $stmt->bind_param('isssiiii', $bookId, $url, $filetype, $md5, $filesize, $width, $height, $ppi);
        if (!$stmt->execute()) {
            $stmt->close();
            return $this->jsonError($response, 'Errore nel salvataggio.');
        }
        $newId = (int) $this->db->insert_id;
        $stmt->close();

        return $this->jsonSuccess($response, [
            'asset' => [
                'id'           => $newId,
                'url'          => $url,
                'filetype'     => $filetype,
                'md5_hash'     => $md5,
                'filesize'     => $filesize,
                'image_width'  => $width,
                'image_height' => $height,
                'ppi'          => $ppi,
            ],
        ]);
    }

    /**
     * AJAX: POST /admin/api/books/{id}/digital-assets/{aid}/delete — delete a digital asset.
     *
     * @param array<string,string> $args
     */
    public function digitalAssetDeleteAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        if (!$this->requireAdminOrStaff()) {
            return $this->jsonError($response, 'Unauthorized', 403);
        }

        $body  = (string) $request->getBody();
        $data  = (array) (json_decode($body, true) ?? []);
        $token = (string) ($data['csrf_token'] ?? '');
        if (!\App\Support\Csrf::validate($token)) {
            return $this->jsonError($response, 'Token CSRF non valido.');
        }

        $bookId  = (int) ($args['id']  ?? 0);
        $assetId = (int) ($args['aid'] ?? 0);
        if ($bookId <= 0 || $assetId <= 0) {
            return $this->jsonError($response, 'Parametri non validi.');
        }

        $stmt = $this->db->prepare(
            'DELETE FROM digital_assets WHERE id = ? AND libro_id = ? LIMIT 1'
        );
        if ($stmt === false) {
            return $this->jsonError($response, 'Errore database.');
        }
        $stmt->bind_param('ii', $assetId, $bookId);
        if (!$stmt->execute()) {
            $stmt->close();
            return $this->jsonError($response, 'Errore nell\'eliminazione.');
        }
        $stmt->close();

        return $this->jsonSuccess($response, []);
    }

    private function requireAdminOrStaff(): bool
    {
        // Decide on the role read from the database on this request, not on
        // the login-time session snapshot: a lookup failure or a demoted /
        // suspended account fails CLOSED (same contract as AdminAuthMiddleware).
        return isset($_SESSION['user'])
            && \App\Support\SessionRoleRevalidator::holdsActiveRole(['admin', 'staff'], $this->db);
    }

    /**
     * @param array<string,mixed> $data
     */
    private function jsonSuccess(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write((string) json_encode(array_merge(['success' => true], $data)));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function jsonError(ResponseInterface $response, string $error, int $status = 400): ResponseInterface
    {
        $response->getBody()->write((string) json_encode(['success' => false, 'error' => $error]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    /**
     * SQL guard for oai_deleted_records: drop a BOOK tombstone whose row is a
     * library request that never reached the catalogue.
     *
     * The soft-delete trigger fires for every book, and it cannot tell a
     * withdrawn holding from a wish list entry — the desiderata columns may not
     * even exist when the trigger is created. Filtering at read time also
     * covers the tombstones already recorded, which changing the trigger would
     * not. A tombstone for such a row announces the deletion of a record no
     * harvester was given, and publishes the request's id and timestamps.
     *
     * Inert without the plugin: delisted() is then 0=1 and nothing is dropped.
     * Archival units and any other entity type are never affected.
     */
    private function neverPublishedGuard(string $alias): string
    {
        if (!preg_match('/^[a-z_]+$/', $alias)) {
            throw new \InvalidArgumentException('Invalid SQL alias');
        }
        $delisted = \App\Support\BookVisibility::delisted($this->db, 'nl');
        $everCatalogued = \App\Support\BookVisibility::everCatalogued($this->db, 'nl');

        // CI-SOFT-DELETE-EXEMPT: the guard must see the soft-deleted row the tombstone is about.
        return "NOT ({$alias}.entity_type = 'book' AND EXISTS (SELECT 1 FROM libri nl WHERE nl.id = {$alias}.entity_id"
            . " AND {$delisted} AND NOT ({$everCatalogued})))";
    }
}
