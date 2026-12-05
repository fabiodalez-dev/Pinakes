<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\DataIntegrity;
use App\Support\DateHelper;
use App\Support\SecureLogger;
use function __;

class LoanApprovalController
{

    public function pendingLoans(Request $request, Response $response, mysqli $db): Response
    {
        // Get all pending loan requests with origin info
        $stmt = $db->prepare("
            SELECT p.*, l.titolo, l.copertina_url,
                   CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email,
                   p.data_prestito as data_richiesta_inizio,
                   p.data_scadenza as data_richiesta_fine,
                   COALESCE(p.origine, 'richiesta') as origine
            FROM prestiti p
            JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
            JOIN utenti u ON p.utente_id = u.id
            WHERE p.stato = 'pendente'
            ORDER BY p.created_at ASC
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        $pendingLoans = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Get all loans ready for pickup (da_ritirare)
        // "Oggi" nel timezone applicativo (M9), non in quello del processo PHP.
        $today = DateHelper::today();
        // CI-SOFT-DELETE-EXEMPT: a loan approved before its title was archived still holds a copy; confirmPickup()/cancelPickup() act on it, so the desk must list it.
        $pickupStmt = $db->prepare("
            SELECT p.*, l.titolo, l.copertina_url,
                   CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email,
                   p.data_prestito as data_richiesta_inizio,
                   p.data_scadenza as data_richiesta_fine,
                   p.pickup_deadline,
                   COALESCE(p.origine, 'richiesta') as origine
            FROM prestiti p
            JOIN libri l ON p.libro_id = l.id
            JOIN utenti u ON p.utente_id = u.id
            WHERE p.attivo = 1
              AND (p.stato = 'da_ritirare'
                OR (p.stato = 'prenotato' AND p.data_prestito <= ?))
            ORDER BY
                CASE WHEN p.pickup_deadline IS NOT NULL THEN p.pickup_deadline ELSE p.data_prestito END ASC
        ");
        $pickupStmt->bind_param('s', $today);
        $pickupStmt->execute();
        $pickupResult = $pickupStmt->get_result();
        $pickupLoans = $pickupResult->fetch_all(MYSQLI_ASSOC);
        $pickupStmt->close();
        // The last day to collect, as confirmPickup() judges it: a deadline
        // on a day the library was closed runs to the reopening even before
        // maintenance has stored the new date. The page read the stored date
        // and offered only "cancel" for a pickup the desk could still confirm.
        \App\Support\LibraryCalendar::primeCopyBranches($db, array_map(static fn (array $r): int => (int) ($r['copia_id'] ?? 0), $pickupLoans));
        foreach ($pickupLoans as $index => $pickupLoan) {
            $pickupLoans[$index]['effective_pickup_deadline'] = \App\Support\LibraryCalendar::effectivePickupDeadline(
                $db,
                $pickupLoan['pickup_deadline'] !== null ? (string) $pickupLoan['pickup_deadline'] : null,
                $pickupLoan['data_scadenza'] !== null ? (string) $pickupLoan['data_scadenza'] : null,
                $pickupLoan['copia_id'] !== null ? (int) $pickupLoan['copia_id'] : null
            );
        }

        // Get scheduled loans (prenotato with data_prestito > today - future loans)
        $scheduledStmt = $db->prepare("
            SELECT p.*, l.titolo, l.copertina_url,
                   CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email,
                   p.data_prestito as data_richiesta_inizio,
                   p.data_scadenza as data_richiesta_fine,
                   COALESCE(p.origine, 'richiesta') as origine
            FROM prestiti p
            JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
            JOIN utenti u ON p.utente_id = u.id
            WHERE p.stato = 'prenotato' AND p.data_prestito > ? AND p.attivo = 1
            ORDER BY p.data_prestito ASC
        ");
        $scheduledStmt->bind_param('s', $today);
        $scheduledStmt->execute();
        $scheduledLoans = $scheduledStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $scheduledStmt->close();

        // Get the loans that are out, split below by is_overdue
        // CI-SOFT-DELETE-EXEMPT: a copy that is out has to come back whatever happened to its title; hiding the loan left the desk without its return button.
        $activeStmt = $db->prepare("
            SELECT p.*, l.titolo, l.copertina_url,
                   CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email,
                   p.data_prestito as data_richiesta_inizio,
                   p.data_scadenza as data_richiesta_fine,
                   c.numero_inventario as copia_inventario
            FROM prestiti p
            JOIN libri l ON p.libro_id = l.id
            JOIN utenti u ON p.utente_id = u.id
            LEFT JOIN copie c ON p.copia_id = c.id
            WHERE p.stato IN ('in_corso', 'in_ritardo') AND p.attivo = 1
            ORDER BY p.data_scadenza ASC
        ");
        $activeStmt->execute();
        $activeLoans = $activeStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $activeStmt->close();

        // A loan out sits in one list, by what is_overdue says whatever a sweep
        // has stored so far. Both read the usable return day, and the late one the
        // open-day late count, as the notices and the fine do. One branch read for the page.
        \App\Support\LibraryCalendar::primeCopyBranches($db, array_map(static fn (array $r): int => (int) ($r['copia_id'] ?? 0), $activeLoans));
        $loansOut = $activeLoans;
        $activeLoans = [];
        $overdueLoans = [];
        foreach ($loansOut as $loan) {
            $copyId = $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null;
            $dated = $loan + \App\Support\LibraryCalendar::loanDates($db, $loan, $today);
            if ($dated['is_overdue']) {
                $dated['giorni_ritardo'] = max(1, \App\Support\LibraryCalendar::lateDaysForNotice($db, (string) $loan['data_scadenza'], $copyId, $today));
                $overdueLoans[] = $dated;
            } else {
                $activeLoans[] = $dated;
            }
        }

        // Get active reservations
        $reservationsStmt = $db->prepare("
            SELECT r.*, l.titolo, l.copertina_url,
                   CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email,
                   r.data_inizio_richiesta, r.data_fine_richiesta,
                   r.data_scadenza_prenotazione,
                   COALESCE(r.queue_position,
                       (SELECT COUNT(*) + 1 FROM prenotazioni r2
                        WHERE r2.libro_id = r.libro_id
                          AND r2.stato = 'attiva'
                          AND (r2.created_at < r.created_at
                               OR (r2.created_at = r.created_at AND r2.id < r.id)))) AS posizione_coda
            FROM prenotazioni r
            JOIN libri l ON r.libro_id = l.id AND l.deleted_at IS NULL
            JOIN utenti u ON r.utente_id = u.id
            WHERE r.stato = 'attiva'
            ORDER BY r.libro_id ASC, r.queue_position IS NULL, r.queue_position ASC, r.created_at ASC, r.id ASC
        ");
        $reservationsStmt->execute();
        $activeReservations = $reservationsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $reservationsStmt->close();

        ob_start();
        $title = __("Gestione Prestiti") . " - " . __("Amministrazione");
        require __DIR__ . '/../Views/admin/pending_loans.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Borrower scope on the approval desk's writes (Permissions::mayActOnBorrower):
     * a custom role acts only on loans and reservations of accounts in its scope.
     * Null when the row is in scope or does not exist (the handler's own lookup
     * answers that); otherwise the JSON "not found" response, as if absent.
     */
    private function outOfBorrowerScope(mysqli $db, Response $response, string $table, int $id): ?Response
    {
        $sql = $table === 'prenotazioni'
            ? 'SELECT utente_id FROM prenotazioni WHERE id = ?'
            : 'SELECT utente_id FROM prestiti WHERE id = ?';
        try {
            $stmt = $db->prepare($sql);
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable $e) {
            $row = ['utente_id' => 0]; // cannot check: fail closed below
        }
        if (!is_array($row) || \App\Support\Permissions::mayActOnBorrower($db, (int) $row['utente_id'])) {
            return null;
        }
        return $this->scopeNotFound($response, $table);
    }

    /**
     * outOfBorrowerScope() reads the owner before the transaction, and a loan can
     * be handed to another account between that read and the row lock. The writes
     * that lock the row ask again about the account it holds NOW; out of scope,
     * the transaction is rolled back and the answer is "not found", as above.
     * Null when it is in scope.
     *
     * @param array<string, mixed> $row the row read FOR UPDATE, with its utente_id
     */
    private function lockedRowOutOfScope(mysqli $db, Response $response, array $row, string $table): ?Response
    {
        $borrowerId = (int) ($row['utente_id'] ?? 0);
        if (!\App\Support\Permissions::mayActOnBorrower($db, $borrowerId, true)) {
            $db->rollback();
            return $this->scopeNotFound($response, $table);
        }
        if (\App\Support\SelfDealingGuard::blocks($borrowerId)) {
            $db->rollback();
            return $this->selfDealingResponse($response);
        }
        return null;
    }

    private function scopeNotFound(Response $response, string $table): Response
    {
        $message = $table === 'prenotazioni' ? __('Prenotazione non trovata.') : __('Prestito non trovato');
        $response->getBody()->write(json_encode(['success' => false, 'message' => $message]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
    }

    public function approveLoan(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data) || empty($data)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (str_contains($contentType, 'application/json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $loanId = (int) ($data['loan_id'] ?? 0);
        $automaticApproval = (bool) $request->getAttribute('automatic_loan_approval', false);

        if ($loanId <= 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('ID prestito non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        // (An automatic approval is the system acting on the requester's own loan.)
        if (!$automaticApproval && ($scopeDenied = $this->outOfBorrowerScope($db, $response, 'prestiti', $loanId))) {
            return $scopeDenied;
        }
        // Separation of duties: an operator who is not an administrator never
        // approves their own request. An automatic approval (the reader's own
        // request, approved by the system's rules) is not an operator action.
        if (!$automaticApproval && \App\Support\SelfDealingGuard::blocksLoan($db, $loanId)) {
            return $this->selfDealingResponse($response);
        }

        try {
            // ORDINE DI LOCK CANONICO (P3): la riga `libri` per prima, poi `prestiti`.
            // Determiniamo il libro del prestito con una lettura NON bloccante PRIMA
            // di aprire la transazione (lock-first, come update()/renew()): sotto
            // REPEATABLE READ la read view nasce alla prima consistent read della
            // transazione, e farla nascere prima del lock renderebbe ogni SELECT
            // non bloccante successiva cieca ai commit concorrenti avvenuti mentre
            // aspettavamo il lock del libro.
            $bookLookup = $db->prepare("SELECT libro_id FROM prestiti WHERE id = ? AND stato = 'pendente'");
            $bookLookup->bind_param('i', $loanId);
            $bookLookup->execute();
            $bookRow = $bookLookup->get_result()->fetch_assoc();
            $bookLookup->close();
            if (!$bookRow) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o già processato')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $libroId = (int) $bookRow['libro_id'];

            // Runtime compatibility for installations that have not applied
            // 0.7.64 yet. Run any self-healing DDL before begin_transaction():
            // ALTER TABLE would otherwise implicitly commit the circulation
            // transaction.
            $notificationService = new \App\Support\NotificationService($db);
            $pickupNotificationSchemaAvailable = \App\Support\PickupNotificationSchema::ensure($db);
            $pickupNotificationResetSql = $pickupNotificationSchemaAvailable
                ? ", pickup_notification_sent = 0,
                     pickup_notification_claim_token = NULL,
                     pickup_notification_last_attempt_at = NULL"
                : '';

            $db->begin_transaction();

            // Lock della riga `libri` PRIMA — serializza anche le approvazioni dello
            // stesso libro (CONC-03) — ed è la PRIMA statement della transazione,
            // così la read view viene creata solo a lock acquisito (post-competitor).
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockedBook = $lockBookStmt->get_result()->fetch_assoc();
            $lockBookStmt->close();

            // Libro soft-deleted o inesistente: il FOR UPDATE non ha restituito
            // righe. Niente approvazione di un prestito per un titolo rimosso dal
            // catalogo (le query su `libri` devono rispettare deleted_at IS NULL).
            if (!$lockedBook) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Libro non trovato o non più disponibile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Ora lock + ri-verifica del prestito pendente (FOR UPDATE impedisce
            // approvazioni concorrenti dello stesso prestito).
            $stmt = $db->prepare("SELECT libro_id, utente_id, data_prestito, data_scadenza, copia_id FROM prestiti WHERE id = ? AND stato = 'pendente' FOR UPDATE");
            $stmt->bind_param('i', $loanId);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o già processato')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $loan = $result->fetch_assoc();
            $stmt->close();

            // The borrower's row is locked HERE, before the first plain read of
            // this transaction (the audit snapshot, the calendar, the settings
            // below). Under REPEATABLE READ that first plain read creates the
            // snapshot: taken before this lock, the active-loan count further
            // down would not see a loan approved for the same reader on another
            // title while this approval waited for the lock, and both would pass
            // the limit. It also serializes the eligibility check (M7).
            $utenteId = (int) $loan['utente_id'];
            $userLockStmt = $db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
            $userLockStmt->bind_param('i', $utenteId);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();

            // The owner may have changed since the scope check above: ask again about the locked row.
            if (!$automaticApproval && ($scopeDenied = $this->lockedRowOutOfScope($db, $response, $loan, 'prestiti'))) {
                return $scopeDenied;
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $loanId);

            $existingCopiaId = $loan['copia_id'] ? (int) $loan['copia_id'] : null;
            $dataPrestito = $loan['data_prestito'];
            $dataScadenza = $loan['data_scadenza'];
            // "Oggi" calcolato nel timezone configurato dell'applicazione, non in quello
            // di default di PHP (spesso UTC in produzione): altrimenti, vicino alla
            // mezzanotte, un prestito datato oggi (lato browser/Rome) verrebbe visto come
            // futuro e finirebbe 'prenotato' invece di 'da_ritirare' (P1 timezone).
            // DateHelper::today() incapsula già i fallback sul timezone (M9).
            $today = DateHelper::today();

            // BUG8/D13 parity con activateScheduledLoans: una richiesta la cui
            // finestra è interamente trascorsa non è approvabile. Senza questa
            // guardia nascerebbe un 'da_ritirare' con deadline già passata (mai
            // ritirabile) e, con :fine nel passato, i predicati di overlap sotto
            // diventerebbero ciechi ai prestiti correnti.
            $calendar = \App\Support\LibraryCalendar::forDb($db);
            $capacity = new \App\Services\CapacityService($db, lockingReads: true);
            // The preliminary check uses the earliest return day across the
            // book's branches. A pinned copy may fail and have to be replaced.
            $branch = $calendar->hasRules() ? \App\Support\LibraryCalendar::requestScope($db, $libroId, lockingRead: true) : null;
            $usableDue = $dataScadenza !== null ? $calendar->nextOpenDay($dataScadenza, $branch) : null;
            // The earliest return day is useful for capacity below, but
            // cannot expire the request while a different branch can serve it.
            $expired = $usableDue !== null && $usableDue !== '' && $usableDue < $today;
            if ($expired && $calendar->hasRules()) {
                foreach (\App\Support\LibraryCalendar::requestCopyBranches($db, $libroId, lockingRead: true) as $copyBranch) {
                    if ($calendar->nextOpenDay((string) $dataScadenza, $copyBranch) >= $today) {
                        $expired = false;
                        break;
                    }
                }
            }
            if ($expired) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('La finestra richiesta è già trascorsa: aggiorna le date del prestito prima di approvarlo')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // M7 — gate di idoneità anche in APPROVAZIONE: l'utente può essere
            // stato sospeso (o la tessera può essere scaduta) tra la richiesta e
            // l'approvazione admin. Stesso gate usato da store()/createReservation,
            // sotto il lock della riga utente preso sopra (subito dopo il prestito).
            $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId, true);
            if ($eligibilityError !== null) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => \App\Support\LoanEligibility::errorMessage($eligibilityError)
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }

            // Approval atomically assigns a locked physical copy below, so the
            // opt-in multiplicity policy may coexist with other copy-bound loans.
            // Sibling pending/copyless rows remain blocking in every mode.
            $multiplicityPolicy = new \App\Support\LoanMultiplicityPolicy($db);
            if ($multiplicityPolicy->hasBlockingLoan($libroId, $utenteId, true, $loanId)) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('L\'utente ha già un prestito attivo per questo libro')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
            }
            $borrowerCommittedCopyIds = $multiplicityPolicy->committedCopyIds($libroId, $utenteId, $loanId);

            $dupReservationStmt = $db->prepare("
                SELECT id
                FROM prenotazioni
                WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva'
                LIMIT 1
                FOR UPDATE
            ");
            $dupReservationStmt->bind_param('ii', $libroId, $utenteId);
            $dupReservationStmt->execute();
            $hasActiveReservation = $dupReservationStmt->get_result()->num_rows > 0;
            $dupReservationStmt->close();
            if ($hasActiveReservation) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('L\'utente ha già una prenotazione attiva per questo libro')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
            }

            // Enforce max_active_loans_per_user anche in approvazione (P1): il limite era
            // applicato solo alla creazione/richiesta, ma approvando più richieste pendenti
            // su libri diversi un admin poteva superarlo. Conta i prestiti attivi escluso
            // quello in approvazione; il lock sulla riga libro sopra serializza.
            $circulation = new \App\Services\CirculationPolicy($db);
            $approvalPolicy = $circulation->forExistingLoan($loanId);
            if (!$approvalPolicy->loanable || $approvalPolicy->hasQuantityLimits()) {
                // Concurrent approvals for the SAME user on DIFFERENT books are
                // serialized by the borrower's row lock taken right after the
                // loan row: the libri lock only serializes this loan's book, so
                // two parallel approvals could otherwise both read activeCount
                // below the cap and both flip to active.
                $limitError = $circulation->loanLimitError($approvalPolicy, $utenteId, $loanId);
                if ($limitError !== null) {
                    $db->rollback();
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => $limitError,
                        'message' => $limitError === 'max_loans_reached'
                            ? __('L\'utente ha raggiunto il numero massimo di prestiti attivi consentiti')
                            : \App\Support\LoanEligibility::errorMessage($limitError),
                    ]));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
                }
            }

            // If loan already has a valid assigned copy, we can skip global slot counting
            $selectedCopy = null;

            if ($existingCopiaId !== null && !in_array($existingCopiaId, $borrowerCommittedCopyIds, true)) {
                // Solo copie in sede ('disponibile'/'prenotato') e appartenenti al
                // libro del prestito: una copia_id corrotta o una copia 'prestato'
                // (fuori con un altro prestito) non è assegnabile in approvazione.
                // #366 residual: un 'in_corso' scaduto per data ma non ancora
                // flippato dal cron è la stessa copia non rientrata — bloccante
                // come 'in_ritardo' (stesso ramo di CapacityService).
                $existingCopyStmt = $db->prepare("
                    SELECT c.id FROM copie c
                    WHERE c.id = ?
                    AND c.libro_id = ?
                    AND c.stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                    AND " . (new \App\Services\CirculationPolicy($db))->lendableCopySql('c') . "
                    AND NOT EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id
                        AND p.id != ?
                        AND p.data_prestito <= ?
                        AND (p.stato = 'in_ritardo' OR (p.stato = 'in_corso' AND p.data_scadenza < ?) OR p.data_scadenza >= ?)
                        AND (
                            (p.attivo = 1 AND p.stato IN ('in_corso', 'prenotato', 'da_ritirare', 'in_ritardo'))
                            OR (p.stato = 'pendente' AND p.copia_id IS NOT NULL)
                        )
                    )
                ");
                $existingCopyStmt->bind_param('iiisss', $existingCopiaId, $libroId, $loanId, $dataScadenza, $today, $dataPrestito);
                $existingCopyStmt->execute();
                $existingCopyResult = $existingCopyStmt->get_result();
                $selectedCopy = $existingCopyResult ? $existingCopyResult->fetch_assoc() : null;
                $existingCopyStmt->close();
                if ($selectedCopy !== null) {
                    $window = $this->approvalWindow($db, $calendar, $capacity, $libroId, $loanId, (int) $selectedCopy['id'], (string) $dataPrestito, (string) $dataScadenza, $today);
                    if ($window === null) {
                        $selectedCopy = null;
                    }
                }
            }

            // Step 2: If no valid pre-assigned copy, check global availability and find a new copy
            if (!$selectedCopy) {
                // The pending row does not occupy capacity unless it already has a
                // copy (handled above). Check the whole horizon through the requested
                // end, not only the requested window: a fully occupied earlier day
                // means this loan would depend on a preceding loan/reservation being
                // collected and returned on time, which is the bypass fixed by #384.
                // An open sibling can make the earliest effective due date
                // fall in the past while another copy can still be collected
                // today. The per-copy check handles its actual due date below.
                $minimumDue = max($today, (string) $usableDue);
                if (!$capacity->hasFreeCapacity($libroId, $today, $minimumDue, excludePrestitoId: $loanId)) {
                    $db->rollback();
                    // Name the longest loan still possible from today when a
                    // later commitment is what blocks the approval, so staff
                    // can shorten the request instead of waiting for a return.
                    // The capacity check starts at today (a fully occupied
                    // earlier day means the loan would depend on a preceding
                    // return), but the loan itself starts on data_prestito:
                    // the figures count from there, and a conflict before it
                    // cannot be fixed by shortening, so no figures then.
                    $blocked = array_filter([$capacity->firstUnavailableDateInRange($libroId, $today, $minimumDue, null, $loanId)]);
                    // No copy is chosen yet: the return date it names is an
                    // open day of the branches that lend the title, so the
                    // shortened request is not moved onto the blocked day.
                    $cap = ($blocked !== [] && min($blocked) > $dataPrestito)
                        ? \App\Support\LoanWindow::cap(
                            (string) $dataPrestito,
                            $blocked,
                            $calendar,
                            \App\Support\LibraryCalendar::requestScope($db, $libroId)
                        )
                        : null;
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => $cap === null
                            ? __('Nessuna copia disponibile per il periodo richiesto')
                            : \App\Support\LoanWindow::explain($cap['max_duration_days'], $cap['max_end_date'], $cap['first_conflict_date']),
                    ] + ($cap ?? [])));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                // Step 2d: Find a specific lendable copy without overlapping assigned loans for this period
                // Exclude non-lendable copies
                $overlapStmt = $db->prepare("
                    SELECT c.id FROM copie c
                    WHERE c.libro_id = ?
                    AND c.stato IN ('disponibile', 'prenotato')
                    AND " . (new \App\Services\CirculationPolicy($db))->lendableCopySql('c') . "
                    AND NOT EXISTS (
                        SELECT 1 FROM prestiti own
                        WHERE own.copia_id = c.id
                        AND own.libro_id = ?
                        AND own.utente_id = ?
                        AND own.id != ?
                        AND (
                            (own.attivo = 0 AND own.stato = 'pendente')
                            OR (own.attivo = 1 AND own.stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                        )
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id
                        AND p.data_prestito <= ?
                        AND (p.stato = 'in_ritardo' OR (p.stato = 'in_corso' AND p.data_scadenza < ?) OR p.data_scadenza >= ?)
                        AND (
                            (p.attivo = 1 AND p.stato IN ('in_corso', 'prenotato', 'da_ritirare', 'in_ritardo'))
                            OR (p.stato = 'pendente' AND p.copia_id IS NOT NULL)
                        )
                    )
                    -- A preference is insufficient: if every candidate has a
                    -- preceding commitment, ORDER BY would still return the least
                    -- bad one and recreate #384. Require a copy whose use does not
                    -- depend on any earlier borrower returning on time.
                    AND NOT EXISTS (
                        SELECT 1 FROM prestiti prior
                        WHERE prior.copia_id = c.id
                          AND prior.id != ?
                          AND prior.data_prestito <= ?
                          AND (
                              (prior.attivo = 1 AND prior.stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                              OR (prior.attivo = 0 AND prior.stato = 'pendente' AND prior.copia_id IS NOT NULL)
                          )
                    )
                    -- #384 (I3): among copies with no PRECEDING dependency, prefer
                    -- one with no LATER commitment (or whose next one is furthest),
                    -- so approval never binds the copy a future scheduled loan needs
                    -- while a free sibling sits idle. Identical ordering to the
                    -- request gate (findAssignableInLibraryCopyThrough) and the FIFO
                    -- promotion allocator (ReservationManager) so all three agree.
                    ORDER BY COALESCE((
                        SELECT MIN(future.data_prestito)
                        FROM prestiti future
                        WHERE future.copia_id = c.id
                          AND future.data_prestito > ?
                          AND (
                              (future.attivo = 1 AND future.stato IN ('in_corso','da_ritirare','prenotato','in_ritardo'))
                              OR (future.stato = 'pendente' AND future.copia_id IS NOT NULL)
                          )
                    ), '9999-12-31') DESC,
                    c.id ASC
                ");
                $overlapStmt->bind_param('iiiisssiss', $libroId, $libroId, $utenteId, $loanId, $dataScadenza, $today, $dataPrestito, $loanId, $dataScadenza, $dataScadenza);
                $overlapStmt->execute();
                $overlapResult = $overlapStmt->get_result();
                $candidates = $overlapResult ? $overlapResult->fetch_all(MYSQLI_ASSOC) : [];
                $overlapStmt->close();
                foreach ($candidates as $copy) {
                    $window = $this->approvalWindow($db, $calendar, $capacity, $libroId, $loanId, (int) $copy['id'], (string) $dataPrestito, (string) $dataScadenza, $today);
                    if ($window !== null) {
                        $selectedCopy = $copy;
                        break;
                    }
                }
            }

            // Step 3: Step 2 is the authoritative allocator. The historical
            // CopyRepository fallback only repeated a looser date-overlap query;
            // after #384 it could reintroduce the exact preceding-return candidate
            // deliberately rejected above.
            if (!$selectedCopy || !isset($window)) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Nessuna copia disponibile per il periodo richiesto')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Lock selected copy and re-check overlap to prevent race
            $lockCopyStmt = $db->prepare("SELECT id FROM copie WHERE id = ? FOR UPDATE");
            $lockCopyStmt->bind_param('i', $selectedCopy['id']);
            $lockCopyStmt->execute();
            $lockCopyStmt->close();

            [$dataPrestito, $dataScadenza] = $window;
            $isFutureLoan = $dataPrestito > $today;
            $newState = $isFutureLoan ? 'prenotato' : 'da_ritirare';

            // Occupazione canonica #157: la copia è tenuta da un prestito attivo
            // OPPURE da un pending di conversione prenotazione che ha già una
            // copia (attivo=0, stato='pendente', copia_id valorizzato). Omettere
            // il secondo ramo permetteva di assegnare in approvazione una copia
            // già tenuta da un pending sovrapposto → doppia prenotazione della
            // stessa copia (mascherata dal trigger quando presente).
            $overlapCopyStmt = $db->prepare("
                SELECT 1 FROM prestiti
                WHERE copia_id = ? AND id != ?
                AND data_prestito <= ?
                AND (stato = 'in_ritardo' OR (stato = 'in_corso' AND data_scadenza < ?) OR data_scadenza >= ?)
                AND (
                    (attivo = 1 AND stato IN ('in_corso','prenotato','da_ritirare','in_ritardo'))
                    OR (stato = 'pendente' AND copia_id IS NOT NULL)
                )
                LIMIT 1
                FOR UPDATE
            ");
            $overlapCopyStmt->bind_param('iisss', $selectedCopy['id'], $loanId, $dataScadenza, $today, $dataPrestito);
            $overlapCopyStmt->execute();
            $overlapCopy = $overlapCopyStmt->get_result()->fetch_assoc();
            $overlapCopyStmt->close();

            if ($overlapCopy) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Nessuna copia disponibile per il periodo richiesto')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Block the copy for the loan period (prenotato/da_ritirare)
            $copyCheckStmt = $db->prepare("SELECT stato FROM copie WHERE id = ? FOR UPDATE");
            $copyCheckStmt->bind_param('i', $selectedCopy['id']);
            $copyCheckStmt->execute();
            $copyResult = $copyCheckStmt->get_result()->fetch_assoc();
            $copyCheckStmt->close();

            // 'prestato' incluso: una copia ancora fuori con un altro prestito
            // non è assegnabile in approvazione (double-issue, vedi confirmPickup).
            $invalidStates = ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento', 'prestato'];
            if (!$copyResult || in_array($copyResult['stato'], $invalidStates, true)) {
                // #384: the copy-selection query legitimately hands back a copy
                // that is physically out ('prestato') when it is assignable for a
                // date-DISJOINT future window (future scheduling on a currently-out
                // copy). Flipping such a copy to 'prenotato' now would corrupt the
                // active loan still holding it, so this terminal check rejects it —
                // but it must do so with a graceful 400 (the same canonical outcome
                // as the capacity/overlap gates above), NOT an uncaught throw that
                // surfaces as HTTP 500 "Internal error during approval". The request
                // then degrades to pending_approval instead of erroring.
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Nessuna copia disponibile per il periodo richiesto')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $copyRepo = new \App\Models\CopyRepository($db);
            if (!$copyRepo->updateStatus($selectedCopy['id'], 'prenotato')) {
                throw new \RuntimeException(__('Impossibile aggiornare lo stato della copia'));
            }

            // A scheduled approval never announces a pickup on a closed day.
            $pickupDeadline = null;
            if ($newState === 'da_ritirare') {
                $pickupDays = (int) ((new \App\Models\SettingsRepository($db))->get('loans', 'pickup_expiry_days', '3') ?? 3);
                $pickupDeadline = \App\Support\LibraryCalendar::pickupDeadline($db, $today, $pickupDays, $dataScadenza, (int) $selectedCopy['id']);
            }
            $stmt = $db->prepare("
                UPDATE prestiti
                SET stato = ?, attivo = 1, copia_id = ?, pickup_deadline = ?, data_prestito = ?, data_scadenza = ?{$pickupNotificationResetSql}
                WHERE id = ? AND stato = 'pendente'
            ");
            $stmt->bind_param('sisssi', $newState, $selectedCopy['id'], $pickupDeadline, $dataPrestito, $dataScadenza, $loanId);
            $stmt->execute();
            $stmt->close();

            // Per 'da_ritirare' e 'prenotato', la copia resta 'prenotato' fino al ritiro
            // La copia diventa 'prestato' SOLO quando si conferma il ritiro

            // Update book availability with integrity check (inside transaction)
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, true)) {
                throw new \RuntimeException('Failed to recalculate book availability');
            }

            // Automatic approvals run inside the requesting reader's HTTP
            // session: without an explicit operator the audit event would be
            // attributed to the reader, an action they cannot perform.
            // Recorded inside the transaction: atomic with the mutation, and
            // the helper swallows its own failures so it cannot block commit.
            \App\Support\ActivityLog::recordLoanEvent(
                $db,
                $loanId,
                'loan.approved',
                $activityBefore,
                source: 'approval',
                operatorId: $automaticApproval ? \App\Support\ActivityLog::SYSTEM_OPERATOR : null
            );
            $db->commit();

            // A future approval is only a confirmation of the scheduled window.
            // Every immediate approval (manual or automatic) must instead use the
            // durable pickup-ready flow: that message contains the actual pickup
            // deadline and atomically claims/retries the notification.
            try {
                if ($isFutureLoan) {
                    $notificationService->sendLoanApprovedNotification($loanId);
                } else {
                    $notificationService->sendPickupReadyNotification($loanId);
                }
            } catch (\Throwable $notifError) {
                \App\Support\SecureLogger::warning("Approval notification failed for loan {$loanId}: " . $notifError->getMessage());
                // Don't fail the approval if notification fails
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => $isFutureLoan
                    ? __('Prestito prenotato con successo')
                    : __('Prestito approvato - in attesa di ritiro'),
                // Expose the state actually persisted so programmatic callers
                // (autoApproveLoanRequest) can branch on 'prenotato' vs
                // 'da_ritirare' instead of re-deriving it from the date and
                // drifting from the authoritative computation above.
                'loan_state' => $newState,
                'is_future_loan' => $isFutureLoan,
                // The window as written: the due date may have moved over a
                // closure of the assigned copy's branch.
                'data_scadenza' => $dataScadenza,
                'copia_id' => (int) $selectedCopy['id'],
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error("Loan approval failed for loan {$loanId}: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore interno durante l\'approvazione')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /** JSON refusal of an operator action on the operator's own account. */
    private function selfDealingResponse(Response $response): Response
    {
        $response->getBody()->write((string) json_encode([
            'success' => false,
            'code' => \App\Support\SelfDealingGuard::ERROR,
            'message' => \App\Support\SelfDealingGuard::message(),
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
    }

    /** @return array{string,string}|null */
    private function approvalWindow(mysqli $db, \App\Support\LibraryCalendar $calendar, \App\Services\CapacityService $capacity, int $bookId, int $loanId, int $copyId, string $start, string $due, string $today): ?array
    {
        if (!$calendar->hasRules()) {
            // The calendar branch refuses a return day before the start; so does this one.
            return $due < $start ? null : [$start, $due];
        }
        $branch = \App\Support\LibraryCalendar::branchOfCopy($db, $copyId);
        $start = $calendar->nextOpenDay($start, $branch);
        if ($start <= $today && !$calendar->isOpen($today, $branch)) {
            $start = $calendar->nextOpenDay($today, $branch);
        }
        if (!$calendar->isOpen($start, $branch)) {
            return null;
        }
        $usableDue = $capacity->reservationDueDateForCopy($bookId, $copyId, max($start, $today), $due, $loanId);
        return $usableDue === null ? null : [$start, $usableDue];
    }

    public function rejectLoan(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data) || empty($data)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (str_contains($contentType, 'application/json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $loanId = (int) ($data['loan_id'] ?? 0);
        // Used both in the audit note and the rejection email: normalize scalar
        // input once and apply the admin workflow's explicit 500-character bound.
        // `prestiti.note` is TEXT: this is an input-policy limit, not a claim
        // about the persistence column's capacity.
        $rawReason = $data['reason'] ?? '';
        $reason = is_scalar($rawReason) ? mb_substr(trim((string) $rawReason), 0, 500) : '';

        if ($loanId <= 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('ID prestito non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        if ($scopeDenied = $this->outOfBorrowerScope($db, $response, 'prestiti', $loanId)) {
            return $scopeDenied;
        }
        // Separation of duties: an operator who is not an administrator never
        // acts on their own loan from the desk (SelfDealingGuard).
        if (\App\Support\SelfDealingGuard::blocksLoan($db, $loanId)) {
            return $this->selfDealingResponse($response);
        }

        // Canonical lock order: resolve the book without locking, lock `libri`
        // first, then lock the pending loan. DataIntegrity locks the same book
        // during the availability recalculation; taking the loan first here
        // inverted the order used by approval/return and could deadlock.
        // Lock-first (MVCC): the lookup runs BEFORE begin_transaction() so the
        // REPEATABLE READ view is created only after the book lock is acquired —
        // a plain in-txn read here would freeze a pre-lock snapshot and blind
        // every later non-locking SELECT to concurrent committed changes.
        $lookup = $db->prepare("SELECT libro_id FROM prestiti WHERE id = ? AND stato = 'pendente'");
        $lookup->bind_param('i', $loanId);
        $lookup->execute();
        $lookupRow = $lookup->get_result()->fetch_assoc();
        $lookup->close();
        if (!$lookupRow) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Prestito non trovato o già processato')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        $bookId = (int) $lookupRow['libro_id'];

        // Start transaction for the atomic terminal transition + availability update.
        $db->begin_transaction();

        try {
            // NIENTE filtro deleted_at qui né nella JOIN sottostante (eccezione
            // deliberata al soft-delete invariant): rifiutare una richiesta pendente
            // deve funzionare ANCHE se il libro è stato soft-eliminato nel frattempo —
            // filtrare renderebbe la query vuota e lascerebbe la richiesta orfana.
            // CI-SOFT-DELETE-EXEMPT: rejection must release pending circulation state for a deleted book.
            $lockBook = $db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lockBook->bind_param('i', $bookId);
            $lockBook->execute();
            $bookLocked = (bool) $lockBook->get_result()->fetch_row();
            $lockBook->close();
            if (!$bookLocked) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Libro non trovato')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Fetch full loan data under lock before changing state (needed for email).
            // CI-SOFT-DELETE-EXEMPT: rejection needs the deleted book title while releasing its pending loan.
            $stmt = $db->prepare("
                SELECT p.libro_id, p.utente_id, l.titolo as libro_titolo,
                       CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email as utente_email
                FROM prestiti p
                JOIN libri l ON p.libro_id = l.id
                JOIN utenti u ON p.utente_id = u.id
                WHERE p.id = ? AND p.stato = 'pendente'
                FOR UPDATE
            ");
            $stmt->bind_param('i', $loanId);
            $stmt->execute();
            $result = $stmt->get_result();
            $loan = $result->fetch_assoc();
            $stmt->close();

            if (!$loan) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o già processato')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // The owner may have changed since the scope check above: ask again about the locked row.
            if ($scopeDenied = $this->lockedRowOutOfScope($db, $response, $loan, 'prestiti')) {
                return $scopeDenied;
            }

            if ((int) $loan['libro_id'] !== $bookId) {
                throw new \RuntimeException('libro_id del prestito cambiato durante il lock (TOCTOU).');
            }
            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $loanId);
            // Store data needed for the rejection email before changing state.
            $userEmail = $loan['utente_email'];
            $userName = $loan['utente_nome'];
            $bookTitle = $loan['libro_titolo'];

            // Mark as annullato instead of deleting: the rejection was the only
            // terminal transition that destroyed its row, leaving no audit of
            // who rejected what and blinding the statistics. Same shape as the
            // user cancel path (stato='annullato', attivo=0, processed_by, note);
            // the duplicate-request checks ignore 'annullato', so the user can
            // request the same book again.
            $rejectedBy = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null;
            $rejectNote = "\n[Admin] " . __('Richiesta rifiutata');
            if ($reason !== '') {
                $rejectNote .= ': ' . $reason;
            }
            $stmt = $db->prepare("
                UPDATE prestiti
                SET stato = 'annullato', attivo = 0, processed_by = ?,
                    note = CONCAT(COALESCE(note, ''), ?), updated_at = NOW()
                WHERE id = ? AND stato = 'pendente'
            ");
            $stmt->bind_param('isi', $rejectedBy, $rejectNote, $loanId);
            $stmt->execute();

            if ($db->affected_rows === 0) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito già processato da un altro utente')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
            }
            $stmt->close();

            // Update book availability (inside transaction)
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($bookId, true)) {
                throw new \RuntimeException('Failed to recalculate book availability');
            }

            // Promote the waitlist: a rejected reservation-conversion 'pendente'
            // held a copy, and every other release path (return, cancel, expiry)
            // immediately converts the next queued reservation — rejectLoan was
            // the only one that left the freed capacity idle until the next
            // maintenance run. processBookAvailability() is a no-op for bare
            // pendings (nothing was occupied) and for soft-deleted books.
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($bookId); $promoGuard++) {
                // keep promoting while freed capacity converts the next queued reservation
            }

            \App\Support\ActivityLog::recordLoanEvent($db, $loanId, 'loan.cancelled', $activityBefore, source: 'rejection');
            $db->commit();

            // Notifiche accodate durante la transazione esterna (P2): inviale ora
            // che il commit è avvenuto, come fa MaintenanceService.
            try {
                $reservationManager->flushDeferredNotifications();
            } catch (\Throwable $flushError) {
                \App\Support\SecureLogger::warning("[rejectLoan] Deferred notification flush failed: " . $flushError->getMessage());
            }

            // Send notification AFTER successful commit (outside transaction)
            // Use the pre-fetched data because the row is now in a terminal state.
            try {
                $notificationService = new \App\Support\NotificationService($db);
                $notificationService->sendLoanRejectedNotificationDirect(
                    $userEmail,
                    $userName,
                    $bookTitle,
                    $reason
                );
            } catch (\Throwable $notifError) {
                \App\Support\SecureLogger::warning("[rejectLoan] Notification error for loan {$loanId}: " . $notifError->getMessage());
                // Don't fail - deletion already committed
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Richiesta rifiutata')
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error("[rejectLoan] Error: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore nel rifiuto della richiesta')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Confirm pickup of a loan that is ready for pickup.
     * Accepts loans in 'da_ritirare' state or 'prenotato' state if data_prestito <= today.
     * This allows the system to work even without MaintenanceService.
     */
    public function confirmPickup(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data) || empty($data)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (str_contains($contentType, 'application/json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $loanId = (int) ($data['loan_id'] ?? 0);

        if ($loanId <= 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('ID prestito non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        if ($scopeDenied = $this->outOfBorrowerScope($db, $response, 'prestiti', $loanId)) {
            return $scopeDenied;
        }
        // Separation of duties: an operator who is not an administrator never
        // acts on their own loan from the desk (SelfDealingGuard).
        if (\App\Support\SelfDealingGuard::blocksLoan($db, $loanId)) {
            return $this->selfDealingResponse($response);
        }

        try {
            $today = DateHelper::today();

            // ORDINE DI LOCK CANONICO (P3): la riga `libri` per prima, poi `prestiti`.
            // Determiniamo il libro con una lettura NON bloccante PRIMA di
            // begin_transaction() (lock-first, MVCC, come approveLoan/rejectLoan/
            // cancelPickup/returnLoan): sotto REPEATABLE READ la read view nasce
            // alla prima consistent read della transazione, e farla nascere qui,
            // prima del lock, renderebbe ogni lettura non bloccante successiva
            // (idoneità del lettore, calendario, scadenza del ritiro) cieca ai
            // commit avvenuti mentre aspettavamo il lock del libro. Poi i lock
            // nell'ordine libri -> prestiti, evitando deadlock da lock-order
            // inversion con operazioni concorrenti sullo stesso libro (M2).
            $bookLookup = $db->prepare("SELECT libro_id FROM prestiti WHERE id = ?");
            $bookLookup->bind_param('i', $loanId);
            $bookLookup->execute();
            $bookRow = $bookLookup->get_result()->fetch_assoc();
            $bookLookup->close();
            if (!$bookRow) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non pronto per il ritiro')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $libroId = (int) $bookRow['libro_id'];

            $db->begin_transaction();

            // Lock della riga `libri` SENZA filtro deleted_at: come per le restituzioni
            // (vedi LoanRepository::close), l'evasione di un prestito già approvato deve
            // poter procedere anche se il libro è stato soft-deleted nel frattempo.
            // PRIMA statement della transazione: la read view nasce a lock acquisito.
            // CI-SOFT-DELETE-EXEMPT: pickup must finish an already-approved loan for a deleted book.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockBookStmt->close();

            // Poi lock + ri-verifica del prestito con le guardie di stato.
            // Accept 'da_ritirare' OR 'prenotato' if data_prestito <= today (for systems without MaintenanceService)
            $stmt = $db->prepare("
                SELECT id, libro_id, copia_id, utente_id, data_prestito, data_scadenza, stato, pickup_deadline
                FROM prestiti
                WHERE id = ? AND attivo = 1
                AND (stato = 'da_ritirare' OR (stato = 'prenotato' AND data_prestito <= ?))
                FOR UPDATE
            ");
            $stmt->bind_param('is', $loanId, $today);
            $stmt->execute();
            $result = $stmt->get_result();
            $loan = $result->fetch_assoc();
            $stmt->close();

            if (!$loan) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non pronto per il ritiro')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // The owner may have changed since the scope check above: ask again about the locked row.
            if ($scopeDenied = $this->lockedRowOutOfScope($db, $response, $loan, 'prestiti')) {
                return $scopeDenied;
            }

            // Re-verifica TOCTOU: la lettura iniziale era non bloccante per preservare
            // l'ordine di lock canonico; se libro_id fosse cambiato nel frattempo
            // (rarissimo) avremmo lockato il libro sbagliato: abort.
            if ((int) $loan['libro_id'] !== $libroId) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non pronto per il ritiro')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $loanId);

            // Eligibility is mutable: a reader may be suspended or their card
            // may expire after approval but before physically collecting the
            // copy. Recheck at the final hand-off while holding the user row, so
            // a concurrent suspension cannot race the pickup confirmation.
            $utenteId = (int) $loan['utente_id'];
            $userLockStmt = $db->prepare('SELECT id FROM utenti WHERE id = ? FOR UPDATE');
            $userLockStmt->bind_param('i', $utenteId);
            $userLockStmt->execute();
            $userLockStmt->close();
            // Locking read: the audit snapshot above was this transaction's first
            // plain read, so a plain one here would not see a suspension that
            // committed while the lock was awaited.
            $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId, true);
            if ($eligibilityError !== null) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => \App\Support\LoanEligibility::errorMessage($eligibilityError),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }

            // Block if no copy assigned (data integrity issue - legacy/migration problem)
            if (empty($loan['copia_id'])) {
                $db->rollback();
                \App\Support\SecureLogger::error("[confirmPickup] Loan {$loanId} has no assigned copy - cannot confirm pickup");
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito senza copia assegnata - contattare l\'amministratore')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $copiaId = (int) $loan['copia_id'];
            $calendar = \App\Support\LibraryCalendar::forDb($db);
            if ($calendar->hasRules() && !$calendar->isOpen($today, \App\Support\LibraryCalendar::branchOfCopy($db, $copiaId))) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('La sede è chiusa oggi. Riprova il prossimo giorno di apertura.'),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // A closure may have been imported before the maintenance pass
            // had a chance to persist the new pickup deadline.
            $pickupDeadline = \App\Support\LibraryCalendar::effectivePickupDeadline($db, $loan['pickup_deadline'], $loan['data_scadenza'], $copiaId);
            if ($pickupDeadline !== null && $today > $pickupDeadline) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Il termine per il ritiro è scaduto')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // On reopening, a still-unreconciled return date can move under
            // this same book lock. Do not start a loan if the extended
            // window is already promised to another reader.
            $dueDate = $loan['data_scadenza'];
            if ($dueDate !== null && $dueDate < $today) {
                $capacity = new \App\Services\CapacityService($db, lockingReads: true);
                $dueDate = $capacity->reservationDueDateForCopy($libroId, $copiaId, $today, $dueDate, $loanId);
            }
            if (!empty($loan['data_scadenza']) && ($dueDate === null || $dueDate < $today)) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('La finestra del prestito è già trascorsa: annulla il ritiro o modifica le date')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Update loan state to 'in_corso'
            $updateStmt = $db->prepare("
                UPDATE prestiti
                SET stato = 'in_corso', pickup_deadline = NULL, data_scadenza = ?
                WHERE id = ?
            ");
            $updateStmt->bind_param('si', $dueDate, $loanId);
            $updateStmt->execute();
            $updateStmt->close();

            // Update copy status to 'prestato' (only if copy is in a loanable state)
            if ($copiaId) {
                // Verify copy is in a valid state for lending (FOR UPDATE prevents TOCTOU race)
                $copyCheckStmt = $db->prepare("SELECT stato FROM copie WHERE id = ? FOR UPDATE");
                $copyCheckStmt->bind_param('i', $copiaId);
                $copyCheckStmt->execute();
                $copyResult = $copyCheckStmt->get_result()->fetch_assoc();
                $copyCheckStmt->close();

                // 'prestato' incluso (P2): una copia ancora 'prestato' è fuori con un
                // ALTRO prestito aperto (es. predecessore in ritardo non ancora
                // rientrato) — confermare il ritiro creerebbe due prestiti attivi
                // sulla stessa copia fisica (double-issue).
                $invalidStates = ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento', 'prestato'];
                if (!$copyResult || in_array($copyResult['stato'], $invalidStates, true)) {
                    // Fail closed: roll back the just-applied 'in_corso' update instead
                    // of committing a loan over a missing/non-lendable copy (BUG7c/D12).
                    $db->rollback();
                    $copyState = $copyResult ? (string) $copyResult['stato'] : 'inesistente';
                    \App\Support\SecureLogger::error("[confirmPickup] Loan {$loanId} aborted: copy {$copiaId} non-lendable ('{$copyState}')");
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => __('La copia assegnata non è prestabile. Riassegna la copia o annulla il ritiro.')
                    ]));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
                // Non fidarsi del solo copie.stato (pre-0.7.62 / dati legacy): la
                // copia può risultare 'prenotato' mentre un'ALTRA riga aperta la
                // tiene ancora impegnata. Stesso ricontrollo per-riga usato da
                // MaintenanceService::activateScheduledLoans.
                $copyConflictStmt = $db->prepare("
                    SELECT 1
                    FROM prestiti
                    WHERE copia_id = ? AND id <> ?
                      AND ( (attivo = 1 AND stato IN ('in_corso','in_ritardo','da_ritirare'))
                            OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL)
                            OR (attivo = 1 AND stato = 'prenotato'
                                AND data_prestito <= ? AND data_scadenza >= ?) )
                    LIMIT 1
                    FOR UPDATE
                ");
                $copyConflictStmt->bind_param('iiss', $copiaId, $loanId, $loan['data_scadenza'], $loan['data_prestito']);
                $copyConflictStmt->execute();
                $copyHeld = (bool) $copyConflictStmt->get_result()->fetch_row();
                $copyConflictStmt->close();
                if ($copyHeld) {
                    $db->rollback();
                    \App\Support\SecureLogger::error("[confirmPickup] Loan {$loanId} aborted: copy {$copiaId} held by another open loan row");
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => __('La copia assegnata non è prestabile. Riassegna la copia o annulla il ritiro.')
                    ]));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                $copyRepo = new \App\Models\CopyRepository($db);
                $copyRepo->updateStatus($copiaId, 'prestato');
            }

            // Recalculate book availability (inside transaction)
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, true)) {
                throw new \RuntimeException('Failed to recalculate book availability');
            }

            \App\Support\ActivityLog::recordLoanEvent($db, $loanId, 'loan.picked_up', $activityBefore, source: 'pickup');
            $db->commit();

            // Conferma di ritiro al lettore DOPO il commit (outbox + locale del
            // destinatario nel sender): il ritiro era l'unica transizione del
            // ciclo di vita senza email di conferma.
            try {
                (new \App\Support\NotificationService($db))->sendLoanPickedUpNotification($loanId, $today);
            } catch (\Throwable $notifError) {
                \App\Support\SecureLogger::warning("[confirmPickup] Notification error for loan {$loanId}: " . $notifError->getMessage());
                // Don't fail - pickup already committed
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Ritiro confermato con successo')
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error("[confirmPickup] Error for loan {$loanId}: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore durante la conferma del ritiro')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Cancel a pickup that was not collected (e.g., expired or user didn't show up).
     * Accepts loans in 'da_ritirare' state or 'prenotato' state if data_prestito <= today.
     * Releases the copy and updates availability.
     */
    public function cancelPickup(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data) || empty($data)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (str_contains($contentType, 'application/json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $loanId = (int) ($data['loan_id'] ?? 0);
        // Stessa normalizzazione di rejectLoan/cancelReservation: un array farebbe
        // TypeError nel template email, una stringa illimitata finirebbe
        // integralmente nell'email e nella nota di audit.
        $reason = $data['reason'] ?? '';
        $reason = is_scalar($reason) ? trim((string) $reason) : '';
        $reason = mb_substr($reason, 0, 500);

        if ($loanId <= 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('ID prestito non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        if ($scopeDenied = $this->outOfBorrowerScope($db, $response, 'prestiti', $loanId)) {
            return $scopeDenied;
        }
        // Separation of duties: an operator who is not an administrator never
        // acts on their own loan from the desk (SelfDealingGuard).
        if (\App\Support\SelfDealingGuard::blocksLoan($db, $loanId)) {
            return $this->selfDealingResponse($response);
        }

        try {
            $today = DateHelper::today();

            // ORDINE DI LOCK CANONICO (P3): la riga `libri` per prima, poi `prestiti`.
            // Lettura NON bloccante del libro PRIMA di begin_transaction() (lock-first,
            // MVCC): la read view REPEATABLE READ nasce alla prima consistent read in
            // transazione — se nascesse qui, prima del lock, le SELECT non bloccanti
            // successive non vedrebbero i commit concorrenti avvenuti durante l'attesa
            // del lock. Poi lock nell'ordine libri -> prestiti come approveLoan/store/
            // renew (M2, niente lock-order inversion).
            $bookLookup = $db->prepare("SELECT libro_id FROM prestiti WHERE id = ?");
            $bookLookup->bind_param('i', $loanId);
            $bookLookup->execute();
            $bookRow = $bookLookup->get_result()->fetch_assoc();
            $bookLookup->close();
            if (!$bookRow) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non cancellabile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $libroId = (int) $bookRow['libro_id'];

            $db->begin_transaction();

            // Lock della riga `libri` SENZA filtro deleted_at: l'annullamento di un
            // ritiro deve sempre poter procedere anche su libro soft-deleted (vedi
            // LoanRepository::close), altrimenti prestito e copia resterebbero
            // impegnati per sempre.
            // CI-SOFT-DELETE-EXEMPT: cancellation must free circulation state for a deleted book.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockBookStmt->close();

            // Poi lock + ri-verifica del prestito con le guardie di stato.
            // Accept 'da_ritirare' and 'prenotato': a loan booked for a later
            // date ("Prestiti Programmati") can be cancelled by the librarian
            // too, not only by the reader.
            $stmt = $db->prepare("
                SELECT id, libro_id, copia_id, utente_id, stato, pickup_deadline, data_scadenza, data_prestito
                FROM prestiti
                WHERE id = ? AND attivo = 1
                AND stato IN ('da_ritirare', 'prenotato')
                FOR UPDATE
            ");
            $stmt->bind_param('i', $loanId);
            $stmt->execute();
            $result = $stmt->get_result();
            $loan = $result->fetch_assoc();
            $stmt->close();

            if (!$loan) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non cancellabile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // The owner may have changed since the scope check above: ask again about the locked row.
            if ($scopeDenied = $this->lockedRowOutOfScope($db, $response, $loan, 'prestiti')) {
                return $scopeDenied;
            }

            // Re-verifica TOCTOU: se libro_id è cambiato tra la lettura non bloccante e
            // il lock avremmo bloccato (e ricalcolato) il libro sbagliato: abort.
            if ((int) $loan['libro_id'] !== $libroId) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non cancellabile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $loanId);

            $copiaId = $loan['copia_id'] ? (int) $loan['copia_id'] : null;

            // #381: a voluntary cancellation before (or on) the pickup deadline
            // is `annullato`; only an actually elapsed deadline is `scaduto`.
            // Keeping the two terminal outcomes distinct preserves history and
            // reporting semantics (annullato = cancelled, scaduto = expired).
            // Legacy rows without a deadline are necessarily treated as a manual
            // cancellation because there is no expiry fact to assert.
            $pickupDeadline = \App\Support\LibraryCalendar::effectivePickupDeadline($db, $loan['pickup_deadline'], $loan['data_scadenza'], $copiaId);
            $terminalState = $pickupDeadline !== null && $pickupDeadline < $today
                ? 'scaduto'
                : 'annullato';
            // The audit note is rendered in the current staff locale. Keep the raw
            // reason untouched for NotificationService: when it is empty, that
            // service must translate its fallback in the recipient's locale.
            $auditReason = $reason !== ''
                ? $reason
                : ($terminalState === 'scaduto'
                    ? __('Ritiro scaduto')
                    : __('Ritiro annullato'));

            // Audit note + processed_by distinguish the staff action from the
            // automatic expiry sweep even when the terminal state is scaduto. The
            // note wording must match the terminal outcome (scaduto vs annullato)
            // so history reads truthfully.
            $cancelledBy = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null;
            $noteLabel = $terminalState === 'scaduto' ? __('Ritiro scaduto il') : __('Ritiro annullato il');
            $noteSuffix = "\n[Staff] " . $noteLabel . ' '
                . implode('/', array_reverse(explode('-', $today))) . ' — ' . $auditReason;
            $updateStmt = $db->prepare("
                UPDATE prestiti
                SET stato = ?, attivo = 0, pickup_deadline = NULL,
                    processed_by = COALESCE(?, processed_by),
                    note = CONCAT(COALESCE(note, ''), ?)
                WHERE id = ?
            ");
            $updateStmt->bind_param('sisi', $terminalState, $cancelledBy, $noteSuffix, $loanId);
            $updateStmt->execute();
            $updateStmt->close();

            // Prepare reassignment service (for advancing reservation queue)
            // Critical: This is the ONLY reassignment opportunity if MaintenanceService doesn't run
            $reassignmentService = new \App\Services\ReservationReassignmentService($db);
            $reassignmentService->setExternalTransaction(true);

            // Release copy if assigned. Only a copy actually HELD for this pickup
            // (stato='prenotato') may be freed — mirrors the user cancel twin's
            // guarded UPDATE. In particular a copy in 'prestato' is physically out
            // under ANOTHER open loan (the reassignment service deliberately binds
            // 'prestato' copies to disjoint future windows), so flipping it to
            // 'disponibile' here would mark an out-of-library copy as available
            // until its real return. 'disponibile' (promoted pendente) is a no-op.
            // A loan that has not started yet holds no copy on the shelf: its
            // copy may be 'prenotato' for another reader's pickup right now,
            // and must not be freed here.
            $notStartedYet = $loan['stato'] === 'prenotato' && substr((string) $loan['data_prestito'], 0, 10) > $today;
            if ($copiaId && !$notStartedYet) {
                // FOR UPDATE prevents TOCTOU race - lock row before checking and updating
                $copyCheckStmt = $db->prepare("SELECT stato FROM copie WHERE id = ? FOR UPDATE");
                $copyCheckStmt->bind_param('i', $copiaId);
                $copyCheckStmt->execute();
                $copyResult = $copyCheckStmt->get_result()->fetch_assoc();
                $copyCheckStmt->close();

                if ($copyResult && $copyResult['stato'] === 'prenotato') {
                    $copyRepo = new \App\Models\CopyRepository($db);
                    $copyRepo->updateStatus($copiaId, 'disponibile');

                    // Advance reservation queue: promote next waiting user for this copy
                    $reassignmentService->reassignOnReturn($copiaId);
                } elseif ($copyResult && $copyResult['stato'] !== 'disponibile') {
                    \App\Support\SecureLogger::warning("[cancelPickup] Copy {$copiaId} in state '{$copyResult['stato']}' not reset to disponibile");
                }
            }

            // A future cancellation frees this copy's dates, not its
            // present shelf state. Let the allocator check each commitment.
            if ($notStartedYet && $copiaId !== null) {
                $reassignmentService->reassignOnReturn($copiaId);
            }

            // Promote the waitlist (Layer 2): a cancelled pickup frees capacity for
            // queued reservations. Loop until none convert. Both queues (D5/BUG10).
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                // keep promoting while freed capacity converts the next queued reservation
            }

            // Recalculate book availability (inside transaction)
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, true)) {
                throw new \RuntimeException('Failed to recalculate book availability');
            }

            // 'scaduto' is a distinct outcome (deadline passed), not a staff
            // cancellation: give it its own event so the feed does not read
            // "Prestito annullato" for an expiry.
            \App\Support\ActivityLog::recordLoanEvent(
                $db,
                $loanId,
                $terminalState === 'scaduto' ? 'loan.expired' : 'loan.cancelled',
                $activityBefore,
                source: 'pickup'
            );
            $db->commit();

            // Send deferred reservation notifications AFTER commit (outside transaction)
            $reassignmentService->flushDeferredNotifications();
            $reservationManager->flushDeferredNotifications();

            // Send the notification matching the persisted terminal state. Preserve
            // the original deadline because the closed row clears pickup_deadline.
            try {
                $notificationService = new \App\Support\NotificationService($db);
                $notificationService->sendPickupCancelledNotification(
                    $loanId,
                    $reason,
                    $terminalState,
                    $pickupDeadline
                );
            } catch (\Throwable $notifError) {
                \App\Support\SecureLogger::warning("[cancelPickup] Notification error for loan {$loanId}: " . $notifError->getMessage());
                // Don't fail - cancellation already committed
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => $terminalState === 'scaduto'
                    ? __('Ritiro scaduto')
                    : __('Ritiro annullato con successo')
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error("[cancelPickup] Error for loan {$loanId}: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore durante l\'annullamento del ritiro')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Mark an active loan as returned (JSON API for pending loans page).
     */
    public function returnLoan(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data) || empty($data)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (str_contains($contentType, 'application/json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $loanId = (int) ($data['loan_id'] ?? 0);

        if ($loanId <= 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('ID prestito non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        // Separation of duties: an operator who is not an administrator never
        // acts on their own loan from the desk (SelfDealingGuard).
        if (\App\Support\SelfDealingGuard::blocksLoan($db, $loanId)) {
            return $this->selfDealingResponse($response);
        }

        try {
            // ORDINE DI LOCK CANONICO (P3): la riga `libri` per prima, poi `prestiti`.
            // Lettura NON bloccante del libro PRIMA di begin_transaction() (lock-first,
            // MVCC): la read view REPEATABLE READ nasce alla prima consistent read in
            // transazione — anticiparla al pre-lock renderebbe le SELECT non bloccanti
            // successive (promozione coda, capacity gate) cieche ai commit concorrenti
            // avvenuti durante l'attesa del lock. Poi lock nell'ordine libri ->
            // prestiti come approveLoan/store/renew (M2, niente lock-order inversion).
            $bookLookup = $db->prepare("SELECT libro_id FROM prestiti WHERE id = ?");
            $bookLookup->bind_param('i', $loanId);
            $bookLookup->execute();
            $bookRow = $bookLookup->get_result()->fetch_assoc();
            $bookLookup->close();
            if (!$bookRow) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non restituibile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $libroId = (int) $bookRow['libro_id'];

            $db->begin_transaction();

            // Lock della riga `libri` SENZA filtro deleted_at: la RESTITUZIONE deve
            // sempre poter procedere anche su libro soft-deleted (vedi il commento in
            // LoanRepository::close), altrimenti prestito e copia resterebbero
            // occupati per sempre.
            // CI-SOFT-DELETE-EXEMPT: return must release an active loan and copy for a deleted book.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockBookStmt->close();

            // Poi lock + ri-verifica del prestito con le guardie di stato.
            $stmt = $db->prepare("
                SELECT libro_id, copia_id, stato, data_scadenza
                FROM prestiti
                WHERE id = ? AND attivo = 1 AND stato IN ('in_corso','in_ritardo')
                FOR UPDATE
            ");
            $stmt->bind_param('i', $loanId);
            $stmt->execute();
            $result = $stmt->get_result();
            $loan = $result->fetch_assoc();
            $stmt->close();

            if (!$loan) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non restituibile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Re-verifica TOCTOU: se libro_id è cambiato tra la lettura non bloccante e
            // il lock avremmo bloccato (e ricalcolato) il libro sbagliato: abort.
            if ((int) $loan['libro_id'] !== $libroId) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prestito non trovato o non restituibile')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $loanId);

            $copiaId = $loan['copia_id'] ? (int) $loan['copia_id'] : null;
            // "Oggi" nel timezone applicativo (M9): a cavallo della mezzanotte
            // date('Y-m-d') in UTC registrerebbe il giorno sbagliato di restituzione
            // e falserebbe il flag di ritardo.
            $dataRestituzione = DateHelper::today();
            // Returned-late flag: a return past the due date is restituito + flag (I4/BUG5).
            // This is the primary quick-return path — without it late returns keep the
            // flag at 0 and Stats/Recensioni undercount late returners.
            $scadenza = (string) ($loan['data_scadenza'] ?? '');
            $ritardo = \App\Support\LibraryCalendar::isPastDue($db, $scadenza, $copiaId, $dataRestituzione) ? 1 : 0;

            // Close the loan
            $stmt = $db->prepare("UPDATE prestiti SET stato = 'restituito', restituito_in_ritardo = ?, data_restituzione = ?, attivo = 0 WHERE id = ? AND attivo = 1");
            $stmt->bind_param('isi', $ritardo, $dataRestituzione, $loanId);
            $stmt->execute();
            $stmt->close();

            // Late fine into the patron ledger in the same transaction (plan §7).
            $lateFineCents = \App\Services\PatronLedger::forDb($db)->chargeLateReturn(
                $loanId,
                isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null
            );

            // Update copy status (only if not in a non-lendable state)
            $copyAvailable = false;
            if ($copiaId) {
                $copyCheckStmt = $db->prepare("SELECT stato FROM copie WHERE id = ? FOR UPDATE");
                $copyCheckStmt->bind_param('i', $copiaId);
                $copyCheckStmt->execute();
                $copyResult = $copyCheckStmt->get_result()->fetch_assoc();
                $copyCheckStmt->close();

                $invalidStates = ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento'];
                if ($copyResult && !in_array($copyResult['stato'], $invalidStates, true)) {
                    $copyRepo = new \App\Models\CopyRepository($db);
                    if (!$copyRepo->updateStatus($copiaId, 'disponibile')) {
                        throw new \RuntimeException(__('Impossibile aggiornare lo stato della copia'));
                    }
                    $copyAvailable = true;
                }
            }

            // Reassign returned copy to next waiting reservation
            // Niente catch locale: la riassegnazione condivide questa transazione e
            // un errore deve propagare al catch esterno per il rollback completo,
            // evitando il commit di uno stato parziale (CRITICAL #157).
            $reassignmentService = null;
            if ($copiaId && $copyAvailable) {
                $reassignmentService = new \App\Services\ReservationReassignmentService($db);
                $reassignmentService->setExternalTransaction(true);
                $reassignmentService->reassignOnReturn($copiaId);
            }

            // Promote the waitlist (Layer 2): a freed unit may convert one or more
            // queued reservations. Loop until none convert — multi-copy frees can
            // promote several. Both queues on every release path (D5/BUG10).
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                // keep promoting while freed capacity converts the next queued reservation
            }

            // Recalculate availability AFTER reassignment + promotion
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, true)) {
                throw new \RuntimeException('Failed to recalculate book availability');
            }

            \App\Support\ActivityLog::recordLoanEvent($db, $loanId, 'loan.returned', $activityBefore, source: 'return');
            $db->commit();

            // Send deferred notifications after commit
            if ($reassignmentService) {
                $reassignmentService->flushDeferredNotifications();
            }
            $reservationManager->flushDeferredNotifications();

            if ($lateFineCents > 0) {
                try {
                    (new \App\Support\NotificationService($db))->sendFineChargedNotification($loanId);
                } catch (\Throwable $e) {
                    SecureLogger::warning('Fine charged notification failed', ['loan_id' => $loanId, 'error' => $e->getMessage()]);
                }
            }

            // Notify wishlist users AFTER commit, only if book has available copies
            try {
                $availStmt = $db->prepare("SELECT copie_disponibili FROM libri WHERE id = ? AND deleted_at IS NULL");
                $availStmt->bind_param('i', $libroId);
                $availStmt->execute();
                $availResult = $availStmt->get_result()->fetch_assoc();
                $availStmt->close();

                if ($availResult && (int)($availResult['copie_disponibili'] ?? 0) > 0) {
                    $notificationService = new \App\Support\NotificationService($db);
                    $notificationService->notifyWishlistBookAvailability($libroId);
                }
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::warning("[returnLoan] Wishlist notify error for book {$libroId}: " . $e->getMessage());
            }

            // Conferma di restituzione all'utente (GAP-1), dopo il commit
            try {
                (new \App\Support\NotificationService($db))->sendLoanReturnedNotification($loanId);
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::warning("[returnLoan] Loan returned notify error for loan {$loanId}: " . $e->getMessage());
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Libro restituito con successo')
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error("[returnLoan] Error for loan {$loanId}: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore durante la restituzione')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Admin cancel a reservation (JSON API for pending loans page).
     */
    public function cancelReservation(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data) || empty($data)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (str_contains($contentType, 'application/json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $reservationId = (int) ($data['reservation_id'] ?? 0);
        // reason arriva dal body e finisce nel template email come {{motivo}}:
        // neutralizza input non scalare e limita la lunghezza (l'escaping HTML
        // avviene al sink in EmailService::replaceVariables).
        $rawReason = $data['reason'] ?? '';
        $reason = is_scalar($rawReason) ? mb_substr(trim((string) $rawReason), 0, 500) : '';

        if ($reservationId <= 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('ID prenotazione non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        if ($scopeDenied = $this->outOfBorrowerScope($db, $response, 'prenotazioni', $reservationId)) {
            return $scopeDenied;
        }
        // Separation of duties, as for every other desk action: an operator who
        // is not an administrator never cancels their own reservation from the
        // desk (the user area has its own cancel path).
        if (\App\Support\SelfDealingGuard::blocksReservation($db, $reservationId)) {
            return $this->selfDealingResponse($response);
        }

        try {
            // ORDINE DI LOCK CANONICO (P3): la riga `libri` per prima, poi
            // `prenotazioni`. Lettura NON bloccante del libro PRIMA di
            // begin_transaction() (lock-first, MVCC, come
            // UserActionsController::cancelReservation): fatta dentro la
            // transazione fisserebbe la read view prima del lock, e la promozione
            // della coda qui sotto deciderebbe la capienza su righe precedenti ai
            // commit avvenuti mentre aspettavamo il libro (un rientro appena
            // registrato resterebbe invisibile fino al prossimo cron). Poi lock
            // nell'ordine libri -> prenotazioni come approveLoan/store/renew (M2).
            $bookLookup = $db->prepare("SELECT libro_id FROM prenotazioni WHERE id = ? AND stato = 'attiva'");
            $bookLookup->bind_param('i', $reservationId);
            $bookLookup->execute();
            $bookRow = $bookLookup->get_result()->fetch_assoc();
            $bookLookup->close();
            if (!$bookRow) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prenotazione non trovata o già annullata')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $libroId = (int) $bookRow['libro_id'];

            $db->begin_transaction();

            // Lock della riga `libri` SENZA filtro deleted_at: l'annullamento di una
            // prenotazione deve sempre poter procedere anche su libro soft-deleted
            // (vedi LoanRepository::close), per non lasciare la coda bloccata.
            // PRIMA statement della transazione: la read view nasce a lock acquisito.
            // CI-SOFT-DELETE-EXEMPT: reservation cancellation must unblock the queue for a deleted book.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockBookStmt->close();

            // Poi lock + ri-verifica della prenotazione. Il JOIN recupera anche
            // destinatario e titolo per la notifica post-commit (M11), come fa
            // rejectLoan; niente filtro deleted_at sul libro (vedi sopra).
            // CI-SOFT-DELETE-EXEMPT: cancellation notification needs the deleted book title for the affected user.
            $stmt = $db->prepare("
                SELECT r.libro_id, r.utente_id, l.titolo as libro_titolo,
                       CONCAT(u.nome, ' ', u.cognome) as utente_nome, u.email as utente_email
                FROM prenotazioni r
                JOIN libri l ON r.libro_id = l.id
                JOIN utenti u ON r.utente_id = u.id
                WHERE r.id = ? AND r.stato = 'attiva'
                FOR UPDATE
            ");
            $stmt->bind_param('i', $reservationId);
            $stmt->execute();
            $result = $stmt->get_result();
            $reservation = $result->fetch_assoc();
            $stmt->close();

            if (!$reservation) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prenotazione non trovata o già annullata')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // The owner may have changed since the scope check above: ask again about the locked row.
            if ($scopeDenied = $this->lockedRowOutOfScope($db, $response, $reservation, 'prenotazioni')) {
                return $scopeDenied;
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadReservationSnapshot($db, $reservationId);

            // Re-verifica TOCTOU: se libro_id è cambiato tra la lettura non bloccante e
            // il lock avremmo bloccato (e ricalcolato) il libro sbagliato: abort.
            if ((int) $reservation['libro_id'] !== $libroId) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Prenotazione non trovata o già annullata')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Dati per la notifica post-commit (M11).
            $userEmail = (string) $reservation['utente_email'];
            $userName = (string) $reservation['utente_nome'];
            $bookTitle = (string) $reservation['libro_titolo'];

            // Cancel the reservation
            $stmt = $db->prepare("UPDATE prenotazioni SET stato = 'annullata' WHERE id = ?");
            $stmt->bind_param('i', $reservationId);
            $stmt->execute();
            $stmt->close();

            // Reorder queue positions for remaining active reservations
            $reorderStmt = $db->prepare("
                SELECT id FROM prenotazioni
                WHERE libro_id = ? AND stato = 'attiva'
                ORDER BY queue_position ASC, id ASC
                FOR UPDATE
            ");
            $reorderStmt->bind_param('i', $libroId);
            $reorderStmt->execute();
            $reorderResult = $reorderStmt->get_result();

            // Two-phase move (stesso pattern di ReservationManager): prima le
            // righe attive vanno su posizioni temporanee fuori intervallo, poi
            // si assegnano le posizioni finali — il trigger BEFORE UPDATE
            // rifiuta i duplicati riga per riga durante il riordino.
            // Offset DINAMICO: un offset fisso può collidere con posizioni
            // residue già oltre l'offset; deve superare sia il MAX attivo sia
            // l'ultima posizione finale assegnata (righe NULL incluse in N).
            $maxStmt = $db->prepare("SELECT COALESCE(MAX(queue_position), 0) FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva'");
            $maxStmt->bind_param('i', $libroId);
            $maxStmt->execute();
            $offset = max((int) $maxStmt->get_result()->fetch_row()[0], (int) $reorderResult->num_rows);
            $maxStmt->close();
            if ($offset > 0) {
                $shiftStmt = $db->prepare("
                    UPDATE prenotazioni
                    SET queue_position = queue_position + ?
                    WHERE libro_id = ? AND stato = 'attiva' AND queue_position IS NOT NULL
                ");
                $shiftStmt->bind_param('ii', $offset, $libroId);
                $shiftStmt->execute();
                $shiftStmt->close();
            }

            $position = 1;
            $updatePos = $db->prepare("UPDATE prenotazioni SET queue_position = ? WHERE id = ?");
            while ($row = $reorderResult->fetch_assoc()) {
                $updatePos->bind_param('ii', $position, $row['id']);
                $updatePos->execute();
                $position++;
            }
            $updatePos->close();
            $reorderStmt->close();

            // Recalculate book availability
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, true)) {
                throw new \RuntimeException('Failed to recalculate book availability');
            }

            // Promote the waitlist: an admin-cancelled reservation frees capacity,
            // and every sibling release path (user cancel, admin edit, reject,
            // cancelPickup, return) immediately converts the next queued
            // reservation — cancelReservation was the only one that left the
            // freed capacity idle until the next maintenance run.
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                // keep promoting while freed capacity converts the next queued reservation
            }

            \App\Support\ActivityLog::recordReservationEvent(
                $db,
                $reservationId,
                'reservation.cancelled',
                $activityBefore,
                source: 'admin'
            );
            $db->commit();

            // Notifiche accodate durante la transazione esterna (P2): inviale ora
            // che il commit è avvenuto, come fa MaintenanceService.
            try {
                $reservationManager->flushDeferredNotifications();
            } catch (\Throwable $flushError) {
                \App\Support\SecureLogger::warning("[cancelReservation] Deferred notification flush failed: " . $flushError->getMessage());
            }

            // Notifica all'utente DOPO il commit (M11): try/catch isolato, un errore
            // di invio non deve far fallire l'annullamento già committato.
            try {
                $notificationService = new \App\Support\NotificationService($db);
                // Fallback del motivo nel locale del DESTINATARIO (#360 parity),
                // non in quello della sessione admin che sta annullando.
                $notificationService->sendReservationCancelledNotification($userEmail, [
                    'utente_nome' => $userName,
                    'libro_titolo' => $bookTitle,
                    'motivo' => $reason !== '' ? $reason : $notificationService->translateInLocale(
                        'Annullata dalla biblioteca',
                        $notificationService->resolveRecipientLocale($userEmail)
                    )
                ]);
            } catch (\Throwable $notifError) {
                \App\Support\SecureLogger::warning("[cancelReservation] Notification error for reservation {$reservationId}: " . $notifError->getMessage());
                // Don't fail - cancellation already committed
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Prenotazione annullata con successo')
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error("[cancelReservation] Error for reservation {$reservationId}: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore durante l\'annullamento della prenotazione')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

}
