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
 * check holds a shared lock on the title's row), the mobile delete starts and
 * waits for that lock, and only once the second connection sees it waiting
 * does it commit. The delete must answer 409 and leave the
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
// E2E_DB_* first, then .env decoded as the application decodes it (Dotenv):
// a DB_PASS written "secret'" or "p\$ss" reaches MySQL as typed.
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
$settings = hardeningDbSettings();
$cfg = [
    'host' => $settings['host'] !== '' ? $settings['host'] : '127.0.0.1',
    'user' => $settings['user'],
    'pass' => $settings['pass'],
    'name' => $settings['base'],
    'port' => $settings['port'],
    'socket' => $settings['socket'],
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
$userId = 0;
$bookId = 0;
$freeId = 0;

// The holder inserts the reservation and keeps its transaction open until it
// SEES the delete waiting for the lock of the title's row (the foreign key
// check of its insert holds a shared lock on it), then commits. No fixed
// sleep: on a slow runner the commit can neither come before the delete
// starts nor before it waits. Waiting is read from INNODB_TRX (trx_state
// LOCK WAIT) when the account has the PROCESS privilege, else from the
// PROCESSLIST row of the deleting connection (same account, always visible):
// its locking read in progress across consecutive polls, which it cannot
// leave while the shared lock is held.
$holderCode = <<<'PHP'
    [$c, $bookId, $userId, $waiterId] = json_decode($argv[1], true);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = $c['socket'] !== '' && file_exists($c['socket'])
        ? new mysqli(null, $c['user'], $c['pass'], $c['name'], 0, $c['socket'])
        : new mysqli($c['host'], $c['user'], $c['pass'], $c['name'], $c['port']);
    $db->begin_transaction();
    $db->query("INSERT INTO prenotazioni (libro_id, utente_id, stato, queue_position) VALUES ({$bookId}, {$userId}, 'attiva', 1)");
    echo "held\n";
    $useTrx = true;
    $seen = 0;
    $how = 'timeout';
    $deadline = microtime(true) + 30;
    while (microtime(true) < $deadline) {
        if ($useTrx) {
            try {
                $row = $db->query("SELECT trx_state FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = " . (int) $waiterId)->fetch_row();
                if (is_array($row) && $row[0] === 'LOCK WAIT') {
                    $how = 'lock-wait';
                    break;
                }
            } catch (mysqli_sql_exception $e) {
                $useTrx = false; // no PROCESS privilege
            }
        }
        if (!$useTrx) {
            $row = $db->query("SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = " . (int) $waiterId)->fetch_row();
            $seen = is_array($row) && stripos((string) $row[0], 'FOR UPDATE') !== false ? $seen + 1 : 0;
            if ($seen >= 3) {
                $how = 'locking-read-in-progress';
                break;
            }
        }
        usleep(100000);
    }
    $db->commit();
    echo "committed:{$how}\n";
    PHP;

$pipes = [];
try {
    $db->query("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES ('{$tag}', 'Race', 'Reader', '{$tag}@example.invalid', 'x', 'attivo', 'standard', 1)");
    $userId = (int) $db->insert_id;
    $db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, created_at, updated_at) VALUES ('{$tag} title', 1, 1, NOW(), NOW())");
    $bookId = (int) $db->insert_id;
    $db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, created_at, updated_at) VALUES ('{$tag} free', 1, 1, NOW(), NOW())");
    $freeId = (int) $db->insert_id;

    echo "A. a reservation committed while the delete runs blocks it\n";
    $holder = proc_open([PHP_BINARY, '-r', $holderCode, '--', json_encode([$cfg, $bookId, $userId, $db->thread_id])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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
        $check(in_array($rest, ['committed:lock-wait', 'committed:locking-read-in-progress'], true), "A.2 the reservation was committed only once the delete waited for it ({$rest})", $err);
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
    // Only the fixtures this run created, in the same order as always.
    $bookIds = implode(', ', array_filter([$bookId, $freeId], static fn (int $id): bool => $id > 0));
    if ($userId > 0) {
        $db->query("DELETE FROM prenotazioni WHERE utente_id = {$userId}");
    }
    if ($bookIds !== '') {
        $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$bookIds})");
        $db->query("DELETE FROM libri WHERE id IN ({$bookIds})");
    }
    if ($userId > 0) {
        $db->query("DELETE FROM utenti WHERE id = {$userId}");
    }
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
