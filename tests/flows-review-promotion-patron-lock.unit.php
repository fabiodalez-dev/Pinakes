<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, PR review: the queue is promoted while the request
 * still holds its own patron's row lock.
 *
 * reserve(), changeReservationDate() and the desk's reservation store() and
 * update() lock the row of the reader they act for (the eligibility gate),
 * write, and then promoted the title's queue INSIDE the same transaction.
 * Promotion locks the row of every reader it considers. Reader A reserving
 * title 1 (whose queue is headed by B) and reader B reserving title 2
 * (headed by A) therefore took the two patron rows in opposite order:
 * InnoDB aborted one of them, and that reader got `reserve_error=db` and
 * lost the reservation just made.
 *
 * Each case plays one half of that cycle by hand: just before the
 * promotion reads its candidate (the harness hook `beforePromotionScan`),
 * the second session takes the row of the reader at the head of the queue,
 * as that reader's own request does at its eligibility gate. The promotion
 * then cannot have that row. What the reader or the operator asked for must
 * be stored and answered as done all the same: the promotion happens after
 * the commit, in a transaction of its own, and one that cannot be done now
 * is left to the next release path or maintenance run, as before the
 * reservation was promoted at once.
 *
 * No timing is asserted: the promotion fails on the row lock either way
 * (the harness sets innodb_lock_wait_timeout to its minimum); what differs
 * is whether that failure takes the request's own write down with it.
 *
 * NOT covered here, and still open: DataIntegrity::recalculateBookAvailability()
 * runs inside these transactions and, through CapacityService's locking
 * reads, also locks the rows of the readers whose reservations cover today.
 * A second session holding such a row BEFORE the request starts still makes
 * the request fail in the recount, on every write path that recounts a
 * title under a patron lock; that was so before the promotion was added.
 *
 *   1 reader reserves                 UserActionsController::reserve()
 *   2 reader moves a reservation      UserActionsController::changeReservationDate()
 *   3 desk creates a reservation      ReservationsAdminController::store()
 *   4 desk edits a reservation        ReservationsAdminController::update()
 *   5 nothing in the way: the reservation a shelf copy can serve today is
 *     still a loan request when the request answers (the M3 invariant)
 *
 * Run: php tests/flows-review-promotion-patron-lock.unit.php
 * Optional: FRPP_CASE=1,3 selects cases; FLOWS_SANDBOX=<database> reuses a
 * database that already holds the schema instead of creating one.
 */

use App\Controllers\ReservationsAdminController;
use App\Controllers\UserActionsController;
use Slim\Psr7\Response;

require __DIR__ . '/flows-review-patron-limit-stale-snapshot.unit.php';

/**
 * One free copy; $head is first in the queue with a window that starts
 * today, so the next promotion of this title is theirs. When that promotion
 * is about to read its candidate, the second session takes $head's row, as
 * $head's own request in flight would.
 *
 * @return array{id:int, copies:list<int>, codes:list<string>}
 */
function frppTitleHeadedBy(SettingsReview25 $t, int $head): array
{
    $book = $t->book();
    $t->db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$book['id']},{$head},'{$t->today}','{$t->day(5)}','{$t->day(5)} 23:59:59','attiva',1)");
    $t->db->beforePromotionScan = static function () use ($t, $head): void {
        $t->other->begin_transaction();
        $t->other->query("SELECT id FROM utenti WHERE id={$head} FOR UPDATE")->fetch_all();
    };
    return $book;
}

function frppWaiting(SettingsReview25 $t, int $bookId, int $reader, string $from, string $end): int
{
    $t->db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$bookId},{$reader},'{$from}','{$end}','{$end} 23:59:59','attiva',2)");
    return (int) $t->db->insert_id;
}

/** @var array<string, Closure(SettingsReview25): void> $cases */
$cases = [];

