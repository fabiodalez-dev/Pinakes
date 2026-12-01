<?php
declare(strict_types=1);

/**
 * Catalogue-only mode pauses the reservation queue.
 *
 * In catalogue-only mode the staff loan screens are closed, but cancelling a
 * reservation (admin form, reader cancel) and returning a loan stay possible.
 * Each of those frees a copy and runs ReservationManager::processBookAvailability(),
 * which used to promote the next queued reservation into a 'pendente' loan
 * holding the copy: a request nobody could approve or reject until the mode
 * was switched off.
 *
 * This proves, on a disposable database built from installer/database/schema.sql:
 *  1. mode on: freeing the head of the queue promotes nobody, writes no loan,
 *     claims no copy;
 *  2. mode on: the maintenance sweep promotes nobody either;
 *  3. mode off: the paused queue resumes on the next sweep, nothing lost;
 *  4. control: with the mode off from the start, the same seed promotes at
 *     once (so check 1 passes because of the mode, not a bad seed).
 *
 * Run: php tests/catalogue-mode-queue-promotion.unit.php
 */

use App\Controllers\ReservationManager;
use App\Models\SettingsRepository;
use App\Support\ConfigStore;
use App\Support\DateHelper;
use App\Support\MaintenanceService;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';

try {
    $sandbox = hardeningSandboxDb('catq');
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: sandbox database could not be created: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured (E2E_DB_* or .env) — this suite is mandatory\n");
    exit(1);
}
$db = $sandbox['db'];
DateHelper::synchronizeDatabaseSession($db);

// Promotions e-mail the reader: stop before any SMTP contact.
$smtpProbe = new ReflectionProperty(\App\Support\Mailer::class, 'smtpReachable');
$smtpProbe->setValue(null, false);

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK  ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$today = DateHelper::today();
$day = static fn (int $offset): string => date('Y-m-d', strtotime("{$today} {$offset} days"));

/** @return array{0:int,1:int} book id, copy id */
$mkBook = static function (string $title) use ($db): array {
    $stmt = $db->prepare("INSERT INTO libri (titolo, stato, copie_totali, copie_disponibili, created_at, updated_at) VALUES (?, 'disponibile', 1, 1, NOW(), NOW())");
    $stmt->bind_param('s', $title);
    $stmt->execute();
    $stmt->close();
    $bookId = (int) $db->insert_id;
    $code = 'CATQ-' . $bookId;
    $stmt = $db->prepare("INSERT INTO copie (libro_id, numero_inventario, stato) VALUES (?, ?, 'disponibile')");
    $stmt->bind_param('is', $bookId, $code);
    $stmt->execute();
    $stmt->close();
    return [$bookId, (int) $db->insert_id];
};
$mkReservation = static function (int $book, int $user, int $position) use ($db, $day): int {
    $start = $day(-1);
    $end = $day(10);
    $deadline = $end . ' 23:59:59';
    $stmt = $db->prepare("INSERT INTO prenotazioni (libro_id, utente_id, data_inizio_richiesta, data_fine_richiesta, data_scadenza_prenotazione, queue_position, stato)
                          VALUES (?, ?, ?, ?, ?, ?, 'attiva')");
    $stmt->bind_param('iisssi', $book, $user, $start, $end, $deadline, $position);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$state = static fn (int $reservation): string => (string) $db->query("SELECT stato FROM prenotazioni WHERE id = {$reservation}")->fetch_row()[0];
$loans = static fn (int $book): int => (int) $db->query("SELECT COUNT(*) FROM prestiti WHERE libro_id = {$book}")->fetch_row()[0];
$copyState = static fn (int $copy): string => (string) $db->query("SELECT stato FROM copie WHERE id = {$copy}")->fetch_row()[0];
/** Cancel the head of the queue, then free the book the way the release paths do. */
$cancelHead = static function (int $reservation, int $book) use ($db): bool {
    $db->query("UPDATE prenotazioni SET stato = 'annullata', queue_position = NULL WHERE id = {$reservation}");
    return (new ReservationManager($db))->processBookAvailability($book);
};

$readerA = hardeningSeedUser($db, 'catq-a@example.invalid', 'x');
$readerB = hardeningSeedUser($db, 'catq-b@example.invalid', 'x');

$exitCode = 0;
try {
    ConfigStore::usingConnection($db, static function () use (
        $db, $check, $mkBook, $mkReservation, $state, $loans, $copyState, $cancelHead, $readerA, $readerB
    ): void {
        $settings = new SettingsRepository($db);
        $setCatalogueMode = static function (bool $on) use ($settings): void {
            $settings->set('system', 'catalogue_mode', $on ? '1' : '0');
            ConfigStore::clearCache();
        };

        // ── 1. mode on: the cancel frees the head, nobody is promoted ───────
        [$book, $copy] = $mkBook('Catalogue queue paused');
        $a = $mkReservation($book, $readerA, 1);
        $b = $mkReservation($book, $readerB, 2);
        $setCatalogueMode(true);
        $converted = $cancelHead($a, $book);
        $check($converted === false && $state($a) === 'annullata' && $state($b) === 'attiva'
            && $loans($book) === 0 && $copyState($copy) === 'disponibile',
            '1 catalogue mode: cancelling the head leaves the next reservation queued, no loan, copy still free',
            json_encode(['converted' => $converted, 'a' => $state($a), 'b' => $state($b), 'loans' => $loans($book), 'copy' => $copyState($copy)]));

        // ── 2. mode on: the maintenance sweep is paused too ─────────────────
        $swept = (new MaintenanceService($db))->processScheduledReservations();
        $check($swept === 0 && $state($b) === 'attiva' && $loans($book) === 0,
            '2 catalogue mode: the maintenance sweep promotes nobody',
            json_encode(['swept' => $swept, 'b' => $state($b), 'loans' => $loans($book)]));

        // ── 3. mode off: the paused queue resumes ───────────────────────────
        $setCatalogueMode(false);
        $swept = (new MaintenanceService($db))->processScheduledReservations();
        $row = $db->query("SELECT utente_id, origine FROM prestiti WHERE libro_id = {$book}")->fetch_all(MYSQLI_ASSOC);
        $check($swept === 1 && $state($b) === 'completata' && count($row) === 1
            && (int) $row[0]['utente_id'] === $readerB && $row[0]['origine'] === 'prenotazione',
            '3 mode off: the next sweep promotes the waiting reservation into exactly one loan',
            json_encode(['swept' => $swept, 'b' => $state($b), 'loans' => $row]));

        // ── 4. control: mode off from the start promotes at once ────────────
        [$control] = $mkBook('Catalogue queue control');
        $ca = $mkReservation($control, $readerA, 1);
        $cb = $mkReservation($control, $readerB, 2);
        $converted = $cancelHead($ca, $control);
        $check($converted === true && $state($cb) === 'completata' && $loans($control) === 1,
            '4 control, mode off: the same cancel promotes the next reservation at once',
            json_encode(['converted' => $converted, 'b' => $state($cb), 'loans' => $loans($control)]));
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL);
    $exitCode = 1;
} finally {
    ($sandbox['drop'])();
}

echo PHP_EOL . "catalogue-mode-queue-promotion: {$passed} passed, {$failed} failed" . PHP_EOL;
exit(($failed > 0 || $exitCode !== 0) ? 1 : 0);
