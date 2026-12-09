<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, D2-A1 / D2-M7: a patron's limits decided on a snapshot
 * taken before the patron's row lock.
 *
 * The per-patron checks (active-loan limit, reservation limit, account state)
 * run under `SELECT id FROM utenti ... FOR UPDATE`, which serialises two
 * writers for the same patron on DIFFERENT books. The counts themselves are
 * plain reads. Under REPEATABLE READ a plain read answers from the read view
 * created by the transaction's FIRST plain read, so when that first read
 * happened before the patron lock, the count that follows the lock is blind
 * to whatever the other writer committed while this one waited for it: both
 * pass, and the patron ends up over the limit.
 *
 * Each case orders the two sessions by hand: the competing session commits
 * immediately before the tested transaction asks for the patron lock (the
 * harness hook `beforeUserLock`), exactly where a real competitor releases
 * it. No timing is involved. What is asserted is what ends up stored.
 *
 *   1 desk loan            PrestitiController::store()
 *   2 approval             LoanApprovalController::approveLoan()
 *   3 reader's request     UserActionsController::loan()
 *   4 reader's reservation UserActionsController::reserve()
 *   5 pickup               LoanApprovalController::confirmPickup(), suspended meanwhile
 *   6 due date extension   PrestitiController::update(), suspended meanwhile
 *   7 desk reactivation    ReservationsAdminController::update(), the reservation limit
 *   8 pickup               confirmPickup(), a charge over the debt threshold meanwhile
 *   9 pickup               confirmPickup(), the debt paid meanwhile
 *  10 pickup               confirmPickup(), the patron type (debt threshold) changed meanwhile
 *  11 lock order           every path that creates a loan or a reservation locks book, reader,
 *                          then the duplicate checks: at the reader lock it holds nothing that
 *                          makes the same reader's reservation of another title wait
 *
 * Fresh isolated schema (SettingsReview25 harness: real controllers, two
 * real MySQL sessions, production triggers); creates and drops its own
 * database.
 * Run: php tests/flows-review-patron-limit-stale-snapshot.unit.php
 * Optional: FRPL_CASE=1,4 selects cases; FLOWS_SANDBOX=<database> reuses a
 * database that already holds the schema instead of creating one.
 */

use App\Controllers\LoanApprovalController;
use App\Controllers\PrestitiController;
use App\Controllers\ReservationsAdminController;
use App\Controllers\UserActionsController;
use App\Support\ConfigStore;
use App\Support\LibraryCalendar;
use App\Support\OneTimeFormToken;
use Slim\Psr7\Response;

require __DIR__ . '/settings-pr-independent-25.unit.php';

/**
 * The harness on its own throw-away database or, with FLOWS_SANDBOX set to
 * the name of a database that already carries schema.sql, data_it_IT.sql and
 * triggers.sql, on that one (kept afterwards): importing the schema is the
 * slow part, and a developer iterating on one case does it once.
 */
function frplSuite(): SettingsReview25
{
    $name = (string) getenv('FLOWS_SANDBOX');
    if ($name === '') {
        return new SettingsReview25();
    }
    if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
        throw new RuntimeException('FLOWS_SANDBOX must be a plain database name');
    }
    $env = Dotenv\Dotenv::parse((string) @file_get_contents(dirname(__DIR__) . '/.env'));
    $args = [
        getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? 'localhost'),
        getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''),
        getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ''),
        $name,
        (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)),
        (getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '')) ?: null,
    ];
    $suite = (new ReflectionClass(SettingsReview25::class))->newInstanceWithoutConstructor();
    $suite->sandbox = $name;
    $suite->created = false;
    $suite->admin = new mysqli(...$args);
    $suite->db = new Review25Db(...$args);
    $suite->other = new mysqli(...$args);
    foreach ([$suite->db, $suite->other] as $connection) {
        $connection->set_charset('utf8mb4');
        $connection->query("SET time_zone = '+00:00'");
        $connection->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->query('SET SESSION innodb_lock_wait_timeout = 1');
    }
    $suite->today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
    return $suite;
}

