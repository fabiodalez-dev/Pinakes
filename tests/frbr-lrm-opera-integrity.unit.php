<?php
/**
 * frbr-lrm: opera integrity on update and delete.
 *
 *   A. The uniform title is required on UPDATE as well as on create, and is
 *      capped at 255 characters: a blank / whitespace / missing / non-scalar /
 *      over-long title bounces back to the form with a flash error and the
 *      stored row is unchanged.
 *   B. Soft-deleting an opera soft-deletes its espressioni and detaches every
 *      book (soft-deleted ones too) in one atomic unit that joins the caller's
 *      transaction; the expressions stop being editable through the real
 *      admin actions; other operas are untouched; a repeat is a no-op.
 *   C. ensureSchema() heals expressions orphaned by older versions,
 *      idempotently.
 *
 * Drives the REAL plugin actions and repositories against the plugin's own
 * schema (created by the real ensureSchema()) in a disposable database
 * (tests/helpers/hardening-sandbox-db.php; SKIP without E2E_DB_* or .env).
 *
 * Run: php tests/frbr-lrm-opera-integrity.unit.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/tests/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/frbr-lrm/FrbrLrmPlugin.php';
require_once $root . '/storage/plugins/frbr-lrm/OpereRepository.php';
require_once $root . '/storage/plugins/frbr-lrm/EspressioniRepository.php';

use App\Plugins\FrbrLrm\EspressioniRepository;
use App\Plugins\FrbrLrm\FrbrLrmPlugin;
use App\Plugins\FrbrLrm\OpereRepository;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

try {
    $sandbox = hardeningSandboxDb('frbrop');
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL: the disposable database could not be built: ' . $e->getMessage() . "\n");
    exit(1);
}
if ($sandbox === null) {
    if (getenv('CI_STRICT_TESTS') === '1') {
        fwrite(STDERR, "FAIL: no database configured in strict mode\n");
        exit(1);
    }
    echo "SKIP: no database configured (E2E_DB_* or .env)\n";
    exit(0);
}

$db = $sandbox['db'];
$_SESSION = [];

$request = static function (array $body): \Psr\Http\Message\ServerRequestInterface {
    return (new ServerRequestFactory())->createServerRequest('POST', '/admin/opere')->withParsedBody($body);
};
$response = static fn (): \Psr\Http\Message\ResponseInterface => (new ResponseFactory())->createResponse();
$scalar = static function (string $sql) use ($db) {
    $row = $db->query($sql)->fetch_row();
    return $row[0] ?? null;
};
$titleOf = static fn (int $id) => $scalar("SELECT titolo_uniforme FROM opere WHERE id = {$id}");
$book = static function (string $title, ?int $opera, ?int $esp, bool $deleted = false) use ($db): int {
    $stmt = $db->prepare('INSERT INTO libri (titolo, opera_id, espressione_id, deleted_at) VALUES (?, ?, ?, ' . ($deleted ? 'NOW()' : 'NULL') . ')');
    $stmt->bind_param('sii', $title, $opera, $esp);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
};
$link = static fn (int $bookId): array => $db->query("SELECT opera_id, espressione_id FROM libri WHERE id = {$bookId}")->fetch_assoc();

try {
    $plugin = new FrbrLrmPlugin($db, new \App\Support\HookManager($db));
    $schema = $plugin->ensureSchema();
    $check($schema['failed'] === [], 'ensureSchema() creates the plugin tables (failed: ' . implode(',', $schema['failed']) . ')');
    if ($schema['failed'] !== []) {
        throw new RuntimeException('frbr-lrm ensureSchema failed');
    }

    $opere = new OpereRepository($db);
    $esp = new EspressioniRepository($db);

    // ── A. Uniform title on update / create ────────────────────────────────
    echo "A. Uniform title is required on update\n";
    $a = $opere->create(['titolo_uniforme' => 'Titolo A']);
    foreach ([
        'empty' => ['titolo_uniforme' => ''],
        'whitespace' => ['titolo_uniforme' => '   '],
        'missing key' => ['note' => 'x'],
        'array value' => ['titolo_uniforme' => ['x']],
        '256 characters' => ['titolo_uniforme' => str_repeat('é', 256)],
    ] as $label => $body) {
        $_SESSION = [];
        $res = $plugin->adminUpdateAction($request($body), $response(), $a);
        $check($titleOf($a) === 'Titolo A', "update with {$label} title leaves the stored title unchanged");
        $check($res->getStatusCode() === 302 && str_ends_with($res->getHeaderLine('Location'), "/admin/opere/{$a}/edit"), "update with {$label} title bounces back to the edit form");
        $check(is_string($_SESSION['error_message'] ?? null) && $_SESSION['error_message'] !== '', "update with {$label} title flashes an error");
    }

    $_SESSION = [];
    $res = $plugin->adminUpdateAction($request(['titolo_uniforme' => 'Titolo B', 'note' => 'Nota']), $response(), $a);
    $check($titleOf($a) === 'Titolo B' && $scalar("SELECT note FROM opere WHERE id = {$a}") === 'Nota', 'a valid update is stored');
    $check(str_ends_with($res->getHeaderLine('Location'), "/admin/opere/{$a}") && !isset($_SESSION['error_message']), 'a valid update goes to the opera page with no error');

    $max = str_repeat('é', 255);
    $_SESSION = [];
    $plugin->adminUpdateAction($request(['titolo_uniforme' => $max]), $response(), $a);
    $check($titleOf($a) === $max, 'a 255-character title is accepted and stored whole');

    $_SESSION = [];
    $before = (int) $scalar('SELECT COUNT(*) FROM opere');
    $res = $plugin->adminStoreAction($request(['titolo_uniforme' => '  ']), $response());
    $check((int) $scalar('SELECT COUNT(*) FROM opere') === $before, 'create with a blank title adds no row');
    $check(str_ends_with($res->getHeaderLine('Location'), '/admin/opere/new') && isset($_SESSION['error_message']), 'create with a blank title bounces to the new form with an error');
    $_SESSION = [];

    // ── B. Soft-delete cascades to expressions ─────────────────────────────
    echo "B. Deleting an opera deletes its expressions\n";
    $opA = $opere->create(['titolo_uniforme' => 'Opera A']);
    $opB = $opere->create(['titolo_uniforme' => 'Opera B']);
    $e1 = $esp->create(['opera_id' => $opA, 'titolo_espressione' => 'E1']);
    $e2 = $esp->create(['opera_id' => $opA, 'titolo_espressione' => 'E2']);
    $e3 = $esp->create(['opera_id' => $opA, 'titolo_espressione' => 'E3']);
    $db->query("UPDATE espressioni SET deleted_at = '2020-01-02 03:04:05' WHERE id = {$e3}");
    $e4 = $esp->create(['opera_id' => $opB, 'titolo_espressione' => 'E4']);
    $bookA1 = $book('Libro A1', $opA, $e1);
    $bookA2 = $book('Libro A2', $opA, null, true);
    $bookB = $book('Libro B', $opB, $e4);

    $check($opere->softDelete($opA) === true, 'softDelete(A) returns true');
    $check(!$opere->exists($opA) && $opere->getById($opA) === null, 'opera A is gone');
    $check($esp->getById($e1) === null && $esp->getById($e2) === null, 'its expressions are no longer readable');
    $check($esp->listForOpera($opA) === [], 'listForOpera(A) is empty');
    $check((int) $scalar("SELECT COUNT(*) FROM espressioni WHERE opera_id = {$opA} AND deleted_at IS NULL") === 0, 'no live espressioni row of A remains');
    $check($scalar("SELECT deleted_at FROM espressioni WHERE id = {$e3}") === '2020-01-02 03:04:05', 'an already deleted expression keeps its deleted_at');
    $check($link($bookA1) === ['opera_id' => null, 'espressione_id' => null], 'the live book of A is detached');
    $check($link($bookA2) === ['opera_id' => null, 'espressione_id' => null], 'the soft-deleted book of A is detached too');
    $check($opere->exists($opB) && $esp->getById($e4) !== null, 'opera B and its expression are untouched');
    $check((int) $link($bookB)['opera_id'] === $opB && (int) $link($bookB)['espressione_id'] === $e4, "B's book keeps its links");

    $res = $plugin->adminEspressioneEditAction($request([]), $response(), $e1);
    $check($res->getStatusCode() === 302 && str_ends_with($res->getHeaderLine('Location'), '/admin/opere'), 'editing an expression of the deleted opera redirects to the list');
    $plugin->adminEspressioneUpdateAction($request(['titolo_espressione' => 'Changed', 'tipo_espressione' => 'testo']), $response(), $e1);
    $check($scalar("SELECT titolo_espressione FROM espressioni WHERE id = {$e1}") === 'E1', 'updating an expression of the deleted opera changes nothing');

    $stamp = $scalar("SELECT deleted_at FROM opere WHERE id = {$opA}");
    $check($opere->softDelete($opA) === true && $scalar("SELECT deleted_at FROM opere WHERE id = {$opA}") === $stamp, 'a second softDelete(A) is a harmless no-op');

    echo "B2. Atomicity\n";
    $db->begin_transaction();
    $opere->softDelete($opB);
    $db->rollback();
    $check($opere->exists($opB) && $esp->getById($e4) !== null && (int) $link($bookB)['espressione_id'] === $e4,
        'softDelete joins the caller transaction: a rollback restores opera, expression and book link');

    $triggerOk = true;
    try {
        $db->query("CREATE TRIGGER trg_frbrop_fail BEFORE UPDATE ON opere FOR EACH ROW
                    BEGIN IF NEW.deleted_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'; END IF; END");
    } catch (\Throwable $e) {
        $triggerOk = false;
        echo "  SKIP forced-failure case (cannot create trigger: {$e->getMessage()})\n";
    }
    if ($triggerOk) {
        $threw = false;
        try {
            $opere->softDelete($opB);
        } catch (\Throwable $e) {
            $threw = true;
        }
        $db->query('DROP TRIGGER IF EXISTS trg_frbrop_fail');
        $check($threw, 'a failing last statement surfaces as an exception');
        $check($opere->exists($opB) && $esp->getById($e4) !== null && (int) $link($bookB)['opera_id'] === $opB && (int) $link($bookB)['espressione_id'] === $e4,
            'after the failure the book is still attached and the expression still live');
    }

    // ── C. Legacy heal in ensureSchema() ───────────────────────────────────
    echo "C. ensureSchema() heals orphaned expressions\n";
    $opC = $opere->create(['titolo_uniforme' => 'Opera C']);
    $e5 = $esp->create(['opera_id' => $opC, 'titolo_espressione' => 'E5']);
    $bookC = $book('Libro C', null, $e5);
    // Old-version state: opera deleted, expression left live, book linked.
    $db->query("UPDATE opere SET deleted_at = '2021-05-06 07:08:09' WHERE id = {$opC}");
    $check($esp->getById($e5) === null, 'an orphaned expression is already hidden by the parent join');
    // An update from the admin page bumps the version with the OLD class loaded:
    // only PluginManager's same-version pass, in a later request, can repair.
    $manager = (new ReflectionClass(\App\Support\PluginManager::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(\App\Support\PluginManager::class, 'db'))->setValue($manager, $db);
    $incomplete = new ReflectionMethod(\App\Support\PluginManager::class, 'bundledSchemaIncomplete');
    $check($incomplete->invoke($manager, $plugin) === true, 'the same-version pass sees that rows are still to be repaired');
    $schema = $plugin->ensureSchema();
    $check($incomplete->invoke($manager, $plugin) === false, '… and nothing to do once they are, so it does not repeat');
    $check($schema['failed'] === [], 'ensureSchema() reports no failure');
    $check($scalar("SELECT deleted_at FROM espressioni WHERE id = {$e5}") === '2021-05-06 07:08:09', "the orphan gets the opera's deleted_at");
    $check($link($bookC)['espressione_id'] === null, 'the book is detached from the orphan');
    $check($esp->getById($e4) !== null && (int) $link($bookB)['espressione_id'] === $e4, 'live data is not touched by the heal');
    $db->query('SELECT 1');
    $plugin->ensureSchema();
    $check($scalar("SELECT deleted_at FROM espressioni WHERE id = {$e5}") === '2021-05-06 07:08:09'
        && $scalar("SELECT deleted_at FROM espressioni WHERE id = {$e3}") === '2020-01-02 03:04:05', 'a second ensureSchema() changes nothing');
} catch (\Throwable $e) {
    $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage());
} finally {
    $sandbox['drop']();
}

echo "\n" . ($fail === 0 ? "ALL {$pass} PASS\n" : "{$pass} passed, {$fail} FAILED\n");
exit($fail === 0 ? 0 : 1);
