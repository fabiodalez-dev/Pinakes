<?php
declare(strict_types=1);

/**
 * The public SRU server answering the requests real clients send.
 *
 *   R. recordSchema may be the short name or the schema identifier explain
 *      advertises (info:srw/schema/1/marcxml-v1.1 ...). An identifier used to
 *      crash the request with HTTP 500: the access log wrote it into
 *      z39_access_logs.format VARCHAR(20) under strict sql_mode. An unknown
 *      schema is diagnostic 66, and logging can never fail a request.
 *   P. A staff copy note (copie.note) is never in a public SRU answer, in any
 *      record schema, version or packing; the public holdings still are.
 *   O. SRU 2.0 has no operation parameter: query means searchRetrieve,
 *      scanClause means scan, neither means explain. A request carrying the
 *      2.0-only recordXMLEscaping and no version is answered in 2.0.
 *
 * Runs the real SRUServer against a disposable database rebuilt from
 * schema.sql (tests/helpers/hardening-sandbox-db.php; E2E_DB_* or .env, SKIP
 * otherwise), with the plugin's own tables created by its ensureSchema().
 *
 * Run: php tests/sru-server-requests.unit.php   (exit 0 iff all pass)
 */

use Z39Server\MARCXMLFormatter;
use Z39Server\MODSFormatter;
use Z39Server\SRUServer;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/z39-server/Z39ServerPlugin.php';
foreach ([
    'Exceptions/CQLException.php',
    'Exceptions/InvalidCQLSyntaxException.php',
    'Exceptions/UnsupportedIndexException.php',
    'Exceptions/UnsupportedRelationException.php',
    'Exceptions/SRUQueryException.php',
    'Exceptions/DatabaseException.php',
    'CQLParser.php',
    'RecordFormatter.php',
    'DublinCoreFormatter.php',
    'MARCXMLFormatter.php',
    'MODSFormatter.php',
    'UNIMARCXMLFormatter.php',
    'SRUServer.php',
] as $z39File) {
    require_once $root . '/storage/plugins/z39-server/classes/' . $z39File;
}

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

const NS_LOC        = 'http://www.loc.gov/zing/srw/';
const NS_LOC_DIAG   = 'http://www.loc.gov/zing/srw/diagnostic/';
const NS_OASIS      = 'http://docs.oasis-open.org/ns/search-ws/sruResponse';
const NS_OASIS_SCAN = 'http://docs.oasis-open.org/ns/search-ws/scan';
const NS_OASIS_DIAG = 'http://docs.oasis-open.org/ns/search-ws/diagnostic';
const NS_ZEEREX     = 'http://explain.z3950.org/dtd/2.1/';
const NS_MARC       = 'http://www.loc.gov/MARC21/slim';
const NS_MODS       = 'http://www.loc.gov/mods/v3';

$xpathOf = static function (string $xml): \DOMXPath {
    $doc = new \DOMDocument();
    if (!@$doc->loadXML($xml)) {
        throw new \RuntimeException('the response is not well-formed XML: ' . substr($xml, 0, 200));
    }
    $xp = new \DOMXPath($doc);
    foreach (['zs' => NS_LOC, 'd1' => NS_LOC_DIAG, 'sru' => NS_OASIS, 'scan' => NS_OASIS_SCAN, 'd2' => NS_OASIS_DIAG,
              'ex' => NS_ZEEREX, 'marc' => NS_MARC, 'mods' => NS_MODS] as $prefix => $uri) {
        $xp->registerNamespace($prefix, $uri);
    }
    return $xp;
};
$count = static fn(\DOMXPath $xp, string $query): int => (int) $xp->evaluate("count({$query})");
$text = static fn(\DOMXPath $xp, string $query): string => trim((string) $xp->evaluate("string({$query})"));
/** @return list<string> */
$texts = static function (\DOMXPath $xp, string $query): array {
    $out = [];
    foreach ($xp->query($query) ?: [] as $node) {
        $out[] = trim((string) $node->textContent);
    }
    return $out;
};
$rootName = static fn(\DOMXPath $xp): string => $xp->document->documentElement->namespaceURI . ' ' . $xp->document->documentElement->localName;

