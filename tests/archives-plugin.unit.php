<?php
declare(strict_types=1);

/**
 * Unit test for the Archives plugin (issue #103, phase 1a).
 *
 * Scope: regression assertions on the DDL strings emitted by the plugin.
 * Constants and bundled-list membership are verified elsewhere (by PHPStan
 * at compile time, and by the plugin-integrity E2E regression at runtime),
 * so this file focuses on what PHPStan *cannot* determine statically:
 * the content of the DDL strings that will hit the production database
 * when an admin activates the plugin.
 *
 * Run:
 *   php tests/archives-plugin.unit.php
 * Exits 0 on success, 1 on any failure.
 */

require_once __DIR__ . '/../app/Support/Hooks.php';
require_once __DIR__ . '/../app/Support/HookManager.php';
require_once __DIR__ . '/../app/Support/ConfigStore.php';
require_once __DIR__ . '/../app/Support/SecureLogger.php';
require_once __DIR__ . '/../storage/plugins/archives/ArchivesPlugin.php';

use App\Plugins\Archives\ArchivesPlugin;

$failed = 0;
$passed = 0;

$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) {
        $passed++;
        echo "  OK  $label\n";
    } else {
        $failed++;
        echo "  FAIL $label\n";
    }
};

echo "DDL string shape — archival_units:\n";
$ddl = ArchivesPlugin::ddlArchivalUnits();
$check(str_contains($ddl, 'CREATE TABLE IF NOT EXISTS archival_units'), 'CREATE TABLE IF NOT EXISTS');
$check(str_contains($ddl, 'parent_id'), 'parent_id column (hierarchy)');
$check(str_contains($ddl, "ENUM('fonds','series','file','item')"), 'level enum matches LEVELS constant');
$check(str_contains($ddl, 'FOREIGN KEY (parent_id) REFERENCES archival_units(id)'), 'self-referencing FK for tree');
$check(str_contains($ddl, 'deleted_at'), 'soft-delete column aligned with libri convention');
$check(str_contains($ddl, 'FULLTEXT KEY ft_search'), 'full-text index for unified search');
$check(str_contains($ddl, 'UNIQUE KEY uq_reference (institution_code, reference_code)'), 'composite unique on institution+reference');
$check(str_contains($ddl, 'ENGINE=InnoDB'), 'InnoDB engine for FK support');
$check(str_contains($ddl, 'utf8mb4'), 'utf8mb4 charset for full Unicode');

echo "\nDDL string shape — authority_records:\n";
$ddl2 = ArchivesPlugin::ddlAuthorityRecords();
$check(str_contains($ddl2, 'CREATE TABLE IF NOT EXISTS authority_records'), 'CREATE TABLE IF NOT EXISTS');
$check(str_contains($ddl2, "ENUM('person','corporate','family')"), 'type enum matches AUTHORITY_TYPES');
$check(str_contains($ddl2, 'dates_of_existence'), 'ISAAR 5.2.1 dates column');
$check(str_contains($ddl2, 'functions'), 'ISAAR 5.2.5 functions column');
$check(str_contains($ddl2, 'FULLTEXT KEY ft_search'), 'full-text index for unified search');

echo "\nDDL string shape — archival_unit_authority link:\n";
$ddl3 = ArchivesPlugin::ddlArchivalAuthorityLinks();
$check(str_contains($ddl3, 'CREATE TABLE IF NOT EXISTS archival_unit_authority'), 'CREATE TABLE IF NOT EXISTS');
$check(str_contains($ddl3, "ENUM('creator','subject','recipient','custodian','associated')"), 'role enum covers ISAD relationships');
$check(str_contains($ddl3, 'ON DELETE CASCADE'), 'cascade delete when a unit or authority is removed');
$check(str_contains($ddl3, 'PRIMARY KEY (archival_unit_id, authority_id, role)'), 'composite PK prevents duplicate role links');

echo "\nplannedHooks() source-level checks:\n";
$source = file_get_contents(__DIR__ . '/../storage/plugins/archives/ArchivesPlugin.php');
$check($source !== false && str_contains($source, "'search.unified.sources'"),   'plannedHooks lists search.unified.sources');
$check($source !== false && str_contains($source, "'admin.menu.render'"),        'plannedHooks lists admin.menu.render');
$check($source !== false && str_contains($source, "'libri.authority.resolve'"),  'plannedHooks lists libri.authority.resolve');
$check($source !== false && str_contains($source, 'reference_code LIKE ?'),      'unified search matches archival reference_code');
// The unified search binds whatever the shared condition builds (one
// placeholder per column and term, #501); the real query is exercised in
// tests/exact-search-archives-501.unit.php. Here: it uses that builder and
// binds its own types/params instead of a hard-coded type string.
$unified = $source !== false ? (string) strstr((string) strstr($source, 'public function addArchivalSources('), 'public function getPublicArchiveResults(', true) : '';
$check(
    str_contains($unified, '$this->archiveSearchCondition($q)')
        && str_contains($unified, "bind_param(\$match['types'], ...\$match['params'])")
        && str_contains($source, "['reference_code', 'constructed_title', 'formal_title', 'scope_content']"),
    'unified search binds reference_code LIKE placeholder'
);

