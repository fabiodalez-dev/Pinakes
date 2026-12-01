<?php
declare(strict_types=1);

/**
 * OAI-PMH: a per-set source enabled AFTER the OAI-PMH plugin still gets its
 * deletion trigger, and Identify never promises persistent deletions it does
 * not record.
 *
 * installTriggers() skips a trigger whose watched table does not exist yet,
 * and it only ran from OAI's own ensureSchema(). Enabling Emeroteca (or
 * Archives) later therefore left trg_emeroteca_hard_delete uninstalled: a
 * masthead a harvester had received was hard-deleted with no tombstone, while
 * Identify kept saying deletedRecord=persistent because the libri trigger
 * alone satisfied the old "any trigger" probe.
 *
 * The suite reproduces that order of events in a disposable database and
 * drives the REAL dispatcher (oaiPmhAction), asserting what a harvester sees.
 *
 * Run: php tests/oai-late-plugin-triggers.unit.php   (exit 0 iff all pass)
 */

use App\Plugins\OaiPmhServer\OaiPmhServerPlugin;
use App\Support\HookManager;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/oai-pmh-server/OaiPmhServerPlugin.php';
require_once $root . '/storage/plugins/emeroteca/EmerotecaPlugin.php';
require_once $root . '/storage/plugins/archives/ArchivesPlugin.php';

if (!function_exists('__')) {
    function __(string $text, mixed ...$args): string
    {
        return $args ? vsprintf($text, $args) : $text;
    }
}

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

/**
 * mysqli that records every CREATE / DROP TRIGGER it is asked to run, and can
 * simulate losing the creation race: with $raceOn set, the first CREATE
 * TRIGGER naming it is first run once on its own (the concurrent request
 * winning), so the plugin's own CREATE then fails with 1359.
 */
final class TriggerRecordingDb extends mysqli
{
    /** @var list<string> */
    public array $createTriggers = [];

    /** @var list<string> */
    public array $dropTriggers = [];

    public ?string $raceOn = null;

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if (stripos($query, 'CREATE TRIGGER') !== false) {
            $this->createTriggers[] = $query;
            if ($this->raceOn !== null && str_contains($query, '`' . $this->raceOn . '`')) {
                $this->raceOn = null;
                parent::query($query);
            }
        }
        if (stripos($query, 'DROP TRIGGER') !== false) {
            $this->dropTriggers[] = $query;
        }
        return parent::query($query, $result_mode);
    }
}

$sb = hardeningSandboxDb('oaitrg');
if ($sb === null) {
    echo "SKIP: no database configured\n";
    exit(0);
}
$sb['db']->close();

$settings = hardeningDbSettings();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $settings['socket'] !== '' && file_exists($settings['socket'])
    ? new TriggerRecordingDb('localhost', $settings['user'], $settings['pass'], $sb['name'], 0, $settings['socket'])
    : new TriggerRecordingDb($settings['host'] !== '' ? $settings['host'] : '127.0.0.1', $settings['user'], $settings['pass'], $sb['name'], $settings['port']);
$db->set_charset('utf8mb4');
$sandboxName = $sb['name'];
$drop = static function () use ($db, $sandboxName): void {
    try {
        $db->query("DROP DATABASE IF EXISTS `{$sandboxName}`");
        $db->close();
    } catch (\Throwable) {
        // best effort
    }
};

$triggers = static function () use ($db): array {
    $out = [];
    $res = $db->query(
        "SELECT TRIGGER_NAME, CREATED, ACTION_STATEMENT FROM INFORMATION_SCHEMA.TRIGGERS
          WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'trg\\_%'"
    );
    while ($row = $res->fetch_assoc()) {
        $out[(string) $row['TRIGGER_NAME']] = (string) $row['CREATED'] . '|' . md5((string) $row['ACTION_STATEMENT']);
    }
    return $out;
};

/** One OAI request through a fresh plugin instance (no per-request cache carry-over). */
$oai = static function (array $params) use ($db): array {
    $plugin = new OaiPmhServerPlugin($db, new HookManager($db));
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/oai')->withQueryParams($params);
    $response = $plugin->oaiPmhAction($request, new SlimResponse());
    $stream = $response->getBody();
    $stream->rewind();
    return [$response->getStatusCode(), $stream->getContents()];
};

$wellFormed = static function (string $xml): bool {
    $prev = libxml_use_internal_errors(true);
    $ok = simplexml_load_string($xml) !== false;
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $ok;
};

