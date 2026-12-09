<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 2 (circulation): one case per correction, each
 * asserting what ends up stored or what the page answers.
 *
 *   A2  the expiry sweep renumbers the queue it sees after the book lock,
 *       so a reservation queued while it waited is renumbered too
 *   A3  a copy kept for consultation is never bound to a waiting hold when
 *       it comes back on the shelf, and the desk scanner does not call it
 *       available
 *   A5  a reader who may not borrow cannot move a reservation's date, and
 *       the page says why
 *   A6  a custom role sees no administrator's or Staff account's email in
 *       the loans list, its pending widget and the CSV export
 *   M1  making a consultation copy lendable serves the approved hold that
 *       has no copy before the waiting list
 *   M2  reactivating a reservation applies the patron type's reservation
 *       rules, as creating one does
 *   M3  a reader's reservation that a copy on the shelf can serve today
 *       becomes a loan request at once, as the desk's does
 *   M5  the desk offers "confirm pickup" while the calendar still allows
 *       it, and lists the loans out of titles archived meanwhile
 *   M8  the "copy unavailable" notification links to a page that exists
 *   M9  the reservation form explains every refusal the store answers, and
 *       the list confirms a creation
 *   B1  the late fine of a loan closed from the list names its operator
 *   B4  the overdue sweep locks its loans in id order: blocked on the
 *       newest loan by another session, it already holds the older ones,
 *       then finishes without a deadlock
 *   B5  the CSV export gives the usable return day and the title of an
 *       archived book
 *   R1  redirect back: a referer on this host and port is kept, `/\host`
 *       and another port are not
 *   R2  the header's reservation counter leaves out archived titles
 *
 * Fresh isolated schema (SettingsReview25 harness: real controllers, two
 * real MySQL sessions, production triggers).
 * Run: php tests/flows-review-circulation-d2.unit.php
 * Optional: FRD2_CASE=3,4 selects cases; FLOWS_SANDBOX=<database> reuses a
 * database that already holds the schema instead of creating one.
 */

use App\Controllers\CopyController;
use App\Controllers\LoanApprovalController;
use App\Controllers\PrestitiController;
use App\Controllers\ReservationManager;
use App\Controllers\ReservationsAdminController;
use App\Controllers\UserActionsController;
use App\Controllers\UserDashboardController;
use App\Models\LoanRepository;
use App\Support\LibraryCalendar;
use App\Support\LoanEligibility;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require __DIR__ . '/flows-review-patron-limit-stale-snapshot.unit.php';

function frd2Get(string $path, array $query = []): Psr\Http\Message\ServerRequestInterface
{
    return (new ServerRequestFactory())->createServerRequest('GET', $path)->withQueryParams($query);
}

/** A custom role that works the loan desk: a reader account holding loans.manage. */
function frd2AsDeskRole(int $account): void
{
    $_SESSION = ['user' => ['id' => $account, 'tipo_utente' => 'standard', 'stato' => 'attivo',
        'permissions' => ['backend.access', 'loans.manage'], 'role_name' => 'Desk']];
}