echo "\nOAI-PMH interoperability regressions:\n";
$check($source !== false && str_contains($source, "\$app->get('/archives/{id:[0-9]+}/dc.xml'"), 'public Dublin Core route exists');
$posDecodeTok  = $source !== false ? strpos($source, 'decodeOaiResumptionToken($token)') : false;
$posMetaValid  = $source !== false ? strpos($source, "'cannotDisseminateFormat'") : false;
$check($posDecodeTok !== false && $posMetaValid !== false && $posDecodeTok < $posMetaValid,
    'resumptionToken is decoded before metadata validation');
$check(
    $source !== false && (bool) preg_match('/if\s*\(!\$identifiersOnly\)\s*\{[^}]*startElement\s*\(\s*[\'"]record[\'"]/', $source),
    'ListIdentifiers does not force record wrappers'
);
$check($source !== false && str_contains($source, 'archival_unit|archives'), 'ListMetadataFormats accepts canonical archival_unit identifier');
$check($source !== false && str_contains($source, "'noSetHierarchy'"), 'ListSets reports noSetHierarchy');
$check($source !== false && str_contains($source, "writeElementNs('dc', 'publisher'"), 'Dublin Core emits dc:publisher');
$check($source !== false && str_contains($source, "'type' => 'application/xml', 'title' => 'Dublin Core (OAI-DC)'"), 'Dublin Core discovery advertises application/xml');
$check($source !== false && str_contains($source, 'filename="archives.ead3.xml"'), 'EAD3 export filename matches issue #125');

$layoutSource = file_get_contents(__DIR__ . '/../app/Views/layout.php');
$check($layoutSource !== false && str_contains($layoutSource, '$headLinks'), 'admin layout renders $headLinks (structured, no XSS sink)');
$check($layoutSource !== false && !str_contains($layoutSource, "echo \"\\n\" . \$headExtra"), 'admin layout does not raw-echo $headExtra');
$frontendLayoutSource = file_get_contents(__DIR__ . '/../app/Views/frontend/layout.php');
$check($frontendLayoutSource !== false && str_contains($frontendLayoutSource, '$headLinks'), 'public layout renders $headLinks (structured, no XSS sink)');
$check($frontendLayoutSource !== false && !str_contains($frontendLayoutSource, "echo \"\\n\" . \$headExtra"), 'public layout does not raw-echo $headExtra');

echo "\nRiC-O persistence regressions:\n";
$check(
    $source !== false
    && str_contains($source, 'ricUnitAction secondary fetch failed')
    && str_contains($source, 'ricAgentAction secondary fetch failed')
    && str_contains($source, "'persistence_error'"),
    'RiC endpoints convert secondary fetch failures to persistence_error 500'
);
foreach ([
    'fetchArchivalUnitsForAuthority',
    'fetchAuthoritiesForArchivalUnit',
    'fetchDirectChildren',
    'collectSameAsForAuthority',
] as $helperName) {
    $check(
        $source !== false
        && preg_match(
            '/function\s+' . preg_quote($helperName, '/') . '\s*\(.*?get_result\(\).*?'
            . preg_quote("[Archives] {$helperName} get_result failed:", '/')
            . '/s',
            $source
        ) === 1,
        "{$helperName} propagates get_result failures"
    );
}
$check(
    $source !== false && str_contains($source, 'collectSameAsForAuthority group_concat_max_len failed'),
    'collectSameAsForAuthority propagates group_concat_max_len setup failure'
);

$reflection = new ReflectionClass(ArchivesPlugin::class);
$instance = $reflection->newInstanceWithoutConstructor();

$invokeXmlFragment = static function (
    ReflectionClass $reflection,
    object $instance,
    string $methodName,
    array $args = []
): string {
    $xw = new XMLWriter();
    $xw->openMemory();
    $xw->setIndent(true);
    $method = $reflection->getMethod($methodName);
    $method->invokeArgs($instance, array_merge([$xw], $args));
    return $xw->outputMemory();
};