/** @return array<string, bool> identifier => deleted */
$headers = static function (string $xml): array {
    $out = [];
    if (preg_match_all('#<header(\s+status="deleted")?>\s*<identifier>([^<]+)</identifier>#', $xml, $m, PREG_SET_ORDER)) {
        foreach ($m as $h) {
            $out[$h[2]] = $h[1] !== '';
        }
    }
    return $out;
};

try {
    // OAI-PMH installed first, while Emeroteca and Archives tables do not exist.
    $first = new OaiPmhServerPlugin($db, new HookManager($db));
    $first->ensureSchema();
    $t0 = $triggers();
    if (!isset($t0['trg_libri_soft_delete'])) {
        echo "SKIP: the sandbox user cannot create triggers\n";
        $drop();
        exit(0);
    }
    foreach (['oai-pmh-server', 'emeroteca', 'archives'] as $name) {
        $stmt = $db->prepare("INSERT INTO plugins (name, display_name, version, is_active, path, main_file) VALUES (?, ?, '1.0.0', 1, ?, 'wrapper.php')");
        $stmt->bind_param('sss', $name, $name, $name);
        $stmt->execute();
        $stmt->close();
    }

    // Emeroteca enabled later: its table appears after OAI's schema step.
    $db->query(EmerotecaPlugin::ddlTestate());
    $db->query("INSERT INTO emeroteca_testate (titolo) VALUES ('Rivista OAI late trigger')");
    $mastheadId = (int) $db->insert_id;

    $check(!isset($triggers()['trg_emeroteca_hard_delete']), '01 precondition: trg_emeroteca_hard_delete absent before any OAI request');

    $from = gmdate('Y-m-d', time() - 2 * 86400);
    $db->createTriggers = [];
    $db->dropTriggers = [];
    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'periodicals']);
    $createdNow = array_values(array_filter(
        $db->createTriggers,
        static fn (string $q): bool => str_contains($q, '`trg_emeroteca_hard_delete`')
    ));
    $check(
        count($createdNow) === 1 && count($db->createTriggers) === 1 && $db->dropTriggers === [],
        '02b the lazy restore creates trg_emeroteca_hard_delete once and issues no DROP TRIGGER ('
        . count($db->createTriggers) . ' create, ' . count($db->dropTriggers) . ' drop)'
    );
    $mIdent = null;
    foreach ($headers($xml) as $ident => $deleted) {
        if (preg_match('/:periodical:' . $mastheadId . '$/', $ident)) {
            $mIdent = $deleted ? null : $ident;
        }
    }
    $check($mIdent !== null, '02 ListIdentifiers set=periodicals returns the masthead as a live record');
    $mIdent ??= 'oai:pinakes:periodical:' . $mastheadId;

    // The plain DELETE PeriodicalAdminController runs.
    $db->query('DELETE FROM emeroteca_testate WHERE id = ' . $mastheadId);
    $check(true, '03 masthead hard-deleted');

    [, $xml] = $oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc', 'identifier' => $mIdent]);
    $check(
        str_contains($xml, '<header status="deleted">') && !str_contains($xml, 'idDoesNotExist'),
        '04 GetRecord on the deleted masthead answers a deleted header'
    );

    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'periodicals', 'from' => $from]);
    $check(($headers($xml)[$mIdent] ?? null) === true, '05 ListIdentifiers from=' . $from . ' lists the masthead as deleted');

    [$status, $xml] = $oai(['verb' => 'Identify']);
    $check($status === 200 && str_contains($xml, '<deletedRecord>persistent</deletedRecord>'), '06 Identify advertises deletedRecord=persistent');

    // Idempotency: more requests neither duplicate nor re-create anything.
    $before = $triggers();
    $threw = null;
    try {
        $oai(['verb' => 'Identify']);
        $oai(['verb' => 'ListSets']);
    } catch (\Throwable $e) {
        $threw = $e;
    }
    $after = $triggers();
    $check($threw === null && $after === $before, '07 repeated requests are no-ops (no throw, triggers untouched)');
    $check(($after['trg_libri_soft_delete'] ?? null) === ($t0['trg_libri_soft_delete'] ?? ''), '07b trg_libri_soft_delete was never dropped and re-created');

    // Archives enabled later: same story for archival units (soft delete).
    (new \App\Plugins\Archives\ArchivesPlugin($db, new HookManager($db)))->ensureSchema();
    $check(!isset($triggers()['trg_archival_soft_delete']), '08a precondition: trg_archival_soft_delete absent after Archives installs');
    $hasPublished = (int) $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'archival_units' AND COLUMN_NAME = 'published'"
    )->fetch_row()[0] > 0;
    $db->query(
        "INSERT INTO archival_units (reference_code, level, constructed_title"
        . ($hasPublished ? ', published' : '') . ") VALUES ('OAI-LATE-1', 'fonds', 'Fondo OAI late trigger'"
        . ($hasPublished ? ', 1' : '') . ')'
    );
    $unitId = (int) $db->insert_id;
    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'archives']);
    $uIdent = null;
    foreach ($headers($xml) as $ident => $deleted) {
        if (preg_match('/:archival_unit:' . $unitId . '$/', $ident) && !$deleted) {
            $uIdent = $ident;
        }
    }
    $check($uIdent !== null, '08b ListIdentifiers set=archives returns the unit as a live record');
    $db->query('UPDATE archival_units SET deleted_at = NOW() WHERE id = ' . $unitId);
    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'archives', 'from' => $from]);
    $check($uIdent !== null && ($headers($xml)[$uIdent] ?? null) === true, '08c the soft-deleted unit is listed as deleted');

    // Concurrent restore: both per-set triggers missing, and another request
    // creates trg_archival_soft_delete between this request's read and its
    // CREATE. The restore must neither drop anything nor stop at the 1359
    // error: the second trigger in the batch still has to be installed.
    $db->query('DROP TRIGGER trg_archival_soft_delete');
    $db->query('DROP TRIGGER trg_emeroteca_hard_delete');
    $libriBefore = $triggers()['trg_libri_soft_delete'] ?? null;
    $db->createTriggers = [];
    $db->dropTriggers = [];
    $db->raceOn = 'trg_archival_soft_delete';
    [$status, $xml] = $oai(['verb' => 'Identify']);
    $db->raceOn = null;
    $tRace = $triggers();
    $check($status === 200 && $wellFormed($xml), '08d Identify during a lost creation race answers a well-formed 200');
    $check($db->dropTriggers === [], '08e the restore issues no DROP TRIGGER (' . count($db->dropTriggers) . ')');
    $check(
        isset($tRace['trg_archival_soft_delete'], $tRace['trg_emeroteca_hard_delete']),
        '08f one request leaves BOTH per-set triggers installed after losing the race on the first'
    );
    $check(($tRace['trg_libri_soft_delete'] ?? null) === $libriBefore, '08g trg_libri_soft_delete untouched by the restore');
    $check(str_contains($xml, '<deletedRecord>persistent</deletedRecord>'), '08h Identify still advertises deletedRecord=persistent');
    $db->query("INSERT INTO emeroteca_testate (titolo) VALUES ('Rivista OAI race')");
    $raceMasthead = (int) $db->insert_id;
    $db->query('DELETE FROM emeroteca_testate WHERE id = ' . $raceMasthead);
    $check(
        (int) $db->query('SELECT COUNT(*) FROM oai_deleted_periodicals WHERE entity_id = ' . $raceMasthead)->fetch_row()[0] === 1,
        '08i the restored trg_emeroteca_hard_delete records a hard delete'
    );

    // The full refresh (ensureSchema) still drops and re-creates all three:
    // that is how a changed trigger body is deployed.
    $db->dropTriggers = [];
    (new OaiPmhServerPlugin($db, new HookManager($db)))->ensureSchema();
    $dropped = implode("\n", $db->dropTriggers);
    $tFull = $triggers();
    $check(
        str_contains($dropped, '`trg_libri_soft_delete`') && str_contains($dropped, '`trg_archival_soft_delete`')
        && str_contains($dropped, '`trg_emeroteca_hard_delete`')
        && isset($tFull['trg_libri_soft_delete'], $tFull['trg_archival_soft_delete'], $tFull['trg_emeroteca_hard_delete']),
        '08j ensureSchema() still drops and re-creates all three triggers'
    );

    // A book that was a real holding, then soft-deleted: a book tombstone in
    // oai_deleted_records. Plus a live book, so "no deleted header" below is
    // never satisfied by an empty response.
    $hasCatAt = (int) $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'libri' AND COLUMN_NAME = 'catalogued_at'"
    )->fetch_row()[0] > 0;
    $bookSql = 'INSERT INTO libri (titolo' . ($hasCatAt ? ', catalogued_at' : '') . ") VALUES (?" . ($hasCatAt ? ', NOW()' : '') . ')';
    $stmt = $db->prepare($bookSql);
    $title = 'Libro OAI tombstone';
    $stmt->bind_param('s', $title);
    $stmt->execute();
    $goneBookId = (int) $db->insert_id;
    $title = 'Libro OAI vivo';
    $stmt->execute();
    $liveBookId = (int) $db->insert_id;
    $stmt->close();
    $db->query('UPDATE libri SET deleted_at = NOW() WHERE id = ' . $goneBookId);

    $findIdent = static function (array $hdrs, string $entity, int $id): ?string {
        foreach (array_keys($hdrs) as $ident) {
            if (preg_match('/:' . $entity . ':' . $id . '$/', $ident)) {
                return $ident;
            }
        }
        return null;
    };
    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'from' => $from]);
    $hAll = $headers($xml);
    $bIdent = $findIdent($hAll, 'book', $goneBookId);
    $liveIdent = $findIdent($hAll, 'book', $liveBookId);
    $check(
        $bIdent !== null && $hAll[$bIdent] === true && $liveIdent !== null && $hAll[$liveIdent] === false
        && ($hAll[$uIdent] ?? null) === true,
        '08k control, all triggers active: unqualified ListIdentifiers lists the book and unit tombstones and the live book'
    );
    $bIdent ??= 'oai:pinakes:book:' . $goneBookId;

    // Honesty: the periodical trigger cannot be installed (tombstone table
    // gone, `requires` guard) while the periodicals set stays exposed.
    $db->query('DROP TRIGGER IF EXISTS trg_emeroteca_hard_delete');
    $db->query('RENAME TABLE oai_deleted_periodicals TO oai_deleted_periodicals_bak');
    [$status, $xml] = $oai(['verb' => 'Identify']);
    $check(
        $status === 200 && $wellFormed($xml) && str_contains($xml, '<deletedRecord>no</deletedRecord>'),
        '09 trigger impossible: Identify answers deletedRecord=no, well-formed 200'
    );
    $check(!isset($triggers()['trg_emeroteca_hard_delete']), '09b no trigger attached without its tombstone table');

    // OAI-PMH 2.0 §2.5.1: with deletedRecord=no no response may carry a
    // deleted status, although the tombstone rows are still in the tables.
    [$status, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'from' => $from]);
    $h = $headers($xml);
    $check(
        $status === 200 && $wellFormed($xml) && array_filter($h) === [] && ($h[$liveIdent ?? ''] ?? null) === false,
        '09c deletedRecord=no: unqualified ListIdentifiers has no deleted header, live records still listed'
    );
    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'archives', 'from' => $from]);
    $check(($headers($xml)[$uIdent] ?? null) !== true, '09d deletedRecord=no: set=archives does not list the unit as deleted');
    foreach (['unit' => $uIdent, 'book' => $bIdent] as $label => $ident) {
        [, $xml] = $oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc', 'identifier' => $ident]);
        $check(
            str_contains($xml, 'idDoesNotExist') && !str_contains($xml, '<header status="deleted">'),
            '09e deletedRecord=no: GetRecord on the tombstoned ' . $label . ' answers idDoesNotExist'
        );
    }
    [, $xml] = $oai(['verb' => 'ListMetadataFormats', 'identifier' => $uIdent]);
    $check(str_contains($xml, 'idDoesNotExist'), '09f deletedRecord=no: ListMetadataFormats on the tombstoned unit answers idDoesNotExist');

    // No-privilege shape: no libri trigger at all -> the heal never tries.
    $db->query('DROP TRIGGER IF EXISTS trg_libri_soft_delete');
    $db->query('DROP TRIGGER IF EXISTS trg_archival_soft_delete');
    $db->createTriggers = [];
    [$status, $xml] = $oai(['verb' => 'Identify']);
    $check($db->createTriggers === [], '10 without the libri trigger no CREATE TRIGGER is attempted (' . count($db->createTriggers) . ')');
    $check($status === 200 && str_contains($xml, '<deletedRecord>no</deletedRecord>'), '10b Identify answers deletedRecord=no');

    // The periodical tombstone table is back with the step-03 masthead in it.
    $db->query('RENAME TABLE oai_deleted_periodicals_bak TO oai_deleted_periodicals');
    [, $xml] = $oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'periodicals', 'from' => $from]);
    $check(array_filter($headers($xml)) === [], '10c deletedRecord=no: set=periodicals lists no deleted masthead');
    [, $xml] = $oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc', 'identifier' => $mIdent]);
    $check(
        str_contains($xml, 'idDoesNotExist') && !str_contains($xml, '<header status="deleted">'),
        '10d deletedRecord=no: GetRecord on the deleted masthead answers idDoesNotExist'
    );
} catch (\Throwable $e) {
    $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $drop();
}

echo "\n{$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
