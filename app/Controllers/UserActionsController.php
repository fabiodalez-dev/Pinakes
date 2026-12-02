<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use App\Controllers\ReservationManager;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as SlimResponse;

class UserActionsController
{
    public function reservationsPage(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);
        }
        $uid = (int) $user['id'];

        // Richieste di prestito in sospeso.
        // CI-SOFT-DELETE-EXEMPT: un 'pendente' promosso dalla coda TIENE una copia
        // (copia_id) anche se il libro è stato archiviato nel frattempo — i
        // solleciti per quell'impegno continuano (deliberato), quindi l'utente
        // deve poterlo vedere e annullare, col titolo REALE (stessa
        // convenzione di mobile ed email — CI-SOFT-DELETE-EXEMPT: impegno
        // proprio dell'utente); le richieste nude su libri archiviati, che
        // non impegnano nulla, restano nascoste dal predicato sotto.
        $sql = "SELECT pr.id, pr.libro_id, pr.data_prestito, pr.data_scadenza, pr.stato, pr.created_at,
                       l.titolo, l.copertina_url
                FROM prestiti pr
                LEFT JOIN libri l ON l.id = pr.libro_id
                WHERE pr.utente_id = ? AND pr.stato = 'pendente'
                  AND (l.deleted_at IS NULL OR pr.copia_id IS NOT NULL)
                ORDER BY pr.created_at DESC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $pendingRequests = [];
        while ($r = $res->fetch_assoc()) {
            $r['titolo'] = $r['titolo'] ?? __('Titolo non disponibile');
            $pendingRequests[] = $r;
        }
        $stmt->close();

        // Prestiti in corso (include prenotato=scheduled, in_corso=active, in_ritardo=overdue).
        // CI-SOFT-DELETE-EXEMPT: un prestito ATTIVO resta un impegno reale anche
        // dopo l'archiviazione del libro — le email di sollecito/scadenza per
        // quel prestito continuano (deliberato), quindi nasconderlo qui faceva
        // ricevere solleciti per un prestito invisibile. Il filtro deleted_at
        // e col titolo REALE (convenzione unica con mobile ed email —
        // CI-SOFT-DELETE-EXEMPT: prestito proprio dell'utente, che per
        // quel titolo riceve anche i solleciti).
        $sql = "SELECT pr.id, pr.libro_id, pr.copia_id, pr.data_prestito, pr.data_scadenza, pr.stato, pr.pickup_deadline,
                       l.titolo, l.copertina_url,
                       EXISTS(SELECT 1 FROM recensioni r WHERE r.libro_id = pr.libro_id AND r.utente_id = ?) as has_review
                FROM prestiti pr
                LEFT JOIN libri l ON l.id = pr.libro_id
                WHERE pr.utente_id = ? AND pr.attivo = 1 AND pr.stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo')
                ORDER BY pr.data_prestito ASC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ii', $uid, $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $activePrestiti = [];
        while ($r = $res->fetch_assoc()) {
            $r['titolo'] = $r['titolo'] ?? __('Titolo non disponibile');
            // The last day to collect a ready loan, as the reader app shows it.
            $r['effective_pickup_deadline'] = $r['stato'] === 'da_ritirare'
                ? \App\Support\LibraryCalendar::effectivePickupDeadline(
                    $db,
                    $r['pickup_deadline'] !== null ? (string) $r['pickup_deadline'] : null,
                    $r['data_scadenza'] !== null ? (string) $r['data_scadenza'] : null,
                    $r['copia_id'] !== null ? (int) $r['copia_id'] : null
                )
                : null;
            $activePrestiti[] = $r + \App\Support\LibraryCalendar::loanDates($db, $r);
        }
        $stmt->close();

        // Prenotazioni attive
        $sql = "SELECT p.id, p.libro_id, p.data_prenotazione, p.data_scadenza_prenotazione, p.queue_position, p.stato,
                       l.titolo, l.copertina_url
                FROM prenotazioni p JOIN libri l ON l.id=p.libro_id
                WHERE p.utente_id=? AND p.stato='attiva' AND l.deleted_at IS NULL ORDER BY p.data_prenotazione DESC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $items = [];
        while ($r = $res->fetch_assoc()) {
            $items[] = $r;
        }
        $stmt->close();

        // Storico prestiti (ultimi 20) - tutti i prestiti conclusi, inclusi
        // annullati e scaduti (prima sparivano dallo storico). Questi non hanno
        // data_restituzione: ordina sul momento di chiusura (updated_at) così
        // un annullamento recente non finisce in fondo alla lista.
        $sql = "SELECT pr.id, pr.libro_id, pr.data_prestito, pr.data_restituzione, pr.stato,
                       l.titolo, l.copertina_url,
                       EXISTS(SELECT 1 FROM recensioni r WHERE r.libro_id = pr.libro_id AND r.utente_id = ?) as has_review
                FROM prestiti pr
                JOIN libri l ON l.id = pr.libro_id AND l.deleted_at IS NULL
                WHERE pr.utente_id = ? AND pr.attivo = 0 AND pr.stato IN ('restituito','perso','danneggiato','annullato','scaduto')
                ORDER BY COALESCE(pr.data_restituzione, pr.updated_at) DESC, pr.data_prestito DESC
                LIMIT 20";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ii', $uid, $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $pastPrestiti = [];
        while ($r = $res->fetch_assoc()) {
            $pastPrestiti[] = $r;
        }
        $stmt->close();

        // Le mie recensioni
        $sql = "SELECT r.*, l.titolo as libro_titolo, l.copertina_url as libro_copertina
                FROM recensioni r
                JOIN libri l ON l.id = r.libro_id AND l.deleted_at IS NULL
                WHERE r.utente_id = ?
                ORDER BY r.created_at DESC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $myReviews = [];
        while ($r = $res->fetch_assoc()) {
            $myReviews[] = $r;
        }
        $stmt->close();

        $title = 'I miei prestiti - Biblioteca';
        ob_start();
        require __DIR__ . '/../Views/profile/reservations.php';
        $content = ob_get_clean();
        require __DIR__ . '/../Views/frontend/layout.php';
        return $response;
    }

    public function cancelLoan(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withStatus(401);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $loanId = (int) ($data['loan_id'] ?? 0);
        if ($loanId <= 0) {
            return $response->withStatus(422);
        }
        $uid = (int) $user['id'];

        // ORDINE DI LOCK CANONICO (P3, M2): risolvi libro_id con una lettura
        // NON bloccante PRIMA di begin_transaction() (lock-first, MVCC: la read
        // view REPEATABLE READ nasce alla prima consistent read in transazione —
        // anticiparla al pre-lock renderebbe le SELECT non bloccanti successive,
        // promozione coda inclusa, cieche ai commit concorrenti avvenuti durante
        // l'attesa del lock), blocca la riga `libri` PRIMA e solo dopo il prestito
        // — stesso pattern di cancelReservation qui sotto. Lockare prima la
        // riga prestiti incrocerebbe i lock con i percorsi di creazione/
        // approvazione (che vanno libri -> prestiti) causando deadlock.
        // Note: 'pendente' has attivo=0, 'prenotato'/'da_ritirare' have attivo=1.
        // 'da_ritirare' (approved, waiting for pickup) must be user-cancellable too
        // (#381): its copy is held in copie.stato='prenotato' exactly like a
        // 'prenotato' loan, so the same release path below applies.
        $lookupStmt = $db->prepare("
            SELECT libro_id
            FROM prestiti
            WHERE id = ? AND utente_id = ? AND (
                (attivo = 0 AND stato = 'pendente')
                OR (attivo = 1 AND stato IN ('prenotato', 'da_ritirare'))
            )
        ");
        $lookupStmt->bind_param('ii', $loanId, $uid);
        $lookupStmt->execute();
        $lookupRow = $lookupStmt->get_result()->fetch_assoc();
        $lookupStmt->close();

        if (!$lookupRow) {
            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=not_found')->withStatus(302);
        }

        $libroId = (int) $lookupRow['libro_id'];

        $db->begin_transaction();

        try {
            // Lock della riga libri per serializzare rilascio copia, promozione
            // coda e ricalcolo disponibilità con gli altri percorsi sullo stesso libro.
            // CI-SOFT-DELETE-EXEMPT: user cancellation must release existing circulation state for a deleted book.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockBookStmt->close();

            // Ora blocca e ri-verifica il prestito: la lettura iniziale era non
            // bloccante, quindi un'approvazione/annullamento concorrente può
            // averne cambiato lo stato (o, TOCTOU, il libro) nel frattempo.
            $stmt = $db->prepare("
                SELECT id, copia_id, stato, libro_id, pickup_deadline, data_scadenza
                FROM prestiti
                WHERE id = ? AND utente_id = ? AND (
                    (attivo = 0 AND stato = 'pendente')
                    OR (attivo = 1 AND stato IN ('prenotato', 'da_ritirare'))
                )
                FOR UPDATE
            ");
            $stmt->bind_param('ii', $loanId, $uid);
            $stmt->execute();
            $result = $stmt->get_result();
            $loan = $result->fetch_assoc();
            $stmt->close();

            if (!$loan || (int) $loan['libro_id'] !== $libroId) {
                $db->rollback();
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=not_found')->withStatus(302);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($db, $loanId);

            // Parità con lo sweep e con cancelPickup admin (#366/#381): se il
            // termine di ritiro è GIÀ trascorso, l'esito vero è la scadenza, non
            // un annullamento volontario — l'utente sta solo chiudendo per primo
            // ciò che il cron avrebbe chiuso come 'scaduto'. Solo 'da_ritirare'
            // porta una deadline attiva; prenotato/pendente restano 'annullato'.
            $todayApp = \App\Support\DateHelper::today();
            $pickupDeadline = \App\Support\LibraryCalendar::effectivePickupDeadline(
                $db, $loan['pickup_deadline'], $loan['data_scadenza'], $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null
            );
            $pickupExpired = (string) $loan['stato'] === 'da_ritirare'
                && $pickupDeadline !== null
                && $pickupDeadline < $todayApp;
            $terminalState = $pickupExpired ? 'scaduto' : 'annullato';

            $cancelNote = $pickupExpired
                ? "\n[User] Ritiro scaduto (chiuso dall'utente)"
                : "\n[User] Annullato dall'utente";
            // pickup_deadline = NULL: a 'da_ritirare' loan carries a deadline;
            // clear it on cancel so the expiry cron / PickupDeadlineBackfill (#366)
            // cannot act on a dead deadline.
            $updateStmt = $db->prepare("
                UPDATE prestiti
                SET stato = ?, attivo = 0, pickup_deadline = NULL, updated_at = NOW(), note = CONCAT(COALESCE(note, ''), ?)
                WHERE id = ?
            ");
            $updateStmt->bind_param('ssi', $terminalState, $cancelNote, $loanId);
            $updateStmt->execute();
            $updateStmt->close();

            // If it had a reserved copy, free it and reassign. Vale anche per un
            // 'pendente' promosso dalla coda (attivo=0 con copia_id): prima solo
            // il ramo 'prenotato' riassegnava subito e la copia del pendente
            // annullato restava in attesa dello sweep di manutenzione.
            if ($loan['copia_id'] && in_array((string) $loan['stato'], ['prenotato', 'pendente', 'da_ritirare'], true)) {
                $copiaId = (int) $loan['copia_id'];

                // Update copy status to available. Both 'prenotato' and 'da_ritirare'
                // hold the copy in copie.stato='prenotato', so this guarded UPDATE
                // frees it; a promoted 'pendente' keeps its copy 'disponibile' and
                // the UPDATE is a no-op.
                $copyStmt = $db->prepare("UPDATE copie SET stato = 'disponibile' WHERE id = ? AND stato = 'prenotato'");
                $copyStmt->bind_param('i', $copiaId);
                $copyStmt->execute();
                $copyStmt->close();

                // Trigger reassignment
                $reassignmentService = new \App\Services\ReservationReassignmentService($db);
                $reassignmentService->setExternalTransaction(true);
                $reassignmentService->reassignOnReturn($copiaId);
            }

            // Promote the waitlist (Layer 2): a cancellation frees capacity for
            // queued reservations. Loop until none convert. Both queues (D5/BUG10).
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            // Reassignment and every queue promotion share this outer transaction:
            // any exception reaches the catch below and rolls all mutations back.
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability((int) $loan['libro_id']); $promoGuard++) {
                // keep promoting while freed capacity converts the next queued reservation
            }

            // Recalculate book availability (insideTransaction: true — TXN-002:
            // siamo dentro la transazione aperta in questo metodo, evita il
            // commit implicito di una begin_transaction() annidata)
            $integrity = new \App\Support\DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability((int) $loan['libro_id'], insideTransaction: true)) {
                throw new \RuntimeException('Failed to recalculate availability after loan cancellation.');
            }

            // 'scaduto' è un esito distinto (deadline trascorsa), non un
            // annullamento volontario: stesso split di cancelPickup admin.
            \App\Support\ActivityLog::recordLoanEvent(
                $db,
                $loanId,
                $terminalState === 'scaduto' ? 'loan.expired' : 'loan.cancelled',
                $activityBefore,
                source: 'user',
                operatorId: $uid
            );
            $db->commit();

            // Send deferred notifications after commit
            if (isset($reassignmentService)) {
                try {
                    $reassignmentService->flushDeferredNotifications();
                } catch (\Throwable $e) {
                    SecureLogger::warning('Failed to flush deferred notifications after loan cancellation', ['error' => $e->getMessage()]);
                }
            }
            try {
                $reservationManager->flushDeferredNotifications();
            } catch (\Throwable $e) {
                SecureLogger::warning('Failed to flush reservation notifications after loan cancellation', ['error' => $e->getMessage()]);
            }

            // Conferma al lettore DOPO il commit (decisione di prodotto): solo
            // per pickup/hold ('prenotato'/'da_ritirare'), come il gemello admin
            // cancelPickup. Ramo scaduto -> stessa email di scadenza del flusso
            // admin (template loan_pickup_expired, il motivo lì non è usato);
            // ramo volontario -> loan_pickup_cancelled con motivo tradotto nel
            // locale del destinatario. Una richiesta 'pendente' annullata non
            // ha email dedicata (parità con rejectLoan che copre l'altro esito).
            if (in_array((string) $loan['stato'], ['prenotato', 'da_ritirare'], true)) {
                try {
                    $notificationService = $this->createNotificationService($db);
                    if ($terminalState === 'scaduto') {
                        $notificationService->sendPickupCancelledNotification($loanId, '', 'scaduto', $pickupDeadline);
                    } else {
                        $emailStmt = $db->prepare('SELECT email FROM utenti WHERE id = ?');
                        $emailStmt->bind_param('i', $uid);
                        $emailStmt->execute();
                        $userEmail = (string) ($emailStmt->get_result()->fetch_assoc()['email'] ?? '');
                        $emailStmt->close();
                        $motivo = $notificationService->translateInLocale(
                            'Annullamento effettuato su tua richiesta',
                            $notificationService->resolveRecipientLocale($userEmail)
                        );
                        $notificationService->sendPickupCancelledNotification($loanId, $motivo, 'annullato');
                    }
                } catch (\Throwable $e) {
                    SecureLogger::warning('Failed to send self-service pickup cancellation email', ['loan_id' => $loanId, 'error' => $e->getMessage()]);
                }
            }

            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?canceled=1')->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Errore annullamento prestito'), ['error' => $e->getMessage()]);
            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=db')->withStatus(302);
        }
    }

    public function cancelReservation(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withStatus(401);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $rid = (int) ($data['reservation_id'] ?? 0);
        if ($rid <= 0) {
            return $response->withStatus(422);
        }
        $uid = (int) $user['id'];

        // CANONICAL LOCK ORDER (P3, L7): resolve libro_id with a NON-blocking
        // read BEFORE begin_transaction() (lock-first, MVCC: the REPEATABLE READ
        // view is created at the transaction's first consistent read — creating
        // it pre-lock would blind every later non-locking SELECT, queue
        // promotion included, to commits that landed while waiting for the book
        // lock), then lock the `libri` row FIRST and only then the reservation —
        // same order as LoanRepository::close, so this path never crosses
        // locks with the create/approve paths (which go libri -> rows).
        $lookupStmt = $db->prepare("SELECT libro_id FROM prenotazioni WHERE id = ? AND utente_id = ? AND stato = 'attiva'");
        $lookupStmt->bind_param('ii', $rid, $uid);
        $lookupStmt->execute();
        $lookupRow = $lookupStmt->get_result()->fetch_assoc();
        $lookupStmt->close();

        if (!$lookupRow) {
            // Check if it's actually a loan/active reservation (prestiti table) request instead?
            // Sometimes frontend might send reservation_id for prestiti items if confusingly named
            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=not_found')->withStatus(302);
        }

        $libroId = (int) $lookupRow['libro_id'];

        $db->begin_transaction();

        try {
            // Lock the book row to serialize the queue reorder + availability
            // recalculation with other paths working on the same book's queue.
            // CI-SOFT-DELETE-EXEMPT: reservation cancellation must unblock a deleted book's existing queue.
            $lockBookStmt = $db->prepare("SELECT id FROM libri WHERE id = ? FOR UPDATE");
            $lockBookStmt->bind_param('i', $libroId);
            $lockBookStmt->execute();
            $lockBookStmt->close();

            // Now lock and re-verify the reservation: the initial read was
            // non-blocking, so a concurrent promotion/cancellation may have
            // changed its state (or, TOCTOU, its book) in the meantime.
            $getStmt = $db->prepare("SELECT libro_id FROM prenotazioni WHERE id = ? AND utente_id = ? AND stato = 'attiva' FOR UPDATE");
            $getStmt->bind_param('ii', $rid, $uid);
            $getStmt->execute();
            $result = $getStmt->get_result();
            $reservation = $result->fetch_assoc();
            $getStmt->close();

            if (!$reservation || (int) $reservation['libro_id'] !== $libroId) {
                $db->rollback();
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=not_found')->withStatus(302);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadReservationSnapshot($db, $rid);

            // Dati per la conferma email post-commit (stesso fetch del gemello
            // admin LoanApprovalController::cancelReservation).
            // CI-SOFT-DELETE-EXEMPT: the self-service cancellation notice needs the (possibly archived) book title for the affected user.
            $notifyStmt = $db->prepare("
                SELECT u.email, CONCAT(u.nome, ' ', u.cognome) AS utente_nome, l.titolo
                FROM prenotazioni r
                JOIN utenti u ON u.id = r.utente_id
                JOIN libri l ON l.id = r.libro_id
                WHERE r.id = ?
            ");
            $notifyStmt->bind_param('i', $rid);
            $notifyStmt->execute();
            $cancelNotification = $notifyStmt->get_result()->fetch_assoc() ?: null;
            $notifyStmt->close();

            // Cancel the reservation
            $stmt = $db->prepare("UPDATE prenotazioni SET stato='annullata' WHERE id=? AND utente_id=?");
            $stmt->bind_param('ii', $rid, $uid);
            $stmt->execute();
            $stmt->close();

            // Reorder queue positions for remaining active reservations.
            // FOR UPDATE like the admin twin (LoanApprovalController): without
            // row locks two concurrent cancel/reserve leave gaps or duplicates.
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

            // Cancelling a queue reservation frees a promised capacity unit.
            // Promote every now-eligible row in the same transaction, matching
            // the admin cancellation and physical-copy release paths.
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                // promote until the newly-freed capacity is exhausted
            }

            $integrity = new \App\Support\DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                throw new \RuntimeException('Failed to recalculate availability after reservation cancellation.');
            }

            \App\Support\ActivityLog::recordReservationEvent(
                $db,
                $rid,
                'reservation.cancelled',
                $activityBefore,
                source: 'user',
                operatorId: $uid
            );
            $db->commit();

            try {
                $reservationManager->flushDeferredNotifications();
            } catch (\Throwable $e) {
                SecureLogger::warning('Failed to flush reservation notifications after user cancellation', ['error' => $e->getMessage()]);
            }

            // Conferma al lettore DOPO il commit (decisione di prodotto): stesso
            // template del gemello admin, con motivo tradotto nel SUO locale.
            if ($cancelNotification !== null && trim((string) ($cancelNotification['email'] ?? '')) !== '') {
                try {
                    $notificationService = $this->createNotificationService($db);
                    $recipientEmail = (string) $cancelNotification['email'];
                    $notificationService->sendReservationCancelledNotification($recipientEmail, [
                        'utente_nome' => (string) $cancelNotification['utente_nome'],
                        'libro_titolo' => (string) $cancelNotification['titolo'],
                        'motivo' => $notificationService->translateInLocale(
                            'Annullamento effettuato su tua richiesta',
                            $notificationService->resolveRecipientLocale($recipientEmail)
                        ),
                    ]);
                } catch (\Throwable $e) {
                    SecureLogger::warning('Failed to send self-service reservation cancellation email', ['reservation_id' => $rid, 'error' => $e->getMessage()]);
                }
            }

            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?canceled=1')->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Errore annullamento prenotazione'), ['error' => $e->getMessage()]);
            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=db')->withStatus(302);
        }
    }

    public function changeReservationDate(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withStatus(401);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $rid = (int) ($data['reservation_id'] ?? 0);
        $date = trim((string) ($data['desired_date'] ?? ''));
        if ($rid <= 0 || !\App\Support\DateHelper::isISODateFormat($date)) {
            return $response->withStatus(422);
        }
        // "Today" via DateHelper (M9): see loan() — avoids the midnight
        // day-boundary mismatch between process tz and app tz.
        if (strtotime($date) < strtotime(\App\Support\DateHelper::today())) {
            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=past_date')->withStatus(302);
        }
        // No request starts later than the last day the request calendar
        // offers (ReservationsController::requestStartUntil()): a date posted
        // by hand beyond it is refused like a malformed one.
        $startUntil = ReservationsController::requestStartUntil();
        if ($date > $startUntil) {
            return $response->withStatus(422);
        }

        $uid = (int) $user['id'];
        try {
            // Resolve the book before starting the transaction. The first
            // consistent read inside it must happen after the book lock.
            $getStmt = $db->prepare("SELECT libro_id FROM prenotazioni WHERE id = ? AND utente_id = ? AND stato = 'attiva'");
            $getStmt->bind_param('ii', $rid, $uid);
            $getStmt->execute();
            $reservation = $getStmt->get_result()->fetch_assoc();
            $getStmt->close();
            if (!$reservation) {
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=not_found')->withStatus(302);
            }

            $libroId = (int) $reservation['libro_id'];
            $db->begin_transaction();
            // Lock book row first to serialize every capacity decision.
            $lockStmt = $db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->bind_param('i', $libroId);
            $lockStmt->execute();
            if (!$lockStmt->get_result()->fetch_assoc()) {
                $lockStmt->close();
                $db->rollback();
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=book_not_found')->withStatus(302);
            }
            $lockStmt->close();

            // Re-lock and revalidate the reservation after acquiring the book.
            $getStmt = $db->prepare("SELECT libro_id FROM prenotazioni WHERE id = ? AND utente_id = ? AND stato = 'attiva' FOR UPDATE");
            $getStmt->bind_param('ii', $rid, $uid);
            $getStmt->execute();
            $lockedReservation = $getStmt->get_result()->fetch_assoc();
            $getStmt->close();
            if (!$lockedReservation || (int) $lockedReservation['libro_id'] !== $libroId) {
                $db->rollback();
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=not_found')->withStatus(302);
            }

            // Moving a reservation is asking for the title again, on other
            // days: the same account gate as reserve() and loan(), under the
            // patron's row lock (book -> reservation -> patron, the order every
            // request path takes). A suspended reader, an expired card or a
            // debt over the threshold keeps the reservation as it is; it can
            // still be cancelled.
            $userLockStmt = $db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
            $userLockStmt->bind_param('i', $uid);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();
            if (($eligibilityError = \App\Support\LoanEligibility::checkUser($db, $uid, true)) !== null) {
                $db->rollback();
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=' . rawurlencode($eligibilityError))->withStatus(302);
            }

            $startDate = \App\Support\LibraryCalendar::requestStartDay($db, $date, $libroId);
            // A closed day at the end of the horizon must not carry the start past it.
            if ($startDate > $startUntil) {
                $db->rollback();
                return $response->withStatus(422);
            }
            $loanDays = (new \App\Services\CirculationPolicy($db))->forLoan($uid, $libroId)->requestDurationDays();
            $endDate = \App\Support\LibraryCalendar::requestDueDate($db, $startDate, $loanDays, $libroId);

            // Snapshot AFTER the FOR UPDATE lock: taken earlier it could
            // capture a concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadReservationSnapshot($db, $rid);

            // Canonical peak-capacity check, excluding the row being moved.
            $capacity = new \App\Services\CapacityService($db, lockingReads: true);
            if (!$capacity->hasFreeCapacity($libroId, $startDate, $endDate, excludeReservationId: $rid, excludeUserId: $uid, forQueue: true)) {
                // Say how long a loan from the new date could be (LoanWindow),
                // as every other capacity refusal does. excludeUserId leaves
                // out the moved row itself, which belongs to this user.
                $blocked = $capacity->unavailableDatesInRange($libroId, $startDate, $endDate, $uid, null, $rid, forQueue: true);
                $db->rollback();
                // The proposed end is an open day of the branch that lends:
                // a closed one would be moved onto the blocked day when stored.
                $query = http_build_query(['error' => 'not_available'] + \App\Support\LoanWindow::redirectParams(
                    $startDate,
                    $blocked,
                    \App\Support\LibraryCalendar::forDb($db),
                    \App\Support\LibraryCalendar::requestScope($db, $libroId)
                ));
                return $response->withHeader('Location', RouteTranslator::route('reservations') . '?' . $query)->withStatus(302);
            }

            // Update reservation with new dates
            // Update both date pairs for consistency
            $startDt = $startDate . ' 00:00:00';
            $endDt = $endDate . ' 23:59:59';
            $stmt = $db->prepare("
                UPDATE prenotazioni
                SET data_prenotazione = ?,
                    data_scadenza_prenotazione = ?,
                    data_inizio_richiesta = ?,
                    data_fine_richiesta = ?
                WHERE id = ? AND utente_id = ? AND stato = 'attiva'
            ");
            $stmt->bind_param('ssssii', $startDt, $endDt, $startDate, $endDate, $rid, $uid);
            $stmt->execute();
            $stmt->close();

            // Lo spostamento/restringimento della finestra può liberare capacità
            // nel periodo lasciato scoperto: promuovi subito la coda come ogni
            // altro percorso di rilascio, invece di aspettare la manutenzione.
            $reservationManager = new \App\Controllers\ReservationManager($db);
            $reservationManager->setExternalTransaction(true);
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                // promuovi finché la capacità liberata converte la prossima prenotazione
            }

            // Recalculate book availability
            $integrity = new \App\Support\DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                throw new \RuntimeException('Failed to recalculate availability after reservation date change.');
            }

            \App\Support\ActivityLog::recordReservationEvent(
                $db,
                $rid,
                'reservation.updated',
                $activityBefore,
                source: 'user',
                operatorId: $uid
            );
            $db->commit();

            // Notifiche differite dalla promozione (P2): dopo il commit.
            try {
                $reservationManager->flushDeferredNotifications();
            } catch (\Throwable $e) {
                SecureLogger::warning('Failed to flush reservation notifications after reservation date change', ['error' => $e->getMessage()]);
            }

            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?updated=1')->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Errore modifica data prenotazione'), ['error' => $e->getMessage()]);
            return $response->withHeader('Location', RouteTranslator::route('reservations') . '?error=db')->withStatus(302);
        }
    }
    public function reservationsCount(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        $count = 0;
        if ($user && !empty($user['id'])) {
            $uid = (int) $user['id'];
            // Same rows as the reservations page lists: an archived title's
            // reservation is hidden there, so it is not counted here either.
            $stmt = $db->prepare("SELECT COUNT(*) AS c FROM prenotazioni p JOIN libri l ON l.id = p.libro_id AND l.deleted_at IS NULL WHERE p.utente_id=? AND p.stato='attiva'");
            $stmt->bind_param('i', $uid);
            $stmt->execute();
            $count = (int) ($stmt->get_result()->fetch_assoc()['c'] ?? 0);
            $stmt->close();
        }
        $response->getBody()->write(json_encode(['count' => $count]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    public function loan(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $libroId = (int) ($data['libro_id'] ?? 0);
        if ($libroId <= 0) {
            return $this->back($response, ['loan_error' => 'invalid']);
        }

        $utenteId = (int) $user['id'];

        // User eligibility gate (M7): stato/tessera are only verified at login,
        // so a user suspended (or with an expired card) mid-session could
        // otherwise keep submitting loan requests.
        if (($eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId)) !== null) {
            // debt_block keeps its own message; any other refusal is not_eligible.
            return $this->back($response, ['loan_error' => $eligibilityError === 'debt_block' ? 'debt_block' : 'not_eligible']);
        }

        // "Today" via DateHelper (M9): PHP process tz is often UTC while the
        // library runs in a local zone, so a raw date('Y-m-d') near midnight
        // would date the request to the wrong day.
        // A day the library is closed starts on the next open day instead.
        $requestDay = \App\Support\DateHelper::today();
        $data_prestito = \App\Support\LibraryCalendar::requestStartDay($db, $requestDay, $libroId);
        // A closure that runs past the last day a request may start on leaves
        // no day to offer: the same horizon as a chosen date (reserve()).
        if ($data_prestito > ReservationsController::requestStartUntil($requestDay)) {
            return $this->back($response, ['loan_error' => 'not_available']);
        }
        $circulation = new \App\Services\CirculationPolicy($db);
        $loanPolicy = $circulation->forLoan($utenteId, $libroId);
        $data_scadenza = \App\Support\LibraryCalendar::requestDueDate($db, $data_prestito, $loanPolicy->requestDurationDays(), $libroId);
        // Optional return date (Mobile API 1.8.2): the app proposes the day
        // before a scheduled loan or reservation when the default would cross
        // it, exactly as the website calendar does. Bounded like the public
        // endpoint: a real day, not before the start, within the maximum.
        $endOverride = $this->requestedEndDate($loanPolicy->maxRequestDays, $data, $data_prestito, $db, $libroId);
        if ($endOverride === false) {
            return $this->back($response, ['loan_error' => 'invalid_date']);
        }
        if ($endOverride === 'max_duration_exceeded') {
            return $this->back($response, ['loan_error' => 'max_duration_exceeded']);
        }
        if ($endOverride !== null) {
            // A chosen return date on a closed day moves to the next open day.
            $data_scadenza = \App\Support\LibraryCalendar::requestDueDate($db, $endOverride, 0, $libroId);
        }

        // Use transaction + lock to prevent race conditions
        $db->begin_transaction();

        try {
            // Lock the book row to prevent concurrent loan requests
            $lockStmt = $db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->bind_param('i', $libroId);
            $lockStmt->execute();
            $lockResult = $lockStmt->get_result();
            if (!$lockResult->fetch_assoc()) {
                $db->rollback();
                return $this->back($response, ['loan_error' => 'book_not_found']);
            }
            $lockStmt->close();

            // Every read from here to the patron's row lock is a locking one.
            // The availability check further down is made of plain reads, and
            // the first plain read creates the REPEATABLE READ snapshot: made
            // before that lock, the reservation and active-loan limits counted
            // under it would miss what a parallel request of the same reader
            // (for another title) committed while this one waited for the lock.

            // Check for existing active loan from this user for this book:
            // predicato unico in LoanMultiplicityPolicy (dedup dei 3 entry-point).
            // operationWillBindCopy=false — la richiesta non vincola una copia,
            // quindi vale la regola storica per-titolo con policy ON e OFF.
            if ((new \App\Support\LoanMultiplicityPolicy($db))->hasBlockingLoan($libroId, $utenteId, false)) {
                $db->rollback();
                return $this->back($response, ['loan_error' => 'duplicate']);
            }

            $dupReservationStmt = $db->prepare("
                SELECT id
                FROM prenotazioni
                WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva'
                LIMIT 1
                FOR UPDATE
            ");
            $dupReservationStmt->bind_param('ii', $libroId, $utenteId);
            $dupReservationStmt->execute();
            $dupReservationResult = $dupReservationStmt->get_result();
            if ($dupReservationResult->fetch_assoc()) {
                $dupReservationStmt->close();
                $db->rollback();
                return $this->back($response, ['loan_error' => 'duplicate']);
            }
            $dupReservationStmt->close();

            // Revalidate eligibility while holding the user row. The fast check
            // before the transaction improves feedback, but an administrator can
            // suspend the patron between that check and this INSERT.
            $userLockStmt = $db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
            $userLockStmt->bind_param('i', $utenteId);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();
            if (($eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId, true)) !== null) {
                $db->rollback();
                // debt_block keeps its own message; any other refusal is not_eligible.
                return $this->back($response, ['loan_error' => $eligibilityError === 'debt_block' ? 'debt_block' : 'not_eligible']);
            }

            // Re-check availability under the book lock - check full loan period
            $reservationManager = new ReservationManager($db);
            // Pass utenteId to exclude their own reservation from blocking the loan request
            if (!$reservationManager->isBookAvailableForImmediateLoan($libroId, $data_prestito, $data_scadenza, $utenteId)) {
                $db->rollback();
                // This form has no return-date field, so the reader cannot
                // shorten the loan here: say how long it could be and from
                // which day the book is already booked (LoanWindow), so the
                // page and the Mobile API can explain instead of a bare refusal.
                $blocked = (new \App\Services\CapacityService($db))
                    ->unavailableDatesInRange($libroId, $data_prestito, $data_scadenza, $utenteId);
                // The return date it names is an open day: requestDueDate()
                // moves a closed one forward, onto the blocked day.
                return $this->back($response, ['loan_error' => 'not_available']
                    + \App\Support\LoanWindow::redirectParams(
                        $data_prestito,
                        $blocked,
                        \App\Support\LibraryCalendar::forDb($db),
                        \App\Support\LibraryCalendar::requestScope($db, $libroId)
                    ));
            }

            // #384 coherence: the reservation-vs-loan decision is the SAME
            // shared gate used by the book-detail modal endpoint
            // (ReservationsController::createReservation). When the title has
            // physical copies but no in-library copy can serve the requested
            // window without depending on a preceding borrower returning on
            // time (or an earlier FIFO reservation consumes the only capacity
            // slot), the gate creates a REAL prenotazioni.attiva waitlist row
            // instead of letting this route commit a bare prestiti.pendente
            // that admin approval would then reject (HTTP 400). Legacy books
            // with no `copie` rows keep the bare-pending fallback (I6). The
            // gate runs inside THIS transaction (inCallerTransaction: true)
            // under the canonical book lock taken above and never commits it.
            // Checked BEFORE the max-active-loans cap, mirroring
            // createReservation: a waitlist reservation does not consume an
            // active-loan slot until promotion.
            // Circulation rules of the patron type, under the user lock
            // (same order as createReservation): consultation-only material,
            // then the reservation limit (queue + requests awaiting approval).
            $policyError = !$loanPolicy->loanable
                ? 'not_loanable'
                : $circulation->reservationLimitError($loanPolicy->user, $utenteId, queue: false);
            if ($policyError !== null) {
                $db->rollback();
                return $this->back($response, ['loan_error' => $policyError]);
            }

            $routing = (new \App\Services\LoanRequestGate($db))
                ->route($libroId, $utenteId, $data_prestito, $data_scadenza, inCallerTransaction: true);
            if ($routing->isReservation()) {
                if (!$loanPolicy->user->reservationsEnabled) {
                    $db->rollback();
                    return $this->back($response, ['loan_error' => 'reservations_disabled']);
                }
                $db->commit();
                // Reuse the reserve() success contract: the frontend already
                // renders reserve_success as "queued in the waitlist".
                return $this->back($response, [
                    'reserve_success' => 1,
                    'reserve_date' => $data_prestito,
                ]);
            }

            // Circulation limits of this patron and title (CirculationPolicy;
            // 0 = no limit), counted under the user lock.
            $limitError = $circulation->loanLimitError($loanPolicy, $utenteId);
            if ($limitError !== null) {
                $db->rollback();
                return $this->back($response, ['loan_error' => $limitError]);
            }

            // Capture the setting while the canonical book/copy locks are still
            // held. With automatic approval enabled, persist the exact copy
            // selected by LoanRequestGate in the pending row BEFORE commit: the
            // copy-bound pending is canonical capacity, so a concurrent request
            // cannot pass the gate in the post-commit approval window. This is
            // the same claim protocol used by ReservationsController.
            $autoApproveEnabled = false;
            try {
                $autoApproveEnabled = (new \App\Models\SettingsRepository($db))->autoApproveLoanRequests();
            } catch (\Throwable $settingError) {
                SecureLogger::warning('Automatic-loan setting unavailable; request left for manual approval', [
                    'book_id' => $libroId,
                    'user_id' => $utenteId,
                    'error' => $settingError->getMessage(),
                ]);
            }

            $preassignedCopyId = $autoApproveEnabled ? $routing->assignableCopyId : null;
            if ($preassignedCopyId !== null) {
                $stmt = $db->prepare("
                    INSERT INTO prestiti
                        (libro_id, copia_id, utente_id, data_prestito, data_scadenza, stato, attivo)
                    VALUES (?, ?, ?, ?, ?, 'pendente', 0)
                ");
                $stmt->bind_param('iiiss', $libroId, $preassignedCopyId, $utenteId, $data_prestito, $data_scadenza);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO prestiti
                        (libro_id, utente_id, data_prestito, data_scadenza, stato, attivo)
                    VALUES (?, ?, ?, ?, 'pendente', 0)
                ");
                $stmt->bind_param('iiss', $libroId, $utenteId, $data_prestito, $data_scadenza);
            }

            if (!$stmt->execute()) {
                $stmt->close();
                $db->rollback();
                return $this->back($response, ['loan_error' => 'db']);
            }

            $newLoanId = (int) $db->insert_id;
            $stmt->close();

            if ($preassignedCopyId !== null) {
                $integrity = new \App\Support\DataIntegrity($db);
                if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                    throw new \RuntimeException('Failed to recalculate availability after automatic copy claim.');
                }
            }
            \App\Support\ActivityLog::recordLoanEvent(
                $db,
                $newLoanId,
                'loan.created',
                action: 'inserimento',
                source: 'user',
                operatorId: $utenteId
            );
            $db->commit();

            // Promote immediately before performing slower email I/O, minimizing
            // the post-commit window in which another request could claim the
            // same copy. The canonical approval path re-checks every constraint.
            // ?string: the persisted state ('prenotato'/'da_ritirare') on
            // success, null when the request stays pending.
            $autoApproved = $this->autoApproveLoanRequest($request, $db, $newLoanId, $autoApproveEnabled);

            // A successfully auto-approved request no longer needs admin action.
            // Emitting the old "new request" notification here left a stale
            // approval link pointing at a loan that was already da_ritirare.
            if (!$autoApproved) {
                try {
                    $notificationService = $this->createNotificationService($db);
                    $notificationService->notifyLoanRequest($newLoanId);
                } catch (\Throwable $e) {
                    SecureLogger::warning(__('Notifica richiesta prestito fallita'), ['error' => $e->getMessage()]);
                }
            }

            return $this->back($response, [
                'loan_request_success' => 1,
                'loan_id' => $newLoanId,
                'auto_approved' => $autoApproved ? 1 : 0,
                // Thread the persisted state through the redirect so the alert
                // can distinguish a scheduled ('prenotato') loan from one
                // awaiting pickup ('da_ritirare').
                'loan_state' => $autoApproved ?? '',
            ]);

        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Errore richiesta prestito'), ['error' => $e->getMessage()]);
            return $this->back($response, ['loan_error' => 'db']);
        }
    }

    public function reserve(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $libroId = (int) ($data['libro_id'] ?? 0);
        if ($libroId <= 0) {
            return $this->back($response, ['reserve_error' => 'invalid']);
        }
        $desired = trim((string) ($data['desired_date'] ?? ''));
        if ($desired !== '' && !\App\Support\DateHelper::isISODateFormat($desired)) {
            return $this->back($response, ['reserve_error' => 'invalid_date']);
        }
        // "Today" via DateHelper (M9): see loan() — avoids the midnight
        // day-boundary mismatch between process tz and app tz.
        $today = \App\Support\DateHelper::today();
        if ($desired !== '' && strtotime($desired) < strtotime($today)) {
            return $this->back($response, ['reserve_error' => 'past_date']);
        }
        // No request starts later than the last day the request calendars
        // offer (ReservationsController::requestStartUntil(), the horizon of
        // the book page and of the app): a date posted by hand beyond it is
        // refused like any other date the picker cannot produce.
        $startUntil = ReservationsController::requestStartUntil($today);
        if ($desired !== '' && $desired > $startUntil) {
            return $this->back($response, ['reserve_error' => 'invalid_date']);
        }
        $utenteId = (int) $user['id'];

        // User eligibility gate (M7): stato/tessera are only verified at login,
        // so a user suspended (or with an expired card) mid-session could
        // otherwise keep queueing reservations.
        if (($eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId)) !== null) {
            // debt_block keeps its own message; any other refusal is not_eligible.
            return $this->back($response, ['reserve_error' => $eligibilityError === 'debt_block' ? 'debt_block' : 'not_eligible']);
        }

        // Calculate date range for availability check. A start day the library
        // is closed moves to the next open day, as the request calendar
        // proposes it; identical without closures.
        $start = \App\Support\LibraryCalendar::requestStartDay($db, ($desired !== '') ? $desired : $today, $libroId);
        // A closed day at the end of the horizon must not carry the start past
        // it: a chosen date is refused as one the picker cannot produce, and
        // with no date chosen there is simply no day left to offer.
        if ($start > $startUntil) {
            return $this->back($response, ['reserve_error' => $desired !== '' ? 'invalid_date' : 'not_available']);
        }
        $reservePolicy = (new \App\Services\CirculationPolicy($db))->forLoan($utenteId, $libroId);
        $end = \App\Support\LibraryCalendar::requestDueDate($db, $start, $reservePolicy->requestDurationDays(), $libroId);
        // Optional return date (Mobile API 1.8.2), bounded as in loan().
        $endOverride = $this->requestedEndDate($reservePolicy->maxRequestDays, $data, $start, $db, $libroId);
        if ($endOverride === false) {
            return $this->back($response, ['reserve_error' => 'invalid_date']);
        }
        if ($endOverride === 'max_duration_exceeded') {
            return $this->back($response, ['reserve_error' => 'max_duration_exceeded']);
        }
        if ($endOverride !== null) {
            // A chosen end date on a closed day moves to the next open day.
            $end = \App\Support\LibraryCalendar::requestDueDate($db, $endOverride, 0, $libroId);
        }

        // Start transaction for concurrency control
        $db->begin_transaction();

        try {
            // Lock the book row to serialize reservations for this book
            $lockStmt = $db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->bind_param('i', $libroId);
            $lockStmt->execute();
            $lockResult = $lockStmt->get_result();
            if (!$lockResult->fetch_assoc()) {
                $db->rollback();
                return $this->back($response, ['reserve_error' => 'book_not_found']);
            }
            $lockStmt->close();

            // Every read from here to the patron's row lock is a locking one
            // (the duplicate-reservation check, a plain read, comes after it).
            // The first plain read creates the REPEATABLE READ snapshot: made
            // before that lock, the reservation limit counted under it would
            // miss a reservation the same reader queued for another title
            // while this request waited for the lock.

            // Prestito aperto sullo stesso titolo: predicato unico in
            // LoanMultiplicityPolicy (dedup). operationWillBindCopy=false — una
            // prenotazione in coda non vincola una copia, regola storica sempre.
            if ((new \App\Support\LoanMultiplicityPolicy($db))->hasBlockingLoan($libroId, $utenteId, false)) {
                $db->rollback();
                return $this->back($response, ['reserve_error' => 'duplicate']);
            }

            // Revalidate under the user lock so a concurrent suspension/card
            // expiry cannot race the pre-transaction eligibility check.
            $userLockStmt = $db->prepare("SELECT id FROM utenti WHERE id = ? FOR UPDATE");
            $userLockStmt->bind_param('i', $utenteId);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();
            if (($eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId, true)) !== null) {
                $db->rollback();
                // debt_block keeps its own message; any other refusal is not_eligible.
                return $this->back($response, ['reserve_error' => $eligibilityError === 'debt_block' ? 'debt_block' : 'not_eligible']);
            }

            // Check if already has an active reservation for this book (inside
            // the transaction and under the book lock, which serializes every
            // reservation of this title).
            $dupStmt = $db->prepare("SELECT id FROM prenotazioni WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva' LIMIT 1");
            $dupStmt->bind_param('ii', $libroId, $utenteId);
            $dupStmt->execute();
            $dupResult = $dupStmt->get_result();
            if ($dupResult->fetch_assoc()) {
                $dupStmt->close();
                $db->rollback();
                return $this->back($response, ['reserve_error' => 'duplicate']);
            }
            $dupStmt->close();

            // Circulation rules of the patron type, under the user lock.
            $policyError = !$reservePolicy->loanable
                ? 'not_loanable'
                : (new \App\Services\CirculationPolicy($db))->reservationLimitError($reservePolicy->user, $utenteId, queue: true);
            if ($policyError !== null) {
                $db->rollback();
                return $this->back($response, ['reserve_error' => $policyError]);
            }

            // Canonical peak-capacity decision (same service as admin create,
            // approval, renew and audit), excluding this user defensively.
            $capacity = new \App\Services\CapacityService($db);
            // Senza righe in `copie` la coda non può mai convertire (la
            // promozione seleziona solo copie fisiche): rifiuta a monte invece
            // di accettare una prenotazione che fallirebbe in silenzio per sempre.
            if (!$capacity->hasPhysicalCopies($libroId)) {
                $db->rollback();
                return $this->back($response, ['reserve_error' => 'not_available']);
            }
            if (!$capacity->hasFreeCapacity($libroId, $start, $end, excludeUserId: $utenteId, forQueue: true)) {
                $db->rollback();
                $blocked = $capacity->unavailableDatesInRange($libroId, $start, $end, $utenteId, forQueue: true);
                return $this->back($response, ['reserve_error' => 'not_available']
                    + \App\Support\LoanWindow::redirectParams(
                        $start,
                        $blocked,
                        \App\Support\LibraryCalendar::forDb($db),
                        \App\Support\LibraryCalendar::requestScope($db, $libroId)
                    ));
            }

            // Calculate queue position
            $stmt = $db->prepare("SELECT COALESCE(MAX(queue_position),0)+1 AS pos FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva'");
            $stmt->bind_param('i', $libroId);
            $stmt->execute();
            $res = $stmt->get_result();
            $pos = (int) ($res->fetch_assoc()['pos'] ?? 1);
            $stmt->close();

            $startDt = $start . ' 00:00:00';
            $endDt = $end . ' 23:59:59';

            // Set both date pairs for consistency with availability checks:
            // - data_prenotazione / data_scadenza_prenotazione (datetime, legacy)
            // - data_inizio_richiesta / data_fine_richiesta (date, used by availability calculations)
            $stmt = $db->prepare("INSERT INTO prenotazioni (libro_id, utente_id, queue_position, stato, data_prenotazione, data_scadenza_prenotazione, data_inizio_richiesta, data_fine_richiesta) VALUES (?, ?, ?, 'attiva', ?, ?, ?, ?)");
            $stmt->bind_param('iiissss', $libroId, $utenteId, $pos, $startDt, $endDt, $start, $end);

            if ($stmt->execute()) {
                // insert_id right after the INSERT: any later query resets it.
                $reservationId = (int) $db->insert_id;
                $stmt->close();

                // Recalculate book availability after reservation
                $integrity = new \App\Support\DataIntegrity($db);
                if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                    throw new \RuntimeException('Failed to recalculate availability after reservation creation.');
                }

                // Same audit trail as cancelReservation()/changeReservationDate();
                // recorded inside the transaction, and the helper swallows its
                // own failures so it cannot abort the reservation.
                \App\Support\ActivityLog::recordReservationEvent(
                    $db,
                    $reservationId,
                    'reservation.created',
                    action: 'inserimento',
                    source: 'user',
                    operatorId: $utenteId
                );

                // A reservation that can be served now (a copy on the shelf, the
                // window starting today) turns into a loan request at once, as
                // one created at the desk does (ReservationsAdminController::
                // store()), instead of waiting in the queue for the next
                // maintenance sweep. Same transaction: a failure rolls the
                // reservation back with it.
                $reservationManager = new ReservationManager($db);
                $reservationManager->setExternalTransaction(true);
                for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($libroId); $promoGuard++) {
                    // promote while capacity is free
                }

                $db->commit();
                try {
                    $reservationManager->flushDeferredNotifications();
                } catch (\Throwable $flushError) {
                    SecureLogger::warning('Deferred promotion notifications failed after a reader reservation', [
                        'reservation_id' => $reservationId,
                        'error' => $flushError->getMessage(),
                    ]);
                }
                $params = ['reserve_success' => 1];
                if ($desired !== '') {
                    // The stored start: a closed desired day moved to the next open one.
                    $params['reserve_date'] = $start;
                }
                return $this->back($response, $params);
            }
            $stmt->close();
            $db->rollback();
        } catch (\Throwable $e) {
            $db->rollback();
            SecureLogger::error(__('Errore prenotazione'), ['error' => $e->getMessage()]);
        }

        return $this->back($response, ['reserve_error' => 'db']);
    }

    /**
     * The optional `end_date` of a loan or reservation request: null when
     * absent, false when it is not a real day or precedes the start, the
     * string 'max_duration_exceeded' when it runs past max_loan_duration_days,
     * else the Y-m-d date to use instead of the configured default.
     *
     * @param array<mixed> $data
     * @return string|false|null
     */
    private function requestedEndDate(int $maxDays, array $data, string $startDate, \mysqli $db, int $bookId): string|false|null
    {
        $raw = $data['end_date'] ?? null;
        if (!is_scalar($raw)) {
            return $raw === null ? null : false;
        }
        $end = trim((string) $raw);
        if ($end === '') {
            return null;
        }
        if (!\App\Support\DateHelper::isISODateFormat($end) || $end < $startDate) {
            return false;
        }
        // The longest loan ends on the maximum day, moved forward like every
        // due date when it falls on a closed day (closed days are not loan
        // days); without closures this is start + maximum, as before.
        return $end > \App\Support\LibraryCalendar::requestDueDate($db, $startDate, $maxDays, $bookId) ? 'max_duration_exceeded' : $end;
    }

    private function back(Response $response, array $params): Response
    {
        $qs = http_build_query($params);
        $referer = $_SERVER['HTTP_REFERER'] ?? '/';

        // Validate referer to prevent open redirect and header injection
        if (!$this->isValidReferer($referer)) {
            $referer = '/'; // Fallback to safe default
        }

        $sep = (str_contains($referer, '?') ? '&' : '?');
        return $response->withHeader('Location', $referer . $sep . $qs)->withStatus(302);
    }

    /**
     * Promote a newly-created request through the canonical approval pipeline.
     * A failure deliberately leaves the request pending, so an administrator can
     * still process it instead of losing an otherwise valid request.
     */
    private function autoApproveLoanRequest(
        Request $request,
        mysqli $db,
        int $loanId,
        ?bool $knownEnabled = null
    ): ?string
    {
        // The normal request path captures the setting under the book lock and
        // passes it in $knownEnabled, keeping its pre-commit copy claim and its
        // post-commit approval decision identical. Legacy/reflection callers may
        // omit it; their settings read remains inside this try so a DB hiccup
        // degrades to "left pending" instead of escaping after the durable INSERT.
        try {
            $enabled = $knownEnabled
                ?? (new \App\Models\SettingsRepository($db))->autoApproveLoanRequests();
            if (!$enabled) {
                // A disabled setting is not a failure: leave the request pending
                // for an admin without logging any warning noise.
                return null;
            }

            $approvalRequest = $request
                ->withParsedBody(['loan_id' => $loanId])
                ->withAttribute('automatic_loan_approval', true);
            $result = (new LoanApprovalController())->approveLoan(
                $approvalRequest,
                new SlimResponse(),
                $db
            );

            if ($result->getStatusCode() >= 200 && $result->getStatusCode() < 300) {
                // Return the state approveLoan actually persisted ('prenotato'
                // for a future-dated loan, 'da_ritirare' for an immediate one)
                // so the caller can describe the real outcome.
                $body = json_decode((string) $result->getBody(), true);
                return is_array($body) && isset($body['loan_state']) && is_string($body['loan_state'])
                    ? $body['loan_state']
                    : 'da_ritirare';
            }

            SecureLogger::warning('Automatic loan approval left request pending', [
                'loan_id' => $loanId,
                'status' => $result->getStatusCode(),
            ]);
        } catch (\Throwable $e) {
            SecureLogger::warning('Automatic loan approval failed; request left pending', [
                'loan_id' => $loanId,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Factory seam for request notifications. Production receives the normal
     * service; DB-backed controller tests override it with a no-op so exercising
     * the manual queue never contacts an external mail transport.
     */
    protected function createNotificationService(mysqli $db): \App\Support\NotificationService
    {
        return new \App\Support\NotificationService($db);
    }

    /**
     * Validate referer URL to prevent open redirect attacks
     */
    private function isValidReferer(string $referer): bool
    {
        // Control characters (CR/LF header injection, NUL, tab) and the
        // backslash: browsers read `/\host` as `//host`, another origin.
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $referer) === 1) {
            return false;
        }

        // Allow relative URLs starting with a single /
        if (str_starts_with($referer, '/') && !str_starts_with($referer, '//')) {
            return true;
        }

        // Absolute URLs: http(s) on this host AND port. HTTP_HOST carries the
        // port when it is not the scheme's default, parse_url() splits it off
        // the referer, so the two are compared part by part (comparing the
        // referer's bare host with "host:8081" refused every same-site page
        // of an installation on a non-default port).
        $parsedReferer = parse_url($referer);
        if (!is_array($parsedReferer) || !isset($parsedReferer['scheme'], $parsedReferer['host'])) {
            return false;
        }
        $scheme = strtolower($parsedReferer['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $current = parse_url('http://' . strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost')));
        if (!is_array($current) || !isset($current['host'])) {
            return false;
        }
        if (strtolower($parsedReferer['host']) !== $current['host']) {
            return false;
        }
        $defaultPort = $scheme === 'https' ? 443 : 80;
        return ($parsedReferer['port'] ?? $defaultPort) === ($current['port'] ?? $defaultPort);
    }
}
