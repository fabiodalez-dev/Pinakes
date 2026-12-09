<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, PR review: the availability recount locked the rows of
 * OTHER readers while the request held its own reader's row.
 *
 * reserve(), changeReservationDate() and the desk's reservation store() and
 * update() lock the row of the reader they act for (the eligibility gate),
 * write, and recount the title inside the same transaction
 * (DataIntegrity::recalculateBookAvailability()). The recount asks
 * CapacityService which reservations hold a copy today, and that answer
 * depends on each reservation holder's eligibility (account state, card,
 * debt, loan limit, material rules). It read all of that with locking reads,
 * so it took the row of every reader whose reservation covers today. Reader
 * A reserving title 1 (where B waits from today) while B's own request on
 * title 2 (where A waits from today) held B's row took the two rows in
 * opposite order: one of them waited and was aborted, and lost the
 * reservation it had just written (`reserve_error=db`). The capacity gates
 * of changeReservationDate(), store() and update() did the same with their
 * own locking CapacityService (which rows a join locks depends on the plan,
 * so those cases failed in the gate or in the recount from run to run).
 *
 * Each case plays one half of that cycle by hand: before the request starts,
 * the second session takes the row of the reader at the head of the title's
 * queue, as that reader's own request in flight does at its eligibility
 * gate. What the reader or the operator asked for must be stored and
 * answered as done all the same, and the counter must be the one the same
 * request computes with nobody in the way.
 *
 * No timing is asserted: the harness sets innodb_lock_wait_timeout to its
 * minimum, so a statement that waits for the busy row fails either way;
 * what is asserted is whether any statement of the request waits for it.
 *
 *   1 reader reserves                 UserActionsController::reserve()
 *   2 reader moves a reservation      UserActionsController::changeReservationDate()
 *   3 desk creates a reservation      ReservationsAdminController::store()
 *   4 desk edits a reservation        ReservationsAdminController::update()
 *   5 the head reader is being suspended meanwhile: the request does not
 *     wait for it, counts the last committed state, and the next recount
 *     sees the suspension (the counter is a display cache, never a gate)
 *
 * Run: php tests/flows-review-recalc-patron-lock.unit.php
 * Optional: FRRP_CASE=1,3 selects cases; FLOWS_SANDBOX=<database> reuses a
 * database that already holds the schema instead of creating one.
 */

use App\Controllers\ReservationsAdminController;
use App\Controllers\UserActionsController;
use Slim\Psr7\Response;

require __DIR__ . '/flows-review-patron-limit-stale-snapshot.unit.php';

/**
 * One copy on the shelf; $head waits first in the queue with a window that
 * covers today, so the recount of this title asks about $head's eligibility.
 *
 * @return array{id:int, copies:list<int>, codes:list<string>}
 */
function frrpTitleHeadedBy(SettingsReview25 $t, int $head): array
{
    $book = $t->book();
    $t->db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$book['id']},{$head},'{$t->today}','{$t->day(5)}','{$t->day(5)} 23:59:59','attiva',1)");
    return $book;
}

/** The second session holds $reader's row, as $reader's own request at its eligibility gate does. */
function frrpBusy(SettingsReview25 $t, int $reader): void
{
    $t->other->begin_transaction();
    $t->other->query("SELECT id FROM utenti WHERE id={$reader} FOR UPDATE")->fetch_all();
}

function frrpWaiting(SettingsReview25 $t, int $bookId, int $reader, string $from, string $end): int
{
    $t->db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$bookId},{$reader},'{$from}','{$end}','{$end} 23:59:59','attiva',2)");
    return (int) $t->db->insert_id;
}

/** The head's reservation covers today and takes the only copy: nothing is free today. */
function frrpCounterUnchanged(SettingsReview25 $t, int $bookId): void
{
    SettingsReview25::eq((int) $t->scalar("SELECT copie_disponibili FROM libri WHERE id={$bookId}"), 0,
        'The counter is the one computed with nobody in the way');
}

/** @var array<string, Closure(SettingsReview25): void> $cases */
$cases = [];