$cases['1 a reader reservation is kept when the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frppTitleHeadedBy($t, $t->secondReader);
    frplAsReader($t->reader);
    $response = (new UserActionsController())->reserve(
        $t->request('/user/reserve', ['libro_id' => (string) $book['id'], 'desired_date' => $t->day(10)]),
        new Response(),
        $t->db
    );
    SettingsReview25::check($t->db->beforePromotionScan === null, 'The promotion must have been attempted');
    $t->other->rollback();
    SettingsReview25::check(isset(frplQuery($response)['reserve_success']), 'The reader is told the reservation is made: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='attiva'"), 1, 'And the reservation is stored');
};

$cases['2 a moved reservation is kept when the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frppTitleHeadedBy($t, $t->secondReader);
    $reservation = frppWaiting($t, $book['id'], $t->reader, $t->day(10), $t->day(20));
    frplAsReader($t->reader);
    $response = (new UserActionsController())->changeReservationDate(
        $t->request('/reservation/change-date', ['reservation_id' => (string) $reservation, 'desired_date' => $t->day(12)]),
        new Response(),
        $t->db
    );
    SettingsReview25::check($t->db->beforePromotionScan === null, 'The promotion must have been attempted');
    $t->other->rollback();
    SettingsReview25::check(isset(frplQuery($response)['updated']), 'The reader is told the date is changed: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq($t->scalar("SELECT data_inizio_richiesta FROM prenotazioni WHERE id={$reservation}"), $t->day(12), 'And the new date is stored');
};

$cases['3 a desk reservation is kept when the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frppTitleHeadedBy($t, $t->secondReader);
    $t->asAdmin();
    $response = (new ReservationsAdminController())->store($t->request('/admin/reservations/create', [
        'libro_id' => (string) $book['id'], 'utente_id' => (string) $t->reader,
        'data_prenotazione' => $t->day(10), 'data_scadenza' => $t->day(20),
    ]), new Response(), $t->db);
    SettingsReview25::check($t->db->beforePromotionScan === null, 'The promotion must have been attempted');
    $t->other->rollback();
    SettingsReview25::check(isset(frplQuery($response)['created']), 'The operator is told the reservation is created: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='attiva'"), 1, 'And the reservation is stored');
};

$cases['4 a desk edit is kept when the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frppTitleHeadedBy($t, $t->secondReader);
    $reservation = frppWaiting($t, $book['id'], $t->reader, $t->day(10), $t->day(20));
    $t->asAdmin();
    $response = (new ReservationsAdminController())->update($t->request('/admin/reservations/update/' . $reservation, [
        'stato' => 'attiva', 'data_prenotazione' => $t->day(12), 'data_scadenza_prenotazione' => $t->day(22),
    ]), new Response(), $t->db, $reservation);
    SettingsReview25::check($t->db->beforePromotionScan === null, 'The promotion must have been attempted');
    $t->other->rollback();
    SettingsReview25::check(isset(frplQuery($response)['updated']), 'The operator is told the edit is saved: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq($t->scalar("SELECT data_inizio_richiesta FROM prenotazioni WHERE id={$reservation}"), $t->day(12), 'And the new dates are stored');
};

$cases['5 with nothing in the way the queue is still promoted before the request answers'] = static function (SettingsReview25 $t): void {
    // Reader: a copy on the shelf, a window starting today.
    $book = $t->book();
    frplAsReader($t->reader);
    (new UserActionsController())->reserve($t->request('/user/reserve', ['libro_id' => (string) $book['id']]), new Response(), $t->db);
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='pendente' AND origine='prenotazione'"), 1,
        'The reader\'s reservation is a loan request at once');
    // Desk: the same for a reservation the operator creates.
    $deskBook = $t->book();
    $t->asAdmin();
    (new ReservationsAdminController())->store($t->request('/admin/reservations/create', [
        'libro_id' => (string) $deskBook['id'], 'utente_id' => (string) $t->secondReader,
        'data_prenotazione' => $t->today, 'data_scadenza' => $t->day(10),
    ]), new Response(), $t->db);
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE libro_id={$deskBook['id']} AND utente_id={$t->secondReader} AND stato='pendente' AND origine='prenotazione'"), 1,
        'The desk\'s reservation is a loan request at once');
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE stato='attiva'"), 0, 'Nothing is left waiting in a queue');
};

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}
exit(frplRun($cases, 'Promotion outside the patron lock', 'FRPP_CASE') === 0 ? 0 : 1);
