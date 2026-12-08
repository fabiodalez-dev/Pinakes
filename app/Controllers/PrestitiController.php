<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\Csv;
use App\Support\DataIntegrity;
use App\Support\NotificationService;
use App\Support\SecureLogger;
use Exception;

/**
 * Controller for managing loans (prestiti) in the admin panel
 *
 * Handles loan listing, creation, approval, return, renewal,
 * and CSV export functionality. Requires staff or admin access.
 *
 * @package App\Controllers
 */
class PrestitiController
{
    /**
     * The create-form redirect for a window with no free copy on every day.
     * When the start day is free, the query also carries the longest loan
     * still possible (LoanWindow::redirectParams()), so the form can say
     * "maximum N days, booked from D" instead of asking staff to wait for a
     * return that is not what blocks them.
     *
     * The due date it proposes is an open day: store() moves a typed due date
     * on a closed day forward, which from the day before the conflict is the
     * blocked day itself. $copyId is the copy the loan is being written for,
     * when one is already chosen (its branch's closures apply); before that
     * the branches lending the title decide, as for a reader's request.
     */
    private function noCapacityRedirect($response, mysqli $db, \App\Services\CapacityService $capacity, int $libroId, string $start, string $end, ?int $copyId = null)
    {
        $blocked = array_filter([$capacity->firstUnavailableDateInRange($libroId, $start, $end)]);
        $query = http_build_query(['error' => 'no_copies_available'] + \App\Support\LoanWindow::redirectParams(
            $start,
            $blocked,
            \App\Support\LibraryCalendar::forDb($db),
            $copyId !== null
                ? \App\Support\LibraryCalendar::branchOfCopy($db, $copyId)
                : \App\Support\LibraryCalendar::requestScope($db, $libroId)
        ));
        return $response->withHeader('Location', url('/admin/loans/create') . '?' . $query)->withStatus(302);
    }

    /**
     * Display the loans list page with filtering and pending loans widget
     *
     * @param Request $request PSR-7 request
     * @param Response $response PSR-7 response
     * @param mysqli $db Database connection
     * @return Response Rendered view
     */
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $repo = new \App\Models\LoanRepository($db);
        $prestiti = $repo->listRecent(100);

        // Get pending loans for the dashboard widget
        $stmt = $db->prepare("
            SELECT p.id, p.libro_id, p.utente_id, p.data_prestito, p.data_scadenza, p.created_at,
                   l.titolo as libro_titolo, l.copertina_url,
                   CONCAT(u.nome, ' ', u.cognome) as utente_nome,
                   " . \App\Models\LoanRepository::scopedBorrowerEmailSql('u') . " as utente_email
            FROM prestiti p
            JOIN libri l ON p.libro_id = l.id
            JOIN utenti u ON p.utente_id = u.id
            WHERE p.stato = 'pendente' AND l.deleted_at IS NULL
            ORDER BY p.created_at DESC
            LIMIT 10
        ");
        $stmt->execute();
        $pending_loans = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        ob_start();
        $prestiti = $prestiti; // Make variable available to included file
        $pending_loans = $pending_loans; // Make pending loans variable available to included file
        require __DIR__ . '/../Views/prestiti/index.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function createForm(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }

        // Retained input from a failed submit or a "save and add another"
        // (shown once, then discarded).
        $old = $_SESSION['loan_form_old'] ?? [];
        if (!is_array($old)) {
            $old = [];
        }
        unset($_SESSION['loan_form_old']);

        // Small helper: resolve a user's display label "Nome Cognome (tessera)".
        $resolveUserLabel = static function (mysqli $db, int $userId): ?array {
            if ($userId <= 0) {
                return null;
            }
            $stmt = $db->prepare("SELECT id, nome, cognome, codice_tessera FROM utenti WHERE id = ? LIMIT 1");
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                return null;
            }
            // The "Me" button targets staff/admin, who often have no library
            // card — only append " (code)" when a card number is actually set,
            // otherwise the label reads "Name Surname ()".
            $row['label'] = full_name($row['nome'] ?? '', $row['cognome'] ?? '')
                . (!empty($row['codice_tessera']) ? ' (' . $row['codice_tessera'] . ')' : '');
            return $row;
        };

        // Pre-fill user info: a ?utente_id query param LOCKS the field (deep link
        // from a user page); a retained value from $old pre-fills but stays editable.
        $queryParams = $request->getQueryParams();
        $queryUserId = $queryParams['utente_id'] ?? null;
        $presetUserId = is_scalar($queryUserId) ? (int) $queryUserId : 0;
        $presetUserName = '';
        $presetUserLocked = false;
        if ($presetUserId > 0) {
            $presetUser = $resolveUserLabel($db, $presetUserId);
            if ($presetUser) {
                $presetUserName = $presetUser['label'];
                $presetUserLocked = true;
            } else {
                $presetUserId = 0;
            }
        } elseif (!empty($old['utente_id'])) {
            $presetUser = $resolveUserLabel($db, (int) $old['utente_id']);
            if ($presetUser) {
                $presetUserId = (int) $old['utente_id'];
                $presetUserName = $presetUser['label'];
            }
        }

        // Retained book (title looked up so the search box shows a label).
        $oldBookId = !empty($old['libro_id']) ? (int) $old['libro_id'] : 0;
        $oldBookTitle = '';
        if ($oldBookId > 0) {
            $bStmt = $db->prepare("SELECT titolo, sottotitolo FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            if ($bStmt) {
                $bStmt->bind_param('i', $oldBookId);
                $bStmt->execute();
                $bRow = $bStmt->get_result()->fetch_assoc();
                $bStmt->close();
                if ($bRow) {
                    $oldBookTitle = trim((string) $bRow['titolo'] . (!empty($bRow['sottotitolo']) ? ' — ' . $bRow['sottotitolo'] : ''));
                } else {
                    $oldBookId = 0;
                }
            }
        }

        // Other retained scalar fields (copy_code is deliberately never retained).
        $oldDataPrestito = isset($old['data_prestito']) ? (string) $old['data_prestito'] : '';
        $oldDataScadenza = isset($old['data_scadenza']) ? (string) $old['data_scadenza'] : '';
        $oldNote = isset($old['note']) ? (string) $old['note'] : '';
        // Checkboxes: on a re-render, absence means unchecked (the browser omits
        // unchecked boxes), so only honour $old when the form was actually submitted.
        $oldSubmitted = $old !== [];
        $oldConsegna = $oldSubmitted ? (isset($old['consegna_immediata']) && $old['consegna_immediata'] === '1') : true;
        $oldPdf = $oldSubmitted ? (isset($old['scarica_pdf']) && $old['scarica_pdf'] === '1') : true;

        // "Me" button: the logged-in staff/admin as a borrower (teacher self-checkout).
        // Offered only to whom the desk would let record it: an administrator, or an
        // operator granted "Prestiti sul proprio account" (SelfDealingGuard, #555).
        $meUserId = 0;
        $meUserName = '';
        if (!empty($_SESSION['user']['id']) && !\App\Support\SelfDealingGuard::blocks((int) $_SESSION['user']['id'])) {
            $me = $resolveUserLabel($db, (int) $_SESSION['user']['id']);
            if ($me) {
                $meUserId = (int) $me['id'];
                $meUserName = $me['label'];
            }
        }

        // Prefill delle date nel timezone APPLICATIVO e con la durata configurata:
        // il vecchio date('Y-m-d') (TZ processo, spesso UTC) mostrava "ieri" dopo
        // mezzanotte, e il '+1 month' della view divergeva dal default server (30gg).
        $defaultDataPrestito = \App\Support\DateHelper::today();
        $loanSettings = new \App\Models\SettingsRepository($db);
        $defaultLoanDays = (new \App\Services\CirculationPolicy($db, $loanSettings))->defaults()->durationDays;
        $allowMultipleLoansSameBook = $loanSettings->allowsMultipleLoansSameBook();
        $defaultDataScadenza = \App\Services\CirculationPolicy::dueDateFor($defaultDataPrestito, $defaultLoanDays, $db);
        // Closed days for the admin pickers (closures calendar), one year ahead.
        $closedDates = \App\Support\LibraryCalendar::forDb($db)->closedDatesBetween($defaultDataPrestito, \App\Support\LibraryCalendar::shift($defaultDataPrestito, 400));
        $loanSubmissionToken = \App\Support\OneTimeFormToken::issue('loan.create');

        ob_start();
        require __DIR__ . '/../Views/prestiti/crea_prestito.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function store(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();

        // CSRF validated by CsrfMiddleware
        // CSRF is intentionally reusable for the session; this additional
        // one-time token makes the non-idempotent loan INSERT replay-safe. PHP's
        // session lock serializes concurrent POSTs, so exactly one request can
        // consume a token even across retries or duplicate browser tabs.
        $submissionToken = $data['loan_submission_token'] ?? null;
        if (!\App\Support\OneTimeFormToken::consume('loan.create', $submissionToken)) {
            return $response->withHeader('Location', url('/admin/loans/create') . '?error=duplicate_submission')->withStatus(302);
        }

        // Preserve the submitted values so a validation/availability error can
        // re-render the form pre-filled instead of wiping everything. Cleared on
        // success below (except the "save and add another" path, which keeps them
        // minus the copy code). csrf_token is regenerated by the view.
        // Keep only the form's scalar fields. Besides avoiding needless session
        // growth, this prevents crafted array values from reaching casts in the
        // subsequent GET and emitting Array-to-string warnings.
        $oldInput = [];
        foreach ([
            'utente_id',
            'libro_id',
            'copy_code',
            'data_prestito',
            'data_scadenza',
            'note',
            'consegna_immediata',
            'scarica_pdf',
            'save_and_new',
        ] as $field) {
            if (isset($data[$field]) && is_scalar($data[$field])) {
                $oldInput[$field] = (string) $data[$field];
            }
        }
        // In sessione senza copy_code/save_and_new: la view non ripopola mai il
        // campo scanner (come da commento in createForm) e i due flag hanno senso
        // solo dentro QUESTA request — trattenerli lasciava un residuo inutile.
        $_SESSION['loan_form_old'] = array_diff_key($oldInput, ['copy_code' => true, 'save_and_new' => true]);

        // Verifica dati obbligatori
        $utente_id = (int) ($oldInput['utente_id'] ?? 0);
        $libro_id = (int) ($oldInput['libro_id'] ?? 0);
        $data_prestito = $oldInput['data_prestito'] ?? '';
        $data_scadenza = $oldInput['data_scadenza'] ?? '';
        $note = trim($oldInput['note'] ?? '') ?: null;

        // Se le date sono vuote, usa i valori di default. "Oggi" nel timezone
        // applicativo (M9): date() userebbe la TZ del processo (spesso UTC).
        if (empty($data_prestito)) {
            $data_prestito = \App\Support\DateHelper::today();
        }