try {
    $sandbox = hardeningSandboxDb('srureq');
    $sandboxError = null;
} catch (\Throwable $e) {
    $sandbox = null;
    $sandboxError = $e->getMessage();
}
if ($sandboxError !== null) {
    $check(false, 'the disposable database could be built: ' . $sandboxError);
} elseif ($sandbox === null) {
    echo "SKIP: no database configured (E2E_DB_* or .env)\n";
    exit(0);
} else {
    $db = $sandbox['db'];
    try {
        // Strict mode regardless of the server default: an over-long value
        // must be an error here, as it is on a default MySQL/MariaDB.
        $db->query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");
        $plugin = new Z39ServerPlugin($db, new \App\Support\HookManager($db));
        $schema = $plugin->ensureSchema();
        $check($schema['failed'] === [], 'the plugin creates its own tables (' . implode(', ', $schema['failed']) . ')');

        $run = 'zzr';
        for ($i = 0; $i < 8; $i++) {
            $run .= chr(random_int(97, 122));
        }
        $bookTitle = "{$run} Rosa";
        $stmt = $db->prepare("INSERT INTO libri (titolo, copie_totali, copie_disponibili) VALUES (?, 2, 2)");
        $stmt->bind_param('s', $bookTitle);
        $stmt->execute();
        $bookId = (int) $db->insert_id;
        $stmt->close();
        $marker = 'STAFFNOTE-' . bin2hex(random_bytes(4));
        $staffNote = "{$marker} danneggiata da Mario Rossi";
        $inv1 = "INV-{$run}-1";
        $inv2 = "INV-{$run}-2";
        $stmt = $db->prepare("INSERT INTO copie (libro_id, numero_inventario, stato, note) VALUES (?, ?, 'disponibile', ?), (?, ?, 'disponibile', NULL)");
        $stmt->bind_param('issis', $bookId, $inv1, $staffNote, $bookId, $inv2);
        $stmt->execute();
        $stmt->close();

        $settings = [
            'server_host'       => 'localhost',
            'server_port'       => '80',
            'server_database'   => 'catalog',
            'supported_formats' => 'marcxml,dc,mods,oai_dc,unimarcxml',
            'default_format'    => 'marcxml',
            'default_records'   => '10',
            'max_records'       => '100',
            'enable_logging'    => 'true',
        ];
        $sru = static fn(array $params): string => (new SRUServer($db, $settings))->handleRequest($params);
        /** Runs a request; an escaping exception or PHP warning is reported, not fatal. */
        $ask = static function (array $params) use ($sru): array {
            $warnings = [];
            set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
                $warnings[] = $msg;
                return true;
            });
            try {
                return ['xml' => $sru($params), 'error' => null, 'warnings' => $warnings];
            } catch (\Throwable $e) {
                return ['xml' => '', 'error' => get_class($e) . ': ' . $e->getMessage(), 'warnings' => $warnings];
            } finally {
                restore_error_handler();
            }
        };
        $query = 'dc.title="' . $bookTitle . '"';
        $search = static fn(array $extra): array => $ask(['operation' => 'searchRetrieve', 'query' => $query] + $extra);
        $lastLog = static function () use ($db): array {
            return $db->query('SELECT operation, format, http_status FROM z39_access_logs ORDER BY id DESC LIMIT 1')->fetch_assoc() ?: [];
        };

        // ── R. recordSchema ───────────────────────────────────────────────
        echo "\nR. recordSchema\n";
        $explain = $xpathOf($sru(['operation' => 'explain']));
        $identifiers = [];
        foreach ($explain->query('//ex:schemaInfo/ex:schema') ?: [] as $schemaEl) {
            $identifiers[$schemaEl->getAttribute('name')] = $schemaEl->getAttribute('identifier');
        }
        $check(count($identifiers) === 5, 'R0 explain advertises the five schemas (' . implode(', ', $identifiers) . ')');
        foreach ($identifiers as $name => $uri) {
            $r = $search(['recordSchema' => $uri]);
            $ok = $r['error'] === null;
            if ($ok) {
                $xp = $xpathOf($r['xml']);
                $ok = $text($xp, '/zs:searchRetrieveResponse/zs:numberOfRecords') === '1'
                    && $count($xp, '//d1:diagnostic') === 0
                    && $count($xp, '//zs:record') === 1
                    && $text($xp, '//zs:record/zs:recordSchema') === $uri
                    && $count($xp, '//zs:record/zs:recordData/*') === 1
                    && ($name !== 'marcxml' || $count($xp, '//zs:recordData/marc:record') === 1);
            }
            $check($ok, "R1 recordSchema={$uri} answers the record ({$name})" . ($r['error'] !== null ? ' — ' . $r['error'] : ''));
        }
        foreach (['marcxml', 'dc', 'mods', 'oai_dc', 'unimarcxml', 'MARCXML'] as $short) {
            $r = $search(['recordSchema' => $short]);
            $xp = $r['error'] === null ? $xpathOf($r['xml']) : null;
            $check($xp !== null && $count($xp, '//zs:record') === 1 && $count($xp, '//d1:diagnostic') === 0
                && $text($xp, '//zs:record/zs:recordSchema') === $identifiers[strtolower($short)],
                "R2 the short name {$short} still answers a record");
        }
        $r = $search(['recordSchema' => 'nosuch']);
        $xp = $xpathOf($r['xml']);
        $check($text($xp, '//d1:diagnostic/d1:uri') === 'info:srw/diagnostic/1/66'
            && $text($xp, '//d1:diagnostic/d1:details') === 'nosuch'
            && $text($xp, '//zs:numberOfRecords') === '0',
            'R3 an unknown schema is diagnostic 66 with the schema as details');
        $r = $search(['recordSchema' => 'nosuch', 'version' => '2.0']);
        $xp = $xpathOf($r['xml']);
        $check($text($xp, '//d2:diagnostic/d2:uri') === 'info:srw/diagnostic/1/66' && $count($xp, '//zs:*') === 0,
            'R3b and in SRU 2.0 it is written in the OASIS diagnostic namespace');
        $r = $search(['recordSchema' => '']);
        $xp = $xpathOf($r['xml']);
        $check($count($xp, '//zs:record') === 1 && $count($xp, '//d1:diagnostic') === 0
            && $text($xp, '//zs:record/zs:recordSchema') === $identifiers['marcxml'],
            'R4 an empty recordSchema answers the default format');
        $r = $ask(['operation' => str_repeat('x', 80)]);
        $check($r['error'] === null && $text($xpathOf($r['xml']), '//d1:diagnostic/d1:uri') === 'info:srw/diagnostic/1/4',
            'R5 an 80-character operation is diagnostic 4, not an exception' . ($r['error'] !== null ? ' — ' . $r['error'] : ''));
        $junk = str_repeat('j', 300);
        $r = $search(['recordSchema' => $junk]);
        $check($r['error'] === null && $text($xpathOf($r['xml']), '//d1:diagnostic/d1:uri') === 'info:srw/diagnostic/1/66',
            'R5b a 300-character recordSchema is diagnostic 66, not an exception' . ($r['error'] !== null ? ' — ' . $r['error'] : ''));

        $widths = [];
        $res = $db->query("SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'z39_access_logs' AND COLUMN_NAME IN ('operation', 'format')");
        while ($row = $res->fetch_row()) {
            $widths[(string) $row[0]] = (int) $row[1];
        }
        $tooLong = (int) $db->query("SELECT COUNT(*) FROM z39_access_logs
                                      WHERE CHAR_LENGTH(operation) > " . ($widths['operation'] ?? 0)
            . " OR CHAR_LENGTH(format) > " . ($widths['format'] ?? 0))->fetch_row()[0];
        $logged = (int) $db->query('SELECT COUNT(*) FROM z39_access_logs')->fetch_row()[0];
        $check(($widths['operation'] ?? 0) > 0 && ($widths['format'] ?? 0) > 0 && $logged > 10 && $tooLong === 0,
            "R6 every request was logged ({$logged}) and every value fits its column");
        $search(['recordSchema' => $identifiers['marcxml']]);
        $log = $lastLog();
        $check(($log['format'] ?? null) === 'marcxml' && (int) ($log['http_status'] ?? 0) === 200 && ($log['operation'] ?? null) === 'searchRetrieve',
            'R6b a schema identifier is logged under its short name, with status 200 (' . json_encode($log) . ')');

        $r = $ask(['operation' => 'searchRetrieve', 'query' => ['x']]);
        $check($r['error'] === null && $r['warnings'] === [] && $text($xpathOf($r['xml']), '//d1:diagnostic/d1:uri') === 'info:srw/diagnostic/1/7',
            'R8 query[]=x is diagnostic 7, with no exception and no warning (' . implode('; ', $r['warnings']) . ')');

        // ── P. copy notes stay private ────────────────────────────────────
        echo "\nP. copy notes\n";
        $leaks = [];
        foreach (['marcxml', 'mods', 'dc', 'oai_dc', 'unimarcxml'] as $schemaName) {
            foreach ([['version' => '1.2'], ['version' => '2.0'], ['version' => '1.2', 'recordPacking' => 'string'], ['version' => '2.0', 'recordXMLEscaping' => 'string']] as $variant) {
                $r = $search(['recordSchema' => $schemaName] + $variant);
                if ($r['error'] !== null || str_contains($r['xml'], $marker) || !str_contains($r['xml'], 'Rosa')) {
                    $leaks[] = $schemaName . ' ' . json_encode($variant) . ($r['error'] ?? '');
                }
            }
        }
        $check($leaks === [], 'P1 no answer, in any schema, version or packing, carries the staff copy note (' . implode(' | ', $leaks) . ')');

        $xp = $xpathOf($search(['recordSchema' => 'marcxml'])['xml']);
        $holdings = $xp->query("//marc:datafield[@tag='852']") ?: [];
        $statusOk = true;
        $invs =$texts($xp, "//marc:datafield[@tag='852']/marc:subfield[@code='j']");
        foreach ($holdings as $field) {
            $zs = [];
            foreach ($xp->query("marc:subfield[@code='z']", $field) ?: [] as $z) {
                $zs[] = $z->textContent;
            }
            $statusOk = $statusOk && $zs !== [] && str_starts_with($zs[0], 'Status: ');
        }
        $check($holdings->length === 2 && $invs === [$inv1, $inv2] && $statusOk,
            'P2 MARCXML still carries one 852 per copy with the inventory number ($j) and its status ($z)');
        $modsXp = $xpathOf($search(['recordSchema' => 'mods'])['xml']);
        $shelf = $texts($modsXp, '//mods:location/mods:shelfLocator');
        $copyNotes = $texts($modsXp, '//mods:location/mods:holdingSimple/mods:copyInformation/mods:note');
        $check($shelf === [$inv1, $inv2] && count($copyNotes) === 2
            && array_filter($copyNotes, static fn(string $n): bool => !str_starts_with($n, 'Status: ')) === [],
            'P2b MODS still carries the shelf locator and the status of each copy');
        $noteSubfields = array_filter(
            array_merge($texts($xp, "//marc:datafield[@tag='852']/marc:subfield[@code='z']"), $copyNotes),
            static fn(string $n): bool => str_starts_with($n, 'Note: ')
        );
        $check($noteSubfields === [], 'P3 no 852 $z and no MODS copy note starts with "Note: "');

        // A future SELECT * would hand the formatters the whole copie row.
        $record = ['id' => $bookId, 'titolo' => $bookTitle, 'copie_totali' => 1, 'copie_disponibili' => 1,
                   'copies' => [['libro_id' => $bookId, 'numero_inventario' => $inv1, 'stato' => 'disponibile', 'note' => $staffNote]]];
        $marcDoc = new \DOMDocument('1.0', 'UTF-8');
        $marcDoc->appendChild((new MARCXMLFormatter($marcDoc))->format($record));
        $modsDoc = new \DOMDocument('1.0', 'UTF-8');
        $modsDoc->appendChild((new MODSFormatter($modsDoc))->format($record));
        $check(!str_contains((string) $marcDoc->saveXML(), $marker) && !str_contains((string) $modsDoc->saveXML(), $marker)
            && str_contains((string) $marcDoc->saveXML(), $inv1),
            'P4 the formatters themselves never publish a copy note they are handed');

        // ── O. operation inferred from the request ────────────────────────
        echo "\nO. operation\n";
        $db->query('DELETE FROM z39_access_logs');
        $xp = $xpathOf($sru(['version' => '2.0', 'query' => $query]));
        $check($rootName($xp) === NS_OASIS . ' searchRetrieveResponse' && $text($xp, '/sru:searchRetrieveResponse/sru:numberOfRecords') === '1'
            && $count($xp, '//sru:record') === 1,
            'O1 SRU 2.0 query without operation is a searchRetrieve (' . $rootName($xp) . ')');
        $log = $lastLog();
        $check(($log['operation'] ?? null) === 'searchRetrieve', 'O8 the log records the inferred operation (' . json_encode($log) . ')');
        $xp = $xpathOf($sru(['version' => '2.0', 'scanClause' => 'dc.title="' . $run . '"']));
        $check($rootName($xp) === NS_OASIS_SCAN . ' scanResponse' && in_array($bookTitle, $texts($xp, '//scan:term/scan:value'), true),
            'O2 SRU 2.0 scanClause without operation is a scan (' . $rootName($xp) . ')');
        $xp = $xpathOf($sru(['query' => $query]));
        $check($rootName($xp) === NS_LOC . ' searchRetrieveResponse' && $count($xp, '//zs:record') === 1,
            'O3 a query with no version and no operation answers in the 1.2 envelope');
        $xp = $xpathOf($sru(['scanClause' => 'dc.title="' . $run . '"']));
        $check($rootName($xp) === NS_LOC . ' scanResponse', 'O3b a scanClause with no version and no operation is a 1.2 scan');
        $check($rootName($xpathOf($sru([]))) === NS_LOC . ' explainResponse'
            && $rootName($xpathOf($sru(['version' => '2.0']))) === NS_OASIS . ' explainResponse',
            'O4 the bare base URL (1.2 and 2.0) is still explain');
        $xp = $xpathOf($sru(['version' => '2.0', 'query' => $query, 'scanClause' => 'dc.title="' . $run . '"']));
        $check($rootName($xp) === NS_OASIS . ' searchRetrieveResponse', 'O5 query wins over scanClause');
        $check($rootName($xpathOf($sru(['operation' => 'explain', 'query' => $query]))) === NS_LOC . ' explainResponse',
            'O6 an explicit operation=explain is never overridden');
        $check($text($xpathOf($sru(['operation' => 'bogus', 'query' => $query])), '//d1:diagnostic/d1:uri') === 'info:srw/diagnostic/1/4',
            'O6b an explicit unknown operation is still diagnostic 4');
        $xp = $xpathOf($sru(['query' => $query, 'recordXMLEscaping' => 'string']));
        $check($rootName($xp) === NS_OASIS . ' searchRetrieveResponse'
            && $text($xp, '//sru:record/sru:recordXMLEscaping') === 'string'
            && $count($xp, '//sru:record/sru:recordData/*') === 0
            && str_contains($text($xp, '//sru:record/sru:recordData'), '<record'),
            'O7 recordXMLEscaping without version is a 2.0 request, its records escaped');
        $xp = $xpathOf($sru(['query' => $query, 'recordPacking' => 'string']));
        $check($rootName($xp) === NS_LOC . ' searchRetrieveResponse' && $text($xp, '//zs:record/zs:recordPacking') === 'string',
            'O7b recordPacking without version stays a 1.2 request');

        // ── R7. logging never fails a request ─────────────────────────────
        echo "\nR7. logging\n";
        $db->query('DROP TABLE z39_access_logs');
        $r = $search(['recordSchema' => $identifiers['marcxml']]);
        $xp = $r['error'] === null ? $xpathOf($r['xml']) : null;
        $check($xp !== null && $count($xp, '//zs:record') === 1 && $count($xp, '//d1:diagnostic') === 0,
            'R7 with the log table gone the request still answers its record' . ($r['error'] !== null ? ' — ' . $r['error'] : ''));
    } catch (\Throwable $e) {
        $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        ($sandbox['drop'])();
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
