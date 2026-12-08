<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Exception;
use DateTime;
use DateInterval;
use App\Support\NotificationService;

class ReservationsController
{
    /**
     * How many days, today included, a reader's request may start in: the
     * horizon the request calendars are given (getBookAvailabilityData()'s
     * $days on the book page, the availability API and the Mobile API) and
     * the one the write paths enforce through requestStartUntil(), so a start
     * date posted by hand cannot go further than the last day a picker offers.
     */
    public const REQUEST_START_HORIZON_DAYS = 180;

    private $db;

    /**
     * The last day a reader's request may start on, in the application
     * timezone: the `start_until` getBookAvailabilityData() reports for
     * REQUEST_START_HORIZON_DAYS days from today.
     */
    public static function requestStartUntil(?string $today = null): string
    {
        return \App\Support\LibraryCalendar::shift(
            $today ?? \App\Support\DateHelper::today(),
            self::REQUEST_START_HORIZON_DAYS - 1
        );
    }

    public function __construct(?mysqli $db = null)
    {
        // Accept DB connection from dependency injection (preferred)
        if ($db !== null) {
            $this->db = $db;
            return;
        }

        // Fallback: create own connection if not provided (legacy compatibility)
        $settings = require __DIR__ . '/../../config/settings.php';
        $cfg = $settings['db'];

        $socket = $cfg['socket'] ?? null;
        $this->db = new mysqli(
            $cfg['hostname'],
            $cfg['username'],
            $cfg['password'],
            $cfg['database'],
            $cfg['port'],
            $socket
        );
        if ($this->db->connect_error) {
            throw new Exception("Connection failed: " . $this->db->connect_error);
        }
        $this->db->set_charset($cfg['charset']);
        \App\Support\DateHelper::synchronizeDatabaseSession($this->db);
    }

    // Rimosso getBookAvailability(): non era instradato da nessuna rotta e il
    // suo payload esponeva gli utente_id dei prenotanti (le rotte reali passano
    // da getBookAvailabilityData(), che filtra i campi sensibili).

    private function calculateAvailability(array $currentLoans, array $reservationIntervals, int $totalCopies, ?string $startDate, int $days, bool $hasActiveReservation, array $closedDates, string $startUntil)
    {
        // Default start = "today" in the APP timezone (DateHelper), not the PHP
        // process TZ (usually UTC): a bare `new DateTime()` made the mobile
        // calendar (the only null-start caller) begin on "yesterday" between
        // midnight and 2am Rome time, diverging from every web surface.
        $start = new DateTime($startDate ?: \App\Support\DateHelper::today());
        $start->setTime(0, 0, 0);
        $today = \App\Support\DateHelper::today();

        // Normalize intervals (#157, model A-refined):
        // approved loans (prenotato, da_ritirare, in_corso, in_ritardo) hold a
        // copy, and so does a reservation-conversion 'pendente' that already
        // carries a copia_id. A bare 'pendente' request with no copy assigned
        // does NOT block a slot.
        $loanIntervals = [];
        foreach ($currentLoans as $loan) {
            $overdueOpenEnded = false;
            $startDateLoan = $loan['data_prestito'] ?? null;
            $loanStatus = $loan['stato'] ?? '';

            if (!$startDateLoan) {
                continue;
            }

            // A 'pendente' loan blocks a slot only when it already holds a copy.
            if ($loanStatus === 'pendente' && empty($loan['copia_id'])) {
                continue;
            }

            // For approved states, use the actual loan period
            // 'prenotato': future loan - block from data_prestito to data_scadenza
            // 'da_ritirare': ready for pickup - block until data_scadenza (copy is committed)
            // 'in_corso'/'in_ritardo': active loan - block until data_scadenza or data_restituzione
            if ($loanStatus === 'da_ritirare') {
                // Block the full loan period: the copy is committed to this user
                // even though they haven't picked it up yet
                $endDateLoan = $loan['data_scadenza'] !== null
                    ? $this->holdingEnd($loan)
                    : (new DateTime($startDateLoan))->add(new DateInterval('P7D'))->format('Y-m-d');
            } elseif (
                empty($loan['data_restituzione'])
                && (
                    $loanStatus === 'in_ritardo'
                    || ($loanStatus === 'in_corso'
                        && !empty($loan['data_scadenza'])
                        && \App\Support\LibraryCalendar::isPastDue(
                            $this->db, (string) $loan['data_scadenza'], $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null, $today
                        ))
                )
            ) {
                // Overdue and not yet returned: the copy is physically still out and its
                // original data_scadenza is in the PAST — using it would free the copy on
                // the availability calendar and let a new request slip in (double-booking).
                // Keep it blocked open-ended until it is actually returned.
                $endDateLoan = '9999-12-31';
                $overdueOpenEnded = true;
            } else {
                // For other states: data_restituzione > data_scadenza > null
                $endDateLoan = $loan['data_restituzione']
                    ?? ($loanStatus !== 'pendente' && !empty($loan['data_scadenza']) ? $this->holdingEnd($loan) : ($loan['data_scadenza'] ?? null));
            }

            // Fallback: if still no end date, use start date (single day block)
            if (!$endDateLoan || $endDateLoan < $startDateLoan) {
                $endDateLoan = $startDateLoan;
            }

            // Third element: the end that counts for a place in the queue. An
            // overdue copy blocks the queue through today, even though it
            // blocks the physical copy until it actually comes back.
            $loanIntervals[] = [$startDateLoan, $endDateLoan, $overdueOpenEnded ? $today : $endDateLoan];
        }

        $closedDays = array_fill_keys($closedDates, true);

        $unavailableDates = [];
        $daysData = [];
        $earliestAvailable = null;
        $earliestQueue = null;

        for ($i = 0; $i < $days; $i++) {
            $current = clone $start;
            if ($i > 0) {
                $current->add(new DateInterval("P{$i}D"));
            }
            $d = $current->format('Y-m-d');

            $loaned = 0;
            $loanedForQueue = 0;
            foreach ($loanIntervals as [$s, $e, $queueEnd]) {
                if ($s <= $d && $d <= $e) {
                    $loaned++;
                }
                if ($s <= $d && $d <= $queueEnd) {
                    $loanedForQueue++;
                }
            }

            $reserved = 0;
            foreach ($reservationIntervals as [$s, $e]) {
                if ($s <= $d && $d <= $e) {
                    $reserved++;
                }
            }

            $available = max(0, $totalCopies - $loaned - $reserved);
            $state = 'free';
            if ($available <= 0) {
                $unavailableDates[] = $d;
            }
            if ($available <= 0 && $d > $today && $totalCopies - $loanedForQueue - $reserved > 0) {
                // No copy for a loan (an overdue reader still has it), but a
                // place in the queue from this day: the reader can choose it.
                $state = 'waitlist';
                if ($earliestQueue === null && $d <= $startUntil && !isset($closedDays[$d])) {
                    $earliestQueue = $d;
                }
            } elseif ($available <= 0) {
                $state = $loaned > 0 ? 'borrowed' : 'reserved';
            } elseif ($earliestAvailable === null && $d <= $startUntil && !isset($closedDays[$d])) {
                $earliestAvailable = $d;
            }

            $daysData[] = [
                'date' => $d,
                'available' => $available,
                'loaned' => $loaned,
                'reserved' => $reserved,
                'state' => $state,
            ];
        }

        return [
            'total_copies' => $totalCopies,
            'unavailable_dates' => array_values(array_unique($unavailableDates)),
            'earliest_available' => $earliestAvailable,
            // First day a place in the queue can start when no copy is free
            // for a loan (state 'waitlist'); null otherwise.
            'earliest_queue' => $earliestQueue,
            'days' => $daysData,
            'by_date' => array_column($daysData, null, 'date'),
            'has_active_reservation' => $hasActiveReservation,
        ];
    }