echo "\nOAI-PMH interoperability behavior:\n";
$listSetsXml = $invokeXmlFragment($reflection, $instance, 'oaiListSets');
$check(str_contains($listSetsXml, 'code="noSetHierarchy"'), 'ListSets returns noSetHierarchy');
$check(!str_contains($listSetsXml, '<ListSets'), 'ListSets does not publish a set hierarchy');

$listRecordsSetXml = $invokeXmlFragment($reflection, $instance, 'oaiListRecords', [
    ['metadataPrefix' => 'oai_dc', 'set' => 'series'],
    false,
]);
$check(str_contains($listRecordsSetXml, 'code="noSetHierarchy"'), 'ListRecords rejects set filters with noSetHierarchy');

$buildDc = $reflection->getMethod('buildDublinCoreXml');
$dcXml = (string) $buildDc->invoke($instance, [
    'constructed_title' => 'Test collection',
    'reference_code' => 'TEST-DC-001',
    'repository_name' => 'Archivio Storico Test',
    'level' => 'fonds',
], [
    ['role' => 'creator', 'authorised_form' => 'Creator Test'],
]);
$check(str_contains($dcXml, '<dc:publisher>Archivio Storico Test</dc:publisher>'), 'Dublin Core maps repository_name to dc:publisher');

$configReflection = new ReflectionClass(\App\Support\ConfigStore::class);
$runtimeCache = $configReflection->getProperty('runtimeCache');
$previousRuntimeCache = $runtimeCache->getValue();
$runtimeCache->setValue(null, ['app' => ['name' => 'Pinakes Test Repository']]);
$dcFallbackXml = (string) $buildDc->invoke($instance, [
    'constructed_title' => 'Fallback publisher collection',
    'reference_code' => 'TEST-DC-002',
    'repository_name' => '',
    'level' => 'file',
], []);
$runtimeCache->setValue(null, $previousRuntimeCache);
$check(str_contains($dcFallbackXml, '<dc:publisher>Pinakes Test Repository</dc:publisher>'), 'Dublin Core falls back to configured app name as publisher');

echo "\nClass reflection — DI contract:\n";
$ctor = $reflection->getConstructor();
$check($ctor !== null, 'constructor is defined');
if ($ctor !== null) {
    $params = $ctor->getParameters();
    $check(count($params) === 2, 'constructor takes 2 params (db, hookManager)');
    $check(isset($params[0]) && (string) $params[0]->getType() === 'mysqli', 'first param is mysqli');
    $check(isset($params[1]) && (string) $params[1]->getType() === 'App\\Support\\HookManager', 'second param is HookManager');
}
$check($reflection->hasMethod('ensureSchema'), 'ensureSchema method exists');
$check($reflection->hasMethod('plannedHooks'), 'plannedHooks method exists');
$check($reflection->hasMethod('getHookManager'), 'getHookManager method exists');

echo "\nOAI-PMH resumptionToken round-trip:\n";
$encode = $reflection->getMethod('encodeOaiResumptionToken');
$decode = $reflection->getMethod('decodeOaiResumptionToken');
$token = (string) $encode->invoke($instance, 100, 'ead3', '2026-05-01T00:00:00Z', '2026-05-02T12:34:56Z', 'series');
$decoded = $decode->invoke($instance, $token);
$check(is_array($decoded), 'encoded token decodes');
$check(is_array($decoded) && $decoded['cursor'] === 100, 'token preserves cursor');
$check(is_array($decoded) && $decoded['metadataPrefix'] === 'ead3', 'token preserves metadataPrefix');
$check(is_array($decoded) && $decoded['from'] === '2026-05-01T00:00:00Z', 'token preserves from date with colons');
$check(is_array($decoded) && $decoded['until'] === '2026-05-02T12:34:56Z', 'token preserves until date with colons');
$check(is_array($decoded) && $decoded['set'] === 'series', 'token preserves set');
$check($decode->invoke($instance, 'not-valid-token') === null, 'invalid token is rejected');

echo "\nWrapper self-heal surface (global proxy class):\n";
require_once __DIR__ . '/../storage/plugins/archives/wrapper.php';
// PluginManager probes these with method_exists(), which ignores __call:
// each one the namespaced class declares must be a real method on the proxy.
$check(method_exists('ArchivesPlugin', 'expectedTables'), 'proxy declares expectedTables()');
$check(method_exists('ArchivesPlugin', 'expectedColumns'), 'proxy declares expectedColumns()');
foreach (['expectedTables', 'expectedColumns', 'expectedForeignKeys'] as $probe) {
    if ($reflection->hasMethod($probe) && $reflection->getMethod($probe)->isPublic()) {
        $check(method_exists('ArchivesPlugin', $probe), "proxy forwards {$probe}() (method_exists-visible)");
    }
}
$proxyReflection = new ReflectionClass('ArchivesPlugin');
$proxyInstanceProp = $proxyReflection->getProperty('instance');
$proxyInstanceProp->setAccessible(true);
$proxy = $proxyReflection->newInstanceWithoutConstructor();
$proxyInstanceProp->setValue($proxy, $instance);
$proxyColumns = $proxy->expectedColumns();
$check($proxyColumns === $instance->expectedColumns(), 'proxy expectedColumns() returns the real declaration');
$check(in_array(['table' => 'archival_units', 'column' => 'published'], $proxyColumns, true), 'declaration includes archival_units.published');