function frd2Reserve(SettingsReview25 $t, int $bookId, int $reader, string $from, string $end, int $position, string $state = 'attiva', ?mysqli $on = null): int
{
    $db = $on ?? $t->db;
    $db->query("INSERT INTO prenotazioni (libro_id,utente_id,data_inizio_richiesta,data_fine_richiesta,data_scadenza_prenotazione,stato,queue_position)
        VALUES ({$bookId},{$reader},'{$from}','{$end}','{$end} 23:59:59','{$state}',{$position})");
    return (int) $db->insert_id;
}

/** An approved hold of $reader on $bookId with no copy (or pinned to $copy). */
function frd2Hold(SettingsReview25 $t, int $bookId, int $reader, string $from, string $due, ?int $copy = null): int
{
    $t->db->query("INSERT INTO prestiti (libro_id,copia_id,utente_id,data_prestito,data_scadenza,stato,origine,attivo)
        VALUES ({$bookId}," . ($copy ?? 'NULL') . ",{$reader},'{$from}','{$due}','prenotato','prenotazione',1)");
    return (int) $t->db->insert_id;
}

function frd2Close(SettingsReview25 $t, string $day): void
{
    $t->db->query("INSERT INTO calendario_chiusure (data_inizio,data_fine,descrizione,ricorrente_annuale,sede_id,attiva)
        VALUES ('{$day}','{$day}','Flows review',0,NULL,1)");
    LibraryCalendar::reset();
}

function frd2Email(SettingsReview25 $t, int $account): string
{
    return (string) $t->scalar("SELECT email FROM utenti WHERE id={$account}");
}

/** @var array<string, Closure(SettingsReview25): void> $cases */
$cases = [];

$cases['A2 expiry sweep: a reservation queued while it waited for the book is renumbered'] = static function (SettingsReview25 $t): void {
    $book = $t->book(null, 'libro', 2);
    $third = $t->patron();
    frd2Reserve($t, $book['id'], $t->reader, $t->day(-6), $t->day(-3), 1);
    $second = frd2Reserve($t, $book['id'], $t->secondReader, $t->day(10), $t->day(15), 2);
    $late = 0;
    $t->db->beforeBookLock = static function () use ($t, $book, $third, &$late): void {
        $late = frd2Reserve($t, $book['id'], $third, $t->day(20), $t->day(25), 3, 'attiva', $t->other);
    };
    $cancelled = (new ReservationManager($t->db))->cancelExpiredReservations();
    SettingsReview25::eq($cancelled, 1, 'The reservation whose window is over expires');
    SettingsReview25::check($late > 0, 'The competing reservation must commit before the book lock');
    SettingsReview25::eq((int) $t->scalar("SELECT queue_position FROM prenotazioni WHERE id={$second}"), 1, 'The reader who was second is now first');
    SettingsReview25::eq((int) $t->scalar("SELECT queue_position FROM prenotazioni WHERE id={$late}"), 2, 'The reader who queued meanwhile is second, with no gap');
};

$cases['A3 a consultation copy back on the shelf is not bound to a waiting hold'] = static function (SettingsReview25 $t): void {
    $book = $t->book(null, 'libro', 2);
    [$lost, $reference] = $book['copies'];
    $hold = frd2Hold($t, $book['id'], $t->reader, $t->day(3), $t->day(10), $lost);
    $t->db->query("UPDATE copie SET stato='perso' WHERE id={$lost}");
    $t->db->query("UPDATE copie SET stato='manutenzione', solo_consultazione=1 WHERE id={$reference}");
    $t->asAdmin();
    $_SERVER['HTTP_REFERER'] = '/';
    (new CopyController())->updateCopy($t->request('/admin/copies/update/' . $reference, ['stato' => 'disponibile', 'note' => '']), new Response(), $t->db, $reference);
    SettingsReview25::eq($t->scalar("SELECT stato FROM copie WHERE id={$reference}"), 'disponibile', 'The copy is back on the shelf');
    $bound = $t->scalar("SELECT copia_id FROM prestiti WHERE id={$hold}");
    SettingsReview25::check($bound === null || (int) $bound !== $reference, 'A copy kept for consultation is never promised to a reader');
};

$cases['A3 the desk scanner does not call a consultation copy available'] = static function (SettingsReview25 $t): void {
    $book = $t->book(null, 'libro', 2);
    $t->db->query("UPDATE copie SET solo_consultazione=1 WHERE id={$book['copies'][1]}");
    $t->asAdmin();
    $answer = static fn (string $code): array => (array) json_decode((string) (new CopyController())
        ->byCode(frd2Get('/admin/copies/by-code', ['code' => $code]), new Response(), $t->db)->getBody(), true);
    SettingsReview25::eq($answer($book['codes'][0])['available'] ?? null, true, 'A lendable copy on the shelf is available');
    $reference = $answer($book['codes'][1]);
    SettingsReview25::eq($reference['found'] ?? null, true, 'The consultation copy is found');
    SettingsReview25::eq($reference['available'] ?? null, false, 'But it cannot be lent');
};

$cases['A5 a suspended reader cannot move a reservation, and the page says why'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $t->loan($book, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $reservation = frd2Reserve($t, $book['id'], $t->reader, $t->day(10), $t->day(20), 1);
    $t->db->query("UPDATE utenti SET stato='sospeso' WHERE id={$t->reader}");
    frplAsReader($t->reader);
    $response = (new UserActionsController())->changeReservationDate(
        $t->request('/reservation/change-date', ['reservation_id' => (string) $reservation, 'desired_date' => $t->day(12)]),
        new Response(),
        $t->db
    );
    SettingsReview25::eq($t->scalar("SELECT data_inizio_richiesta FROM prenotazioni WHERE id={$reservation}"), $t->day(10), 'The reservation keeps its dates');
    SettingsReview25::eq(frplQuery($response)['error'] ?? null, 'user_suspended', 'The redirect names the reason');
    SettingsReview25::eq(parse_url($response->getHeaderLine('Location'), PHP_URL_PATH), \App\Support\RouteTranslator::route('reservations'),
        'The redirect lands on the reader\'s reservations page');

    // The page the redirect lands on, opened with the redirect's own query,
    // explains it instead of a generic failure.
    $saved = $_GET;
    try {
        $_GET = frplQuery($response);
        $page = (string) (new UserDashboardController())->prenotazioni(frd2Get('/prenotazioni', $_GET), new Response(), $t->db)->getBody();
    } finally {
        $_GET = $saved;
    }
    SettingsReview25::check(str_contains($page, htmlspecialchars(LoanEligibility::errorMessage('user_suspended'), ENT_QUOTES, 'UTF-8'))
        || str_contains($page, LoanEligibility::errorMessage('user_suspended')), 'The reservations page shows the suspension message');
};

$cases['A6 a custom role sees no operator email in the loans list, its widget and the CSV'] = static function (SettingsReview25 $t): void {
    $staff = $t->patron('staff');
    $administrator = $t->patron('admin');
    $desk = $t->patron();
    $staffBook = $t->book();
    $adminBook = $t->book();
    $readerBook = $t->book();
    $t->loan($staffBook, $t->day(5), ['reader' => $staff, 'start' => $t->day(-2)]);
    $t->loan($adminBook, $t->day(5), ['reader' => $administrator, 'start' => $t->day(-2)]);
    $t->loan($readerBook, $t->day(5), ['reader' => $t->reader, 'start' => $t->day(-2)]);
    $asked = $t->book();
    $t->db->query("INSERT INTO prestiti (libro_id,utente_id,data_prestito,data_scadenza,stato,origine,attivo)
        VALUES ({$asked['id']},{$staff},'{$t->today}','{$t->day(14)}','pendente','richiesta',0)");
    $staffEmail = frd2Email($t, $staff);
    $adminEmail = frd2Email($t, $administrator);
    $readerEmail = frd2Email($t, $t->reader);
    SettingsReview25::check(count(array_unique([$staffEmail, $adminEmail, $readerEmail])) === 3, 'Three distinct addresses to tell apart');

    frd2AsDeskRole($desk);
    $rows = (new LoanRepository($t->db))->listRecent(100);
    $emails = array_column($rows, 'utente_email');
    SettingsReview25::check(!in_array($staffEmail, $emails, true), 'The list rows carry no Staff email');
    SettingsReview25::check(!in_array($adminEmail, $emails, true), 'The list rows carry no administrator email');
    SettingsReview25::check(in_array($readerEmail, $emails, true), 'A reader\'s email is still there');

    $csv = (string) (new PrestitiController())->exportCsv(frd2Get('/admin/loans/export-csv'), new Response(), $t->db)->getBody();
    SettingsReview25::check(!str_contains($csv, $staffEmail), 'The CSV carries no Staff email');
    SettingsReview25::check(!str_contains($csv, $adminEmail), 'The CSV carries no administrator email');
    SettingsReview25::check(str_contains($csv, $readerEmail), 'The CSV still carries the reader\'s email');

    $page = (string) (new PrestitiController())->index(frd2Get('/admin/loans'), new Response(), $t->db)->getBody();
    SettingsReview25::check(!str_contains($page, $staffEmail), 'The loans page (list and pending widget) carries no Staff email');
    SettingsReview25::check(!str_contains($page, $adminEmail), 'The loans page carries no administrator email');
    SettingsReview25::check(str_contains($page, $readerEmail), 'The loans page still shows the reader\'s email');

    // Administrators and Staff keep seeing every account.
    $t->asAdmin();
    $csv = (string) (new PrestitiController())->exportCsv(frd2Get('/admin/loans/export-csv'), new Response(), $t->db)->getBody();
    SettingsReview25::check(str_contains($csv, $staffEmail) && str_contains($csv, $adminEmail), 'An administrator still exports every email');
};

$cases['M1 a consultation copy made lendable serves the approved hold that has no copy'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $copy = $book['copies'][0];
    $t->db->query("UPDATE copie SET solo_consultazione=1 WHERE id={$copy}");
    $hold = frd2Hold($t, $book['id'], $t->reader, $t->day(3), $t->day(10));
    // A waiting reservation that could take the copy too, for another reader:
    // the approved hold is served first, the queue keeps waiting.
    $queued = frd2Reserve($t, $book['id'], $t->secondReader, $t->today, $t->day(14), 1);
    $t->asAdmin();
    $_SERVER['HTTP_REFERER'] = '/';
    (new CopyController())->toggleConsultation($t->request('/admin/copies/consultation/' . $copy, ['solo_consultazione' => '0']), new Response(), $t->db, $copy);
    SettingsReview25::eq((int) $t->scalar("SELECT solo_consultazione FROM copie WHERE id={$copy}"), 0, 'The copy is lendable');
    SettingsReview25::eq((int) $t->scalar("SELECT COALESCE(copia_id,0) FROM prestiti WHERE id={$hold}"), $copy, 'The approved hold gets the copy at once');
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE libro_id={$book['id']} AND utente_id={$t->secondReader}"), 0, 'The queued reader gets no loan of the only copy');
    SettingsReview25::eq($t->scalar("SELECT stato FROM prenotazioni WHERE id={$queued}"), 'attiva', 'The queued reader is still waiting');
};

$cases['M2 reactivating a reservation applies the patron type reservation limit'] = static function (SettingsReview25 $t): void {
    $type = $t->type(14);
    $t->db->query("UPDATE tipologie_lettore SET max_prenotazioni=1 WHERE id={$type}");
    $reader = $t->patron('standard', $type);
    $kept = $t->book();
    $t->loan($kept, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    frd2Reserve($t, $kept['id'], $reader, $t->day(10), $t->day(20), 1);
    $book = $t->book();
    $t->loan($book, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $cancelled = frd2Reserve($t, $book['id'], $reader, $t->day(10), $t->day(20), 1, 'annullata');
    $t->asAdmin();
    $post = static fn (array $extra) => (new ReservationsAdminController())->update($t->request('/admin/reservations/update/' . $cancelled, [
        'stato' => 'attiva', 'data_prenotazione' => $t->day(10), 'data_scadenza_prenotazione' => $t->day(20),
    ] + $extra), new Response(), $t->db, $cancelled);
    $response = $post([]);
    SettingsReview25::eq($t->scalar("SELECT stato FROM prenotazioni WHERE id={$cancelled}"), 'annullata', 'A reader at the reservation limit gets no second one');
    SettingsReview25::eq(frplQuery($response)['error'] ?? null, 'reservation_limit_reached', 'The desk is told why');
    // The explicit override the creation form offers works here too.
    $post(['force_limits' => '1']);
    SettingsReview25::eq($t->scalar("SELECT stato FROM prenotazioni WHERE id={$cancelled}"), 'attiva', 'The operator can still decide to ignore the limit');
};

$cases['M3 a reader reservation a shelf copy can serve today becomes a loan request at once'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    frplAsReader($t->reader);
    $response = (new UserActionsController())->reserve($t->request('/user/reserve', ['libro_id' => (string) $book['id']]), new Response(), $t->db);
    SettingsReview25::check(isset(frplQuery($response)['reserve_success']), 'The reservation is accepted: ' . json_encode(frplQuery($response)));
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prestiti WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='pendente' AND origine='prenotazione'"), 1,
        'The copy on the shelf is asked for at once, not at the next maintenance run');
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM prenotazioni WHERE libro_id={$book['id']} AND utente_id={$t->reader} AND stato='attiva'"), 0, 'Nothing is left waiting in the queue');
};

$cases['M5 the desk offers confirm pickup while the calendar allows it, and lists archived titles out on loan'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $loan = $t->loan($book, $t->day(10), ['start' => $t->day(-3), 'status' => 'da_ritirare']);
    $t->db->query("UPDATE prestiti SET pickup_deadline='{$t->day(-1)}' WHERE id={$loan}");
    // The library was closed on the last pickup day: it runs to the reopening.
    frd2Close($t, $t->day(-1));
    $archived = $t->book();
    $t->loan($archived, $t->day(5), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $archivedTitle = (string) $t->scalar("SELECT titolo FROM libri WHERE id={$archived['id']}");
    $t->db->query("UPDATE libri SET deleted_at=NOW() WHERE id={$archived['id']}");
    $t->asAdmin();
    $page = (string) (new LoanApprovalController())->pendingLoans($t->request('/admin/loans/pending'), new Response(), $t->db)->getBody();
    SettingsReview25::check(preg_match('/confirm-pickup-btn[^>]*data-loan-id="' . $loan . '"/', $page) === 1,
        'The pickup can still be confirmed on the reopening day');
    SettingsReview25::check(str_contains($page, htmlspecialchars($archivedTitle, ENT_QUOTES, 'UTF-8')), 'A loan out of an archived title is still on the desk');
};

$cases['M8 the copy-unavailable notification links to the loans page'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $copy = $book['copies'][0];
    frd2Hold($t, $book['id'], $t->reader, $t->day(3), $t->day(10), $copy);
    $t->db->query("UPDATE copie SET stato='prenotato' WHERE id={$copy}");
    $t->asAdmin();
    $_SERVER['HTTP_REFERER'] = '/';
    (new CopyController())->updateCopy($t->request('/admin/copies/update/' . $copy, ['stato' => 'perso', 'note' => '']), new Response(), $t->db, $copy);
    $link = $t->scalar("SELECT link FROM admin_notifications ORDER BY id DESC LIMIT 1");
    SettingsReview25::check($link !== null, 'The operators are notified that the hold lost its copy');
    SettingsReview25::eq($link, '/admin/loans', 'The link opens the loans page');
};

$cases['M9 the reservation form explains every refusal and the list confirms a creation'] = static function (SettingsReview25 $t): void {
    $t->asAdmin();
    $saved = $_GET;
    try {
        $form = static function (string $error) use ($t): string {
            $_GET = ['error' => $error];
            return (string) (new ReservationsAdminController())->createForm(frd2Get('/admin/reservations/create', $_GET), new Response(), $t->db)->getBody();
        };
        $plain = substr_count($form(''), 'role="alert"');
        $reasons = [
            'duplicate' => __('Questo utente ha già un prestito o una prenotazione attiva per questo libro.'),
            'invalid_date' => __('Formato data non valido'),
            'book_not_found' => __('Libro non trovato.'),
        ];
        foreach ($reasons as $error => $reason) {
            $page = $form($error);
            SettingsReview25::check(substr_count($page, 'role="alert"') === $plain + 1, "The form shows an alert for error={$error}");
            SettingsReview25::check(str_contains($page, $reason) || str_contains($page, htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')), "… naming the reason for error={$error}");
            foreach ($reasons as $otherError => $otherReason) {
                if ($otherError !== $error) {
                    SettingsReview25::check(!str_contains($page, $otherReason), "… and not the reason of error={$otherError}");
                }
            }
        }
        $list = static function (array $query) use ($t): string {
            $_GET = $query;
            return (string) (new ReservationsAdminController())->index(frd2Get('/admin/reservations', $query), new Response(), $t->db)->getBody();
        };
        SettingsReview25::check(substr_count($list(['created' => '1']), 'role="alert"') === substr_count($list([]), 'role="alert"') + 1,
            'The list confirms the reservation just created');
    } finally {
        $_GET = $saved;
    }
};

$cases['B1 the late fine of a loan closed from the list names its operator'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $loan = $t->loan($book, $t->day(-5), ['start' => $t->day(-20)]);
    $t->asAdmin();
    (new PrestitiController())->close($t->request('/prestiti/close/' . $loan), new Response(), $t->db, $loan);
    SettingsReview25::eq($t->scalar("SELECT stato FROM prestiti WHERE id={$loan}"), 'restituito', 'The loan is closed');
    SettingsReview25::eq((int) $t->scalar("SELECT COUNT(*) FROM movimenti_lettore WHERE prestito_id={$loan}"), 1, 'Five days late at 0.50 a day: one fine');
    SettingsReview25::eq((int) $t->scalar("SELECT COALESCE(creato_da,0) FROM movimenti_lettore WHERE prestito_id={$loan}"), $t->operator, 'The fine names the operator who closed the loan');
};

$cases['B4 the overdue sweep locks its loans in id order'] = static function (SettingsReview25 $t): void {
    // Two sessions, the second a real process running the real sweep. The
    // first holds the newest overdue loan; the sweep, run meanwhile, must
    // wait on it already holding every older one (it takes them in id
    // order, as every other run does, so two overlapping runs queue instead
    // of deadlocking), and once the first session lets go it must finish
    // and mark every loan late, none skipped.
    $loans = [];
    for ($i = 0; $i < 3; $i++) {
        $loans[] = $t->loan($t->book(), $t->day(-5), ['start' => $t->day(-20)]);
    }
    sort($loans);
    [$oldest, $middle, $newest] = $loans;
    $t->other->begin_transaction();
    $t->other->query("SELECT id FROM prestiti WHERE id = {$newest} FOR UPDATE");

    $env = Dotenv\Dotenv::parse((string) @file_get_contents(dirname(__DIR__) . '/.env'));
    $c = [
        'host' => getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? 'localhost'),
        'user' => getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''),
        'pass' => getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ''),
        'port' => (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)),
        'socket' => (string) (getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '')),
        'name' => $t->sandbox,
    ];
    $sweep = <<<'PHP'
        [$root, $c] = json_decode($argv[1], true);
        require $root . '/vendor/autoload.php';
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new mysqli($c['host'], $c['user'], $c['pass'], $c['name'], $c['port'], $c['socket'] !== '' ? $c['socket'] : null);
        $db->set_charset('utf8mb4');
        $db->query("SET time_zone = '+00:00'");
        $db->query('SET SESSION innodb_lock_wait_timeout = 15');
        echo "ready\n";
        try {
            $n = \App\Support\ConfigStore::usingConnection($db, static fn () => (new \App\Support\MaintenanceService($db))->updateOverdueLoans());
            echo "done {$n}\n";
        } catch (\Throwable $e) {
            echo 'error ' . $e->getCode() . ' ' . $e->getMessage() . "\n";
            exit(1);
        }
        PHP;
    $pipes = [];
    $child = proc_open([PHP_BINARY, '-r', $sweep, '--', json_encode([dirname(__DIR__), $c])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    SettingsReview25::check(is_resource($child), 'The second sweep starts');
    $output = '';
    try {
        SettingsReview25::eq(trim((string) fgets($pipes[1])), 'ready', 'The second sweep is connected');
        // Probe without waiting: while the sweep is blocked on the newest
        // loan, the older ones must already be its own.
        $heldByChild = static function (int $id) use ($t): bool {
            try {
                $t->admin->query("SELECT id FROM `{$t->sandbox}`.prestiti WHERE id = {$id} FOR UPDATE NOWAIT");
                return false;
            } catch (mysqli_sql_exception $e) {
                // MySQL answers a NOWAIT conflict with 3572; MariaDB with
                // 1205 (lock wait timeout), the same code a real wait gives.
                if (!in_array($e->getCode(), [3572, 1205], true)) {
                    throw $e;
                }
                return true;
            }
        };
        $held = false;
        for ($i = 0; $i < 80 && !$held; $i++) {
            usleep(100000);
            $held = $heldByChild($oldest) && $heldByChild($middle);
        }
        SettingsReview25::check($held, 'Waiting on the newest loan, the sweep already holds the older ones (id order)');
    } finally {
        $t->other->rollback();
        if (is_resource($child)) {
            // The child is meant to exit now that the lock is released.
            $output = trim((string) stream_get_contents($pipes[1])) . ' ' . trim((string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($child);
        }
    }
    SettingsReview25::eq(trim($output), 'done 3', 'The sweep finishes once the lock is released, with no deadlock');
    foreach ($loans as $loan) {
        SettingsReview25::eq($t->scalar("SELECT stato FROM prestiti WHERE id={$loan}"), 'in_ritardo', "Loan {$loan} is marked late");
    }
};

$cases['B5 the CSV gives the usable return day and the title of an archived book'] = static function (SettingsReview25 $t): void {
    $book = $t->book();
    $t->loan($book, $t->day(3), ['start' => $t->day(-2)]);
    frd2Close($t, $t->day(3));
    $archived = $t->book();
    $t->loan($archived, $t->day(40), ['reader' => $t->secondReader, 'start' => $t->day(-2)]);
    $archivedTitle = (string) $t->scalar("SELECT titolo FROM libri WHERE id={$archived['id']}");
    $t->db->query("UPDATE libri SET deleted_at=NOW() WHERE id={$archived['id']}");
    $t->asAdmin();
    $csv = (string) (new PrestitiController())->exportCsv(frd2Get('/admin/loans/export-csv'), new Response(), $t->db)->getBody();
    $asShown = static fn (string $ymd): string => (new DateTimeImmutable($ymd))->format('d/m/Y');
    SettingsReview25::check(str_contains($csv, $asShown($t->day(4))), 'The due date is the day the library reopens, as the loans list shows it');
    SettingsReview25::check(!str_contains($csv, $asShown($t->day(3))), 'Not the closed day');
    SettingsReview25::check(str_contains($csv, $archivedTitle), 'A loan of an archived book keeps its title');
};

$cases['R1 redirect back keeps a referer on this host and port only'] = static function (SettingsReview25 $t): void {
    $savedHost = $_SERVER['HTTP_HOST'] ?? null;
    try {
        $_SERVER['HTTP_HOST'] = 'library.test:8193';
        $back = static function (string $referer) use ($t): string {
            frplAsReader($t->reader);
            $_SERVER['HTTP_REFERER'] = $referer;
            // An invalid book id is answered by the redirect alone.
            return (new UserActionsController())->loan($t->request('/user/loan', ['libro_id' => '0']), new Response(), $t->db)->getHeaderLine('Location');
        };
        SettingsReview25::eq($back('http://library.test:8193/libro/7'), 'http://library.test:8193/libro/7?loan_error=invalid', 'The page the reader came from, on this host and port');
        SettingsReview25::eq($back('/libro/7'), '/libro/7?loan_error=invalid', 'A local path');
        SettingsReview25::eq($back('/\\evil.example/x'), '/?loan_error=invalid', 'A backslash after the slash is another host to a browser');
        SettingsReview25::eq($back('http://library.test:9999/libro/7'), '/?loan_error=invalid', 'Another port is another origin');
        SettingsReview25::eq($back('http://evil.example/libro/7'), '/?loan_error=invalid', 'Another host');
        SettingsReview25::eq($back('javascript://library.test:8193/%0aalert(1)'), '/?loan_error=invalid', 'Only http and https');
    } finally {
        if ($savedHost === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $savedHost;
        }
    }
};

$cases['R2 the reservation counter leaves out archived titles'] = static function (SettingsReview25 $t): void {
    $live = $t->book();
    $archived = $t->book();
    frd2Reserve($t, $live['id'], $t->reader, $t->day(10), $t->day(20), 1);
    frd2Reserve($t, $archived['id'], $t->reader, $t->day(10), $t->day(20), 1);
    $t->db->query("UPDATE libri SET deleted_at=NOW() WHERE id={$archived['id']}");
    frplAsReader($t->reader);
    $body = json_decode((string) (new UserActionsController())->reservationsCount(frd2Get('/api/user/reservations/count'), new Response(), $t->db)->getBody(), true);
    SettingsReview25::eq($body['count'] ?? null, 1, 'Only the reservation of the title still in the catalogue counts');
};

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}
exit(frplRun($cases, 'Flows review, circulation', 'FRD2_CASE') === 0 ? 0 : 1);