/**
 * @param array<string, Closure(SettingsReview25): void> $cases
 * @return int the number of failed cases
 */
function frplRun(array $cases, string $label, string $selector): int
{
    $passed = $failed = 0;
    $suite = null;
    $savedSession = $_SESSION ?? [];
    $savedReferer = $_SERVER['HTTP_REFERER'] ?? null;
    try {
        $selected = array_filter(explode(',', getenv($selector) ?: ''));
        $suite = frplSuite();
        ConfigStore::usingConnection($suite->db, static function () use ($suite, $cases, $selected, &$passed, &$failed): void {
            $number = 0;
            foreach ($cases as $name => $case) {
                $number++;
                if ($selected !== [] && !in_array((string) $number, $selected, true)) {
                    continue;
                }
                try {
                    $suite->reset();
                    $case($suite);
                    $passed++;
                    echo "OK   {$name}\n";
                } catch (Throwable $error) {
                    $failed++;
                    echo "FAIL {$name}: {$error->getMessage()}\n";
                }
            }
        });
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, 'FAIL setup: ' . $error->getMessage() . PHP_EOL);
    } finally {
        $_SESSION = $savedSession;
        if ($savedReferer === null) {
            unset($_SERVER['HTTP_REFERER']);
        } else {
            $_SERVER['HTTP_REFERER'] = $savedReferer;
        }
        LibraryCalendar::reset();
        $suite?->close();
    }
    echo "{$label}: {$passed} passed, {$failed} failed\n";
    return $failed;
}