echo "\nWrapper forwards onInstall() to the ensureSchema install routine:\n";
$recorder = new class {
    /** @var list<string> */
    public array $calls = [];
    public function onInstall(): void { $this->calls[] = 'onInstall'; }
    public function onActivate(): void { $this->calls[] = 'onActivate'; }
    public function onDeactivate(): void { $this->calls[] = 'onDeactivate'; }
};
$proxy2 = $proxyReflection->newInstanceWithoutConstructor();
$proxyInstanceProp->setValue($proxy2, $recorder);
$proxy2->onInstall();
$check($recorder->calls === ['onInstall'], 'onInstall() reaches the real install routine exactly once');
$proxy2->onActivate();
$proxy2->onDeactivate();
$check($recorder->calls === ['onInstall', 'onActivate', 'onDeactivate'], 'onActivate()/onDeactivate() still forward once each');
$failing = new class {
    public function onInstall(): void { throw new \RuntimeException('[Archives] Schema install failed for: archival_units'); }
};
$proxy3 = $proxyReflection->newInstanceWithoutConstructor();
$proxyInstanceProp->setValue($proxy3, $failing);
$thrown = null;
try {
    $proxy3->onInstall();
} catch (\RuntimeException $e) {
    $thrown = $e->getMessage();
}
$check($thrown === '[Archives] Schema install failed for: archival_units', 'a schema failure in onInstall() is not swallowed by the wrapper');

echo "\nSRU CQL: operators inside quoted phrases:\n";
$cqlMethod = $reflection->getMethod('cqlToWhere');
$cqlMethod->setAccessible(true);
$cql = static fn(string $q): ?array => $cqlMethod->invoke($instance, $q);
$r = $cql('title="War and Peace"');
$check($r !== null && $r['params'] === ['%War and Peace%'] && $r['types'] === 's' && str_contains($r['sql'], 'constructed_title LIKE ?'), 'title="War and Peace" is one LIKE term');
$r = $cql('title="to be or not"');
$check($r !== null && $r['params'] === ['%to be or not%'], 'title="to be or not" is not rejected as OR/NOT');
$r = $cql('anywhere="cats not dogs"');
$check($r !== null && $r['params'] === ['cats not dogs'] && str_contains($r['sql'], 'MATCH('), 'anywhere="cats not dogs" is one MATCH term');
$r = $cql('title="War and Peace" AND level=fonds');
$check($r !== null && $r['params'] === ['%War and Peace%', 'fonds'] && $r['types'] === 'ss', 'quoted phrase AND level= splits into two clauses');
$r = $cql('title="rock AND roll" and reference="A-1"');
$check($r !== null && $r['params'] === ['%rock AND roll%', '%A-1%'], 'top-level lowercase and splits, quoted AND does not');
$r = $cql('title="say \\"hi\\" and go"');
$check($r !== null && count($r['params']) === 1 && str_contains($r['params'][0], 'say "hi" and go'), 'escaped quotes inside a phrase survive');
$r = $cql('title=war AND level=fonds');
$check($r !== null && $r['params'] === ['%war%', 'fonds'], 'unquoted AND still parses to two clauses');
$check($cql('title=a OR title=b') === null, 'top-level OR is still rejected');
$check($cql('title=a NOT level=item') === null, 'top-level NOT is still rejected');
$check($cql('title=a PROX title=b') === null, 'top-level PROX is still rejected');
$check($cql('level=bogus') === null, 'level whitelist still enforced');
$check($cql('') === null, 'empty query is rejected');
$r = $cql('title="%"');
$check($r !== null && $r['params'] === ['%\\%%'], 'LIKE wildcards inside a phrase stay escaped');
$check($cql('title="War') === null, 'unbalanced quote is rejected');
$check($cql('title=Wa"r') === null, 'a bare value cannot carry a quote');
$check($cql("title=\"a\x00b\"") === null, 'NUL byte is rejected');
$r = $cql('level="fonds"');
$check($r !== null && $r['params'] === ['fonds'], 'quoted level value still accepted');

echo "\n================================\n";
echo "Passed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