$cases['1 a reader reservation is kept while the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frrpTitleHeadedBy($t, $t->secondReader);
    frplAsReader($t->reader);
    frrpBusy($t, $t->secondReader);
    try {
        $response = (new UserActionsController())->reserve(
            $t->request('/user/reserve', ['libro_id' => (string) $book['id'], 'desired_date' => $t->day(10)]),
            new Response(),
            $t->db
        );
    } finally {
        $t->other->rollback();
    }
    SettingsReview25::check(isset(frplQuery($response)['reserve_success']), 'The reader is told the reservation is made: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='attiva'"), 1, 'And the reservation is stored');
    frrpCounterUnchanged($t, $book['id']);
};

$cases['2 a moved reservation is kept while the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frrpTitleHeadedBy($t, $t->secondReader);
    $reservation = frrpWaiting($t, $book['id'], $t->reader, $t->day(10), $t->day(20));
    frplAsReader($t->reader);
    frrpBusy($t, $t->secondReader);
    try {
        $response = (new UserActionsController())->changeReservationDate(
            $t->request('/reservation/change-date', ['reservation_id' => (string) $reservation, 'desired_date' => $t->day(12)]),
            new Response(),
            $t->db
        );
    } finally {
        $t->other->rollback();
    }
    SettingsReview25::check(isset(frplQuery($response)['updated']), 'The reader is told the date is changed: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq($t->scalar("SELECT data_inizio_richiesta FROM prenotazioni WHERE id={$reservation}"), $t->day(12), 'And the new date is stored');
    frrpCounterUnchanged($t, $book['id']);
};

$cases['3 a desk reservation is kept while the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frrpTitleHeadedBy($t, $t->secondReader);
    $t->asAdmin();
    frrpBusy($t, $t->secondReader);
    try {
        $response = (new ReservationsAdminController())->store($t->request('/admin/reservations/create', [
            'libro_id' => (string) $book['id'], 'utente_id' => (string) $t->reader,
            'data_prenotazione' => $t->day(10), 'data_scadenza' => $t->day(20),
        ]), new Response(), $t->db);
    } finally {
        $t->other->rollback();
    }
    SettingsReview25::check(isset(frplQuery($response)['created']), 'The operator is told the reservation is created: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='attiva'"), 1, 'And the reservation is stored');
    frrpCounterUnchanged($t, $book['id']);
};

$cases['4 a desk edit is kept while the head of the queue is busy elsewhere'] = static function (SettingsReview25 $t): void {
    $book = frrpTitleHeadedBy($t, $t->secondReader);
    $reservation = frrpWaiting($t, $book['id'], $t->reader, $t->day(10), $t->day(20));
    $t->asAdmin();
    frrpBusy($t, $t->secondReader);
    try {
        $response = (new ReservationsAdminController())->update($t->request('/admin/reservations/update/' . $reservation, [
            'stato' => 'attiva', 'data_prenotazione' => $t->day(12), 'data_scadenza_prenotazione' => $t->day(22),
        ]), new Response(), $t->db, $reservation);
    } finally {
        $t->other->rollback();
    }
    SettingsReview25::check(isset(frplQuery($response)['updated']), 'The operator is told the edit is saved: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq($t->scalar("SELECT data_inizio_richiesta FROM prenotazioni WHERE id={$reservation}"), $t->day(12), 'And the new dates are stored');
    frrpCounterUnchanged($t, $book['id']);
};

$cases['5 a suspension in flight is not waited for, and the next recount sees it'] = static function (SettingsReview25 $t): void {
    $book = frrpTitleHeadedBy($t, $t->secondReader);
    frplAsReader($t->reader);
    // The desk is suspending the head of the queue and has not committed yet.
    $t->other->begin_transaction();
    $t->other->query("UPDATE utenti SET stato='sospeso' WHERE id={$t->secondReader}");
    try {
        $response = (new UserActionsController())->reserve(
            $t->request('/user/reserve', ['libro_id' => (string) $book['id'], 'desired_date' => $t->day(10)]),
            new Response(),
            $t->db
        );
        SettingsReview25::check(isset(frplQuery($response)['reserve_success']), 'The reader is told the reservation is made: ' . json_encode(frplQuery($response)));
        // The request counted what was committed when it ran: the head still
        // eligible, so the only copy is still promised to them.
        frrpCounterUnchanged($t, $book['id']);
        $t->other->commit();
    } finally {
        $t->other->rollback();
    }
    // The suspension pauses the head's reservation: the next recount of the
    // title (any later write, or the maintenance run) frees the copy again.
    SettingsReview25::check((new \App\Support\DataIntegrity($t->db))->recalculateBookAvailability($book['id']), 'A standalone recount runs');
    SettingsReview25::eq((int) $t->scalar("SELECT copie_disponibili FROM libri WHERE id={$book['id']}"), 1,
        'The next recount no longer counts the suspended reader\'s reservation');
};

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}
exit(frplRun($cases, 'Availability recount outside other readers\' locks', 'FRRP_CASE') === 0 ? 0 : 1);
