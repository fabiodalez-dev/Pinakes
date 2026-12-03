<?php
declare(strict_types=1);

/**
 * Deleting a title from the mobile staff API while a reservation for it is
 * being created.
 *
 * The web single and bulk deletes check "is it in circulation?" and archive
 * the title under the lock of its row, with locking reads. The mobile
 * DELETE /staff/books/{id} asked the same question with plain reads and then
 * archived in a separate statement: a reservation or a loan committed between
 * the two was not seen, and the title was archived with a live queue on it.
 *
 * Against the real database: a second connection inserts an active
 * reservation for the title and holds its transaction open (the foreign key
 * check holds a shared lock on the title's row), the mobile delete starts,
 * the second connection commits. The delete must answer 409 and leave the
 * title in the catalogue.
 *
 * Run: php tests/mobile-api-staff-delete-race.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

$plugin = __DIR__ . '/../storage/plugins/mobile-api/src';
require_once $plugin . '/Support/ResponseEnvelope.php';
require_once $plugin . '/Support/BookCirculationCheck.php';
require_once $plugin . '/Support/StaffBookPayload.php';
require_once $plugin . '/Support/HttpCache.php';
require_once $plugin . '/Support/StaffBookReader.php';
require_once $plugin . '/Support/StaffCoverStore.php';
require_once $plugin . '/Support/JsonBody.php';
require_once $plugin . '/Controllers/StaffBooksController.php';

use App\Plugins\MobileApi\Controllers\StaffBooksController;
use App\Support\DateHelper;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$root = dirname(__DIR__);
$env = [];
foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) as $line) {
    if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim(trim($value), "\"'");
}
$cfg = [
    'host' => getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'),
    'user' => getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''),
    'pass' => getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? '')),
    'name' => getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? ''),
    'port' => (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)),
    'socket' => getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? ''),
];
$connect = static function (array $c): mysqli {
    $db = $c['socket'] !== '' && file_exists($c['socket'])
        ? new mysqli(null, $c['user'], $c['pass'], $c['name'], 0, $c['socket'])
        : new mysqli($c['host'], $c['user'], $c['pass'], $c['name'], $c['port']);
    $db->set_charset('utf8mb4');
    return $db;
};
try {
    $db = $connect($cfg);
    DateHelper::synchronizeDatabaseSession($db);
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: database unreachable — mobile delete race suite is mandatory: {$e->getMessage()}\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  OK   {$label}\n";
        return;
    }
    $failed++;
    echo "  FAIL {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
};

$tag = 'ZZ_MDEL_' . bin2hex(random_bytes(4));
$db->query("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES ('{$tag}', 'Race', 'Reader', '{$tag}@example.invalid', 'x', 'attivo', 'standard', 1)");
$userId = (int) $db->insert_id;
$db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, created_at, updated_at) VALUES ('{$tag} title', 1, 1, NOW(), NOW())");
$bookId = (int) $db->insert_id;
$db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, created_at, updated_at) VALUES ('{$tag} free', 1, 1, NOW(), NOW())");
$freeId = (int) $db->insert_id;

$holderCode = <<<'PHP'
    [$c, $bookId, $userId] = json_decode($argv[1], true);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = $c['socket'] !== '' && file_exists($c['socket'])
        ? new mysqli(null, $c['user'], $c['pass'], $c['name'], 0, $c['socket'])
        : new mysqli($c['host'], $c['user'], $c['pass'], $c['name'], $c['port']);
    $db->begin_transaction();
    $db->query("INSERT INTO prenotazioni (libro_id, utente_id, stato, queue_position) VALUES ({$bookId}, {$userId}, 'attiva', 1)");
    echo "held\n";
    usleep(1500000);
    $db->commit();
    echo "committed\n";
    PHP;

$pipes = [];
try {
    echo "A. a reservation committed while the delete runs blocks it\n";
    $holder = proc_open([PHP_BINARY, '-r', $holderCode, '--', json_encode([$cfg, $bookId, $userId])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $state = is_resource($holder) ? trim((string) fgets($pipes[1])) : 'no process';
    $check($state === 'held', "A.1 a second connection holds an uncommitted reservation ({$state})");

    $controller = new StaffBooksController($db);
    $request = (new ServerRequestFactory())->createServerRequest('DELETE', "/api/v1/staff/books/{$bookId}");
    $response = $controller->delete($request, new Response(), $bookId);
    if (is_resource($holder)) {
        $rest = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($holder);
        $check($rest === 'committed', 'A.2 the reservation was committed', $err);
    }
    $body = json_decode((string) $response->getBody(), true);
    $check($response->getStatusCode() === 409, 'A.3 the delete answers 409', $response->getStatusCode() . ' ' . (string) $response->getBody());
    $check(($body['error']['details']['reason'] ?? $body['error']['reason'] ?? null) === 'active_circulation' || str_contains((string) $response->getBody(), 'active_circulation'), 'A.4 … because the title is in circulation');
    $row = $db->query("SELECT deleted_at FROM libri WHERE id = {$bookId}")->fetch_row();
    $check(is_array($row) && $row[0] === null, 'A.5 the title is still in the catalogue', json_encode($row));

    echo "\nB. a title nobody holds is still deleted\n";
    $response = $controller->delete((new ServerRequestFactory())->createServerRequest('DELETE', "/api/v1/staff/books/{$freeId}"), new Response(), $freeId);
    $check($response->getStatusCode() === 200, 'B.1 the delete answers 200', (string) $response->getBody());
    $deletedAt = $db->query("SELECT deleted_at FROM libri WHERE id = {$freeId}")->fetch_row()[0] ?? null;
    $check($deletedAt !== null, 'B.2 the title is archived');
    $check(!DbAtomicProbe::open($db), 'B.3 no transaction is left open');
} finally {
    $db->query("DELETE FROM prenotazioni WHERE utente_id = {$userId}");
    $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$bookId}, {$freeId})");
    $db->query("DELETE FROM libri WHERE id IN ({$bookId}, {$freeId})");
    $db->query("DELETE FROM utenti WHERE id = {$userId}");
}

final class DbAtomicProbe
{
    public static function open(mysqli $db): bool
    {
        return \App\Support\DbAtomic::inTransaction($db);
    }
}

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