        // Validate the start date before deriving the default deadline. Feeding
        // malformed user input to strtotime() used to normalize ambiguous dates
        // (and could throw on NUL bytes) before the validation below ran.
        if (!\App\Support\DateHelper::isISODateFormat($data_prestito)) {
            return $response->withHeader('Location', url('/admin/loans/create') . '?error=invalid_date_format')->withStatus(302);
        }
        $typedDueDate = !empty($data_scadenza);
        if (!$typedDueDate) {
            // Default loan duration from the circulation rules of this patron
            // and title (fallback: the global loans settings, 30 days).
            $loanDays = (new \App\Services\CirculationPolicy($db))->forLoan($utente_id, $libro_id)->durationDays;
            $startDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $data_prestito);
            if ($startDate === false) {
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=invalid_date_format')->withStatus(302);
            }
            $data_scadenza = \App\Services\CirculationPolicy::dueDateFor($startDate->format('Y-m-d'), $loanDays, $db);
        }

        if ($utente_id <= 0 || $libro_id <= 0) {
            return $response->withHeader('Location', url('/admin/loans/create') . '?error=missing_fields')->withStatus(302);
        }

        // Validazione ISO stretta di ENTRAMBE le date (stessa regola di update()):
        // il vecchio guard `strtotime($a) <= strtotime($b)` con una data non
        // parsabile confrontava int con false in modo booleano e PASSAVA, e
        // l'ambiguità '12/03/2026' veniva letta all'americana (3 dicembre).
        // L'input arriva libero (il campo è data-no-flatpickr), quindi qui è
        // l'unico punto di difesa prima dell'INSERT.
        // F028: un formato non-ISO e un range invertito sono due errori diversi.
        // Separo i codici così l'admin non legge "la scadenza deve essere
        // successiva" quando il vero problema è il formato — con l'indicazione
        // esplicita del formato atteso YYYY-MM-DD.
        if (!\App\Support\DateHelper::isISODateFormat($data_scadenza)) {
            return $response->withHeader('Location', url('/admin/loans/create') . '?error=invalid_date_format')->withStatus(302);
        }

        // La scadenza non può precedere la data di prestito (confronto
        // lessicografico sicuro: entrambe validate Y-m-d qui sopra). Un
        // prestito di un giorno (scadenza = inizio) è lecito, come nel form
        // di modifica e nel calendario del lettore.
        if ($data_scadenza < $data_prestito) {
            return $response->withHeader('Location', url('/admin/loans/create') . '?error=invalid_dates')->withStatus(302);
        }
        if ($typedDueDate) {
            // A typed due date on a closed day moves to the next open day.
            $data_scadenza = \App\Services\CirculationPolicy::dueDateFor($data_scadenza, 0, $db);
        }

        // A newly-created active loan whose entire window is already over is
        // physically open-ended until returned, even if its nominal dates do
        // not overlap a future hold. Reject it at the application boundary so
        // crafted staff POSTs cannot rely on the database trigger as the first
        // (and less actionable) line of defence. Approval uses the same rule.
        if ($data_scadenza < \App\Support\DateHelper::today()) {
            return $response->withHeader('Location', url('/admin/loans/create') . '?error=expired_window')->withStatus(302);
        }

        // Ensure the pickup claim schema before the INSERT and before opening
        // the circulation transaction. On a legacy install, the helper marks
        // rows that already existed as historical and then restores DEFAULT 0;
        // doing this only after creating the new ready loan would incorrectly
        // classify that brand-new row as already announced. Restricted DB
        // users safely fall back to the historical one-shot send.
        $pickupNotificationSchemaAvailable = \App\Support\PickupNotificationSchema::ensure($db);

        // The opt-in "several loans of one title" setting is a plain read. Read
        // inside the transaction it would create the REPEATABLE READ snapshot
        // before the borrower's row lock below, and the active-loan count taken
        // under that lock would then miss a loan another desk committed for the
        // same reader (on another title) while this request waited for the lock.
        // Read here, the transaction's first plain read comes after that lock.
        $multiplicityPolicy = new \App\Support\LoanMultiplicityPolicy($db);
        $multiplicityPolicy->isEnabled();

        $db->begin_transaction();

        try {
            // ORDINE DI LOCK CANONICO: la riga `libri` SEMPRE per prima, poi `prestiti`
            // e `copie` (P3). Tutti gli entry point di creazione/richiesta prestito
            // (store, createReservation, loan) usano questo stesso ordine per evitare
            // deadlock da lock-order inversion.
            $lockStmt = $db->prepare("SELECT id, stato, copie_disponibili FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->bind_param('i', $libro_id);
            $lockStmt->execute();
            $bookResult = $lockStmt->get_result();
            $book = $bookResult ? $bookResult->fetch_assoc() : null;
            $lockStmt->close();

            if (!$book) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=book_not_found')->withStatus(302);
            }

            // The reader's row right after the book's, before the duplicate checks.
            // Taken after them, it deadlocked with a request of the same reader for
            // another title: served from the reader index, a locking check by book
            // AND reader also holds the reader's other reservations and the gap of
            // the next one. Every path that creates or edits a loan or a reservation
            // uses this order: book -> reader -> duplicate checks. The check on
            // prenotazioni is a plain read for the same reason: a queue promotion
            // holds its reservation while it asks for the reader. It needs no lock:
            // reservations of a title change only under that title's lock, and this
            // transaction's snapshot is taken after it.
            // The book lock only excludes requests for the SAME book: this one also
            // keeps two loans of the reader on different books from both passing
            // the limit. Il lock è INCONDIZIONATO (M7): prima viveva nel ramo
            // maxLoans>0, quindi con il default 0 un utente_id inesistente arrivava
            // all'INSERT e moriva sulla FK con un 500 invece di un errore pulito.
            $userLockStmt = $db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
            $userLockStmt->bind_param('i', $utente_id);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();

            // By default the historical borrower/title uniqueness rule remains.
            // The opt-in policy relaxes it only for this staff flow, which always
            // resolves and locks a physical copy before INSERT. Pending/copyless
            // commitments still block, as do active queue reservations below.
            if ($multiplicityPolicy->hasBlockingLoan($libro_id, $utente_id, true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=duplicate_reservation')->withStatus(302);
            }
            $borrowerCommittedCopyIds = $multiplicityPolicy->committedCopyIds($libro_id, $utente_id);

            $dupReservationStmt = $db->prepare("
                SELECT id
                FROM prenotazioni
                WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva'
                LIMIT 1
            ");
            $dupReservationStmt->bind_param('ii', $libro_id, $utente_id);
            $dupReservationStmt->execute();
            if ($dupReservationStmt->get_result()->num_rows > 0) {
                $dupReservationStmt->close();
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=duplicate_reservation')->withStatus(302);
            }
            $dupReservationStmt->close();

            // Borrower scope on the write, not only on the picker: a custom role
            // records loans for reader accounts only, never for an administrator
            // or a Staff account (the app's create delegates here too). Same
            // answer as an account that does not exist.
            if (!\App\Support\Permissions::mayActOnBorrower($db, $utente_id, true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=user_not_found')->withStatus(302);
            }
            // Separation of duties: an operator who is not an administrator
            // never records a loan for their own account (SelfDealingGuard).
            if (\App\Support\SelfDealingGuard::blocks($utente_id)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=' . \App\Support\SelfDealingGuard::ERROR)->withStatus(302);
            }

            // Idoneità utente (M7): esistenza + stato attivo + tessera in corso di
            // validità, verificati sotto il lock della riga utente. Il codice
            // restituito (user_not_found/user_suspended/card_expired) diventa il
            // codice errore della query string.
            $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utente_id, true);
            if ($eligibilityError !== null) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=' . $eligibilityError)->withStatus(302);
            }

            // Circulation rules of this patron and title (CirculationPolicy):
            // loanability and active-loan limits (0 = no limit), counted under
            // the user lock above.
            $circulation = new \App\Services\CirculationPolicy($db);
            $limitError = $circulation->loanLimitError($circulation->forLoan($utente_id, $libro_id), $utente_id);
            if ($limitError !== null) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=' . $limitError)->withStatus(302);
            }

            // Check if loan starts today (immediate loan) or in the future (scheduled loan).
            // "Oggi" nel timezone configurato dell'app, non nel default PHP (UTC in prod):
            // altrimenti vicino a mezzanotte un prestito datato oggi verrebbe trattato come
            // futuro (stesso bug timezone corretto in LoanApprovalController).
            $today = \App\Support\DateHelper::today();
            $loanStartDate = date('Y-m-d', strtotime($data_prestito));
            $isImmediateLoan = ($loanStartDate <= $today);

            // Select a copy for the loan
            // For IMMEDIATE loans: find a copy that is currently 'disponibile'
            // For FUTURE loans: find a copy that has no overlapping active loans in the requested period
            $copyRepo = new \App\Models\CopyRepository($db);
            $selectedCopy = null;

            // OPTIONAL per-copy code (numero_inventario): when supplied, the operator
            // is loaning a SPECIFIC physical copy (e.g. scanned/typed at the desk).
            // Resolve it, verify it belongs to the selected book and is free for the
            // requested period, then force it. When empty, fall through to the normal
            // auto-assign paths below (fully backward compatible).
            $copyCode = trim($oldInput['copy_code'] ?? '');
            if ($copyCode !== '') {
                // Resolve without locking first: borrower/title commitments must
                // be locked before the selected copy to preserve the canonical
                // order. The final copy lock + overlap re-check below is the
                // authority immediately before INSERT.
                // Soft-delete stays covered: the copy_wrong_book check below
                // requires this copy to belong to $libro_id, which was resolved
                // under `deleted_at IS NULL`.
                $codeStmt = $db->prepare("
                    SELECT c.id, c.stato, c.libro_id
                    FROM copie c
                    WHERE c.numero_inventario = ?
                    LIMIT 1
                ");
                $codeStmt->bind_param('s', $copyCode);
                $codeStmt->execute();
                $codeRow = $codeStmt->get_result()->fetch_assoc();
                $codeStmt->close();

                if (!$codeRow) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans/create') . '?error=copy_not_found')->withStatus(302);
                }
                if ((int) $codeRow['libro_id'] !== $libro_id) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans/create') . '?error=copy_wrong_book')->withStatus(302);
                }

                $forcedCopyId = (int) $codeRow['id'];

                // A copy kept for in-house consultation is never lent.
                if ((new \App\Services\CirculationPolicy($db))->isConsultationCopy($forcedCopyId)) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans/create') . '?error=not_loanable')->withStatus(302);
                }

                // Multiple open rows for one borrower/title must represent
                // different physical items even when their date windows do not
                // overlap. The book lock makes this early snapshot race-safe.
                if (in_array($forcedCopyId, $borrowerCommittedCopyIds, true)) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans/create') . '?error=copy_not_available')->withStatus(302);
                }

                // Must be in a lendable state and have no overlapping hold for the period.
                $lendable = !in_array($codeRow['stato'], ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento'], true);
                if ($lendable) {
                    $ovStmt = $db->prepare("
                        SELECT 1 FROM prestiti
                        WHERE copia_id = ?
                          AND data_prestito <= ?
                          AND (stato = 'in_ritardo'
                               OR (stato = 'in_corso' AND data_scadenza < ?)
                               OR data_scadenza >= ?)
                          AND (
                                (attivo = 1 AND stato IN ('in_corso','da_ritirare','prenotato','in_ritardo'))
                                OR (stato = 'pendente' AND copia_id IS NOT NULL)
                          )
                        LIMIT 1
                    ");
                    $ovStmt->bind_param('isss', $forcedCopyId, $data_scadenza, $today, $data_prestito);
                    $ovStmt->execute();
                    if ($ovStmt->get_result()->fetch_row()) {
                        $lendable = false;
                    }
                    $ovStmt->close();
                }

                if (!$lendable) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans/create') . '?error=copy_not_available')->withStatus(302);
                }

                // A forced physical-copy scan must still respect the book-level
                // capacity gate: active prenotazioni do not pin this copia_id, but
                // they reserve one capacity unit for the requested period.
                $capacity = new \App\Services\CapacityService($db);
                if (!$capacity->hasFreeCapacity($libro_id, $data_prestito, $data_scadenza)) {
                    $db->rollback();
                    return $this->noCapacityRedirect($response, $db, $capacity, $libro_id, $data_prestito, $data_scadenza, $forcedCopyId);
                }

                $selectedCopy = ['id' => $forcedCopyId];
            }

            if ($selectedCopy === null) {
                // Single canonical book-level gate: peak daily occupancy, including
                // soft reservations, must leave one slot for every requested day.
                // A raw COUNT of overlapping intervals over-rejects multi-copy books
                // when commitments are disjoint within the requested window.
                $capacity = new \App\Services\CapacityService($db);
                if (!$capacity->hasFreeCapacity($libro_id, $data_prestito, $data_scadenza)) {
                    $db->rollback();
                    return $this->noCapacityRedirect($response, $db, $capacity, $libro_id, $data_prestito, $data_scadenza);
                }

                // Pick a physical copy free for the whole interval. A copy may be
                // physically 'prestato' today yet legitimately reusable for a
                // disjoint future window, so only operationally non-lendable states
                // are excluded here.
                // #384 parity: which of the free copies is bound is decided, not
                // left to the order the engine returns rows in. The request gate
                // (LoanRequestGate::findAssignableInLibraryCopyThrough), the queue
                // promotion and the approval refuse a copy with a preceding
                // commitment and then prefer the one with no later commitment, or
                // whose next one is furthest away, then the lower id. The desk
                // keeps its own lenient rule (the operator may stack a loan onto a
                // date-disjoint earlier one when that is the only copy left), so
                // their hard rule is the first preference here and their ordering
                // follows: whenever they would bind a copy, the desk binds the same.
                $overlapStmt = $db->prepare("
                    SELECT c.id FROM copie c
                    WHERE c.libro_id = ?
                    AND c.stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                    AND " . (new \App\Services\CirculationPolicy($db))->lendableCopySql('c') . "
                    AND NOT EXISTS (
                        SELECT 1 FROM prestiti own
                        WHERE own.copia_id = c.id
                        AND own.libro_id = ?
                        AND own.utente_id = ?
                        AND (
                            (own.attivo = 0 AND own.stato = 'pendente')
                            OR (own.attivo = 1 AND own.stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                        )
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id
                        AND p.data_prestito <= ?
                        AND (p.stato = 'in_ritardo'
                             OR (p.stato = 'in_corso' AND p.data_scadenza < ?)
                             OR p.data_scadenza >= ?)
                        AND (
                            (p.attivo = 1 AND p.stato IN ('in_corso', 'da_ritirare', 'prenotato', 'in_ritardo'))
                            OR (p.stato = 'pendente' AND p.copia_id IS NOT NULL)
                        )
                    )
                    ORDER BY EXISTS (
                        SELECT 1 FROM prestiti prior
                        WHERE prior.copia_id = c.id
                          AND prior.data_prestito <= ?
                          AND (
                              (prior.attivo = 1 AND prior.stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                              OR (prior.attivo = 0 AND prior.stato = 'pendente' AND prior.copia_id IS NOT NULL)
                          )
                    ) ASC,
                    COALESCE((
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
                    LIMIT 1
                ");
                $overlapStmt->bind_param('iiisssss', $libro_id, $libro_id, $utente_id, $data_scadenza, $today, $data_prestito, $data_scadenza, $data_scadenza);
                $overlapStmt->execute();
                $overlapResult = $overlapStmt->get_result();
                $selectedCopy = $overlapResult ? $overlapResult->fetch_assoc() : null;
                $overlapStmt->close();
            }

            if (!$selectedCopy) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=no_copies_available')->withStatus(302);
            }

            // Lock selected copy and re-check overlap to prevent race conditions
            $lockCopyStmt = $db->prepare("SELECT id, stato, libro_id FROM copie WHERE id = ? FOR UPDATE");
            $lockCopyStmt->bind_param('i', $selectedCopy['id']);
            $lockCopyStmt->execute();
            $lockedCopy = $lockCopyStmt->get_result()->fetch_assoc();
            $lockCopyStmt->close();
            if (!$lockedCopy
                || (int) $lockedCopy['libro_id'] !== $libro_id
                || in_array($lockedCopy['stato'], ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento'], true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=copy_not_available')->withStatus(302);
            }

            // The copy is known only now: a due date closed at its branch moves
            // to the branch's next open day, and the longer window is checked
            // again for capacity (the copy overlap check below uses it too).
            $branchDue = \App\Services\CirculationPolicy::dueDateFor($data_scadenza, 0, $db, (int) $selectedCopy['id']);
            if ($branchDue !== $data_scadenza) {
                $branchCapacity = new \App\Services\CapacityService($db);
                if (!$branchCapacity->hasFreeCapacity($libro_id, $data_prestito, $branchDue)) {
                    $db->rollback();
                    return $this->noCapacityRedirect($response, $db, $branchCapacity, $libro_id, $data_prestito, $branchDue, (int) $selectedCopy['id']);
                }
                $data_scadenza = $branchDue;
            }

            // Race condition check to prevent double-booking
            $overlapCopyStmt = $db->prepare("
                SELECT 1 FROM prestiti
                WHERE copia_id = ?
                AND data_prestito <= ?
                AND (stato = 'in_ritardo'
                     OR (stato = 'in_corso' AND data_scadenza < ?)
                     OR data_scadenza >= ?)
                AND ( (attivo = 1 AND stato IN ('in_corso','da_ritirare','prenotato','in_ritardo'))
                      OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL) )
                LIMIT 1
            ");
            $overlapCopyStmt->bind_param('isss', $selectedCopy['id'], $data_scadenza, $today, $data_prestito);
            $overlapCopyStmt->execute();
            $overlapCopy = $overlapCopyStmt->get_result()->fetch_assoc();
            $overlapCopyStmt->close();

            if ($overlapCopy) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=no_copies_available')->withStatus(302);
            }

            $processedBy = null;
            if (isset($_SESSION['user']['id'])) {
                $candidateId = (int) $_SESSION['user']['id'];
                if ($candidateId > 0) {
                    $staffCheck = $db->prepare("SELECT * FROM utenti WHERE id = ? AND stato = 'attivo' LIMIT 1");
                    if ($staffCheck) {
                        $staffCheck->bind_param('i', $candidateId);
                        if ($staffCheck->execute()) {
                            $result = $staffCheck->get_result();
                            if ($result && $result->num_rows > 0) {
                                $processedBy = $candidateId;
                            }
                        }
                        $staffCheck->close();
                    }
                }
            }

            // Inserimento del prestito con copia_id. origine='diretto' (L5): questo
            // è l'unico percorso di creazione diretta da admin — senza il tag
            // esplicito la colonna resterebbe al default 'richiesta' e l'enum
            // 'diretto' non verrebbe mai scritto da nessuno.
            $pickupInsertColumns = $pickupNotificationSchemaAvailable
                ? ', pickup_notification_sent, pickup_notification_claim_token, pickup_notification_last_attempt_at'
                : '';
            $pickupInsertValues = $pickupNotificationSchemaAvailable ? ', 0, NULL, NULL' : '';
            $stmt = $db->prepare("INSERT INTO prestiti
                (libro_id, copia_id, utente_id, data_prestito, data_scadenza, data_restituzione, stato, origine, sanzione, renewals, processed_by, note, attivo, pickup_deadline{$pickupInsertColumns})
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$pickupInsertValues})");

            $data_restituzione = null;

            // Determine loan state based on date and "Consegna immediata" checkbox
            // - Future loans: always 'prenotato' (user will pick up when loan starts)
            // - Immediate loans with checkbox checked: 'in_corso' (book delivered now)
            // - Immediate loans with checkbox unchecked: 'da_ritirare' (user must confirm pickup)
            $consegnaImmediata = ($oldInput['consegna_immediata'] ?? '') === '1';
            $pickupDeadline = null;

            if ($isImmediateLoan) {
                if ($consegnaImmediata) {
                    // Book delivered immediately to user
                    $stato_prestito = 'in_corso';
                    $copyStatus = 'prestato';
                } else {
                    // User must come to pick up the book
                    $stato_prestito = 'da_ritirare';
                    $copyStatus = 'prenotato';
                    // Calculate pickup deadline from settings, basata su $today
                    // (timezone applicativo) per coerenza con la classificazione
                    // immediato/futuro ed evitare lo scarto di un giorno a mezzanotte.
                    $settingsRepo = new \App\Models\SettingsRepository($db);
                    $pickupDays = (int) ($settingsRepo->get('loans', 'pickup_expiry_days', '3') ?? 3);
                    // Open days only (closures calendar); identical to +N days without closures.
                    $pickupDeadline = \App\Support\LibraryCalendar::pickupDeadline($db, $today, $pickupDays, null, (int) $selectedCopy['id']);
                    // Cap alla fine della finestra del prestito (L1), come
                    // approveLoan/activateScheduledLoans: una deadline oltre
                    // data_scadenza permetterebbe di confermare il ritiro di un
                    // prestito già scaduto e terrebbe la copia impegnata oltre
                    // la finestra. Confronto lessicografico sicuro: entrambe
                    // validate Y-m-d sopra.
                    if ($pickupDeadline > $data_scadenza) {
                        $pickupDeadline = $data_scadenza;
                    }
                }
            } else {
                // Future loan - user will pick up when loan period starts
                $stato_prestito = 'prenotato';
                $copyStatus = 'prenotato';
            }

            $origine = 'diretto';
            $sanzione = 0.00;
            $renewals = 0;
            $attivo = 1;

            $stmt->bind_param(
                "iiisssssdiisis",
                $libro_id,
                $selectedCopy['id'],
                $utente_id,
                $data_prestito,
                $data_scadenza,
                $data_restituzione,
                $stato_prestito,
                $origine,
                $sanzione,
                $renewals,
                $processedBy,
                $note,
                $attivo,
                $pickupDeadline
            );
            if (!$stmt->execute()) {
                $db->rollback();
                throw new Exception(__('Errore durante la creazione del prestito: ') . $stmt->error);
            }
            $newLoanId = (int) $db->insert_id;
            $stmt->close();

            // Update copy status based on delivery mode
            $copyRepo->updateStatus($selectedCopy['id'], $copyStatus);



            // Derived availability is part of the write, not best-effort follow-up:
            // commit loan + copy + counters atomically so the public catalogue can
            // never observe a committed loan with stale copie_disponibili.
            $integrity = new DataIntegrity($db);
            $validation = $integrity->validateAndUpdateLoan($newLoanId, insideTransaction: true);
            if (!($validation['success'] ?? false)) {
                throw new \RuntimeException((string) ($validation['message'] ?? 'Loan validation failed'));
            }

            // Recorded inside the transaction (atomic with the insert); the
            // helper swallows its own failures and cannot abort the commit.
            \App\Support\ActivityLog::recordLoanEvent(
                $db,
                $newLoanId,
                'loan.created',
                action: 'inserimento',
                source: 'manual'
            );

            $db->commit();

            // Create in-app notification for new loan
            try {
                $notificationService = new \App\Support\NotificationService($db);

                // Get book and user details for notification
                $infoStmt = $db->prepare("
                    SELECT l.titolo, CONCAT(u.nome, ' ', u.cognome) as utente_nome, p.stato
                    FROM prestiti p
                    JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
                    JOIN utenti u ON p.utente_id = u.id
                    WHERE p.id = ?
                ");
                $infoStmt->bind_param('i', $newLoanId);
                $infoStmt->execute();
                $loanInfo = $infoStmt->get_result()->fetch_assoc();
                $infoStmt->close();

                if ($loanInfo) {
                    $notificationService->createNotification(
                        'general',
                        __('Nuovo prestito creato'),
                        sprintf(__('%s ha preso in prestito "%s"'), $loanInfo['utente_nome'], $loanInfo['titolo']),
                        url('/admin/loans'),
                        $newLoanId
                    );

                    // #14: an admin-created (origine='diretto') loan sent the borrower no
                    // confirmation, unlike the request→approve flow which always emails.
                    // Mirror approveLoan() for the scheduled states. 'in_corso' means the
                    // patron is at the desk right now, so no email is needed there.
                    if (($loanInfo['stato'] ?? '') === 'prenotato') {
                        $notificationService->sendLoanApprovedNotification($newLoanId);
                    } elseif (($loanInfo['stato'] ?? '') === 'da_ritirare') {
                        $notificationService->sendPickupReadyNotification($newLoanId);
                    }
                }
            } catch (\Throwable $e) {
                SecureLogger::warning(__('Notifica prestito fallita'), ['error' => $e->getMessage()]);
            }

            // "Salva e registra un'altra copia": always clear the physical copy.
            // With the opt-in mode enabled, retain the book too so the operator
            // can scan several copies of the same title without repeating search.
            // Strict mode preserves the historical title-reset behaviour.
            if (($oldInput['save_and_new'] ?? '') === '1') {
                $retain = $oldInput;
                unset($retain['copy_code'], $retain['save_and_new']);
                if (!$multiplicityPolicy->isEnabled()) {
                    unset($retain['libro_id']);
                }
                $_SESSION['loan_form_old'] = $retain;
                $redirectUrl = url('/admin/loans/create') . '?created=1';
                $scaricaPdf = ($oldInput['scarica_pdf'] ?? '') === '1';
                if ($consegnaImmediata && $scaricaPdf) {
                    $redirectUrl .= '&pdf=' . (int) $newLoanId;
                }
                return $response->withHeader('Location', $redirectUrl)->withStatus(302);
            }

            // Normal path: clear the retained input and go to the list.
            unset($_SESSION['loan_form_old']);

            // Redirect to list page — PDF download triggered via JS if requested
            $scaricaPdf = ($oldInput['scarica_pdf'] ?? '') === '1';
            $redirectUrl = url('/admin/loans') . '?created=1';
            if ($consegnaImmediata && $scaricaPdf) {
                $redirectUrl .= '&pdf=' . (int) $newLoanId;
            }

            return $response->withHeader('Location', url($redirectUrl))->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            // Se il messaggio di errore contiene un riferimento a un prestito già
            // attivo. Il frammento è quello comune al vecchio testo ("...per questo
            // libro") e al SIGNAL reale dei trigger ("Esiste già un prestito attivo
            // e sovrapposto per questa copia.", L5): così un SIGNAL diventa il
            // redirect dedicato e non un 500.
            if (str_contains($e->getMessage(), 'Esiste già un prestito attivo')) {
                return $response->withHeader('Location', url('/admin/loans/create') . '?error=libro_in_prestito')->withStatus(302);
            } else {
                throw $e;
            }
        }
    }


    public function editForm(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $repo = new \App\Models\LoanRepository($db);
        $prestito = $repo->getById($id);
        if (!$prestito) {
            return $response->withStatus(404);
        }
        // An overdue loan with a fine accruing: moving its due date forward
        // waives that fine (update()), so the form asks for the reason.
        $extensionFine = ['days' => 0, 'cents' => 0, 'enabled' => false];
        if ((int) ($prestito['attivo'] ?? 0) === 1 && in_array((string) ($prestito['stato'] ?? ''), ['in_corso', 'in_ritardo'], true)) {
            $extensionFine = \App\Services\PatronLedger::forDb($db)->previewLateFine($id);
        }
        ob_start();
        require __DIR__ . '/../Views/prestiti/modifica_prestito.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function update(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware
        $repo = new \App\Models\LoanRepository($db);
        $processedBy = $_SESSION['user']['id'] ?? null;
        // Whitelist esplicita dei campi modificabili per prevenire mass assignment.
        // libro_id è SOLO display (cambiarlo scollegherebbe la copia dal libro → I7);
        // data_restituzione/attivo/stato sono gestiti dal form "Registra Restituzione".
        $allowedFields = ['utente_id', 'data_prestito', 'data_scadenza'];
        $updateData = [];
        $invalidDateInput = false;
        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                switch ($field) {
                    case 'utente_id':
                        $updateData[$field] = (int) $data[$field];
                        break;
                    case 'data_prestito':
                    case 'data_scadenza':
                        if (!is_string($data[$field])) {
                            $invalidDateInput = true;
                            break;
                        }
                        $updateData[$field] = $data[$field];
                        break;
                }
            }
        }
        if ($invalidDateInput) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=invalid_date_format')->withStatus(302);
        }
        $updateData['processed_by'] = $processedBy;

        // Lettura NON bloccante della riga corrente: serve libro_id per il lock
        // canonico (P3) e i valori correnti per completare i campi non inviati.
        $check = $db->prepare('SELECT attivo, data_restituzione, libro_id, utente_id, data_prestito, data_scadenza, copia_id FROM prestiti WHERE id=?');
        $check->bind_param('i', $id);
        $check->execute();
        $current = $check->get_result()->fetch_assoc();
        $check->close();
        if (!$current) {
            return $response->withHeader('Location', url('/admin/loans'))->withStatus(302);
        }
        // Borrower scope on the write (Permissions::mayActOnBorrower): a custom
        // role edits (dates, extension) only loans of accounts in its scope.
        if (!\App\Support\Permissions::mayActOnBorrower($db, (int) $current['utente_id'])) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=loan_not_found')->withStatus(302);
        }
        // Rifiuta la modifica di un prestito CHIUSO: editarlo non deve riattivarlo
        // (I1/I2 — BUG1). Un prestito è chiuso se attivo=0 o data_restituzione valorizzata.
        // (Ri-verificato più sotto, sotto lock.)
        if ((int) $current['attivo'] === 0 || $current['data_restituzione'] !== null) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=loan_closed')->withStatus(302);
        }

        $libroId = (int) $current['libro_id'];
        $newUserId = isset($updateData['utente_id']) ? (int) $updateData['utente_id'] : (int) $current['utente_id'];
        $newPrestito = (string) ($updateData['data_prestito'] ?? $current['data_prestito']);
        // Closures calendar: a changed due date on a closed day moves forward.
        // The edit form always submits the field, so the stored value coming
        // back is no change at all and stays as it is, closed day or not.
        $submittedScadenza = isset($updateData['data_scadenza']) && \App\Support\DateHelper::isISODateFormat((string) $updateData['data_scadenza'])
            ? (string) $updateData['data_scadenza']
            : null;
        $dueFromSubmitted = static function (array $row) use ($submittedScadenza, $db): string {
            return $submittedScadenza === substr((string) $row['data_scadenza'], 0, 10)
                ? (string) $row['data_scadenza']
                : \App\Services\CirculationPolicy::dueDateFor((string) $submittedScadenza, 0, $db, $row['copia_id'] !== null ? (int) $row['copia_id'] : null);
        };
        if ($submittedScadenza !== null) {
            $updateData['data_scadenza'] = $dueFromSubmitted($current);
        }
        $newScadenza = (string) ($updateData['data_scadenza'] ?? $current['data_scadenza']);

        // Valida il range date (M6a): una scadenza precedente alla partenza
        // creerebbe un intervallo invertito che nessun predicato di overlap
        // intercetta. Errore dedicato, mai un 500. La parità (prestito a
        // giornata singola) è lecita: createReservation accetta end == start,
        // quindi un rifiuto strettamente esclusivo renderebbe immodificabili
        // i prestiti a giornata nati dal calendario utente.
        // F028 (#335) + strict-ISO (#337): valida entrambe le date in Y-m-d
        // STRETTO senza strtotime, con CODICI D'ERRORE SEPARATI — formato non
        // valido vs range invertito — così l'admin riceve un messaggio azionabile.
        // DateHelper rifiuta date ambigue o inesistenti (2026-02-30) e byte NUL;
        // la ri-validazione sotto lock più in basso applica lo stesso criterio.
        if (!\App\Support\DateHelper::isISODateFormat($newPrestito) || !\App\Support\DateHelper::isISODateFormat($newScadenza)) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=invalid_date_format')->withStatus(302);
        }
        if ($newScadenza < $newPrestito) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=invalid_dates')->withStatus(302);
        }

        // Reassignment resets recipient-specific pickup state. Ensure its
        // optional upgrade columns before opening the circulation transaction;
        // DDL inside the transaction would implicitly commit it. Restricted
        // legacy DB users degrade to recall-only reset until migration 0.7.64.
        $pickupNotificationSchemaAvailable = isset($updateData['utente_id'])
            && \App\Support\PickupNotificationSchema::ensure($db);

        $db->begin_transaction();
        try {
            // ORDINE DI LOCK CANONICO (P3): la riga `libri` PRIMA del prestito,
            // come store/renew/close. Niente filtro deleted_at: la modifica di un
            // prestito esistente deve poter procedere anche su libro soft-deleted
            // (stessa regola dei rientri in LoanRepository::close()).
            // CI-SOFT-DELETE-EXEMPT: editing an existing loan must remain possible after its book is deleted.
            $lockBook = $db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lockBook->bind_param('i', $libroId);
            $lockBook->execute();
            $lockBook->get_result();
            $lockBook->close();

            // Lock del prestito e ri-verifica sotto lock: stato aperto invariato e
            // libro_id non cambiato (TOCTOU sulla lettura non bloccante iniziale).
            // Rilegge anche le DATE correnti: un update concorrente tra la lettura
            // iniziale e questo lock le può aver cambiate, e la finestra "vecchia"
            // del check di capacità qui sotto deve basarsi sui valori realmente
            // salvati, non su quelli pre-transazione (CodeRabbit, PR #337).
            $pickupClaimSelect = $pickupNotificationSchemaAvailable
                ? ', pickup_notification_claim_token, pickup_notification_last_attempt_at'
                : '';
            $lockLoan = $db->prepare(
                'SELECT attivo, data_restituzione, libro_id, copia_id, utente_id, stato, origine, data_prestito, data_scadenza'
                . $pickupClaimSelect
                . ' FROM prestiti WHERE id=? FOR UPDATE'
            );
            $lockLoan->bind_param('i', $id);
            $lockLoan->execute();
            $locked = $lockLoan->get_result()->fetch_assoc();
            $lockLoan->close();
            if (!$locked || (int) $locked['attivo'] === 0 || $locked['data_restituzione'] !== null) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=loan_closed')->withStatus(302);
            }
            // A reassignment locks two utenti rows: the current borrower's (the scope
            // re-check below) and the new borrower's (eligibility + max-loans). Taken
            // old-then-new, two reassignments in opposite directions (A->B and B->A
            // on different books) each held one row and waited for the other: an
            // AB/BA deadlock. Both rows are locked here in ascending id order, so the
            // locking reads that follow only re-enter locks this transaction holds.
            $lockedOwnerId = (int) $locked['utente_id'];
            $targetUserId = isset($updateData['utente_id']) ? (int) $updateData['utente_id'] : $lockedOwnerId;
            if ($targetUserId !== $lockedOwnerId) {
                $userRowsToLock = array_values(array_unique(array_filter(
                    [$lockedOwnerId, $targetUserId],
                    static fn (int $uid): bool => $uid > 0
                )));
                sort($userRowsToLock);
                $orderedUserLock = $db->prepare('SELECT id FROM utenti WHERE id = ? FOR UPDATE');
                foreach ($userRowsToLock as $userRowId) {
                    $orderedUserLock->bind_param('i', $userRowId);
                    $orderedUserLock->execute();
                    $orderedUserLock->get_result();
                }
                $orderedUserLock->close();
            }

            // The owner may have changed since the scope check above (an administrator can
            // hand the loan to a Staff account in between): ask again about the locked row.
            if (!\App\Support\Permissions::mayActOnBorrower($db, $lockedOwnerId, true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=loan_not_found')->withStatus(302);
            }
            if ((int) $locked['libro_id'] !== $libroId) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=loan_update_failed')->withStatus(302);
            }
            // Separation of duties: an operator who is not an administrator
            // neither edits their own loan (extension included) nor hands a
            // loan to their own account.
            $targetUserId = isset($updateData['utente_id']) ? (int) $updateData['utente_id'] : (int) $locked['utente_id'];
            if (\App\Support\SelfDealingGuard::blocks((int) $locked['utente_id'])
                || \App\Support\SelfDealingGuard::blocks($targetUserId)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=' . \App\Support\SelfDealingGuard::ERROR)->withStatus(302);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $id);

            // Ricostruisci i valori effettivi dai dati LOCKATI: i campi non inviati
            // dal form devono completarsi con lo stato corrente reale della riga.
            // Ri-valida il range con gli stessi criteri del pre-check (che resta
            // come fast-fail senza aprire la transazione).
            $newUserId = isset($updateData['utente_id']) ? (int) $updateData['utente_id'] : (int) $locked['utente_id'];
            $newPrestito = (string) ($updateData['data_prestito'] ?? $locked['data_prestito']);
            // Decided again against the locked row: the date or the copy may have
            // changed since the first read.
            if ($submittedScadenza !== null) {
                $updateData['data_scadenza'] = $dueFromSubmitted($locked);
            }
            $newScadenza = (string) ($updateData['data_scadenza'] ?? $locked['data_scadenza']);

            // A pickup sender owns an immutable recipient snapshot while its
            // short claim is live. Do not let a reassignment commit behind that
            // sender and deliver to the previous borrower. An orphaned claim no
            // longer blocks once its lease expires: the reassignment below owns
            // the locked row and clears the stale token atomically.
            if ($newUserId !== (int) $locked['utente_id']
                && $pickupNotificationSchemaAvailable
                && \App\Support\PickupNotificationSchema::isClaimLive(
                    isset($locked['pickup_notification_claim_token'])
                        ? (string) $locked['pickup_notification_claim_token']
                        : null,
                    isset($locked['pickup_notification_last_attempt_at'])
                        ? (string) $locked['pickup_notification_last_attempt_at']
                        : null
                )) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=concurrent_retry')->withStatus(302);
            }
            if (!\App\Support\DateHelper::isISODateFormat($newPrestito) || !\App\Support\DateHelper::isISODateFormat($newScadenza)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=invalid_date_format')->withStatus(302);
            }
            if ($newScadenza < $newPrestito) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=invalid_dates')->withStatus(302);
            }
            // A loan already out (the reader has the book) started in the past
            // or today: a start date after today would make it "in corso" for a
            // period that has not begun. Only a loan not yet collected
            // ('prenotato', 'da_ritirare') can be moved to a later start.
            if (in_array((string) $locked['stato'], ['in_corso', 'in_ritardo'], true)
                && $newPrestito !== substr((string) $locked['data_prestito'], 0, 10)
                && $newPrestito > \App\Support\DateHelper::today()) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=future_start_out')->withStatus(302);
            }
            // F1: actively backdating the due date into the past makes an active
            // 'in_corso' row open-ended for the per-copy overlap trigger, which
            // then rejects the UPDATE with an opaque 'loan_update_failed'. Guard
            // it up front with the same clear error store()/approve() surface,
            // but only when the due date is actually being changed — editing an
            // already-overdue loan's other fields (its due date unchanged and
            // legitimately in the past) must still succeed.
            if ($newScadenza !== (string) $locked['data_scadenza']
                && $newScadenza < \App\Support\DateHelper::today()) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=expired_window')->withStatus(302);
            }

            // Se l'utente cambia, ri-esegui i controlli di store() (M6b): il campo
            // arriva da hidden field e senza ricontrolli permetterebbe di aggirare
            // idoneità e dup-check assegnando il prestito a un altro utente.
            if ($newUserId !== (int) $locked['utente_id']) {
                // Lock the target user's row before the eligibility + max-loans checks, so two
                // concurrent reassignments to the same user can't both pass the COUNT and
                // overshoot max_active_loans_per_user (store() takes the same lock — #12).
                // Already held since the ordered lock above; kept as the explicit guard.
                $newUserLock = $db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
                $newUserLock->bind_param('i', $newUserId);
                $newUserLock->execute();
                $newUserLock->get_result();
                $newUserLock->close();

                // The new borrower must be in the operator's borrower scope, as
                // in store(): a custom role never hands a loan to an
                // administrator or a Staff account.
                if (!\App\Support\Permissions::mayActOnBorrower($db, $newUserId, true)) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans') . '?error=user_not_found')->withStatus(302);
                }

                $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $newUserId, true);
                if ($eligibilityError !== null) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans') . '?error=' . $eligibilityError)->withStatus(302);
                }

                // Reassignment may use the relaxed rule only when this existing
                // loan is already tied to a physical copy. Legacy copyless rows
                // deliberately retain strict title-level uniqueness. Una riga
                // PROMOSSA dalla coda (origine='prenotazione' in prenotato/
                // da_ritirare) resta a sua volta un impegno di coda: riassegnarla
                // in modalità rilassata darebbe al nuovo utente un prestito fisico
                // PIÙ una posizione di coda per lo stesso titolo — lo stato che
                // store()/approveLoan() vietano nella direzione opposta.
                $isQueueCommitment = ($locked['origine'] ?? null) === 'prenotazione'
                    && in_array((string) $locked['stato'], ['prenotato', 'da_ritirare'], true);
                $multiplicityPolicy = new \App\Support\LoanMultiplicityPolicy($db);
                if ($multiplicityPolicy->hasBlockingLoan(
                    $libroId,
                    $newUserId,
                    $locked['copia_id'] !== null && !$isQueueCommitment,
                    $id
                )) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans') . '?error=duplicate_reservation')->withStatus(302);
                }
                $committedCopyIds = $multiplicityPolicy->committedCopyIds($libroId, $newUserId, $id);
                if ($locked['copia_id'] !== null
                    && in_array((int) $locked['copia_id'], $committedCopyIds, true)) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans') . '?error=duplicate_reservation')->withStatus(302);
                }

                // Also block a user who already holds an ACTIVE queue reservation for this
                // book (store()/approveLoan() enforce this too — #10). Without it a reassign
                // leaves the user with both a loan and a queue reservation for the same book,
                // the state the other paths forbid, which confuses queue promotion.
                $resDupStmt = $db->prepare("SELECT id FROM prenotazioni WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva'");
                $resDupStmt->bind_param('ii', $libroId, $newUserId);
                $resDupStmt->execute();
                $hasResDup = $resDupStmt->get_result()->num_rows > 0;
                $resDupStmt->close();
                if ($hasResDup) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans') . '?error=duplicate_reservation')->withStatus(302);
                }

                // Cap prestiti attivi del NUOVO utente (M6): stesso enforcement di
                // store() — senza, la riassegnazione admin aggira silenziosamente
                // max_active_loans_per_user.
                $circulation = new \App\Services\CirculationPolicy($db);
                $limitError = $circulation->loanLimitError($circulation->forExistingLoan($id, $newUserId), $newUserId);
                if ($limitError !== null) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/loans') . '?error=' . $limitError)->withStatus(302);
                }
            }

            // #11: if the loan is being RESCHEDULED, re-check the new dates against
            // overlapping loans + queue reservations vs capacity (renew() does this — update()
            // used to accept any new dates and only recalc counters, silently extending a loan
            // over a queued reservation). Only when the dates actually change.
            // #336: check ONLY the newly-claimed segments — the EXACT set difference
            // new window ∖ old window. Checking the WHOLE new window re-counted
            // commitments that already coexist with the current period (e.g. a
            // queued reservation overlapping the loan), so on a 1-copy book ANY
            // date edit — even shortening the loan — bounced with
            // no_copies_available. Days inside the old window (boundary days
            // included: they are already held by this loan) need no re-check;
            // only genuinely added days need free capacity.
            // Old window from the LOCKED row, not the pre-transaction read.
            $oldPrestito = (string) $locked['data_prestito'];
            $oldScadenza = (string) $locked['data_scadenza'];
            if ($newPrestito !== $oldPrestito || $newScadenza !== $oldScadenza) {
                // Idoneità del prestatario quando la scadenza viene ESTESA (stesso
                // gate di renew(): l'estensione conferisce un beneficio). Se
                // l'utente cambia l'idoneità è già stata verificata sopra (M6b).
                if ($newScadenza > $oldScadenza && $newUserId === (int) $locked['utente_id']) {
                    // Locking read: no patron lock is held on this path, and a
                    // plain read would answer from the snapshot taken above,
                    // blind to a suspension committed since.
                    $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $newUserId, true);
                    if ($eligibilityError !== null) {
                        $db->rollback();
                        return $response->withHeader('Location', url('/admin/loans') . '?error=' . $eligibilityError)->withStatus(302);
                    }
                }
                // Y-m-d strings compare correctly lexicographically (validated
                // strict above); ±1 day via DateTimeImmutable, no TZ ambiguity.
                $dayBefore = static fn (string $ymd): string => (new \DateTimeImmutable($ymd))->modify('-1 day')->format('Y-m-d');
                $dayAfter = static fn (string $ymd): string => (new \DateTimeImmutable($ymd))->modify('+1 day')->format('Y-m-d');
                $claimedWindows = [];
                if ($newPrestito < $oldPrestito) {
                    $claimedWindows[] = [$newPrestito, min($dayBefore($oldPrestito), $newScadenza)];
                }
                if ($newScadenza > $oldScadenza) {
                    $claimedWindows[] = [max($dayAfter($oldScadenza), $newPrestito), $newScadenza];
                }
                $capacity = new \App\Services\CapacityService($db);
                foreach ($claimedWindows as [$claimStart, $claimEnd]) {
                    // Only a later due date can be shortened meaningfully, and its
                    // figures count from the loan's own start.
                    $isExtension = $claimEnd === $newScadenza && $claimStart > $oldScadenza;
                    if (!$capacity->hasFreeCapacity($libroId, $claimStart, $claimEnd, excludePrestitoId: $id)) {
                        $db->rollback();
                        // The loans list explains the refusal with the longest
                        // loan still possible from its start (LoanWindow).
                        $explained = [];
                        if ($isExtension) {
                            $blocked = array_filter([$capacity->firstUnavailableDateInRange($libroId, $claimStart, $claimEnd, null, $id)]);
                            // An open day at the loan's branch: the edit moves
                            // a due date on a closed day forward ($dueFromSubmitted).
                            $explained = \App\Support\LoanWindow::redirectParams(
                                $newPrestito,
                                $blocked,
                                \App\Support\LibraryCalendar::forDb($db),
                                \App\Support\LibraryCalendar::branchOfCopy($db, $locked['copia_id'] !== null ? (int) $locked['copia_id'] : null)
                            );
                        }
                        $query = http_build_query(['error' => 'no_copies_available'] + $explained);
                        return $response->withHeader('Location', url('/admin/loans') . '?' . $query)->withStatus(302);
                    }
                }

                // CapacityService decides at BOOK level. With multiple copies it
                // can report spare capacity even when the physical copy assigned
                // to this loan has another future loan on the added days. The DB
                // trigger would reject the UPDATE later, but only as the generic
                // loan_update_failed. Mirror renew()/bulkExtend() here so the
                // conflict is detected before the write and reported truthfully.
                $copyId = $locked['copia_id'] !== null ? (int) $locked['copia_id'] : null;
                if ($copyId !== null && $claimedWindows !== []) {
                    $applicationToday = \App\Support\DateHelper::today();
                    $copyOverlap = $db->prepare(
                        "SELECT 1 FROM prestiti
                          WHERE copia_id = ? AND id <> ?
                            AND data_prestito <= ?
                            AND (stato = 'in_ritardo'
                                 OR (stato = 'in_corso' AND data_scadenza < ?)
                                 OR data_scadenza >= ?)
                            AND ((attivo = 1 AND stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                                 OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL))
                          LIMIT 1"
                    );
                    foreach ($claimedWindows as [$claimStart, $claimEnd]) {
                        $copyOverlap->bind_param('iisss', $copyId, $id, $claimEnd, $applicationToday, $claimStart);
                        $copyOverlap->execute();
                        if ((bool) $copyOverlap->get_result()->fetch_row()) {
                            $copyOverlap->close();
                            $db->rollback();
                            return $response->withHeader('Location', url('/admin/loans') . '?error=loan_copy_conflict')->withStatus(302);
                        }
                    }
                    $copyOverlap->close();
                }
            }

            // #281 + separation of fines: moving the due date of an OVERDUE loan
            // forward erases the late fine the return would have charged. The
            // fine accrued up to today is written and waived (condono) with a
            // mandatory reason, as a waiver at the return desk is, before the
            // due date changes (the figure is computed from the stored one).
            // A loan that is not overdue, or no fine accruing, is unchanged.
            if ($newScadenza > $oldScadenza
                && in_array((string) $locked['stato'], ['in_corso', 'in_ritardo'], true)
                && \App\Support\LibraryCalendar::isPastDue($db, $oldScadenza, $locked['copia_id'] !== null ? (int) $locked['copia_id'] : null, \App\Support\DateHelper::today())) {
                $extensionLedger = \App\Services\PatronLedger::forDb($db);
                $accrued = $extensionLedger->previewLateFine($id);
                if ($accrued['cents'] > 0) {
                    $extensionReason = trim(is_scalar($data['waive_reason'] ?? null) ? (string) $data['waive_reason'] : '');
                    if ($extensionReason === '') {
                        $db->rollback();
                        return $response->withHeader('Location', url('/admin/loans') . '?error=extension_reason_required&loan_id=' . $id)->withStatus(302);
                    }
                    // A waiver writes to the borrower's ledger: same borrower
                    // scope as the ledger page and the return desk.
                    if (!\App\Support\Permissions::mayActOnBorrower($db, (int) $locked['utente_id'], true)) {
                        $db->rollback();
                        return $response->withHeader('Location', url('/admin/loans') . '?error=user_not_found')->withStatus(302);
                    }
                    $extensionLedger->waiveAccruedOnExtension(
                        $id,
                        $extensionReason,
                        $processedBy !== null ? (int) $processedBy : null
                    );
                }
            }

            // update() del repository non tocca MAI i campi lifecycle (vedi il suo
            // docblock): qui passano solo utente/date/processed_by. I valori
            // effettivi (campo inviato oppure valore corrente) sono passati
            // esplicitamente: i default del repository (utente 0 / oggi) non
            // devono mai scattare su un campo assente dal form.
            $updateData['utente_id'] = $newUserId;
            $updateData['data_prestito'] = $newPrestito;
            $updateData['data_scadenza'] = $newScadenza;
            if (!$repo->update($id, $updateData)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans') . '?error=loan_update_failed')->withStatus(302);
            }

            // #281: LoanRepository::update() deliberately never touches lifecycle
            // columns, and the in_corso -> in_ritardo transition set by the
            // maintenance/integrity jobs is one-way — nothing reverts it. So
            // extending an overdue loan's due date left stato='in_ritardo' stale
            // and the loan kept showing "Overdue". Recompute stato here against
            // the new due date (app timezone, same clock as MaintenanceService),
            // scoped to the physically-out states so 'prenotato'/'da_ritirare'
            // are never affected. When the loan returns to in_corso (extended
            // into the future) also clear the reminder flags so the new window
            // triggers fresh warning/overdue emails.
            // Guard: only recompute when the DUE DATE actually changed. Editing an
            // unrelated field (e.g. only utente_id, or only data_prestito) on a
            // non-overdue in_corso loan must NOT reset warning_sent/overdue_
            // notification_sent to 0 — that would re-arm duplicate 'due soon'
            // emails. A data_prestito-only edit does not affect the overdue clock,
            // so it is intentionally excluded from this guard (do not reuse the
            // combined data_prestito||data_scadenza condition above).
            if ($newScadenza !== (string) $locked['data_scadenza']) {
                $today = \App\Support\DateHelper::today();
                $recalcStato = $db->prepare(
                    "UPDATE prestiti
                        SET stato = CASE WHEN data_scadenza < ? THEN 'in_ritardo' ELSE 'in_corso' END,
                            warning_sent = CASE WHEN data_scadenza < ? THEN warning_sent ELSE 0 END,
                            overdue_notification_sent = CASE WHEN data_scadenza < ? THEN overdue_notification_sent ELSE 0 END,
                            recall_count = 0,
                            last_recall_at = NULL
                      WHERE id = ? AND attivo = 1 AND stato IN ('in_corso', 'in_ritardo')"
                );
                $recalcStato->bind_param('sssi', $today, $today, $today, $id);
                $recalcStato->execute();
                $recalcStato->close();
            }

            if ($newUserId !== (int) $locked['utente_id']) {
                // A recall belongs to the recipient who received it. Reassigning
                // the loan must not carry that recipient's count/cooldown over to
                // the new user, even when the due date itself is unchanged. The
                // ready-for-pickup claim belongs to that recipient too: release
                // it for a da_ritirare row so the hourly retry notifies the new
                // borrower.
                $pickupReset = $pickupNotificationSchemaAvailable
                    ? ",\n                            pickup_notification_sent = CASE WHEN stato = 'da_ritirare' THEN 0 ELSE pickup_notification_sent END,
                            pickup_notification_claim_token = CASE WHEN stato = 'da_ritirare' THEN NULL ELSE pickup_notification_claim_token END,
                            pickup_notification_last_attempt_at = CASE WHEN stato = 'da_ritirare' THEN NULL ELSE pickup_notification_last_attempt_at END"
                    : '';
                $resetRecall = $db->prepare("
                    UPDATE prestiti
                       SET recall_count = 0,
                           last_recall_at = NULL{$pickupReset}
                     WHERE id = ?
                ");
                $resetRecall->bind_param('i', $id);
                $resetRecall->execute();
                $resetRecall->close();
            }

            // #366 residual: rescheduling an open 'prenotato'/'da_ritirare' loan
            // must keep the pickup lifecycle coherent with the NEW window —
            // update() moved the dates but left stato/pickup_deadline untouched,
            // so checkExpiredPickups() culled a just-rescheduled valid loan
            // against its STALE deadline (wrong "pickup expired" email + lost
            // loan), and shrinking data_scadenza below pickup_deadline left an
            // unexpirable hold pinning the copy past its own loan window.
            // Mirror approveLoan()/activateScheduledLoans():
            //   - new start in the future  -> back to 'prenotato', no deadline;
            //   - already 'da_ritirare'    -> re-derive the deadline from today,
            //     capped at the new data_scadenza (L1);
            //   - 'prenotato' whose start has arrived is deliberately NOT
            //     promoted here: the maintenance sweep owns that transition,
            //     with the #366 copy-free guard and the pickup-ready email.
            if (in_array((string) $locked['stato'], ['prenotato', 'da_ritirare'], true)
                && ($newPrestito !== $oldPrestito || $newScadenza !== $oldScadenza)) {
                $todayApp = \App\Support\DateHelper::today();
                if ($newPrestito > $todayApp) {
                    $pickupRecalc = $db->prepare(
                        "UPDATE prestiti SET stato = 'prenotato', pickup_deadline = NULL
                          WHERE id = ? AND attivo = 1 AND stato IN ('prenotato', 'da_ritirare')"
                    );
                    $pickupRecalc->bind_param('i', $id);
                    $pickupRecalc->execute();
                    $pickupRecalc->close();
                } elseif ((string) $locked['stato'] === 'da_ritirare') {
                    $pickupDays = (int) ((new \App\Models\SettingsRepository($db))->get('loans', 'pickup_expiry_days', '3') ?? 3);
                    $pickupDeadline = \App\Support\LibraryCalendar::pickupDeadline($db, $todayApp, $pickupDays, null, !empty($locked['copia_id']) ? (int) $locked['copia_id'] : null);
                    if ($pickupDeadline > $newScadenza) {
                        $pickupDeadline = $newScadenza;
                    }
                    $pickupRecalc = $db->prepare(
                        "UPDATE prestiti SET pickup_deadline = ?
                          WHERE id = ? AND attivo = 1 AND stato = 'da_ritirare'"
                    );
                    $pickupRecalc->bind_param('si', $pickupDeadline, $id);
                    $pickupRecalc->execute();
                    $pickupRecalc->close();
                }
            }

            // Ricalcola la disponibilità (M6c): spostare le date di un 'prenotato'
            // attraverso oggi cambia l'occupazione corrente e lascerebbe
            // copie_disponibili/libri.stato stantii fino al prossimo evento.
            $integrity = new DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                throw new \RuntimeException('Impossibile ricalcolare la disponibilità del libro.');
            }

            \App\Support\ActivityLog::recordLoanEvent($db, $id, 'loan.updated', $activityBefore, source: 'manual');
            $db->commit();

            // An edit that gives days back (a later start, an earlier due date)
            // can make room for a reader already waiting: promote the queue
            // now, as a return or a cancellation does, instead of leaving the
            // freed days idle until the next maintenance run. After the commit
            // and on its own: the manager opens one transaction per promotion
            // (book lock first), and a failure there is logged and left to that
            // maintenance run, never reported as a failed edit — the edit is
            // already stored. Dates compared on their day part (DATE columns).
            $freedDays = substr($newPrestito, 0, 10) > substr($oldPrestito, 0, 10)
                || substr($newScadenza, 0, 10) < substr($oldScadenza, 0, 10);
            if ($freedDays) {
                try {
                    $reservationManager = new ReservationManager($db);
                    for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                        // keep promoting while the freed days convert the next queued reservation
                    }
                    $reservationManager->flushDeferredNotifications();
                } catch (\Throwable $promotionError) {
                    SecureLogger::warning('Loan update queue promotion failed', ['loan_id' => $id, 'libro_id' => $libroId, 'error' => $promotionError->getMessage()]);
                }
            }

            // Estensione manuale della scadenza su un prestito già fuori
            // (in_corso/in_ritardo): informa il lettore come fa renew() — prima
            // questa era l'unica estensione silenziosa. Post-commit e try/catch:
            // un invio fallito non deve invalidare l'update già durevole. Solo
            // quando la scadenza è davvero cambiata IN AVANTI; riprogrammare un
            // 'prenotato'/'da_ritirare' non è un rinnovo.
            // Scelta deliberata: l'edit amministrativo NON incrementa
            // numero_rinnovi e NON applica il tetto max_renewals — è un
            // override del bibliotecario (correzione data, proroga d'ufficio),
            // non un rinnovo del lettore; solo renew() consuma il contatore.
            if ($newScadenza > $oldScadenza
                && in_array((string) $locked['stato'], ['in_corso', 'in_ritardo'], true)) {
                try {
                    $maxRenewals = (new \App\Services\CirculationPolicy($db))->forExistingLoan($id)->maxRenewals;
                    (new NotificationService($db))->sendLoanRenewedNotification($id, $maxRenewals);
                } catch (\Throwable $notifError) {
                    SecureLogger::warning('Loan update renewal notification failed', ['loan_id' => $id, 'error' => $notifError->getMessage()]);
                }
            }
        } catch (\mysqli_sql_exception $e) {
            $db->rollback();
            // A trigger SIGNAL (e.g. I7) surfaces here under STRICT mode — never a 500.
            \App\Support\SecureLogger::error('Loan update failed: ' . $e->getMessage());
            return $response->withHeader('Location', url('/admin/loans') . '?error=loan_update_failed')->withStatus(302);
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('Loan update failed: ' . $e->getMessage());
            return $response->withHeader('Location', url('/admin/loans') . '?error=loan_update_failed')->withStatus(302);
        }
        return $response->withHeader('Location', url('/admin/loans'))->withStatus(302);
    }
    public function close(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        // CSRF validated by CsrfMiddleware
        if (\App\Support\SelfDealingGuard::blocksLoan($db, $id)) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=' . \App\Support\SelfDealingGuard::ERROR)->withStatus(302);
        }
        $repo = new \App\Models\LoanRepository($db);
        // false = prestito inesistente o non chiudibile (guardia di stato H1):
        // segnala invece di fingere il successo. L'audit loan.returned è
        // registrato DENTRO la transazione del repository (snapshot post-lock).
        $operatorId = is_numeric($_SESSION['user']['id'] ?? null) ? (int) $_SESSION['user']['id'] : null;
        if (!$repo->close($id, staffId: $operatorId)) {
            return $response->withHeader('Location', url('/admin/loans') . '?error=loan_not_closable')->withStatus(302);
        }

        // Legacy close endpoint shares the same post-commit notification
        // contract as processReturn/quick return.
        try {
            $notificationService = new NotificationService($db);
            $notificationService->sendLoanReturnedNotification($id);

            $bookStmt = $db->prepare("
                SELECT p.libro_id, l.copie_disponibili
                FROM prestiti p
                JOIN libri l ON l.id = p.libro_id AND l.deleted_at IS NULL
                WHERE p.id = ?
            ");
            $bookStmt->bind_param('i', $id);
            $bookStmt->execute();
            $book = $bookStmt->get_result()->fetch_assoc();
            $bookStmt->close();
            if ($book && (int) $book['copie_disponibili'] > 0) {
                $notificationService->notifyWishlistBookAvailability((int) $book['libro_id']);
            }
        } catch (\Throwable $e) {
            SecureLogger::warning('Legacy close notification failed', ['loan_id' => $id, 'error' => $e->getMessage()]);
        }
        return $response->withHeader('Location', url('/admin/loans'))->withStatus(302);
    }

    public function returnForm(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        // Recupera i dati del prestito
        $stmt = $db->prepare("
            SELECT prestiti.id, prestiti.libro_id, libri.titolo, prestiti.utente_id,
                   CONCAT(utenti.nome, ' ', utenti.cognome) as utente_nome,
                   utenti.email as utente_email, utenti.telefono as utente_telefono,
                   prestiti.data_prestito, prestiti.data_scadenza, prestiti.data_restituzione,
                   prestiti.stato, prestiti.note, prestiti.sanzione
            FROM prestiti
            LEFT JOIN libri ON prestiti.libro_id = libri.id AND libri.deleted_at IS NULL
            LEFT JOIN utenti ON prestiti.utente_id = utenti.id
            WHERE prestiti.id = ?
              AND prestiti.attivo = 1
              AND prestiti.stato IN ('in_corso','in_ritardo')
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 0) {
            return $response->withStatus(404);
        }
        $prestito = $result->fetch_assoc();
        $stmt->close();
        // A plain return of any loan stays possible (the copy has to come back),
        // but an out-of-scope borrower's contact details stay out of reach.
        $this->redactOutOfScopeContact($db, $prestito);

        // Plan §7: the late fine a return today would charge, shown before the
        // operator confirms (with the option to waive it on the spot).
        $finePreview = \App\Services\PatronLedger::forDb($db)->previewLateFine($id);

        ob_start();
        require __DIR__ . '/../Views/prestiti/restituito_prestito.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function processReturn(Request $request, Response $response, mysqli $db, int $id, ?bool $copyConsultation = null): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $nuovo_stato = $data['stato'] ?? '';
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        // The return form posts the note field (prefilled with the stored
        // note); a return without it (quick return by copy code) keeps the
        // note the loan already has instead of erasing it.
        $noteProvided = array_key_exists('note', $data) ? 1 : 0;
        $redirectTo = $this->sanitizeRedirect($data['redirect_to'] ?? null);

        // 'in_ritardo' NON è più un esito di restituzione: un rientro tardivo è
        // 'restituito' + restituito_in_ritardo=1 (I4). Gli unici esiti sono questi.
        $allowed_status = ['restituito', 'manutenzione', 'in_restauro', 'perso', 'danneggiato'];
        if (!in_array($nuovo_stato, $allowed_status)) {
            return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=invalid_status')->withStatus(302);
        }

        // Optional assessed amount for copies declared lost/damaged. Accept a
        // decimal comma from Italian keyboards, but reject negative, malformed
        // or oversized values rather than silently coercing them.
        $penaltyRaw = str_replace(',', '.', trim((string) ($data['sanzione'] ?? '0')));
        if (!in_array($nuovo_stato, ['perso', 'danneggiato'], true)) {
            $penaltyRaw = '0';
        } elseif ($penaltyRaw === '') {
            $penaltyRaw = '0';
        }
        // The amount is mirrored into the patron ledger (chargeLossPenalty), whose
        // entries are bounded by PatronLedger::MAX_AMOUNT_CENTS: refuse anything
        // above it here rather than record a penalty the ledger cannot hold.
        if (preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D', $penaltyRaw) !== 1
            || (int) round((float) $penaltyRaw * 100) > \App\Services\PatronLedger::MAX_AMOUNT_CENTS) {
            return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=invalid_penalty')->withStatus(302);
        }
        $sanzione = number_format((float) $penaltyRaw, 2, '.', '');

        // Late-fine waiver at the desk (plan §7): the operator may waive the
        // fine shown on the return screen, but only with a reason. Checked
        // before any write so a refused waiver leaves the loan open.
        $waiveFine = isset($data['waive_fine']) && is_scalar($data['waive_fine']) && (string) $data['waive_fine'] === '1';
        $waiveReason = trim((string) (is_scalar($data['waive_reason'] ?? null) ? $data['waive_reason'] : ''));
        if ($waiveFine && $waiveReason === '') {
            return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=waiver_reason_required')->withStatus(302);
        }

        // La riparazione NON è un esito di prestito: `prestiti.stato` non ha stati
        // 'manutenzione'/'in_restauro'. Un rientro-con-riparazione chiude il prestito
        // come 'restituito' (a tutti gli effetti il libro è tornato) e devia la COPIA
        // verso lo stato di riparazione (gestito dal match più sotto). Disaccoppiare
        // l'esito-prestito dallo stato-copia tiene coerente il flusso prestiti.
        $loan_stato = in_array($nuovo_stato, ['manutenzione', 'in_restauro'], true)
            ? 'restituito'
            : $nuovo_stato;

        // "Oggi" nel timezone applicativo (M9): con date() (TZ processo, spesso
        // UTC) un rientro poco dopo mezzanotte verrebbe datato al giorno prima.
        $data_restituzione = \App\Support\DateHelper::today();

        // ORDINE DI LOCK CANONICO (P3): determina il libro del prestito con una
        // lettura NON bloccante PRIMA di begin_transaction() (lock-first, MVCC:
        // la read view REPEATABLE READ nasce alla prima consistent read in
        // transazione — anticiparla al pre-lock renderebbe le SELECT non bloccanti
        // successive cieche ai commit concorrenti avvenuti durante l'attesa del
        // lock), poi blocca la riga `libri` PRIMA e infine quella del prestito —
        // stesso ordine di store/approveLoan/renew/close per evitare deadlock con
        // le approvazioni concorrenti sullo stesso libro.
        $lookup = $db->prepare('SELECT libro_id FROM prestiti WHERE id = ?');
        $lookup->bind_param('i', $id);
        $lookup->execute();
        $lrow = $lookup->get_result()->fetch_assoc();
        $lookup->close();
        if (!$lrow) {
            return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=not_returnable')->withStatus(302);
        }
        $libro_id = (int) $lrow['libro_id'];

        // Avvia transazione
        $db->begin_transaction();
        try {
            // Lock della riga `libri`. NIENTE filtro deleted_at (come in
            // LoanRepository::close()): la restituzione deve sempre poter procedere
            // anche su libro soft-deleted — la regola soft-delete governa
            // prestabilità/visibilità, non i rientri.
            // CI-SOFT-DELETE-EXEMPT: a return must release its copy even when the book is deleted.
            $lockBook = $db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lockBook->bind_param('i', $libro_id);
            $lockBook->execute();
            $lockBook->get_result();
            $lockBook->close();

            // Recupera e BLOCCA il prestito: solo un prestito ancora aperto
            // (attivo=1, in_corso/in_ritardo) è restituibile (BUG4/D10 — niente
            // doppia elaborazione, niente TypeError su copia_id nullo).
            $stmt = $db->prepare("
                SELECT libro_id, copia_id, utente_id, stato, data_scadenza
                FROM prestiti
                WHERE id = ? AND attivo = 1 AND stato IN ('in_corso','in_ritardo')
                FOR UPDATE
            ");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            $loan = $result->fetch_assoc();
            $stmt->close();

            if (!$loan) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=not_returnable')->withStatus(302);
            }

            // Separation of duties: an operator who is not an administrator
            // never records the return of their own loan (nor, with it, a
            // waiver or a penalty on their own ledger).
            if (\App\Support\SelfDealingGuard::blocks((int) $loan['utente_id'])) {
                $db->rollback();
                $selfUrl = $redirectTo !== null
                    ? $redirectTo . (str_contains($redirectTo, '?') ? '&' : '?') . 'error=' . \App\Support\SelfDealingGuard::ERROR
                    : '/admin/loans/returned/' . $id . '?error=' . \App\Support\SelfDealingGuard::ERROR;
                return $response->withHeader('Location', url($selfUrl))->withStatus(302);
            }

            // A loss/damage penalty or a fine waiver writes to the borrower's
            // ledger: it needs the same borrower scope as the ledger page
            // (PatronLedgerController), so a custom role cannot charge or waive
            // on an administrator's or a Staff account. A plain return of such a
            // loan still goes through: the copy has to come back.
            if (($waiveFine || $sanzione !== '0.00')
                && !\App\Support\Permissions::mayActOnBorrower($db, (int) $loan['utente_id'], true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=user_not_found')->withStatus(302);
            }

            // Re-verifica TOCTOU: la lettura iniziale era non bloccante per
            // preservare l'ordine di lock canonico; se libro_id fosse cambiato nel
            // frattempo avremmo lockato (e ricalcolato) il libro sbagliato.
            if ((int) $loan['libro_id'] !== $libro_id) {
                throw new \RuntimeException('libro_id del prestito cambiato durante il lock (TOCTOU).');
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $id);

            $copia_id = $loan['copia_id'];
            if ($copyConsultation !== null) {
                // Only the combined copy editor passes this optional argument.
                // Keep the flag in the return's transaction and promotion flow.
                if ($copyConsultation) {
                    throw new \RuntimeException('A physically loaned copy cannot be reserved for consultation.');
                }
                $wasFlag = $db->prepare('SELECT numero_inventario, solo_consultazione FROM copie WHERE id = ? FOR UPDATE');
                $wasFlag->bind_param('i', $copia_id);
                $wasFlag->execute();
                $flagRow = $wasFlag->get_result()->fetch_assoc() ?: [];
                $wasFlag->close();
                if ((int) ($flagRow['solo_consultazione'] ?? 0) === 1) {
                    $flag = $db->prepare('UPDATE copie SET solo_consultazione = 0 WHERE id = ?');
                    $flag->bind_param('i', $copia_id);
                    $flag->execute();
                    $flag->close();
                    // The book history records the flag as the copy editor does.
                    \App\Support\ActivityLog::recordBookEvent(
                        $db,
                        $libro_id,
                        'aggiornamento',
                        'copy',
                        'copy.updated',
                        ['numero_inventario' => $flagRow['numero_inventario'] ?? null, 'solo_consultazione' => 1],
                        ['numero_inventario' => $flagRow['numero_inventario'] ?? null, 'solo_consultazione' => 0],
                        entityId: (int) $copia_id,
                        source: 'manual'
                    );
                }
            }

            // Ritardo: un rientro oltre la scadenza è 'restituito' + flag (I4/BUG5).
            // Confronto lessicografico Y-m-d sicuro. Significativo solo per 'restituito'.
            $scadenza = (string) ($loan['data_scadenza'] ?? '');
            // Late by the calendar, as the fine: a due day closed afterwards is
            // met by a return on the next open day.
            $ritardo = ($loan_stato === 'restituito' && \App\Support\LibraryCalendar::isPastDue($db, $scadenza, $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null, (string) $data_restituzione)) ? 1 : 0;

            // Aggiorna il prestito (state-guard sull'attivo per evitare doppie restituzioni)
            $stmt = $db->prepare("UPDATE prestiti SET stato = ?, data_restituzione = ?, note = IF(? = 1, ?, note), sanzione = ?, attivo = 0, restituito_in_ritardo = ? WHERE id = ? AND attivo = 1");
            $stmt->bind_param("ssissii", $loan_stato, $data_restituzione, $noteProvided, $note, $sanzione, $ritardo, $id);
            $stmt->execute();
            $loanAffected = $stmt->affected_rows;
            $stmt->close();
            if ($loanAffected < 1) {
                // Un'altra richiesta ha già chiuso questo prestito tra la SELECT e l'UPDATE.
                throw new \RuntimeException('Prestito non più restituibile (race).');
            }

            // Patron ledger (plan §7), same transaction as the close: the late
            // fine (idempotent key late:<id>, 0 when fines are disabled) and the
            // amount assessed for a lost/damaged copy (penalty:<id>, mirrored
            // from prestiti.sanzione, which stays the source for emails/audit).
            $ledger = \App\Services\PatronLedger::forDb($db);
            $ledgerStaffId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null;
            $lateFineCents = $ledger->chargeLateReturn($id, $ledgerStaffId);
            $ledger->chargeLossPenalty($id, $ledgerStaffId);
            if ($waiveFine && $lateFineCents > 0) {
                $ledger->waive((int) $loan['utente_id'], $lateFineCents, $waiveReason, $ledgerStaffId, $id);
            }

            // Mappa esito-rientro → stato copia (form di RESTITUZIONE). Le due voci
            // di riparazione chiudono il prestito come 'restituito' ($loan_stato) ma
            // portano la copia fuori circolazione: il ricalcolo disponibilità la
            // esclude e la preserva (DataIntegrity: WHERE stato IN disponibile/
            // prestato/prenotato), così resta in riparazione finché un operatore non
            // la rimette 'disponibile' (CopyController::updateCopy).
            $copia_stato = match ($nuovo_stato) {
                'restituito'   => 'disponibile',
                'manutenzione' => 'manutenzione',
                'in_restauro'  => 'in_restauro',
                'perso'        => 'perso',
                'danneggiato'  => 'danneggiato',
                default        => 'disponibile'
            };

            // Aggiorna lo stato della copia — solo se il prestito porta una copia
            // (updateStatus ha firma int non-nullable: un copia_id nullo darebbe TypeError).
            if ($copia_id !== null) {
                $copyRepo = new \App\Models\CopyRepository($db);
                if ($copia_stato === 'disponibile') {
                    // Stesso guard del gemello JSON returnLoan (LoanApprovalController):
                    // una copia parcheggiata dall'operatore in uno stato curato fuori
                    // circolazione non va forzata a 'disponibile' da una semplice
                    // restituzione. releaseToAvailable() ritorna lo stato EFFETTIVO,
                    // così i rami a valle (wishlist/riassegnazione/promozione vs
                    // riassegnazione degli hold dalla copia morta) vedono la verità.
                    $copia_stato = $copyRepo->releaseToAvailable((int) $copia_id);
                } else {
                    // Esito esplicito del form (perso/danneggiato/manutenzione/
                    // in_restauro): la volontà dell'operatore vince sempre.
                    $copyRepo->updateStatus((int) $copia_id, $copia_stato);
                }
            }

            $integrity = new DataIntegrity($db);

            // Se copia torna disponibile, gestisci notifiche e riassegnazione coda
            if ($copia_stato === 'disponibile') {
                // Wishlist availability notifications are DEFERRED until after the
                // commit (#157): firing them here, inside the transaction, could
                // e-mail users about availability that a later rollback would undo.
                $notifyWishlistForLibroId = $libro_id;

                // Case 3: Reassign returned copy to next waiting reservation (NEW SYSTEM - prestiti table)
                // Niente catch locale qui: una riassegnazione fallita condivide questa
                // transazione e deve propagare al catch esterno per il rollback
                // dell'intera restituzione, evitando il commit di uno stato parziale
                // (CRITICAL #157). Il servizio rilancia in transazione esterna.
                if ($copia_id !== null) {
                    $reassignmentService = new \App\Services\ReservationReassignmentService($db);
                    $reassignmentService->setExternalTransaction(true);
                    $reassignmentService->reassignOnReturn((int) $copia_id);
                }

                // Processa prenotazioni attive per questo libro (Future/Scheduled
                // reservations). Loop finché la capacità liberata converte la
                // prossima prenotazione in coda: una restituzione può liberare più
                // slot di uno (stesso pattern degli altri release-path, D5/BUG10).
                $reservationManager = new \App\Controllers\ReservationManager($db);
                $reservationManager->setExternalTransaction(true); // TXN-003: siamo già in transazione
                for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libro_id); $promoGuard++) {
                    // continua a promuovere finché una prenotazione converte
                }
            } elseif ($copia_id !== null) {
                // Esito perso/danneggiato/riparazione (M1): la copia esce dalla
                // circolazione, ma eventuali ALTRI prestiti futuri sulla stessa
                // copia (prenotato/da_ritirare non sovrapposti, leciti) resterebbero
                // agganciati a una copia morta. Riassegnali subito a un'altra copia,
                // come fa CopyController::updateCopy per lo stesso evento.
                $reassignmentService = new \App\Services\ReservationReassignmentService($db);
                $reassignmentService->setExternalTransaction(true);
                $reassignmentService->reassignAllOnCopyLost((int) $copia_id);
            }

            // Ricalcola le copie disponibili DOPO l'eventuale riassegnazione/conversione
            // delle prenotazioni: solo così copie_disponibili e libri.stato riflettono lo
            // stato finale e un libro restituito torna correttamente prestabile (TXN-002,
            // TXN-005, A2). insideTransaction:true mantiene l'atomicità della transazione.
            if (!$integrity->recalculateBookAvailability($libro_id, insideTransaction: true)) {
                throw new \RuntimeException('Failed to recalculate availability after loan return.');
            }

            // Evento feed dedicato per gli esiti perso/danneggiato (review 0.7.81):
            // registrarli come 'loan.returned' ("Prestito restituito") era
            // fuorviante — il libro NON è tornato. Stessa transazione, stesso
            // snapshot pre-lock (che include la sanzione) del caso restituito.
            $activityEvent = match ($loan_stato) {
                'perso'       => 'loan.lost',
                'danneggiato' => 'loan.damaged',
                default       => 'loan.returned',
            };
            \App\Support\ActivityLog::recordLoanEvent($db, $id, $activityEvent, $activityBefore, source: 'manual');
            $db->commit();

            // Send deferred notifications after commit. Each action is isolated
            // in its own try/catch: the data is already durably committed, so a
            // failure in one flush must NOT prevent the others — otherwise a
            // single send error would silently drop notifications that were
            // already queued and committed.
            // Wishlist availability: only now that the return is durably
            // committed do we tell wishlist watchers the book is back (#157).
            if (isset($notifyWishlistForLibroId)) {
                try {
                    (new NotificationService($db))->notifyWishlistBookAvailability($notifyWishlistForLibroId);
                } catch (\Throwable $e) {
                    SecureLogger::warning('Wishlist availability notification failed', ['error' => $e->getMessage()]);
                }
            }
            if (isset($reassignmentService)) {
                try {
                    $reassignmentService->flushDeferredNotifications();
                } catch (\Throwable $e) {
                    SecureLogger::warning('Reassignment deferred flush failed', ['error' => $e->getMessage()]);
                }
            }
            // P2: la conversione di una prenotazione schedulata è avvenuta in
            // transazione esterna → la notifica reservation_book_available è stata
            // accodata e va inviata ora, dopo il commit.
            if (isset($reservationManager)) {
                try {
                    $reservationManager->flushDeferredNotifications();
                } catch (\Throwable $e) {
                    SecureLogger::warning('Reservation deferred flush failed', ['error' => $e->getMessage()]);
                }
            }

            // Conferma di restituzione all'utente (GAP-1) — solo per restituzioni
            // effettive, non per copie segnate perse/danneggiate.
            if ($loan_stato === 'restituito') {
                try {
                    (new NotificationService($db))->sendLoanReturnedNotification($id);
                } catch (\Throwable $e) {
                    SecureLogger::warning('Loan returned notification failed', ['loan_id' => $id, 'error' => $e->getMessage()]);
                }
                if ($lateFineCents > 0 && !$waiveFine) {
                    try {
                        (new NotificationService($db))->sendFineChargedNotification($id);
                    } catch (\Throwable $e) {
                        SecureLogger::warning('Fine charged notification failed', ['loan_id' => $id, 'error' => $e->getMessage()]);
                    }
                }
            } elseif (in_array($loan_stato, ['perso', 'danneggiato'], true)) {
                try {
                    (new NotificationService($db))->sendLoanCopyOutcomeNotification($id);
                } catch (\Throwable $e) {
                    SecureLogger::warning('Lost/damaged copy notification failed', ['loan_id' => $id, 'error' => $e->getMessage()]);
                }
            }
            $_SESSION['success_message'] = __('Prestito aggiornato correttamente.');
            $successUrl = $redirectTo ?? (url('/admin/loans') . '?updated=1');
            return $response->withHeader('Location', url($successUrl))->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Errore elaborazione restituzione'), ['loan_id' => $id, 'error' => $e->getMessage()]);
            // Deadlock (1213), lock wait timeout (1205) o riga cambiata dopo lo
            // snapshot (1020, MariaDB con innodb_snapshot_isolation): la transazione
            // è stata annullata, ritentare è sicuro e quasi sempre risolve.
            // Un errore dedicato evita il generico "update_failed" che non dice
            // all'operatore che basta ripetere l'operazione.
            $errno = $e instanceof \mysqli_sql_exception ? (int) $e->getCode() : 0;
            $errorCode = in_array($errno, [1020, 1213, 1205], true) ? 'concurrent_retry' : 'update_failed';
            if ($redirectTo) {
                $separator = strpos($redirectTo, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($redirectTo . $separator . 'error=' . $errorCode))->withStatus(302);
            }
            return $response->withHeader('Location', url('/admin/loans/returned/' . $id) . '?error=' . $errorCode)->withStatus(302);
        }
    }

    /**
     * Return a loan identified by the physical copy's code (numero_inventario).
     *
     * Finds the single ACTIVE (attivo=1, in_corso/in_ritardo) loan whose copy has
     * the given inventory code, then closes it through the SAME canonical return
     * path used by the return button (processReturn) — no duplicated return logic.
     */
    public function returnByCode(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $code = trim((string) ($data['numero_inventario'] ?? ''));
        if ($code === '') {
            $_SESSION['error_message'] = __('Inserisci un codice inventario.');
            return $response->withHeader('Location', url('/admin/loans'))->withStatus(302);
        }

        // Resolve the active loan for this copy code. numero_inventario is UNIQUE and
        // only one loan per copy can be active at a time, so at most one row is
        // expected; the ambiguity guard is defence-in-depth. Archived titles
        // remain returnable: soft deletion controls discovery/lending, never
        // the physical return of a copy already outside the library.
        $stmt = $db->prepare("
            SELECT p.id
            FROM prestiti p
            JOIN copie c ON c.id = p.copia_id
            WHERE c.numero_inventario = ?
              AND p.attivo = 1
              AND p.stato IN ('in_corso','in_ritardo')
        ");
        $stmt->bind_param('s', $code);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (count($rows) === 0) {
            $_SESSION['error_message'] = __('Nessun prestito attivo trovato per questo codice copia.');
            return $response->withHeader('Location', url('/admin/loans'))->withStatus(302);
        }
        if (count($rows) > 1) {
            $_SESSION['error_message'] = __('Trovati più prestiti attivi per questo codice: gestiscili manualmente.');
            return $response->withHeader('Location', url('/admin/loans'))->withStatus(302);
        }

        $loanId = (int) $rows[0]['id'];

        // Delegate to the canonical return handler: mark as 'restituito' and send the
        // operator back to the loans list on both success and failure.
        $delegated = $request->withParsedBody([
            'stato'       => 'restituito',
            'redirect_to' => '/admin/loans',
            'csrf_token'  => $data['csrf_token'] ?? '',
        ]);
        return $this->processReturn($delegated, $response, $db, $loanId);
    }

    public function details(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $stmt = $db->prepare("
            SELECT prestiti.*, libri.titolo AS libro_titolo, libri.sottotitolo AS libro_sottotitolo,
                   copie.numero_inventario AS copia_inventario,
                   CONCAT(utenti.nome, ' ', utenti.cognome) AS utente_nome,
                   utenti.email AS utente_email,
                   CONCAT(staff.nome, ' ', staff.cognome) AS processed_by_name
            FROM prestiti
            LEFT JOIN libri ON prestiti.libro_id = libri.id AND libri.deleted_at IS NULL
            LEFT JOIN copie ON prestiti.copia_id = copie.id
            LEFT JOIN utenti ON prestiti.utente_id = utenti.id
            LEFT JOIN utenti staff ON prestiti.processed_by = staff.id
            WHERE prestiti.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 0) {
            return $response->withStatus(404);
        }
        $prestito = $result->fetch_assoc();
        $stmt->close();
        $this->redactOutOfScopeContact($db, $prestito);

        $prestito += \App\Support\LibraryCalendar::loanDates($db, $prestito);
        // Plan §7: fine accruing on an open overdue loan (shown, written only at
        // return) and the late fine already charged on a closed one.
        $ledger = \App\Services\PatronLedger::forDb($db);
        $loanFineAccruedCents = ((int) ($prestito['attivo'] ?? 0) === 1 && in_array((string) ($prestito['stato'] ?? ''), ['in_corso', 'in_ritardo'], true))
            ? (int) $ledger->previewLateFine($id)['cents']
            : 0;
        // Fines module off: the charged fine is not shown (the row stays).
        $loanFineChargedCents = \App\Services\PatronLedger::active($db) ? $ledger->lateFineNetCents($id) : 0;

        ob_start();
        require __DIR__ . '/../Views/prestiti/dettagli_prestito.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Generate and download PDF receipt for a loan
     *
     * @param Request $request PSR-7 request
     * @param Response $response PSR-7 response
     * @param mysqli $db Database connection
     * @param int $id Loan ID
     * @return Response PDF file download
     */
    public function downloadPdf(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        try {
            $loan = (new \App\Models\LoanRepository($db))->getById($id, scopeToBorrower: true);
            if ($loan === null) {
                return $response->withHeader('Location', url('/admin/loans') . '?error=loan_not_found')->withStatus(302);
            }
            $generator = new \App\Support\LoanPdfGenerator($db);
            $pdfContent = $generator->generateFromLoan($loan);

            $filename = 'prestito_' . $id . '_' . date('Ymd') . '.pdf';

            $response->getBody()->write($pdfContent);
            return $response
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}\"; filename*=UTF-8''" . rawurlencode($filename))
                ->withHeader('Content-Length', (string) strlen($pdfContent))
                ->withHeader('Cache-Control', 'no-cache, must-revalidate')
                ->withHeader('Pragma', 'no-cache');

        } catch (\Throwable $e) {
            SecureLogger::error(__('Errore generazione PDF prestito'), [
                'loan_id' => $id,
                'error' => $e->getMessage()
            ]);
            return $response
                ->withHeader('Location', url('/admin/loans/details/' . $id) . '?error=pdf_failed')
                ->withStatus(302);
        }
    }

    /**
     * #281: bulk-extend the due date of several active out-loans at once.
     * Deliberately mirrors the manual Edit-Loan semantics — NOT renew(), which
     * refuses overdue loans and enforces the renewal limit. Uwe's request is
     * precisely to extend loans that are already overdue, so each selected loan
     * that is active and physically out (in_corso / in_ritardo) has its
     * data_scadenza pushed forward by N days and its stato recomputed against
     * the new date; an overdue loan extended into the future stops showing
     * "Overdue" and its reminder flags reset so the new window notifies afresh.
     */
    /**
     * Upper bound on a single bulk-extend batch. Caps how many libri/prestiti
     * rows are held under FOR UPDATE for the whole transaction, so a runaway
     * "select all" can't block concurrent loans/returns/reservations.
     */
    private const BULK_EXTEND_MAX_LOANS = 500;

    public function bulkExtend(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware.

        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['ids'] ?? [])),
            static fn (int $i): bool => $i > 0
        )));
        $days = (int) ($data['days'] ?? 0);

        $backUrl = url('/admin/loans');
        if ($ids === [] || count($ids) > self::BULK_EXTEND_MAX_LOANS || $days < 1 || $days > 365) {
            return $response->withHeader('Location', $backUrl . '?error=bulk_extend_invalid')->withStatus(302);
        }

        $today = \App\Support\DateHelper::today();
        // Prestiti effettivamente estesi, per le conferme email POST-commit
        // (stesso contratto di renew(): mai inviare dentro la transazione).
        $extendedLoanIds = [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        // ORDINE DI LOCK CANONICO (P3), come in close()/renew()/store(): la
        // lettura che determina i libri va fatta NON bloccante e PRIMA di
        // begin_transaction(). La read view REPEATABLE READ nasce alla prima
        // consistent read in transazione, quindi anticiparla dentro la
        // transazione rende cieche ai commit concorrenti TUTTE le SELECT non
        // bloccanti successive — comprese le verifiche di capacità che girano
        // DOPO aver preso i lock e che esistono proprio per vederli. Una
        // prenotazione confermata fra questa scansione e il lock risultava
        // invisibile, e la proroga veniva concessa sopra di essa.
        //
        // Questa lettura era l'unica del controller a violare la convenzione.
        // Nulla di ciò che restituisce viene dato per buono: serve solo a
        // sapere quali libri bloccare, e ogni prestito viene riletto e
        // rivalidato sotto il proprio lock più sotto, esattamente come prima.
        //
        // Its own guard, because it is now outside the transaction and so
        // outside the catch that used to cover it: under this project's mysqli
        // error mode a failing prepare() throws, and moving the read out here
        // would otherwise have turned a handled error into a 500 on the loans
        // list. Same answer as every other failure in this action.
        $expectedBookByLoan = [];
        $bookIds = [];
        try {
            $bookScan = $db->prepare("SELECT id, libro_id, utente_id, attivo, stato FROM prestiti WHERE id IN ($placeholders)");
            if ($bookScan === false) {
                throw new \RuntimeException($db->error);
            }
            $bookScan->bind_param(str_repeat('i', count($ids)), ...$ids);
            $bookScan->execute();
            $bookResult = $bookScan->get_result();
            $selfLoanId = 0;
            while ($row = $bookResult->fetch_assoc()) {
                $loanId = (int) $row['id'];
                $bookId = (int) $row['libro_id'];
                $expectedBookByLoan[$loanId] = $bookId;
                $bookIds[$bookId] = $bookId;
                // Only loans the locked loop below would extend count: one of
                // the operator's own CLOSED loans in the selection is ignored
                // there, so it must not refuse the whole batch here.
                $extendable = (int) $row['attivo'] === 1 && in_array((string) $row['stato'], ['in_corso', 'in_ritardo'], true);
                if ($selfLoanId === 0 && $extendable && \App\Support\SelfDealingGuard::blocks((int) $row['utente_id'])) {
                    $selfLoanId = $loanId;
                }
            }
            $bookScan->close();
        } catch (\Throwable $e) {
            SecureLogger::error('Bulk loan extend failed while gathering the books: ' . $e->getMessage());
            return $response->withHeader('Location', $backUrl . '?error=bulk_extend_failed')->withStatus(302);
        }
        // Separation of duties: a selection holding one of the operator's own
        // loans is refused as a whole (the list names it), as a conflict is.
        if ($selfLoanId > 0) {
            return $response->withHeader('Location', $backUrl . '?' . http_build_query(['error' => \App\Support\SelfDealingGuard::ERROR, 'loan_id' => $selfLoanId]))->withStatus(302);
        }
        sort($bookIds, SORT_NUMERIC);

        $db->begin_transaction();
        try {
            // CI-SOFT-DELETE-EXEMPT: bulk edits serialize existing loans even if a referenced book was deleted.
            $lockBook = $db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            foreach ($bookIds as $bookId) {
                $lockBook->bind_param('i', $bookId);
                $lockBook->execute();
                $lockBook->get_result();
            }
            $lockBook->close();

            // Re-read and lock the eligible rows after their books are locked.
            // Rows closed or moved out of an extendable state meanwhile are
            // intentionally ignored, matching the previous bulk semantics.
            $lockLoans = $db->prepare(
                "SELECT id, libro_id, copia_id, utente_id, data_prestito, data_scadenza
                   FROM prestiti
                  WHERE id IN ($placeholders)
                    AND attivo = 1
                    AND stato IN ('in_corso', 'in_ritardo')
                  ORDER BY id
                  FOR UPDATE"
            );
            $lockLoans->bind_param(str_repeat('i', count($ids)), ...$ids);
            $lockLoans->execute();
            $loanResult = $lockLoans->get_result();
            $loans = [];
            while ($row = $loanResult->fetch_assoc()) {
                $loans[] = $row;
            }
            $lockLoans->close();

            $capacity = new \App\Services\CapacityService($db);
            $copyOverlap = $db->prepare(
                "SELECT 1 FROM prestiti
                  WHERE copia_id = ? AND id <> ?
                    AND data_prestito <= ?
                    AND (stato = 'in_ritardo'
                         OR (stato = 'in_corso' AND data_scadenza < ?)
                         OR data_scadenza >= ?)
                    AND ((attivo = 1 AND stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                         OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL))
                  LIMIT 1"
            );
            $update = $db->prepare(
                "UPDATE prestiti
                    SET data_scadenza = ?,
                        stato = CASE WHEN ? < ? THEN 'in_ritardo' ELSE 'in_corso' END,
                        warning_sent = CASE WHEN ? < ? THEN warning_sent ELSE 0 END,
                        overdue_notification_sent = CASE WHEN ? < ? THEN overdue_notification_sent ELSE 0 END,
                        recall_count = 0,
                        last_recall_at = NULL
                  WHERE id = ? AND attivo = 1 AND stato IN ('in_corso', 'in_ritardo')"
            );

            $extended = 0;
            foreach ($loans as $loan) {
                // Idoneità del prestatario per OGNI prestito esteso (stesso gate
                // di renew(): l'estensione conferisce un beneficio — un utente
                // sospeso o con tessera scaduta non deve trattenere il libro via
                // bulk). Salta SOLO questo prestito, il resto del lotto procede:
                // l'inidoneità di un utente non è un conflitto di capacità.
                if (\App\Support\LoanEligibility::checkUser($db, (int) $loan['utente_id']) !== null) {
                    continue;
                }
                // Borrower scope on the write: a custom role extends only loans
                // of accounts in its scope; the others are skipped like an
                // ineligible borrower.
                if (!\App\Support\Permissions::mayActOnBorrower($db, (int) $loan['utente_id'], true)) {
                    continue;
                }
                // Re-checked under the lock: the loan may have been reassigned
                // to the operator after the scan above.
                if (\App\Support\SelfDealingGuard::blocks((int) $loan['utente_id'])) {
                    $db->rollback();
                    return $response->withHeader('Location', $backUrl . '?' . http_build_query(['error' => \App\Support\SelfDealingGuard::ERROR, 'loan_id' => (int) $loan['id']]))->withStatus(302);
                }
                // An overdue loan with a fine accruing cannot be pushed forward
                // in bulk: that would erase the fine without the reason and the
                // waiver update() records (#56). The whole batch is refused and
                // the loan named, to be extended individually with a reason.
                // Same figure as update(): overdue by the calendar, preview > 0.
                if (\App\Support\LibraryCalendar::isPastDue($db, (string) $loan['data_scadenza'], $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null, $today)
                    && \App\Services\PatronLedger::forDb($db)->previewLateFine((int) $loan['id'], $today)['cents'] > 0) {
                    $db->rollback();
                    return $response->withHeader('Location', $backUrl . '?' . http_build_query(['error' => 'bulk_extend_fine_accruing', 'loan_id' => (int) $loan['id']]))->withStatus(302);
                }
                // null == a capacity/copy conflict: roll the WHOLE batch back so
                // no partial extension is committed (same all-or-nothing contract
                // the tests pin). A thrown error is handled by the outer catch.
                // Before-snapshot inside the lock, so the audit diff shows the
                // pre-extension due date (same event renew() records).
                $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, (int) $loan['id']);
                $conflict = [];
                $applied = $this->applyBulkLoanExtension(
                    $loan,
                    $days,
                    $today,
                    $capacity,
                    $copyOverlap,
                    $update,
                    $expectedBookByLoan,
                    $conflict,
                    $db
                );
                if ($applied === null) {
                    $copyOverlap->close();
                    $update->close();
                    $db->rollback();
                    // Which loan stopped the batch, and how far it could go (LoanWindow).
                    $query = http_build_query(['error' => 'bulk_extend_conflict', 'loan_id' => (int) $loan['id']] + $conflict);
                    return $response->withHeader('Location', $backUrl . '?' . $query)->withStatus(302);
                }
                if ($applied > 0) {
                    \App\Support\ActivityLog::recordLoanEvent($db, (int) $loan['id'], 'loan.renewed', $activityBefore, source: 'manual');
                    $extendedLoanIds[] = (int) $loan['id'];
                }
                $extended += $applied;
            }
            $copyOverlap->close();
            $update->close();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error('Bulk loan extend failed: ' . $e->getMessage());
            return $response->withHeader('Location', $backUrl . '?error=bulk_extend_failed')->withStatus(302);
        }

        // Conferma al lettore per OGNI prestito esteso (review 0.7.81): il bulk
        // era l'unico path di estensione senza email. Post-commit e try/catch
        // PER prestito: un invio fallito non ferma né il batch (già durevole)
        // né le conferme degli altri prestiti.
        if ($extendedLoanIds !== []) {
            $circulation = new \App\Services\CirculationPolicy($db);
            $notifier = new NotificationService($db);
            foreach ($extendedLoanIds as $extendedLoanId) {
                try {
                    $notifier->sendLoanRenewedNotification($extendedLoanId, $circulation->forExistingLoan($extendedLoanId)->maxRenewals);
                } catch (\Throwable $notifError) {
                    SecureLogger::warning('Bulk extend renewal notification failed', ['loan_id' => $extendedLoanId, 'error' => $notifError->getMessage()]);
                }
            }
        }

        return $response->withHeader('Location', $backUrl . '?bulk_extended=' . (int) $extended . '&days=' . $days)->withStatus(302);
    }

    /**
     * Apply one loan's extension inside bulkExtend()'s transaction.
     *
     * @param array<string, mixed>       $loan               locked prestiti row
     * @param array<int, int>            $expectedBookByLoan loan id -> book id snapshot taken before locking
     * @param array<string, int|string> $conflict Out: on a null return, the
     *        longest extension still possible (LoanWindow::renewalRedirectParams()).
     * @return int|null  affected row count (0/1), or null on a capacity/copy conflict (caller rolls back)
     */
    private function applyBulkLoanExtension(
        array $loan,
        int $days,
        string $today,
        \App\Services\CapacityService $capacity,
        \mysqli_stmt $copyOverlap,
        \mysqli_stmt $update,
        array $expectedBookByLoan,
        array &$conflict = [],
        ?\mysqli $db = null
    ): ?int {
        $loanId = (int) $loan['id'];
        $bookId = (int) $loan['libro_id'];
        if (($expectedBookByLoan[$loanId] ?? null) !== $bookId) {
            throw new \RuntimeException('Loan book changed during bulk extension');
        }

        $dueDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $loan['data_scadenza']);
        if ($dueDate === false) {
            throw new \RuntimeException('Invalid due date during bulk extension');
        }
        // Extend from the LATER of today and the current due date. A loan that is
        // already overdue therefore extends from today, so adding N days lands it
        // in the future and clears the "Overdue" status — instead of staying
        // overdue when N is smaller than the overdue gap. A loan not yet due keeps
        // extending from its due date.
        // The due date counts as its usable return day, as for a single renewal:
        // a stored date on a day closed afterwards is due on the next open day.
        // The capacity window below still starts after the stored date (wider).
        $usableDue = $dueDate;
        if ($db !== null) {
            $usable = \DateTimeImmutable::createFromFormat('!Y-m-d', \App\Support\LibraryCalendar::dueDate($db, $dueDate->format('Y-m-d'), $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null));
            if ($usable !== false && $usable > $dueDate) {
                $usableDue = $usable;
            }
        }
        $todayDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        $base = ($todayDate !== false && $todayDate > $usableDue) ? $todayDate : $usableDue;
        // With the connection, a new due date on a closed day moves forward.
        $newDueDate = \App\Services\CirculationPolicy::dueDateFor($base->format('Y-m-d'), $days, $db, $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null);

        // Apply each accepted extension immediately inside the transaction, so the
        // next capacity check sees all earlier proposed extensions too.
        // #336: BOTH gates check the same interval — only the days the extension
        // actually adds (day after the current due date → new due date). The due
        // date itself is already held by this loan, and the copy-overlap check
        // previously scanned the whole loan window while capacity scanned the
        // extension window: two different intervals for one decision (CodeRabbit).
        $extensionStart = $dueDate->modify('+1 day')->format('Y-m-d');
        $currentDue = $dueDate->format('Y-m-d');
        $copyId = $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null;
        if (!$capacity->hasFreeCapacity($bookId, $extensionStart, $newDueDate, excludePrestitoId: $loanId)) {
            $blocked = $capacity->renewalConflictDates($bookId, $loanId, $copyId, $currentDue, $newDueDate);
            $conflict = \App\Support\LoanWindow::renewalRedirectParams($currentDue, $blocked, $base->format('Y-m-d'), $db !== null ? \App\Support\LibraryCalendar::forDb($db) : null, $db !== null ? \App\Support\LibraryCalendar::branchOfCopy($db, $copyId) : null);
            return null;
        }

        if ($copyId !== null) {
            $copyOverlap->bind_param('iisss', $copyId, $loanId, $newDueDate, $today, $extensionStart);
            $copyOverlap->execute();
            if ((bool) $copyOverlap->get_result()->fetch_row()) {
                // The loan's own copy is needed by a later loan: name that day.
                $blocked = $capacity->renewalConflictDates($bookId, $loanId, $copyId, $currentDue, $newDueDate);
                $conflict = \App\Support\LoanWindow::renewalRedirectParams($currentDue, $blocked, $base->format('Y-m-d'), $db !== null ? \App\Support\LibraryCalendar::forDb($db) : null, $db !== null ? \App\Support\LibraryCalendar::branchOfCopy($db, $copyId) : null);
                return null;
            }
        }

        $update->bind_param(
            'sssssssi',
            $newDueDate,
            $newDueDate,
            $today,
            $newDueDate,
            $today,
            $newDueDate,
            $today,
            $loanId
        );
        $update->execute();

        return max(0, $update->affected_rows);
    }

    public function renew(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $redirectTo = $this->sanitizeRedirect($data['redirect_to'] ?? null);

        // Get current loan
        $stmt = $db->prepare("
            SELECT id, libro_id, utente_id, data_scadenza, stato, renewals, attivo, copia_id
            FROM prestiti
            WHERE id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            $stmt->close();
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_found'))->withStatus(302);
        }

        $loan = $result->fetch_assoc();
        $stmt->close();

        // Borrower scope on the write: answer as for a missing loan.
        if (!\App\Support\Permissions::mayActOnBorrower($db, (int) $loan['utente_id'])) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_found'))->withStatus(302);
        }
        // Separation of duties: an operator who is not an administrator never
        // renews their own loan from the desk (SelfDealingGuard).
        if (\App\Support\SelfDealingGuard::blocks((int) $loan['utente_id'])) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=' . \App\Support\SelfDealingGuard::ERROR))->withStatus(302);
        }

        // Check if loan is active
        if ((int) $loan['attivo'] !== 1) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_active'))->withStatus(302);
        }

        // A due day closed after lending remains usable on its next open day,
        // as in the overdue sweep and fines. Check both before and under the
        // loan lock so renewal and the calendar agree on who is actually late.
        $todayApp = \App\Support\DateHelper::today();
        $isLate = in_array($loan['stato'], ['in_corso', 'in_ritardo'], true)
            && \App\Support\LibraryCalendar::isPastDue($db, (string) $loan['data_scadenza'], isset($loan['copia_id']) ? (int) $loan['copia_id'] : null, $todayApp);
        if ($isLate) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_overdue'))->withStatus(302);
        }

        // Un prestito non ancora ritirato (da_ritirare/prenotato/pendente) non è
        // rinnovabile: il rinnovo estende la scadenza di un prestito GIÀ in corso (F2).
        if (in_array($loan['stato'], ['da_ritirare', 'prenotato', 'pendente'], true)) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_picked_up'))->withStatus(302);
        }

        // Borrower eligibility: a suspended / card-expired user must not keep the book via
        // repeated renewals. This is the single-point-eligibility invariant that store(),
        // update()'s reassignment and approveLoan() all enforce — renew() was the one
        // benefit-conferring write path that skipped it.
        $eligibilityError = \App\Support\LoanEligibility::checkUser($db, (int) $loan['utente_id']);
        if ($eligibilityError !== null) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=' . $eligibilityError))->withStatus(302);
        }

        // Check renewal limit (max_renewals configurabile, default 3) — F2.
        // Limit and renewal length come from the circulation rules of this
        // loan's patron and material (CirculationPolicy).
        $renewPolicy = (new \App\Services\CirculationPolicy($db))->forExistingLoan($id);
        $maxRenewals = $renewPolicy->maxRenewals;
        $currentRenewals = (int) $loan['renewals'];
        if ($currentRenewals >= $maxRenewals) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=max_renewals'))->withStatus(302);
        }

        // Durata del rinnovo dalla setting di durata prestito (M5b): il vecchio
        // '+14 days' hardcoded ignorava la configurazione dell'admin.
        $renewDays = $renewPolicy->renewalDays;

        // Calculate proposed new due date for conflict checking
        $currentDueDate = $loan['data_scadenza'];
        $loanCopyId = isset($loan['copia_id']) ? (int) $loan['copia_id'] : null;
        // The renewal counts from the usable return day: a stored due date on
        // a day closed afterwards is due on the next open day, as the late check.
        $usableDueDate = \App\Support\LibraryCalendar::dueDate($db, (string) $currentDueDate, $loanCopyId);
        $proposedNewDueDate = \App\Services\CirculationPolicy::dueDateFor($usableDueDate, $renewDays, $db, $loanCopyId);
        // Optional shorter renewal: the day before a scheduled loan or a
        // reservation, as the refusal below proposes ("Rinnova fino al D").
        // A real day, after the current due date, never past the standard
        // renewal.
        $rawDue = $data['new_due_date'] ?? '';
        $requestedDue = is_string($rawDue) ? trim($rawDue) : '';
        if ($requestedDue !== '' && \App\Support\DateHelper::isISODateFormat($requestedDue)) {
            $requestedDue = \App\Services\CirculationPolicy::dueDateFor($requestedDue, 0, $db, $loanCopyId);
        }
        if (!is_string($rawDue) || ($requestedDue !== '' && !\App\Support\DateHelper::isISODateFormat($requestedDue))) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=invalid_date_format'))->withStatus(302);
        }
        if ($requestedDue !== '' && ($requestedDue <= $usableDueDate || $requestedDue > $proposedNewDueDate)) {
            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=invalid_renewal_date'))->withStatus(302);
        }
        $libroId = (int) $loan['libro_id'];

        // Start transaction BEFORE conflict check to prevent race conditions
        $db->begin_transaction();

        try {
            // ORDINE DI LOCK CANONICO (P3): la riga `libri` per prima (come store e
            // approveLoan), poi il prestito. $libroId proviene dalla lettura iniziale del
            // prestito (il libro di un prestito non cambia mai).
            // CI-SOFT-DELETE-EXEMPT: renewing an ACTIVE loan must work on an archived title too — the copy is physically out and update()/bulkExtend already extend the same loan; soft-delete governs lendability, not loans already running.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockedBook = $lockBookStmt->get_result()->fetch_assoc();
            $lockBookStmt->close();

            // Book row genuinely missing (hard delete — FK should prevent it):
            // nothing to lock, stop. Soft-deleted titles pass: the loan is
            // already out and all the other guards below still apply.
            if (!$lockedBook) {
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . 'error=book_not_found'))->withStatus(302);
            }

            // Lock the loan row to prevent concurrent renewals and re-validate under lock
            $lockLoanStmt = $db->prepare("
                SELECT id, attivo, stato, renewals, data_scadenza, libro_id, copia_id, utente_id
                FROM prestiti WHERE id = ? FOR UPDATE
            ");
            $lockLoanStmt->bind_param('i', $id);
            $lockLoanStmt->execute();
            $lockedLoan = $lockLoanStmt->get_result()->fetch_assoc();
            $lockLoanStmt->close();

            // Re-validate loan state after acquiring lock (may have changed since initial fetch)
            if (!$lockedLoan || (int) $lockedLoan['attivo'] !== 1) {
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_active'))->withStatus(302);
            }
            // Same for the owner: the scope check above ran before the lock.
            if (!\App\Support\Permissions::mayActOnBorrower($db, (int) $lockedLoan['utente_id'], true)) {
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_found'))->withStatus(302);
            }
            if (in_array($lockedLoan['stato'], ['in_corso', 'in_ritardo'], true)
                && \App\Support\LibraryCalendar::isPastDue($db, (string) $lockedLoan['data_scadenza'], isset($lockedLoan['copia_id']) ? (int) $lockedLoan['copia_id'] : null, $todayApp)) {
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_overdue'))->withStatus(302);
            }
            if (in_array($lockedLoan['stato'], ['da_ritirare', 'prenotato', 'pendente'], true)) {
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . 'error=loan_not_picked_up'))->withStatus(302);
            }
            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $id);

            if ((int) $lockedLoan['renewals'] >= $maxRenewals) {
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . 'error=max_renewals'))->withStatus(302);
            }

            // Use the locked values for calculations (in case they changed)
            $currentDueDate = $lockedLoan['data_scadenza'];
            $lockedCopyId = $lockedLoan['copia_id'] !== null ? (int) $lockedLoan['copia_id'] : null;
            $usableDueDate = \App\Support\LibraryCalendar::dueDate($db, (string) $currentDueDate, $lockedCopyId);
            $proposedNewDueDate = \App\Services\CirculationPolicy::dueDateFor($usableDueDate, $renewDays, $db, $lockedCopyId);
            if ($requestedDue !== '') {
                // Re-bound under the lock: the due date may have moved meanwhile.
                if ($requestedDue <= $usableDueDate || $requestedDue > $proposedNewDueDate) {
                    $db->rollback();
                    $errorUrl = $redirectTo ?? url('/admin/loans');
                    $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                    return $response->withHeader('Location', url($errorUrl . $separator . 'error=invalid_renewal_date'))->withStatus(302);
                }
                $proposedNewDueDate = $requestedDue;
            }
            $currentRenewals = (int) $lockedLoan['renewals'];
            // Refresh libro_id from locked loan to ensure consistency (la riga `libri` è
            // già stata lockata sopra con lo stesso id all'inizio della transazione).
            $libroId = (int) $lockedLoan['libro_id'];

            // Check if renewal conflicts with other reservations/loans
            // Extension is allowed if:
            // 1. No other reservations/loans overlap with the extension period, OR
            // 2. Another copy is available for those overlapping reservations
            // #336 (same fix as bulkExtend/update): the claimed window starts the
            // day AFTER the current due date — the due date itself is already
            // held by this loan, so starting at $currentDueDate double-counted
            // that day and bounced renewals over commitments that only touch it.
            $extensionStart = date('Y-m-d', strtotime($currentDueDate . ' +1 day'));
            $extensionEnd = $proposedNewDueDate;
            $copiaId = $lockedLoan['copia_id'] !== null ? (int) $lockedLoan['copia_id'] : null;

            $capacity = new \App\Services\CapacityService($db);
            // A refusal names the longest renewal still possible (LoanWindow),
            // and which loan it is about, so the page can offer "renew until D".
            // The offered "renew until D" counts from the usable return day, the
            // same base the renewal bound above accepts.
            $explainRefusal = static function (array $blocked) use ($id, $currentDueDate, $usableDueDate, $db, $copiaId): string {
                return http_build_query(['error' => 'extension_conflicts', 'loan_id' => $id]
                    + \App\Support\LoanWindow::renewalRedirectParams((string) $currentDueDate, $blocked, $usableDueDate, \App\Support\LibraryCalendar::forDb($db), \App\Support\LibraryCalendar::branchOfCopy($db, $copiaId)));
            };
            if (!$capacity->hasFreeCapacity($libroId, $extensionStart, $extensionEnd, excludePrestitoId: $id)) {
                $blocked = $capacity->renewalConflictDates($libroId, $id, $copiaId, (string) $currentDueDate, $extensionEnd);
                $db->rollback();
                $errorUrl = $redirectTo ?? url('/admin/loans');
                $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                return $response->withHeader('Location', url($errorUrl . $separator . $explainRefusal($blocked)))->withStatus(302);
            }

            // Overlap-check sulla COPIA del prestito rinnovato (M5c): il check di
            // capacità sopra è a livello LIBRO e con ≥2 copie non vede un impegno
            // schedulato proprio sulla stessa copia nel periodo di estensione.
            // Predicato #157 completo (prestito attivo O pendente-con-copia),
            // escludendo il prestito corrente: senza questo check l'UPDATE farebbe
            // scattare il SIGNAL del trigger → catch-all → errore generico invece
            // del conflitto di estensione dedicato.
            if ($copiaId !== null) {
                $copyOvlStmt = $db->prepare("
                    SELECT 1 FROM prestiti
                    WHERE copia_id = ? AND id <> ?
                    AND data_prestito <= ?
                    AND (stato = 'in_ritardo'
                         OR (stato = 'in_corso' AND data_scadenza < ?)
                         OR data_scadenza >= ?)
                    AND ( (attivo = 1 AND stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                          OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL) )
                    LIMIT 1
                ");
                $copyOvlStmt->bind_param('iisss', $copiaId, $id, $extensionEnd, $todayApp, $extensionStart);
                $copyOvlStmt->execute();
                $hasCopyOverlap = (bool) $copyOvlStmt->get_result()->fetch_row();
                $copyOvlStmt->close();
                if ($hasCopyOverlap) {
                    $blocked = $capacity->renewalConflictDates($libroId, $id, $copiaId, (string) $currentDueDate, $extensionEnd);
                    $db->rollback();
                    // The loan's own copy is needed by a later loan: name that day.
                    $errorUrl = $redirectTo ?? url('/admin/loans');
                    $separator = strpos($errorUrl, '?') === false ? '?' : '&';
                    return $response->withHeader('Location', url($errorUrl . $separator . $explainRefusal($blocked)))->withStatus(302);
                }
            }

            // All checks passed - proceed with renewal
            $newDueDate = $proposedNewDueDate;
            $newRenewalCount = $currentRenewals + 1;

            // Update loan — azzera pickup_deadline così il cron checkExpiredPickups
            // non scade un prestito già in corso e rinnovato (F2). Azzera anche i
            // flag di notifica (M5a): la nuova scadenza deve ricevere il suo
            // promemoria e l'eventuale sollecito, altrimenti un prestito rinnovato
            // dopo il warning non verrebbe mai più avvisato. Arrivano qui solo
            // prestiti non in ritardo per isPastDue(): un vecchio stato 'in_ritardo'
            // con la nuova scadenza futura non lo correggerebbe nessun altro.
            $updateStmt = $db->prepare("
                UPDATE prestiti
                SET data_scadenza = ?, renewals = ?, stato = 'in_corso', pickup_deadline = NULL,
                    warning_sent = 0, overdue_notification_sent = 0,
                    recall_count = 0, last_recall_at = NULL
                WHERE id = ?
            ");
            $updateStmt->bind_param("sii", $newDueDate, $newRenewalCount, $id);
            $updateStmt->execute();
            $updateStmt->close();

            // Validate and update loan status (insideTransaction: true — TXN-001:
            // siamo dentro la transazione aperta a inizio renew())
            $integrity = new DataIntegrity($db);
            $validationResult = $integrity->validateAndUpdateLoan($id, insideTransaction: true);
            if (!$validationResult['success']) {
                SecureLogger::warning(__('Validazione prestito fallita'), ['loan_id' => $id, 'message' => $validationResult['message']]);
            }

            \App\Support\ActivityLog::recordLoanEvent($db, $id, 'loan.renewed', $activityBefore, source: 'manual');
            $db->commit();
            $_SESSION['success_message'] = __('Prestito rinnovato correttamente. Nuova scadenza: %s', format_date($newDueDate, false, '/'));

            // Conferma al lettore con la NUOVA scadenza, DOPO il commit: prima
            // il rinnovo era l'unica transizione benefica senza email — se lo
            // faceva il bibliotecario al banco, l'utente non lo sapeva proprio.
            try {
                (new \App\Support\NotificationService($db))->sendLoanRenewedNotification($id, $maxRenewals);
            } catch (\Throwable $notifError) {
                SecureLogger::warning(__('Notifica rinnovo prestito fallita'), ['loan_id' => $id, 'error' => $notifError->getMessage()]);
            }

            $successUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($successUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($successUrl . $separator . 'renewed=1'))->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Rinnovo prestito fallito'), ['loan_id' => $id, 'error' => $e->getMessage()]);

            $errorUrl = $redirectTo ?? url('/admin/loans');
            $separator = strpos($errorUrl, '?') === false ? '?' : '&';
            return $response->withHeader('Location', url($errorUrl . $separator . 'error=renewal_failed'))->withStatus(302);
        }
    }

    private function sanitizeRedirect(?string $path): ?string
    {
        // Shared same-origin validator (AuthController/LanguageController use
        // it too): refuses '//host', '/\host' and control characters such as
        // '/<TAB>/host', which browsers strip and resolve to '//host'.
        $local = \App\Support\SafeRedirect::localPath($path);
        if ($local === null || str_contains($local, '://')) {
            return null; // avoid absolute URLs or protocols anywhere in the value
        }

        // Collapse multiple slashes to avoid traversal quirks
        $normalized = preg_replace('#/+#', '/', $local);
        return $normalized ?: null;
    }

    /**
     * Export loans to CSV file download
     *
     * Generates a UTF-8 CSV file with loan data, optionally filtered
     * by status. Supports multiple states via comma-separated query param.
     *
     * @param Request $request PSR-7 request with optional ?stati=in_corso,restituito
     * @param Response $response PSR-7 response
     * @param mysqli $db Database connection
     * @return Response CSV file download with Content-Disposition header
     */
    public function exportCsv(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }

        // Get status filter from query params
        $queryParams = $request->getQueryParams();
        $statiParam = $queryParams['stati'] ?? '';
        $validStates = ['pendente', 'prenotato', 'da_ritirare', 'in_corso', 'in_ritardo', 'restituito', 'perso', 'danneggiato', 'annullato', 'scaduto'];

        // Parse and validate requested states
        $requestedStates = [];
        if (!empty($statiParam)) {
            $requestedStates = array_filter(
                explode(',', $statiParam),
                fn($s) => in_array(trim($s), $validStates, true)
            );
            $requestedStates = array_map('trim', $requestedStates);
        }

        // Build the WHERE clause for status filter
        $whereClause = '';
        $params = [];
        if (!empty($requestedStates)) {
            $placeholders = implode(',', array_fill(0, count($requestedStates), '?'));
            $whereClause = "WHERE p.stato IN ($placeholders)";
            $params = $requestedStates;
        }

        // Query loans with full details. The borrower's email is blank for
        // an account outside the operator's borrower scope (a custom role
        // never exports an administrator's or a Staff account's address).
        // CI-SOFT-DELETE-EXEMPT: an export of the loans is a record of what was lent; a loan keeps its title when the book is archived afterwards.
        $sql = "SELECT
                    p.id,
                    p.libro_id,
                    p.copia_id,
                    p.attivo,
                    l.titolo AS libro_titolo,
                    CONCAT(u.nome, ' ', u.cognome) AS utente_nome,
                    " . \App\Models\LoanRepository::scopedBorrowerEmailSql('u') . " AS utente_email,
                    p.data_prestito,
                    p.data_scadenza,
                    p.data_restituzione,
                    p.stato,
                    p.renewals,
                    p.note,
                    p.sanzione,
                    c.numero_inventario AS copia_inventario,
                    CONCAT(staff.nome, ' ', staff.cognome) AS processed_by_name
                FROM prestiti p
                LEFT JOIN libri l ON p.libro_id = l.id
                LEFT JOIN utenti u ON p.utente_id = u.id
                LEFT JOIN copie c ON p.copia_id = c.id
                LEFT JOIN utenti staff ON p.processed_by = staff.id
                $whereClause
                ORDER BY p.id DESC";

        // Execute query with prepared statement if we have filters
        if (!empty($params)) {
            $stmt = $db->prepare($sql);
            $types = str_repeat('s', count($params));
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            $stmt->close();
        } else {
            $result = $db->query($sql);
            if ($result === false) {
                SecureLogger::error(__('Errore export CSV'), ['error' => $db->error]);
            }
        }
        $loans = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $loans[] = $row;
            }
            $result->free();
        }

        // The due date the loans list shows: for a loan still out or awaiting
        // pickup, the first open day when the stored one is closed
        // (LibraryCalendar::loanDates()). One branch read for the whole export.
        \App\Support\LibraryCalendar::primeCopyBranches($db, array_map(static fn (array $r): int => (int) ($r['copia_id'] ?? 0), $loans));
        foreach ($loans as $index => $loan) {
            $loans[$index]['data_scadenza'] = \App\Support\LibraryCalendar::loanDates($db, $loan)['effective_due_at'] ?? $loan['data_scadenza'];
        }

        // Generate CSV content
        $output = fopen('php://temp', 'r+');

        // Formula-injection protection is handled by the writer (formulaPrefix "'"):
        // fields starting with =, +, -, @ are prefixed to neutralise CSV injection.
        $writer = Csv::writerToStream($output, ',', "'");

        // CSV header with i18n
        $writer->insertOne([
            __('ID'),
            __('Libro'),
            __('Utente'),
            __('Email'),
            __('Data Prestito'),
            __('Data Scadenza'),
            __('Data Restituzione'),
            __('Stato'),
            __('Rinnovi'),
            __('N. Inventario'),
            __('Elaborato da'),
            __('Note'),
            __('Sanzione')
        ]);

        // Status translations (shared helper in helpers.php)

        // CSV data rows
        foreach ($loans as $loan) {
            $stato = translate_loan_status($loan['stato']);
            $writer->insertOne([
                $loan['id'],
                $loan['libro_titolo'] ?? '',
                $loan['utente_nome'] ?? '',
                $loan['utente_email'] ?? '',
                $loan['data_prestito'] ? format_date($loan['data_prestito'], false, '/') : '',
                $loan['data_scadenza'] ? format_date($loan['data_scadenza'], false, '/') : '',
                $loan['data_restituzione'] ? format_date($loan['data_restituzione'], false, '/') : '',
                $stato,
                $loan['renewals'] ?? 0,
                $loan['copia_inventario'] ?? '',
                $loan['processed_by_name'] ?? '',
                $loan['note'] ?? '',
                // Importo addebitato per copie perse/danneggiate, come registrato
                // (decimale con punto, neutro rispetto al locale del CSV).
                $loan['sanzione'] ?? '0.00'
            ]);
        }

        // Get CSV content
        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        // Prepend UTF-8 BOM for Excel compatibility with accented characters
        $csvContent = "\xEF\xBB\xBF" . $csvContent;

        // Generate filename with date
        $filename = 'prestiti_' . date('Y-m-d_His') . '.csv';

        // Return CSV response
        $response->getBody()->write($csvContent);
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-cache, must-revalidate')
            ->withHeader('Pragma', 'no-cache');
    }

    /**
     * #360: manual recall (sollecito) for a single overdue loan — JSON endpoint
     * behind the "Invia Sollecito" button on the loan detail page.
     */
    public function sendRecall(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        if ($blocked = $this->catalogueModeJsonGuard($response)) {
            return $blocked;
        }
        // CSRF validated by CsrfMiddleware.

        $result = (new NotificationService($db))->sendManualRecall($id);

        $response->getBody()->write((string) json_encode([
            'success' => (bool) $result['success'],
            'message' => (string) $result['message'],
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * #360: bulk recall — sends the sollecito email to every selected loan that
     * is genuinely overdue. Mirrors bulkExtend()'s form-POST + redirect-flash
     * shape; per-loan claims live in NotificationService::sendManualRecall(),
     * so a loan that isn't overdue, has no email, or fails to send is skipped
     * (counted) without aborting the batch.
     */
    /**
     * Upper bound on one synchronous bulk-recall batch. Each loan is a real
     * SMTP send inside this HTTP request, so the cap must stay small enough
     * not to trip max_execution_time (same rationale as the 20-item cap on
     * /admin/books/bulk-enrich/start). Larger overdue backlogs are what the
     * automatic recall scheduler is for.
     */
    private const BULK_RECALL_MAX_LOANS = 50;

    /**
     * A bulk action is synchronous, but it must not monopolize the PHP worker.
     * This budget is checked before each send, so once the elapsed time crosses
     * it the loop stops starting new sends and reports the remainder as skipped;
     * combined with the single bounded attempt per recipient (sendManualRecall
     * with retries=0), it caps the aggregate work.
     *
     * Residual, transport-level: under the SMTP driver PHPMailer's own Timeout
     * bounds a single send; under the 'mail' driver PHP's mail() hands off to
     * the local MTA and cannot be timed out from PHP — a misconfigured/hung
     * local MTA can therefore block one send past this budget. That is the same
     * exposure every synchronous email in the app has, not specific to bulk
     * recall; the only full fix is moving sends to an async queue, which is out
     * of scope here.
     */
    private const BULK_RECALL_TIME_BUDGET_SECONDS = 15.0;

    public function bulkRecall(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware.

        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['ids'] ?? [])),
            static fn (int $i): bool => $i > 0
        )));

        $backUrl = url('/admin/loans');
        if ($ids === [] || count($ids) > self::BULK_RECALL_MAX_LOANS) {
            return $response->withHeader('Location', $backUrl . '?error=bulk_recall_invalid')->withStatus(302);
        }

        $service = new NotificationService($db);
        $sent = 0;
        $skipped = 0;
        $startedAt = hrtime(true);
        $total = count($ids);
        foreach ($ids as $index => $loanId) {
            $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
            if ($elapsedSeconds >= self::BULK_RECALL_TIME_BUDGET_SECONDS) {
                $skipped += $total - $index;
                break;
            }

            // The interactive single-loan endpoint keeps its retry policy. In a
            // bulk HTTP request use one bounded attempt per recipient: repeating
            // the same SMTP failure up to 50 times would exceed the request SLA.
            $result = $service->sendManualRecall($loanId, 1, 0);
            if ($result['success']) {
                $sent++;
            } else {
                $skipped++;
            }
        }

        return $response
            ->withHeader('Location', $backUrl . '?bulk_recalled=' . $sent . '&bulk_recall_skipped=' . $skipped)
            ->withStatus(302);
    }

    /**
     * #360: email the loan receipt PDF to the loan's user — JSON endpoint
     * behind the "Invia Ricevuta via Email" button on the loan detail page.
     * The attached document is the same one downloadPdf() serves.
     */
    public function emailPdf(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardStaffAccess($response)) {
            return $guard;
        }
        if ($blocked = $this->catalogueModeJsonGuard($response)) {
            return $blocked;
        }
        // CSRF validated by CsrfMiddleware.

        $result = (new NotificationService($db))->sendLoanReceiptEmail($id);

        $response->getBody()->write((string) json_encode([
            'success' => (bool) $result['success'],
            'message' => (string) $result['message'],
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Blank the borrower's contact fields of a loan row when the borrower is
     * outside the operator's loan-desk scope (Permissions::mayActOnBorrower):
     * a custom role sees an administrator's or Staff account's loan to return
     * the copy, never that account's email or phone.
     *
     * @param array<string, mixed> $row
     */
    private function redactOutOfScopeContact(mysqli $db, array &$row): void
    {
        if (\App\Support\Permissions::mayActOnBorrower($db, (int) ($row['utente_id'] ?? 0))) {
            return;
        }
        foreach (['utente_email', 'utente_telefono', 'utente_indirizzo'] as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = '';
            }
        }
    }

    private function guardStaffAccess(Response $response): ?Response
    {
        $role = $_SESSION['user']['tipo_utente'] ?? '';
        if (!\App\Support\Permissions::can('loans.manage')) {
            return $response->withStatus(403);
        }
        return null;
    }

    /**
     * #360: refuse the loan email/recall JSON endpoints in catalogue mode, the
     * same intent bulkRecall's route enforces with a redirect. Loans are
     * disabled in catalogue mode, so a lingering row must not still trigger a
     * patron email through the single-item AJAX endpoints. Returns a JSON body
     * (these are fetch() endpoints) instead of a redirect.
     */
    private function catalogueModeJsonGuard(Response $response): ?Response
    {
        if (!\App\Support\ConfigStore::isCatalogueMode()) {
            return null;
        }
        $response->getBody()->write((string) json_encode([
            'success' => false,
            'message' => __('Funzione non disponibile in modalità catalogo.'),
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
    }
}