/** Open loans of $reader that count against the active-loan limit. */
function frplActive(SettingsReview25 $t, int $reader): int
{
    return (int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE utente_id={$reader} AND attivo=1 AND stato IN ('in_corso','in_ritardo','da_ritirare','prenotato')");
}

/** The competing session hands $reader a copy of $book and commits. */
function frplCompetingLoan(SettingsReview25 $t, array $book, int $reader): void
{
    $t->other->query("INSERT INTO prestiti (libro_id,copia_id,utente_id,data_prestito,data_scadenza,stato,origine,attivo)
        VALUES ({$book['id']},{$book['copies'][0]},{$reader},'{$t->today}','{$t->day(14)}','in_corso','diretto',1)");
    $t->other->query("UPDATE copie SET stato='prestato' WHERE id={$book['copies'][0]}");
}

/** @return array<string,mixed> */
function frplQuery(Psr\Http\Message\ResponseInterface $response): array
{
    $query = [];
    parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
    return $query;
}

function frplAsReader(int $reader): void
{
    $_SESSION = ['user' => ['id' => $reader, 'tipo_utente' => 'standard', 'stato' => 'attivo']];
    $_SERVER['HTTP_REFERER'] = '/';
}

/** @var array<string, Closure(SettingsReview25): void> $cases */
$cases = [];

$cases['1 desk loan: the limit counts the loan another desk recorded while this one waited'] = static function (SettingsReview25 $t): void {
    $t->saveLoans(['max_active_loans_per_user' => '1']);
    $mine = $t->book();
    $theirs = $t->book();
    $committed = false;
    // Also the lock order: were the desk's locking reads on this reader's loans
    // and reservations taken before the reader's row, they would hold up the
    // competitor here (and the two would deadlock).
    $t->db->beforeUserLock = static function () use ($t, $theirs, &$committed): void {
        frplCompetingLoan($t, $theirs, $t->reader);
        $committed = true;
    };
    $t->asAdmin();
    $response = (new PrestitiController())->store($t->request('/admin/loans/store', [
        'utente_id' => (string) $t->reader, 'libro_id' => (string) $mine['id'], 'copy_code' => '',
        'data_prestito' => $t->today, 'data_scadenza' => $t->day(14), 'consegna_immediata' => '1',
        'loan_submission_token' => OneTimeFormToken::issue('loan.create'),
    ]), new Response(), $t->db);
    SettingsReview25::check($committed, 'The competing loan must commit before the patron lock');
    SettingsReview25::eq(frplActive($t, $t->reader), 1, 'A limit of one loan leaves the reader with one loan');
    SettingsReview25::eq(frplQuery($response)['error'] ?? null, 'max_loans_reached', 'The desk is told why');
};

$cases['2 approval: the limit counts the loan approved for another title meanwhile'] = static function (SettingsReview25 $t): void {
    $t->saveLoans(['max_active_loans_per_user' => '1']);
    $mine = $t->book();
    $theirs = $t->book();
    $t->db->query("INSERT INTO prestiti (libro_id,utente_id,data_prestito,data_scadenza,stato,origine,attivo)
        VALUES ({$mine['id']},{$t->reader},'{$t->today}','{$t->day(14)}','pendente','richiesta',0)");
    $request = (int) $t->db->insert_id;
    $committed = false;
    $t->db->beforeUserLock = static function () use ($t, $theirs, &$committed): void {
        frplCompetingLoan($t, $theirs, $t->reader);
        $committed = true;
    };
    $t->asAdmin();
    $response = (new LoanApprovalController())->approveLoan($t->request('/admin/loans/approve', ['loan_id' => $request]), new Response(), $t->db);
    SettingsReview25::check($committed, 'The competing loan must commit before the patron lock');
    SettingsReview25::eq(frplActive($t, $t->reader), 1, 'A limit of one loan leaves the reader with one loan');
    SettingsReview25::eq($t->scalar("SELECT stato FROM prestiti WHERE id={$request}"), 'pendente', 'The request stays to be decided');
    SettingsReview25::eq($response->getStatusCode(), 409, 'The approval is refused: ' . (string) $response->getBody());
};

$cases['3 reader request: no request is stored once the limit is reached meanwhile'] = static function (SettingsReview25 $t): void {
    $t->saveLoans(['max_active_loans_per_user' => '1']);
    $mine = $t->book();
    $theirs = $t->book();
    $committed = false;
    $t->db->beforeUserLock = static function () use ($t, $theirs, &$committed): void {
        frplCompetingLoan($t, $theirs, $t->reader);
        $committed = true;
    };
    frplAsReader($t->reader);
    $response = (new UserActionsController())->loan($t->request('/user/loan', ['libro_id' => (string) $mine['id']]), new Response(), $t->db);
    SettingsReview25::check($committed, 'The competing loan must commit before the patron lock: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE libro_id={$mine['id']} AND utente_id={$t->reader}"), 0, 'No request is stored for a reader already at the limit');
    SettingsReview25::eq(frplQuery($response)['loan_error'] ?? null, 'max_loans_reached', 'The reader is told why');
};

$cases['4 reader reservation: the reservation limit counts the one queued meanwhile'] = static function (SettingsReview25 $t): void {
    $type = $t->type(14);
    $t->db->query("UPDATE tipologie_lettore SET max_prenotazioni=1 WHERE id={$type}");
    $reader = $t->patron('standard', $type);
    // Both titles are out, so a reservation is what the reader can ask for.
    $mine = $t->book();
    $t->loan($mine, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $theirs = $t->book();
    $t->loan($theirs, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $committed = false;
    $t->db->beforeUserLock = static function () use ($t, $theirs, $reader, &$committed): void {
        $t->other->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
            VALUES ({$theirs['id']},{$reader},'{$t->day(10)}','{$t->day(20)}','{$t->day(20)} 23:59:59','attiva',1)");
        $committed = true;
    };
    frplAsReader($reader);
    $response = (new UserActionsController())->reserve($t->request('/user/reserve', ['libro_id' => (string) $mine['id'], 'desired_date' => $t->day(10)]), new Response(), $t->db);
    SettingsReview25::check($committed, 'The competing reservation must commit before the patron lock: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE utente_id={$reader} AND stato='attiva'"), 1, 'A limit of one reservation leaves the reader with one');
    SettingsReview25::eq(frplQuery($response)['reserve_error'] ?? null, 'reservation_limit_reached', 'The reader is told why');
};

$cases['5 pickup: a reader suspended while the desk waited does not collect'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $loan = $t->loan($book, $t->day(14), ['start' => $t->today, 'status' => 'da_ritirare']);
    $suspended = false;
    $t->db->beforeUserLock = static function () use ($t, &$suspended): void {
        $t->other->query("UPDATE utenti SET stato='sospeso' WHERE id={$t->reader}");
        $suspended = true;
    };
    $t->asAdmin();
    $response = (new LoanApprovalController())->confirmPickup($t->request('/admin/loans/confirm-pickup', ['loan_id' => $loan]), new Response(), $t->db);
    SettingsReview25::check($suspended, 'The suspension must commit before the patron lock');
    SettingsReview25::eq($t->scalar("SELECT stato FROM prestiti WHERE id={$loan}"), 'da_ritirare', 'The copy is not handed to a suspended reader');
    SettingsReview25::eq($response->getStatusCode(), 403, 'The desk is told: ' . (string) $response->getBody());
};

$cases['6 extension: a reader suspended while the desk saved does not get more days'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $loan = $t->loan($book, $t->day(5), ['start' => $t->day(-2)]);
    $suspended = false;
    // update() takes no patron lock for the same borrower: the suspension
    // lands just before the eligibility check reads the account, after the
    // transaction's first plain read.
    $t->db->beforeEligibilityRead = static function () use ($t, &$suspended): void {
        $t->other->query("UPDATE utenti SET stato='sospeso' WHERE id={$t->reader}");
        $suspended = true;
    };
    $t->asAdmin();
    $response = (new PrestitiController())->update($t->request('/admin/loans/update/' . $loan, [
        'utente_id' => (string) $t->reader, 'libro_id' => (string) $book['id'],
        'data_prestito' => $t->day(-2), 'data_scadenza' => $t->day(9),
    ]), new Response(), $t->db, $loan);
    SettingsReview25::check($suspended, 'The suspension must commit during the save');
    SettingsReview25::eq($t->due($loan), $t->day(5), 'The due date is not extended for a suspended reader: ' . json_encode(frplQuery($response)));
};

$cases['7 desk reactivation: the reservation limit counts the one the reader queued meanwhile'] = static function (SettingsReview25 $t): void {
    $type = $t->type(14);
    $t->db->query("UPDATE tipologie_lettore SET max_prenotazioni=1 WHERE id={$type}");
    $reader = $t->patron('standard', $type);
    $mine = $t->book();
    $t->loan($mine, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $theirs = $t->book();
    $t->loan($theirs, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    // The reader's cancelled reservation on $mine, which the desk reactivates.
    $t->db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_prenotazione,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$mine['id']},{$reader},'{$t->today} 00:00:00','{$t->day(10)}','{$t->day(20)}','{$t->day(20)} 23:59:59','annullata',NULL)");
    $reservation = (int) $t->db->insert_id;
    // The reader's own reserve() on $theirs holds the reader's row until it
    // commits: here it releases it just before the desk asks for it.
    $committed = false;
    $hookError = '';
    $t->db->beforeUserLock = static function () use ($t, $theirs, $reader, &$committed, &$hookError): void {
        try {
            $t->other->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
                VALUES ({$theirs['id']},{$reader},'{$t->day(10)}','{$t->day(20)}','{$t->day(20)} 23:59:59','attiva',1)");
            $committed = true;
        } catch (Throwable $e) {
            $hookError = $e->getMessage();
        }
    };
    $t->asAdmin();
    $response = (new ReservationsAdminController())->update($t->request('/admin/reservations/update/' . $reservation, [
        'stato' => 'attiva', 'data_prenotazione' => $t->today,
        'data_inizio_richiesta' => $t->day(10), 'data_fine_richiesta' => $t->day(20),
    ]), new Response(), $t->db, $reservation);
    SettingsReview25::check($committed, 'The competing reservation must commit before the patron lock' . ($hookError !== '' ? " (it could not: {$hookError})" : ''));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE utente_id={$reader} AND stato='attiva'"), 1, 'A limit of one reservation leaves the reader with one');
    SettingsReview25::eq($t->scalar("SELECT stato FROM prenotazioni WHERE id={$reservation}"), 'annullata', 'The reservation is not reactivated');
    SettingsReview25::eq(frplQuery($response)['error'] ?? null, 'reservation_limit_reached', 'The desk is told why');
};

/** A pickup with a debt threshold of 1.00, the ledger moved by the other session while the desk waited. */
$frplPickupWithLedgerMove = static function (SettingsReview25 $t, string $before, string $meanwhile): Psr\Http\Message\ResponseInterface {
    $t->saveLoans(['debt_block_threshold' => '1.00', 'feature_automatic_fines' => '0']);
    if ($before !== '') {
        $t->db->query("INSERT INTO movimenti_lettore (utente_id,tipo,importo,descrizione) VALUES ({$t->reader},{$before})");
    }
    $book = $t->book();
    $loan = $t->loan($book, $t->day(14), ['start' => $t->today, 'status' => 'da_ritirare']);
    $moved = false;
    $t->db->beforeUserLock = static function () use ($t, $meanwhile, &$moved): void {
        $t->other->query("INSERT INTO movimenti_lettore (utente_id,tipo,importo,descrizione) VALUES ({$t->reader},{$meanwhile})");
        $moved = true;
    };
    $t->asAdmin();
    $response = (new LoanApprovalController())->confirmPickup($t->request('/admin/loans/confirm-pickup', ['loan_id' => $loan]), new Response(), $t->db);
    SettingsReview25::check($moved, 'The ledger movement must commit before the patron lock');
    return $response->withHeader('X-Loan-State', (string) $t->scalar("SELECT stato FROM prestiti WHERE id={$loan}"));
};

$cases['8 pickup: a charge over the debt threshold recorded while the desk waited blocks the hand-off'] = static function (SettingsReview25 $t) use ($frplPickupWithLedgerMove): void {
    $response = $frplPickupWithLedgerMove($t, '', "'addebito_manuale',5.00,'Review charge'");
    SettingsReview25::eq($response->getHeaderLine('X-Loan-State'), 'da_ritirare', 'The copy is not handed to a reader over the debt threshold');
    SettingsReview25::check(str_contains((string) $response->getBody(), json_encode(\App\Support\LoanEligibility::errorMessage('debt_block'), JSON_UNESCAPED_UNICODE)) || $response->getStatusCode() === 403,
        'The desk is told about the debt: ' . (string) $response->getBody());
};

$cases['9 pickup: a debt paid while the desk waited no longer blocks the hand-off'] = static function (SettingsReview25 $t) use ($frplPickupWithLedgerMove): void {
    $response = $frplPickupWithLedgerMove($t, "'addebito_manuale',5.00,'Review charge'", "'pagamento',-5.00,'Review payment'");
    SettingsReview25::eq($response->getHeaderLine('X-Loan-State'), 'in_corso', 'The copy is handed over once the debt is paid: ' . (string) $response->getBody());
};

$cases['10 pickup: a patron type changed while the desk waited applies its own debt threshold'] = static function (SettingsReview25 $t): void {
    // The balance is read on the latest committed state once the patron lock
    // is held; the threshold it is compared with must come from the patron
    // type as it is at that moment too, not from a read taken before the lock.
    $t->saveLoans(['debt_block_threshold' => '1.00', 'feature_automatic_fines' => '0']);
    $lenient = $t->type(14);
    $strict = $t->type(14);
    $t->db->query("UPDATE tipologie_lettore SET soglia_blocco_debito=100.00 WHERE id={$lenient}");
    $t->db->query("UPDATE tipologie_lettore SET soglia_blocco_debito=1.00 WHERE id={$strict}");
    $reader = $t->patron('standard', $lenient);
    $t->db->query("INSERT INTO movimenti_lettore (utente_id,tipo,importo,descrizione) VALUES ({$reader},'addebito_manuale',5.00,'Review charge')");
    $book = $t->book();
    $loan = $t->loan($book, $t->day(14), ['reader' => $reader, 'start' => $t->today, 'status' => 'da_ritirare']);
    $moved = false;
    $t->db->beforeUserLock = static function () use ($t, $reader, $strict, &$moved): void {
        $t->other->query("UPDATE utenti SET tipologia_id={$strict} WHERE id={$reader}");
        $moved = true;
    };
    $t->asAdmin();
    $response = (new LoanApprovalController())->confirmPickup($t->request('/admin/loans/confirm-pickup', ['loan_id' => $loan]), new Response(), $t->db);
    SettingsReview25::check($moved, 'The patron type change must commit before the patron lock');
    SettingsReview25::eq($t->scalar("SELECT stato FROM prestiti WHERE id={$loan}"), 'da_ritirare', 'A 5.00 debt over the new type\'s 1.00 threshold blocks the hand-off: ' . (string) $response->getBody());
};

/** An active reservation of the reader on $bookId, ten days from now. */
function frd11Reservation(SettingsReview25 $t, int $bookId): int
{
    $t->db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$bookId},{$t->reader},'{$t->day(10)}','{$t->day(20)}','{$t->day(20)} 23:59:59','attiva',1)");
    return (int) $t->db->insert_id;
}

$cases['11 lock order: at the reader lock, nothing yet makes the same reader\'s other reservation wait'] = static function (SettingsReview25 $t): void {
    require_once dirname(__DIR__) . '/storage/plugins/ncip-server/NcipServerPlugin.php';
    $ncip = static function (string $method, array $arguments) use ($t): void {
        $plugin = (new ReflectionClass(\App\Plugins\NcipServer\NcipServerPlugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($plugin, 'db'))->setValue($plugin, $t->db);
        (new ReflectionMethod($plugin, $method))->invokeArgs($plugin, $arguments);
    };
    $paths = [
        'desk loan' => static fn (array $b) => (new PrestitiController())->store($t->request('/admin/loans/store', [
            'utente_id' => (string) $t->reader, 'libro_id' => (string) $b['id'], 'copy_code' => '',
            'data_prestito' => $t->today, 'data_scadenza' => $t->day(14), 'consegna_immediata' => '1',
            'loan_submission_token' => OneTimeFormToken::issue('loan.create'),
        ]), new Response(), $t->db),
        'desk reservation' => static fn (array $b) => (new ReservationsAdminController())->store($t->request('/admin/reservations/store', [
            'utente_id' => (string) $t->reader, 'libro_id' => (string) $b['id'],
            'data_prenotazione' => $t->day(10), 'data_scadenza' => $t->day(20),
        ]), new Response(), $t->db),
        'reader request' => static function (array $b) use ($t): void {
            frplAsReader($t->reader);
            (new UserActionsController())->loan($t->request('/user/loan', ['libro_id' => (string) $b['id']]), new Response(), $t->db);
        },
        'reader reservation' => static function (array $b) use ($t): void {
            frplAsReader($t->reader);
            (new UserActionsController())->reserve($t->request('/user/reserve', ['libro_id' => (string) $b['id'], 'desired_date' => $t->day(10)]), new Response(), $t->db);
        },
        'book page request' => static function (array $b) use ($t): void {
            frplAsReader($t->reader);
            (new \App\Controllers\ReservationsController($t->db))->createReservation(
                $t->request('/api/libro/' . $b['id'] . '/reservation', ['start_date' => $t->day(1), 'end_date' => $t->day(10)]), new Response(), ['id' => $b['id']]);
        },
        'NCIP CheckOutItem' => static function (array $b) use ($t, $ncip): void {
            $due = $t->day(14);
            $why = null;
            $ncip('createLoanAtomic', [$b['id'], $t->reader, &$due, $t->operator, &$why]);
        },
        'NCIP RequestItem' => static function (array $b) use ($t, $ncip): void {
            $why = null;
            $ncip('createRequestItemNcip', [$b['id'], $t->reader, null, 'lock-order', &$why]);
        },
    ];
    $held = [];
    foreach ($paths as $name => $run) {
        $t->reset();
        $mine = $t->book();
        $theirs = $t->book();
        $reached = false;
        $t->db->beforeUserLock = static function () use ($t, $theirs, $name, &$reached, &$held): void {
            $reached = true;
            try {
                $t->other->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
                    VALUES ({$theirs['id']},{$t->reader},'{$t->day(10)}','{$t->day(20)}','{$t->day(20)} 23:59:59','attiva',1)");
            } catch (mysqli_sql_exception $e) {
                $held[] = $name . ' (' . $e->getCode() . ')';
            }
        };
        $run($mine);
        SettingsReview25::check($reached, $name . ' must reach the reader lock');
    }
    SettingsReview25::eq($held, [], 'Paths that hold the reader\'s reservations before the reader\'s row');

    // The other way round: the queue promotion holds one of the reader's
    // reservations and then asks for the reader's row. A loan or a request that
    // already holds that row must not wait for the reservation. The title has a
    // long history of other readers, so the reader index is the cheaper one.
    // (A path that stores a reservation still can: the double-reservation
    // trigger reads that index too.)
    unset($paths['desk reservation'], $paths['reader reservation']);
    $waited = [];
    $columns = '(libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)';
    foreach ($paths as $name => $run) {
        $t->reset();
        $mine = $t->book(null, 'libro', 2);
        $theirs = $t->book();
        $old = $t->day(-40);
        $t->db->query("INSERT INTO prenotazioni {$columns} VALUES "
            . implode(',', array_fill(0, 400, "({$mine['id']},{$t->secondReader},'{$old}','{$old}','{$old} 23:59:59','annullata',1)")));
        $reservation = frd11Reservation($t, $theirs['id']);
        $t->db->query('ANALYZE TABLE prenotazioni');
        $t->other->begin_transaction();
        $t->other->query("SELECT id FROM prenotazioni WHERE id={$reservation} FOR UPDATE");
        $run($mine);
        $t->other->rollback();
        if ((int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE libro_id={$mine['id']} AND utente_id={$t->reader}") !== 1) {
            $waited[] = $name;
        }
    }
    SettingsReview25::eq($waited, [], 'Paths that wait for another reservation of the same reader');

    // An edit asks for the reader's row before it holds the reservation.
    $edits = [
        'desk edit' => static function (int $reservation) use ($t): void {
            (new ReservationsAdminController())->update($t->request('/admin/reservations/update/' . $reservation, [
                'data_prenotazione' => $t->day(12), 'data_scadenza_prenotazione' => $t->day(22), 'stato' => 'attiva',
            ]), new Response(), $t->db, $reservation);
        },
        'reader reschedule' => static function (int $reservation) use ($t): void {
            frplAsReader($t->reader);
            (new UserActionsController())->changeReservationDate($t->request('/reservation/change-date', [
                'reservation_id' => (string) $reservation, 'desired_date' => $t->day(12),
            ]), new Response(), $t->db);
        },
    ];
    $held = [];
    foreach ($edits as $name => $edit) {
        $t->reset();
        $reservation = frd11Reservation($t, $t->book()['id']);
        $reached = false;
        $t->db->beforeUserLock = static function () use ($t, $reservation, $name, &$reached, &$held): void {
            $reached = true;
            try {
                $t->other->begin_transaction();
                $t->other->query("SELECT id FROM prenotazioni WHERE id={$reservation} FOR UPDATE");
            } catch (mysqli_sql_exception $e) {
                $held[] = $name;
            } finally {
                $t->other->rollback();
            }
        };
        $edit($reservation);
        SettingsReview25::check($reached, $name . ' must reach the reader lock');
        SettingsReview25::eq($t->scalar("SELECT data_inizio_richiesta FROM prenotazioni WHERE id={$reservation}"), $t->day(12), $name . ' still moves the reservation');
    }
    SettingsReview25::eq($held, [], 'Edits that hold the reservation before the reader\'s row');
};

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

exit(frplRun($cases, 'Patron limits on a stale snapshot', 'FRPL_CASE') === 0 ? 0 : 1);