    /**
     * Handle the unified loan/reservation calendar submission.
     *
     * If at least one physical copy is in the library and can serve the requested
     * window without depending on a preceding return, create the normal loan
     * request (`prestiti.pendente`) and optionally auto-approve it. The automatic
     * path pins that exact safe copy before releasing the book lock; manual requests
     * remain copy-less until staff approval. If the title
     * has physical copies but every copy is currently out or already committed,
     * create a real period-bearing waitlist reservation
     * (`prenotazioni.attiva`) instead (#384). A contractual due date is not proof
     * that an out copy will actually be back, so such a request must not bypass
     * the reservation queue merely because its future dates are disjoint.
     *
     * Legacy aggregate-only books intentionally keep the pending-loan fallback:
     * without a `copie` row the reservation promotion pipeline can never bind a
     * physical copy.
     */
    public function createReservation($request, $response, $args)
    {
        $bookId = (int) $args['id'];

        // Try to get JSON data properly
        $contentType = $request->getHeaderLine('Content-Type');
        if (strpos($contentType, 'application/json') !== false) {
            $rawBody = $request->getBody()->getContents();
            $data = json_decode($rawBody, true) ?: [];
        } else {
            $data = $request->getParsedBody() ?: [];
        }

        // CSRF validated by CsrfMiddleware

        // Validate user session. Canonical session key is $_SESSION['user']['id'];
        // the legacy $_SESSION['user_id'] fallback is not set anywhere and only
        // risked cross-controller auth inconsistency, so it is dropped.
        $sessionUser = $_SESSION['user'] ?? null;
        $sessionUserId = $sessionUser['id'] ?? null;

        if ($sessionUserId === null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('Accesso non autorizzato')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $userId = (int) $sessionUserId;

        // User eligibility gate (M7): stato/tessera are only verified at login,
        // so a user suspended by the admin (or whose card expired) mid-session
        // could otherwise keep submitting loan requests.
        $eligibilityError = \App\Support\LoanEligibility::checkUser($this->db, $userId);
        if ($eligibilityError !== null) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => \App\Support\LoanEligibility::errorMessage($eligibilityError)]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $startDate = $data['start_date'] ?? null;
        $endDate = $data['end_date'] ?? null;

        if (!$startDate) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('Data inizio richiesta mancante')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Date validation BEFORE any computation (H2). Without these guards the
        // route accepted past start dates (approved loans born already expired),
        // inverted ranges (a row with data_scadenza < data_prestito) and unbounded durations (a
        // far end_date makes calculateAvailability iterate per-day for millions
        // of days: memory-exhaustion DoS on an authenticated request).
        $isValidDate = static function ($value): bool {
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return false;
            }
            $parsed = DateTime::createFromFormat('Y-m-d', $value);
            return $parsed !== false && $parsed->format('Y-m-d') === $value;
        };

        if (!$isValidDate($startDate) || ($endDate && !$isValidDate($endDate))) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => 'invalid_date', 'message' => __('Formato data non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        if ($startDate < \App\Support\DateHelper::today()) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => 'past_date', 'message' => __('La data di inizio non può essere nel passato')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // The request calendar offers start days up to requestStartUntil():
        // a later start posted by hand is refused like any other date the
        // picker cannot produce, before anything is computed from it.
        $startUntil = self::requestStartUntil();
        if ($startDate > $startUntil) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => 'invalid_date', 'message' => __('Data richiesta non valida.')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // A start day the library is closed moves to the next open day, as the
        // request calendar proposes it (a crafted request cannot start on a
        // closure); identical without closures.
        $startDate = \App\Support\LibraryCalendar::requestStartDay($this->db, $startDate, $bookId);

        // A closed day at the end of the horizon must not carry the start past
        // it either: the picker offers no such day.
        if ($startDate > $startUntil) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => 'invalid_date', 'message' => __('Data richiesta non valida.')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        if ($endDate && $endDate < $startDate) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => 'invalid_range', 'message' => __('La data di fine non può precedere la data di inizio')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Configurable duration cap (anti-DoS): applies both to an explicit
        // end_date and to the default end computed from loan_duration_days.
        $circulation = new \App\Services\CirculationPolicy($this->db);
        $requestPolicy = $circulation->forLoan($userId, (int) $bookId);
        $maxDurationDays = $requestPolicy->maxRequestDays;

        // If no end date specified, set it using the configured loan duration (fallback: 30 days)
        if (!$endDate) {
            $endDate = \App\Services\CirculationPolicy::dueDateFor((string) $startDate, $requestPolicy->requestDurationDays());
        }

        // The longest loan ends on the maximum day, moved forward like every
        // due date when it falls on a closed day (closed days are not loan
        // days); without closures this is start + maximum, as before.
        if ($endDate > \App\Support\LibraryCalendar::requestDueDate($this->db, (string) $startDate, $maxDurationDays, (int) $bookId)) {
            $response->getBody()->write(json_encode(['success' => false, 'error' => 'max_duration_exceeded', 'message' => __('Il periodo richiesto supera la durata massima consentita di %d giorni', $maxDurationDays)]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        // Closures calendar: a return date on a closed day moves to the next
        // open day (after the duration cap: closed days are not loan days).
        $endDate = \App\Support\LibraryCalendar::requestDueDate($this->db, (string) $endDate, 0, (int) $bookId);

        // Availability decision routes through CapacityService — the single
        // capacity authority — so this web loan-request gate matches the mobile
        // gate exactly (same COALESCE occupancy semantics). excludeUserId mirrors
        // the previous hand-rolled behaviour of not letting the user's own
        // commitments block them.
        $capacity = new \App\Services\CapacityService($this->db);
        $forQueue = $capacity->hasPhysicalCopies($bookId);

        // A copy out with an overdue reader blocks loans for ever, but not a
        // place in the queue from tomorrow: LoanRequestGate then queues it,
        // since no copy is in the library for the window.
        if (!$capacity->hasFreeCapacity($bookId, $startDate, $endDate, excludeUserId: $userId, forQueue: $forQueue)) {
            $conflictDates = $capacity->unavailableDatesInRange($bookId, $startDate, $endDate, $userId, forQueue: $forQueue);
            $response->getBody()->write(json_encode($this->capacityConflictPayload($startDate, $conflictDates, (int) $bookId)));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Start transaction for concurrency control
        $this->db->begin_transaction();

        try {
            // Lock book row for update to prevent race conditions
            $stmt = $this->db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $stmt->bind_param('i', $bookId);
            $stmt->execute();
            $result = $stmt->get_result();
            if (!$result->fetch_assoc()) {
                $this->db->rollback();
                $response->getBody()->write(json_encode(['success' => false, 'message' => __('Libro non trovato')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }
            $stmt->close();

            // Canonical lock order: book -> reader -> duplicate checks
            // (why: see PrestitiController::store()).
            $userLockStmt = $this->db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
            $userLockStmt->bind_param('i', $userId);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();

            // Check for existing active loan from this user for this book:
            // predicato unico in LoanMultiplicityPolicy (dedup dei 3 entry-point,
            // dentro la transazione dopo il lock per evitare il TOCTOU).
            // operationWillBindCopy=false — la richiesta non vincola una copia,
            // quindi vale la regola storica per-titolo con policy ON e OFF.
            if ((new \App\Support\LoanMultiplicityPolicy($this->db))->hasBlockingLoan($bookId, $userId, false)) {
                $this->db->rollback();
                $response->getBody()->write(json_encode(['success' => false, 'message' => __('Hai già un prestito attivo o in attesa per questo libro')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $dupReservationStmt = $this->db->prepare("
                SELECT id
                FROM prenotazioni
                WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva'
                LIMIT 1
                FOR UPDATE
            ");
            $dupReservationStmt->bind_param('ii', $bookId, $userId);
            $dupReservationStmt->execute();
            if ($dupReservationStmt->get_result()->fetch_assoc()) {
                $dupReservationStmt->close();
                $this->db->rollback();
                $response->getBody()->write(json_encode(['success' => false, 'message' => __('Hai già una prenotazione attiva per questo libro')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $dupReservationStmt->close();

            // The pre-transaction eligibility check is only a fast fail: re-check
            // the patron, whose row is locked above, before creating the durable
            // request, so a concurrent suspension/card expiry cannot slip through.
            $eligibilityError = \App\Support\LoanEligibility::checkUser($this->db, $userId, true);
            if ($eligibilityError !== null) {
                $this->db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => \App\Support\LoanEligibility::errorMessage($eligibilityError),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }

            // Re-check availability after acquiring the canonical book lock.
            // The pre-lock check is only a fast fail; this one closes the race
            // with returns, approvals, cancellations and other reservations.
            $capacity = new \App\Services\CapacityService($this->db, lockingReads: true);
            $forQueue = $capacity->hasPhysicalCopies($bookId);
            if (!$capacity->hasFreeCapacity($bookId, $startDate, $endDate, excludeUserId: $userId, forQueue: $forQueue)) {
                $postLockConflicts = $capacity->unavailableDatesInRange($bookId, $startDate, $endDate, $userId, forQueue: $forQueue);
                $this->db->rollback();
                $response->getBody()->write(json_encode($this->capacityConflictPayload($startDate, $postLockConflicts, (int) $bookId)));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // #384: the public button is deliberately unified (loan when a copy
            // is in hand, reservation otherwise). The reservation-vs-loan
            // decision lives in the shared LoanRequestGate so THIS endpoint and
            // POST /user/loan (UserActionsController::loan) can never diverge:
            // with physical rows but no in-library copy that can serve the
            // window without a preceding return, the gate occupies the period
            // through the real FIFO waitlist instead of letting a bare,
            // capacity-free pending loan be created. The gate runs inside THIS
            // transaction (inCallerTransaction: true) under the canonical book
            // lock taken above.
            // Circulation rules of the patron type, under the user lock:
            // consultation-only material is neither lent nor queued, and the
            // reservation limit counts queue reservations plus requests
            // awaiting approval (CirculationPolicy).
            $policyError = !$requestPolicy->loanable
                ? 'not_loanable'
                : $circulation->reservationLimitError($requestPolicy->user, $userId, queue: false);
            if ($policyError !== null) {
                $this->db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => $policyError,
                    'message' => \App\Support\LoanEligibility::errorMessage($policyError),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
            }

            $routing = (new \App\Services\LoanRequestGate($this->db))
                ->route($bookId, $userId, $startDate, $endDate, inCallerTransaction: true);
            $assignableCopyId = $routing->assignableCopyId;

            if ($routing->isReservation()) {
                // The gate queued the request: refused for a patron type
                // without reservations (the row is rolled back with the rest).
                if (!$requestPolicy->user->reservationsEnabled) {
                    $this->db->rollback();
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => 'reservations_disabled',
                        'message' => \App\Support\LoanEligibility::errorMessage('reservations_disabled'),
                    ]));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
                }
                $reservationId = (int) $routing->reservationId;
                $this->db->commit();

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => __('Prenotazione effettuata con successo'),
                    'reservation_id' => $reservationId,
                    'auto_approved' => false,
                    'status' => 'reserved',
                    'loan_state' => null,
                    // The stored window (closed days already skipped).
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            }

            // Enforce max active loans per user (admin setting; 0 = no limit).
            // A real waitlist reservation is intentionally handled above: like
            // UserActionsController::reserve(), it does not consume an active-
            // loan slot until promotion.
            $limitError = $circulation->loanLimitError($requestPolicy, $userId);
            if ($limitError !== null) {
                $this->db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => $limitError,
                    'message' => $limitError === 'max_loans_reached'
                        ? __('Hai raggiunto il numero massimo di prestiti attivi consentiti')
                        : \App\Support\LoanEligibility::errorMessage($limitError),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
            }

            // Read the setting while the canonical book lock is still held. With
            // automatic approval enabled, persist the exact safe copia_id in the
            // pending row: copy-bound pending rows occupy canonical capacity, so a
            // second request cannot slip through after this transaction commits and
            // before approveLoan() reacquires the lock. Manual requests intentionally
            // remain copy-less and keep their existing review-queue semantics.
            $autoApproveEnabled = false;
            try {
                $autoApproveEnabled = (new \App\Models\SettingsRepository($this->db))->autoApproveLoanRequests();
            } catch (\Throwable $settingError) {
                // A settings lookup failure must not discard an otherwise valid
                // request. Leave it copy-less for staff review and report the fault.
                \App\Support\SecureLogger::warning('Automatic-loan setting unavailable; request left for manual approval', [
                    'book_id' => $bookId,
                    'user_id' => $userId,
                    'error' => $settingError->getMessage(),
                ]);
            }

            $preassignedCopyId = $autoApproveEnabled ? $assignableCopyId : null;
            if ($preassignedCopyId !== null) {
                $stmt = $this->db->prepare("
                    INSERT INTO prestiti
                    (libro_id, copia_id, utente_id, data_prestito, data_scadenza, stato, origine, attivo)
                    VALUES (?, ?, ?, ?, ?, 'pendente', 'richiesta', 0)
                ");
                $stmt->bind_param('iiiss', $bookId, $preassignedCopyId, $userId, $startDate, $endDate);
            } else {
                $stmt = $this->db->prepare("
                    INSERT INTO prestiti
                    (libro_id, utente_id, data_prestito, data_scadenza, stato, origine, attivo)
                    VALUES (?, ?, ?, ?, 'pendente', 'richiesta', 0)
                ");
                $stmt->bind_param('iiss', $bookId, $userId, $startDate, $endDate);
            }

            if ($stmt->execute()) {
                $loanRequestId = (int) $this->db->insert_id;
                if ($preassignedCopyId !== null) {
                    // A copy-bound pending row is a real canonical hold. Keep the
                    // denormalized book counters coherent even if the subsequent
                    // post-commit automatic approval fails and staff must finish it.
                    $integrity = new \App\Support\DataIntegrity($this->db);
                    if (!$integrity->recalculateBookAvailability($bookId, insideTransaction: true)) {
                        throw new \RuntimeException('Failed to recalculate availability after automatic copy claim.');
                    }
                }
                // Audit inside the transaction: recorded after commit, a
                // concurrent request could mutate the loan before the snapshot
                // read and the event would capture the wrong state. The audit
                // helper swallows its own failures, so it cannot abort the tx.
                \App\Support\ActivityLog::recordLoanEvent(
                    $this->db,
                    $loanRequestId,
                    'loan.created',
                    action: 'inserimento',
                    source: 'book_request',
                    operatorId: $userId
                );
                $this->db->commit();

                // #301: honour the automatic-approval setting on THIS entry point
                // too. The book-detail modal posts here, but the auto-approve
                // lived only in UserActionsController::loan() — so real users'
                // requests always landed in the admin approval queue even with
                // the option enabled. Same race-safe canonical pipeline: a
                // failure deliberately leaves the request pending for an admin.
                // ?string: the persisted state ('prenotato' scheduled loan /
                // 'da_ritirare' immediate pickup) on success, null when the
                // request stays pending (setting off / approval failed).
                $approved = null;
                $loanState = $autoApproveEnabled
                    ? $this->autoApproveLoanRequest($request, $loanRequestId, true, $approved)
                    : null;
                // The due date the approval wrote (it may have moved over a
                // closure of the assigned copy's branch): the fallback below
                // when the stored window cannot be read back.
                if (is_array($approved) && is_string($approved['data_scadenza'] ?? null) && \App\Support\DateHelper::isISODateFormat($approved['data_scadenza'])) {
                    $endDate = $approved['data_scadenza'];
                }

                if ($loanState === null) {
                    // Send notification to admins (an auto-approved request no
                    // longer needs admin action — the old "new request" email
                    // would carry a stale approval link).
                    try {
                        $notificationService = new NotificationService($this->db);
                        $notificationService->notifyLoanRequest($loanRequestId);
                    } catch (\Throwable $notifError) {
                        \App\Support\SecureLogger::error('Error sending notification for loan request', ['error' => $notifError->getMessage()]);
                        // Don't fail the loan request creation if notification fails
                    }
                }

                // The message/status must describe the state actually persisted:
                // a future-dated auto-approved loan is SCHEDULED ('prenotato'),
                // not awaiting pickup.
                if ($loanState === 'prenotato') {
                    $message = __('Prestito prenotato con successo');
                    $status = 'scheduled';
                } elseif ($loanState === 'da_ritirare') {
                    $message = __('Prestito approvato - in attesa di ritiro');
                    $status = 'approved';
                } else {
                    $message = __('Richiesta di prestito inviata con successo');
                    $status = 'pending_approval';
                }

                // The window as stored: approval may still move the due date
                // over a closure of the assigned copy's branch.
                // The request is already committed: a failed read only loses
                // the refinement, never the success the reader must see.
                $pickupDeadline = null;
                $pickupDays = null;
                try {
                    $storedWindow = $this->db->prepare('SELECT data_prestito, data_scadenza, copia_id, pickup_deadline FROM prestiti WHERE id = ?');
                    $storedWindow->bind_param('i', $loanRequestId);
                    $storedWindow->execute();
                    $storedRow = $storedWindow->get_result()->fetch_assoc();
                    $storedWindow->close();
                    if (is_array($storedRow)) {
                        $startDate = (string) ($storedRow['data_prestito'] ?? $startDate);
                        $endDate = (string) ($storedRow['data_scadenza'] ?? $endDate);
                        if ($loanState !== null) {
                            [$pickupDeadline, $pickupDays] = $this->expectedPickup($startDate, $endDate, $storedRow);
                        }
                    }
                } catch (\Throwable $windowError) {
                    \App\Support\SecureLogger::warning('ReservationsController: stored window not readable', ['error' => $windowError->getMessage()]);
                    if ($loanState !== null) {
                        [$pickupDeadline, $pickupDays] = $this->fallbackPickup($startDate, $endDate, $approved);
                    }
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => $message,
                    'loan_request_id' => $loanRequestId,
                    // Keep auto_approved a real boolean: book-detail.php compares
                    // it with === true.
                    'auto_approved' => $loanState !== null,
                    'status' => $status,
                    'loan_state' => $loanState,
                    // The stored window (closed days already skipped).
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    // An approved loan's pickup deadline and open pickup days,
                    // with the closures of the assigned copy's branch (null
                    // when unknown: the page then computes them itself). For
                    // a scheduled loan it is the estimate activation applies.
                    'pickup_deadline' => $pickupDeadline,
                    'pickup_days' => $pickupDays,
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            } else {
                $this->db->rollback();
                $response->getBody()->write(json_encode(['success' => false, 'message' => __('Errore nella creazione della richiesta di prestito')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }
        } catch (\Throwable $e) {
            $this->db->rollback();
            \App\Support\SecureLogger::error('ReservationsController: error creating reservation', [
                'error' => $e->getMessage(),
            ]);
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('Errore del server')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    // findAssignableInLibraryCopyThrough() and createActiveReservation() moved
    // verbatim into App\Services\LoanRequestGate: the #384 routing decision and
    // the waitlist write it may perform are shared with POST /user/loan
    // (UserActionsController::loan) so the two public entry points can never
    // diverge again.

    /**
     * The pickup deadline and open pickup days of an approved request, from
     * its stored row: the deadline already stored for a loan awaiting pickup,
     * otherwise the one activation will set (LibraryCalendar::pickupDeadline
     * with the assigned copy's branch, capped at the due date). The days
     * follow the pickup emails: never more than the setting, fewer when the
     * loan ends first or closed days fall inside the window.
     *
     * @param array<string, mixed> $row prestiti row (copia_id, pickup_deadline)
     * @return array{0: ?string, 1: ?int}
     */
    private function expectedPickup(string $startDate, string $endDate, array $row): array
    {
        if (!\App\Support\DateHelper::isISODateFormat($startDate)) {
            return [null, null];
        }
        $copiaId = !empty($row['copia_id']) ? (int) $row['copia_id'] : null;
        $setting = max(1, (int) ((new \App\Models\SettingsRepository($this->db))->get('loans', 'pickup_expiry_days', '3') ?? 3));
        $stored = $row['pickup_deadline'] !== null ? substr((string) $row['pickup_deadline'], 0, 10) : '';
        $deadline = \App\Support\DateHelper::isISODateFormat($stored)
            ? $stored
            : \App\Support\LibraryCalendar::pickupDeadline($this->db, $startDate, $setting, \App\Support\DateHelper::isISODateFormat($endDate) ? $endDate : null, $copiaId);
        $openDays = \App\Support\LibraryCalendar::forDb($this->db)->openDaysBetween($startDate, $deadline, \App\Support\LibraryCalendar::branchOfCopy($this->db, $copiaId));
        return [$deadline, min($setting, $openDays)];
    }

    /**
     * The pickup estimate when the stored row cannot be read back: the copy
     * the approval assigned (its JSON body carries copia_id) still brings its
     * branch closures, so the page does not fall back to the library-wide
     * ones. Counted from the requested start, it is an estimate, not the
     * deadline the approval stored (that one counts from the approval day).
     * The request is already committed: a failure here only loses the
     * estimate, never the success.
     *
     * @param array<mixed>|null $approved
     * @return array{0: ?string, 1: ?int}
     */
    private function fallbackPickup(string $startDate, string $endDate, ?array $approved): array
    {
        try {
            $copiaId = is_array($approved) && is_numeric($approved['copia_id'] ?? null) ? (int) $approved['copia_id'] : null;
            return $this->expectedPickup($startDate, $endDate, ['copia_id' => $copiaId, 'pickup_deadline' => null]);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('ReservationsController: pickup estimate not computed', ['error' => $e->getMessage()]);
            return [null, null];
        }
    }

    /**
     * Promote a newly-created request through the canonical approval pipeline
     * when the automatic-approval setting is on (#301). Mirrors
     * UserActionsController::autoApproveLoanRequest — a failure deliberately
     * leaves the request pending so an administrator can still process it.
     *
     * @param array<mixed>|null $approved set to the approval's JSON
     *        body (data_scadenza, copia_id…) when the loan was approved
     */
    private function autoApproveLoanRequest($request, int $loanId, ?bool $knownEnabled = null, ?array &$approved = null): ?string
    {
        // When the caller already captured the setting under the book lock it
        // passes that decision in $knownEnabled. Legacy/internal callers may omit
        // it; their post-commit settings read stays inside this try so a DB hiccup
        // degrades to "left pending" instead of escaping after the durable INSERT.
        try {
            $enabled = $knownEnabled
                ?? (new \App\Models\SettingsRepository($this->db))->autoApproveLoanRequests();
            if (!$enabled) {
                // A disabled setting is not a failure: leave the request pending
                // for an admin without logging any warning noise.
                return null;
            }

            $approvalRequest = $request
                ->withParsedBody(['loan_id' => $loanId])
                ->withAttribute('automatic_loan_approval', true);
            $result = (new \App\Controllers\LoanApprovalController())->approveLoan(
                $approvalRequest,
                new \Slim\Psr7\Response(),
                $this->db
            );

            if ($result->getStatusCode() >= 200 && $result->getStatusCode() < 300) {
                // Return the state approveLoan actually persisted ('prenotato'
                // for a future-dated loan, 'da_ritirare' for an immediate one)
                // so the response can describe the real outcome instead of
                // assuming "awaiting pickup".
                $body = json_decode((string) $result->getBody(), true);
                $approved = is_array($body) ? $body : null;
                return is_array($body) && isset($body['loan_state']) && is_string($body['loan_state'])
                    ? $body['loan_state']
                    : 'da_ritirare';
            }

            \App\Support\SecureLogger::warning('Automatic loan approval left request pending (createReservation)', [
                'loan_id' => $loanId,
                'status' => $result->getStatusCode(),
            ]);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('Automatic loan approval failed; request left pending (createReservation)', [
                'loan_id' => $loanId,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /** @param array<string, mixed> $loan */
    private function holdingEnd(array $loan): string
    {
        $copyId = !empty($loan['copia_id']) ? (int) $loan['copia_id'] : null;
        // A scheduled hold without a copy reads the title's branches, as
        // CapacityService and DataIntegrity do, so both see the same end.
        $scheduledBookId = ($loan['stato'] ?? '') === 'prenotato' && isset($loan['libro_id']) ? (int) $loan['libro_id'] : null;
        return \App\Support\LibraryCalendar::holdingEnd($this->db, substr((string) $loan['data_scadenza'], 0, 10), $copyId, $scheduledBookId);
    }

    /**
     * Per-day availability payload for a book, or NULL when the book does not
     * exist or is soft-deleted. Every caller must 404 on null: without this
     * guard the method served real per-day occupancy for soft-deleted books
     * (libri queries MUST honour deleted_at IS NULL).
     *
     * Deliberately NOT filtered by BookVisibility. The method backs an admin
     * calendar as well as the public one, and a member must keep seeing a
     * commitment they already hold. A request carries zero copies by invariant
     * (DataIntegrity clears the flag the moment a copy appears), so it reports
     * nothing available and the loan gates refuse it on that ground — the same
     * answer the filter would give, without hiding the record from the
     * operator or from the reader who already has it reserved.
     */
    public function getBookAvailabilityData($bookId, ?string $startDate = null, int $days = 730, ?int $excludeUserId = null, bool $coverLoanWindow = false): ?array
    {
        $bookStmt = $this->db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL");
        $bookStmt->bind_param('i', $bookId);
        $bookStmt->execute();
        $bookExists = $bookStmt->get_result()->fetch_assoc() !== null;
        $bookStmt->close();
        if (!$bookExists) {
            return null;
        }

        $totalCopies = $this->getBookTotalCopies($bookId);

        // Get current and future loans for this book. Approved states always
        // hold a copy; a reservation-conversion pending (attivo=0 with a
        // copia_id) also holds its copy until pickup confirmation (#157, model
        // A-refined). Bare 'pendente' requests with no copy are excluded.
        $stmt = $this->db->prepare("
            SELECT libro_id, data_prestito, data_scadenza, data_restituzione, pickup_deadline, stato, copia_id
            FROM prestiti
            WHERE libro_id = ? AND (
                (attivo = 1 AND stato IN ('in_corso', 'in_ritardo', 'da_ritirare', 'prenotato'))
                OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL)
            )
            ORDER BY data_prestito
        ");
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $loansResult = $stmt->get_result();
        $currentLoans = $loansResult->fetch_all(MYSQLI_ASSOC);

        // Surface the same duplicate guard used by createReservation even
        // when the requesting patron's commitment is excluded from capacity.
        $hasActiveReservation = false;
        if ($excludeUserId !== null) {
            $stmt = $this->db->prepare("SELECT 1 FROM prenotazioni WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva' LIMIT 1");
            $stmt->bind_param('ii', $bookId, $excludeUserId);
            $stmt->execute();
            $hasActiveReservation = $stmt->get_result()->num_rows > 0;
            $stmt->close();
        }

        // The durations every calendar proposes with (public book page, admin
        // loan and reservation forms, the app): the configured default, capped
        // by the maximum the request endpoints enforce, from one source.
        $circulation = new \App\Services\CirculationPolicy($this->db);
        $policy = $excludeUserId !== null
            ? $circulation->forLoan($excludeUserId, (int) $bookId)
            : $circulation->defaults();
        // Closures calendar: closed days in the same horizon, so the request
        // calendars can refuse them as a start/pickup day, plus enough days
        // past it for the browser to move a proposed due date that falls on
        // a closed day forward to the next open day (additive field).
        $from = $startDate ?? \App\Support\DateHelper::today();
        $closedHorizon = max(0, $days - 1) + max($policy->durationDays, $policy->maxRequestDays) + 31;
        // start_until is the last day a request may start on. A start picked
        // there still needs occupancy data for its whole loan window, closed
        // days included: with $coverLoanWindow the days run on as far as the
        // closed days do, or a booked day past them would read as free.
        $startUntil = \App\Support\LibraryCalendar::shift($from, max(0, $days - 1));
        if ($coverLoanWindow) {
            $days = $closedHorizon + 1;
        }
        $closedDates = \App\Support\LibraryCalendar::forDb($this->db)
            ->closedDatesBetween(
                $from,
                \App\Support\LibraryCalendar::shift($from, $closedHorizon),
                \App\Support\LibraryCalendar::requestScope($this->db, (int) $bookId),
                $closedHorizon + 1
            );
        $reservationIntervals = (new \App\Services\CapacityService($this->db))->reservationIntervalsInRange(
            (int) $bookId, $from, \App\Support\LibraryCalendar::shift($from, max(0, $days - 1)), $excludeUserId
        );
        return $this->calculateAvailability($currentLoans, $reservationIntervals, $totalCopies, $startDate, $days, $hasActiveReservation, $closedDates, $startUntil) + [
            'loan_duration_days' => $policy->requestDurationDays(),
            'max_loan_duration_days' => $policy->maxRequestDays,
            'staff_loan_duration_days' => $policy->durationDays,
            'closed_dates' => $closedDates,
            'start_until' => $startUntil,
        ];
    }

    /**
     * The 400 body for a request whose window runs into a day without a free
     * copy. When the start day itself is free, the first blocked day bounds the
     * loan: the message then names the longest loan still possible from that
     * start ("maximum N days, the book is already booked from D") instead of
     * the bare "no copies on the requested dates", and `max_end_date` /
     * `max_duration_days` let a client propose that return date. When the
     * start day is the blocked one there is nothing to shorten, so the generic
     * message stays. The figures and the wording come from LoanWindow, shared
     * with the user-area forms, the Mobile API and the admin loan form.
     * `max_end_date` is an open day of the branch that lends the title: the
     * request moves a return date on a closed day forward (requestDueDate()),
     * which from the day before the conflict is the blocked day itself.
     *
     * @param string[] $conflictDates
     * @return array<string, mixed>
     */
    private function capacityConflictPayload(string $startDate, array $conflictDates, int $bookId): array
    {
        $payload = [
            'success' => false,
            'error' => 'no_capacity',
            'message' => __('Nessuna copia disponibile nelle date richieste'),
            'conflict_dates' => $conflictDates,
        ];
        $cap = \App\Support\LoanWindow::cap(
            $startDate,
            $conflictDates,
            \App\Support\LibraryCalendar::forDb($this->db),
            \App\Support\LibraryCalendar::requestScope($this->db, $bookId)
        );
        if ($cap === null) {
            return $payload;
        }
        $payload['message'] = \App\Support\LoanWindow::explain(
            $cap['max_duration_days'],
            $cap['max_end_date'],
            $cap['first_conflict_date']
        );
        return $payload + $cap;
    }

    private function getBookTotalCopies(int $bookId): int
    {
        // First check if ANY copies exist in the copie table for this book
        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM copie WHERE libro_id = ?");
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        $totalCopiesExist = (int) ($row['total'] ?? 0);

        // If copies exist in copie table, count only loanable ones
        // Exclude non-lendable copies.
        // Include 'disponibile' and 'prestato' (currently on loan but will return)
        if ($totalCopiesExist > 0) {
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as total FROM copie
                WHERE libro_id = ?
                AND stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                AND " . (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('') . "
            ");
            $stmt->bind_param('i', $bookId);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result ? $result->fetch_assoc() : null;
            $stmt->close();

            // Return actual loanable copies (can be 0 if all are lost/damaged)
            return (int) ($row['total'] ?? 0);
        }

        // Fallback: if NO copies exist in copie table at all, use libri.copie_totali.
        // Distinguish two cases of "no copie rows":
        //   - copie_totali IS NULL (legacy rows never migrated to per-copy tracking):
        //     default to 1 loanable copy, so a legacy catalogue entry stays lendable.
        //   - copie_totali = 0 (explicitly declared zero, AVAIL-007): keep 0 — not
        //     lendable, only reservable via the queue.
        // IFNULL replaces only NULL, so an explicit 0 is preserved.
        $stmt = $this->db->prepare("SELECT IFNULL(copie_totali, 1) AS copie_totali FROM libri WHERE id = ? AND deleted_at IS NULL");
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();

        // If book doesn't exist or is soft-deleted, return 0
        if ($row === null) {
            return 0;
        }

        return (int) $row['copie_totali'];
    }
}
