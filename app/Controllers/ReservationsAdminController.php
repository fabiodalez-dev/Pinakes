<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ReservationsAdminController
{
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        $q = $request->getQueryParams();
        $qLibro = trim((string) ($q['q_libro'] ?? ''));
        $qUtente = trim((string) ($q['q_utente'] ?? ''));
        $libroId = (int) ($q['libro_id'] ?? 0);
        $utenteId = (int) ($q['utente_id'] ?? 0);

        $sql = "SELECT p.id, p.libro_id, p.utente_id, p.data_prenotazione, p.data_scadenza_prenotazione, p.queue_position, p.stato,
                       l.titolo AS libro_titolo, CONCAT(u.nome,' ',u.cognome) AS utente_nome
                FROM prenotazioni p 
                JOIN libri l ON l.id=p.libro_id AND l.deleted_at IS NULL
                JOIN utenti u ON u.id=p.utente_id";
        $conds = [];
        $types = '';
        $params = [];
        if ($libroId > 0) {
            $conds[] = 'l.id = ?';
            $types .= 'i';
            $params[] = $libroId;
        }
        if ($utenteId > 0) {
            $conds[] = 'u.id = ?';
            $types .= 'i';
            $params[] = $utenteId;
        }
        // Quoted value = exact spelling, accents included (#501).
        foreach ([
            ['l.titolo', $libroId <= 0 ? $qLibro : ''],
            ["CONCAT(u.nome,' ',u.cognome)", $utenteId <= 0 ? $qUtente : ''],
        ] as [$expr, $value]) {
            $cond = $value !== '' ? \App\Support\ExactSearch::filterCondition([$expr], $value) : null;
            if ($cond !== null) {
                $conds[] = $cond['sql'];
                $types .= $cond['types'];
                array_push($params, ...$cond['params']);
            }
        }
        // Borrower scope (Permissions::accountScopeSql): a custom role sees the
        // reservations of reader accounts only, the same accounts its writes
        // may touch (mayActOnBorrower); administrators and Staff see all.
        $sql .= ' WHERE 1=1' . \App\Support\Permissions::accountScopeSql('u', \App\Support\Permissions::SCOPE_BORROWER);
        if ($conds) {
            $sql .= ' AND ' . implode(' AND ', $conds);
        }
        $sql .= ' ORDER BY p.created_at DESC LIMIT 200';

        $rows = [];
        if ($types !== '') {
            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
            $stmt->close();
        } else {
            if ($res = $db->query($sql)) {
                while ($r = $res->fetch_assoc()) {
                    $rows[] = $r;
                }
            }
        }

        // The view reads these names. They were never set, so the list always
        // rendered empty and the filter boxes lost what had been typed.
        $items = $rows;
        $q_libro = $qLibro;
        $q_utente = $qUtente;
        $libro_id = $libroId;
        $utente_id = $utenteId;

        ob_start();
        require __DIR__ . '/../Views/prenotazioni/index.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function editForm(Request $request, Response $response, mysqli $db, int $id): Response
    {
        $stmt = $db->prepare("SELECT p.*, l.titolo AS libro_titolo, CONCAT(u.nome,' ',u.cognome) AS utente_nome 
                               FROM prenotazioni p JOIN libri l ON l.id=p.libro_id AND l.deleted_at IS NULL JOIN utenti u ON u.id=p.utente_id
                               WHERE p.id=?" . \App\Support\Permissions::accountScopeSql('u', \App\Support\Permissions::SCOPE_BORROWER));
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $item = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        // Out of the borrower scope reads as absent, like update() answers.
        if (!$item)
            return $response->withStatus(404);
        // La vista legge la riga come $p: senza questo alias il form usciva
        // vuoto e puntava a /admin/reservations/update/0.
        $p = $item;
        ob_start();
        require __DIR__ . '/../Views/prenotazioni/modifica_prenotazione.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function update(Request $request, Response $response, mysqli $db, int $id): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $stato = (string) ($data['stato'] ?? 'attiva');
        $start = trim((string) ($data['data_prenotazione'] ?? ''));
        $end = trim((string) ($data['data_scadenza_prenotazione'] ?? ''));

        // Date range for the requested loan period
        $dataInizioRichiesta = trim((string) ($data['data_inizio_richiesta'] ?? ''));
        $dataFineRichiesta = trim((string) ($data['data_fine_richiesta'] ?? ''));

        // Empty optional dates get the documented defaults below; a supplied but
        // impossible date (for example 2026-02-30) is an input error and must not
        // be silently normalized by DateTime/MySQL.
        foreach ([$start, $end, $dataInizioRichiesta, $dataFineRichiesta] as $postedDate) {
            if ($postedDate !== '' && !\App\Support\DateHelper::isISODateFormat($postedDate)) {
                return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=invalid_date')->withStatus(302);
            }
        }

        $lookupStmt = $db->prepare("SELECT libro_id FROM prenotazioni WHERE id = ?");
        $lookupStmt->bind_param('i', $id);
        $lookupStmt->execute();
        $lookupResult = $lookupStmt->get_result()->fetch_assoc();
        $lookupStmt->close();
        if (!$lookupResult) {
            return $response->withHeader('Location', url('/admin/reservations') . '?error=not_found')->withStatus(302);
        }
        $libroId = (int) $lookupResult['libro_id'];

        $today = \App\Support\DateHelper::today();
        if ($start === '') {
            $start = $today;
        }
        if ($stato === 'attiva') {
            // Una prenotazione attiva guarda avanti: una finestra già finita
            // non può più convertirsi in un prestito valido (la promozione
            // creerebbe una richiesta con scadenza nel passato), quindi si
            // rifiuta; un inizio nel passato con fine futura parte da oggi.
            if ($end !== '' && $end < $today) {
                return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=past_dates')->withStatus(302);
            }
            if ($start < $today) {
                $start = $today;
            }
            $start = \App\Support\LibraryCalendar::requestStartDay($db, $start, $libroId);
        }
        if ($end === '') {
            $loanDays = (new \App\Services\CirculationPolicy($db))->forReservation($id)->durationDays;
            $end = $stato === 'attiva'
                ? \App\Support\LibraryCalendar::requestDueDate($db, $start, $loanDays, $libroId)
                : \App\Services\CirculationPolicy::dueDateFor($start, $loanDays);
        }
        // Normalize an inverted range on the reservation dates too (form can post
        // end < start), mirroring the data_*_richiesta clamp below (#252).
        if ($end < $start) {
            $end = $start;
        }
        if ($stato === 'attiva') {
            $end = \App\Support\LibraryCalendar::requestDueDate($db, $end, 0, $libroId);
        }

        // Derive data_inizio_richiesta from data_prenotazione (start) if not explicitly provided
        // This ensures the loan period matches the reservation dates from the form
        if ($dataInizioRichiesta === '') {
            $dataInizioRichiesta = $start;
        }
        // Derive data_fine_richiesta from data_scadenza_prenotazione (end) if not explicitly provided
        if ($dataFineRichiesta === '') {
            $dataFineRichiesta = $end;
        }

        // Normalize inverted date range (defensive check)
        if ($dataFineRichiesta < $dataInizioRichiesta) {
            $dataFineRichiesta = $dataInizioRichiesta;
        }
        if ($stato === 'attiva') {
            if ($dataFineRichiesta < $today) {
                return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=past_dates')->withStatus(302);
            }
            $dataInizioRichiesta = \App\Support\LibraryCalendar::requestStartDay($db, max($today, $dataInizioRichiesta), $libroId);
            $dataFineRichiesta = \App\Support\LibraryCalendar::requestDueDate($db, max($dataInizioRichiesta, $dataFineRichiesta), 0, $libroId);
        }

        $startDt = $start . ' 00:00:00';
        $endDt = $end . ' 23:59:59';

        // Rifiuta (non coercire) uno stato fuori whitelist: la vecchia
        // coercizione ad 'attiva' faceva sì che un POST malformato su una
        // prenotazione annullata/completata la riattivasse silenziosamente.
        if (!in_array($stato, ['attiva', 'completata', 'annullata'], true)) {
            return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=invalid_status')->withStatus(302);
        }

        $cancelNotification = null;
        $db->begin_transaction();
        try {
            $lockStmt = $db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->bind_param('i', $libroId);
            $lockStmt->execute();
            $bookExists = (bool) $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();
            if (!$bookExists) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations') . '?error=book_not_found')->withStatus(302);
            }

            $libroStmt = $db->prepare("SELECT libro_id, utente_id, stato FROM prenotazioni WHERE id = ? FOR UPDATE");
            $libroStmt->bind_param('i', $id);
            $libroStmt->execute();
            $libroResult = $libroStmt->get_result()->fetch_assoc();
            $libroStmt->close();
            if (!$libroResult || (int) $libroResult['libro_id'] !== $libroId) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations') . '?error=not_found')->withStatus(302);
            }

            $utenteId = (int) $libroResult['utente_id'];
            $oldStato = (string) $libroResult['stato'];

            // The patron's row is locked HERE, right after the reservation and
            // before this transaction's first plain read (the audit snapshot
            // below), as approveLoan() does. Under REPEATABLE READ that first
            // plain read creates the snapshot: taken before this lock, the
            // reservation-limit count further down would not see a reservation
            // the reader queued (and committed) while this edit waited for the
            // lock, and both would pass the limit. Taken after the duplicate
            // checks, their gap locks on the reader's reservations also made a
            // concurrent reserve() of the same reader wait on this edit while
            // this edit waited on it. Book -> reservation -> patron is the
            // order of the other circulation paths.
            $userLockStmt = $db->prepare('SELECT id FROM utenti WHERE id = ? FOR UPDATE');
            $userLockStmt->bind_param('i', $utenteId);
            $userLockStmt->execute();
            $userLockStmt->get_result();
            $userLockStmt->close();

            // Borrower scope on the write (Permissions::mayActOnBorrower): a
            // custom role edits reservations of reader accounts only. index()
            // and editForm() apply the same scope in SQL; answer as if absent.
            if (!\App\Support\Permissions::mayActOnBorrower($db, $utenteId, true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations') . '?error=not_found')->withStatus(302);
            }
            // Separation of duties: an operator who is not an administrator
            // never manages their own reservation from the desk.
            if (\App\Support\SelfDealingGuard::blocks($utenteId)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=' . \App\Support\SelfDealingGuard::ERROR)->withStatus(302);
            }

            // Snapshot AFTER the FOR UPDATE lock: taken earlier, a concurrent
            // request could change the row between the read and the lock and
            // the audit diff would attribute someone else's change to this edit.
            $activityBefore = \App\Support\ActivityLog::loadReservationSnapshot($db, $id);

            // Una prenotazione 'completata' è stata promossa: il prestito
            // collegato vive solo tramite origine='prenotazione' (nessuna FK) e
            // questo edit non lo toccherebbe. Finché quel prestito è aperto,
            // cambiare qui lo stato produrrebbe solo coppie incoerenti
            // (prenotazione annullata + prestito promosso vivo): va gestito il
            // prestito, non la prenotazione.
            if ($oldStato === 'completata' && $stato !== 'completata') {
                $promotedStmt = $db->prepare("
                    SELECT id FROM prestiti
                    WHERE libro_id = ? AND utente_id = ? AND origine = 'prenotazione' AND (
                        (attivo = 0 AND stato = 'pendente')
                        OR (attivo = 1 AND stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                    )
                    LIMIT 1
                    FOR UPDATE
                ");
                $promotedStmt->bind_param('ii', $libroId, $utenteId);
                $promotedStmt->execute();
                $hasPromotedLoan = $promotedStmt->get_result()->num_rows > 0;
                $promotedStmt->close();
                if ($hasPromotedLoan) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=promoted_loan_active')->withStatus(302);
                }
            }

            if ($stato === 'attiva') {
                $dupReservationStmt = $db->prepare("
                    SELECT id
                    FROM prenotazioni
                    WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva' AND id != ?
                    LIMIT 1
                    FOR UPDATE
                ");
                $dupReservationStmt->bind_param('iii', $libroId, $utenteId, $id);
                $dupReservationStmt->execute();
                if ($dupReservationStmt->get_result()->fetch_assoc()) {
                    $dupReservationStmt->close();
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=duplicate')->withStatus(302);
                }
                $dupReservationStmt->close();

                $dupLoanStmt = $db->prepare("
                    SELECT id
                    FROM prestiti
                    WHERE libro_id = ? AND utente_id = ? AND (
                        (attivo = 0 AND stato = 'pendente')
                        OR (attivo = 1 AND stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                    )
                    LIMIT 1
                    FOR UPDATE
                ");
                $dupLoanStmt->bind_param('ii', $libroId, $utenteId);
                $dupLoanStmt->execute();
                if ($dupLoanStmt->get_result()->fetch_assoc()) {
                    $dupLoanStmt->close();
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=duplicate')->withStatus(302);
                }
                $dupLoanStmt->close();

                // The shared patron gate, under the patron lock taken above.
                // Locking read, as in the other gates that hold that lock.
                $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId, true);
                if ($eligibilityError !== null) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=' . rawurlencode($eligibilityError))->withStatus(302);
                }

                // Reactivation (cancelled/completed -> active) puts a new
                // reservation in the queue: the circulation rules of the
                // patron type apply as in store(), under the same user lock.
                // Consultation-only material is never queued; the reservation
                // limits can be overridden by the staff with the same explicit
                // flag. An edit of a reservation that is already active adds
                // nothing to the reader's count and is not re-judged.
                if ($oldStato !== 'attiva') {
                    $circulation = new \App\Services\CirculationPolicy($db);
                    $reservationPolicy = $circulation->forLoan($utenteId, $libroId);
                    $policyError = !$reservationPolicy->loanable
                        ? 'not_loanable'
                        : (($data['force_limits'] ?? '') === '1' ? null : $circulation->reservationLimitError($reservationPolicy->user, $utenteId, queue: true));
                    if ($policyError !== null) {
                        $db->rollback();
                        return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=' . $policyError)->withStatus(302);
                    }
                }
            }

            // Capacity gate on edit (the decision): only an 'attiva' reservation
            // occupies. Reject a change that would push the period over capacity,
            // excluding this reservation itself (and the user) from the count.
            if ($stato === 'attiva') {
                // Other readers' state (account, card, debt, limits) is read without
                // locks (lockPatronRows: false), as reserve() reads it: this
                // transaction holds its own reader's row, and locking the rows of the
                // readers queued on the title made two such requests wait on each
                // other's reader until one failed (tests/flows-review-recalc-patron-lock).
                // The title's reservations and loans are still locked and current.
                $capacity = new \App\Services\CapacityService($db, lockingReads: true, lockPatronRows: false);
                // Riattivazione (non-attiva -> attiva): stesso gate di store() —
                // senza righe in `copie` la promozione non può mai convertire la
                // coda (seleziona solo copie fisiche), quindi la prenotazione
                // riattivata non convertirebbe mai. Rifiuta con lo stesso errore.
                if ($oldStato !== 'attiva' && !$capacity->hasPhysicalCopies($libroId)) {
                    $db->rollback();
                    return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=capacity_full')->withStatus(302);
                }
                if (!$capacity->hasFreeCapacity($libroId, $dataInizioRichiesta, $dataFineRichiesta, excludeReservationId: $id, excludeUserId: $utenteId, forQueue: true)) {
                    $db->rollback();
                    $blocked = array_filter([$capacity->firstUnavailableDateInRange($libroId, $dataInizioRichiesta, $dataFineRichiesta, $utenteId, null, $id, forQueue: true)]);
                    $query = http_build_query(['error' => 'capacity_full'] + \App\Support\LoanWindow::redirectParams($dataInizioRichiesta, $blocked, \App\Support\LibraryCalendar::forDb($db), \App\Support\LibraryCalendar::requestScope($db, (int) $libroId)));
                    return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?' . $query)->withStatus(302);
                }
            }

            // #13: reactivating a cancelled/completed reservation must NOT keep its old
            // (small) queue_position — that would jump it ahead of everyone who waited
            // continuously. Append it to the tail, exactly like store() does.
            $reactivating = ($oldStato !== 'attiva' && $stato === 'attiva');
            if ($reactivating) {
                $posStmt = $db->prepare("SELECT COALESCE(MAX(queue_position), 0) + 1 AS position FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva'");
                $posStmt->bind_param('i', $libroId);
                $posStmt->execute();
                $newPosition = (int) ($posStmt->get_result()->fetch_assoc()['position'] ?? 1);
                $posStmt->close();

                $clearPromotion = ReservationManager::hasPromotionLink($db) ? ', prestito_promosso_id=NULL' : '';
                $stmt = $db->prepare("UPDATE prenotazioni SET stato=?, data_prenotazione=?, data_scadenza_prenotazione=?, data_inizio_richiesta=?, data_fine_richiesta=?, queue_position=?, notifica_inviata=0{$clearPromotion} WHERE id=?");
                $stmt->bind_param('sssssii', $stato, $startDt, $endDt, $dataInizioRichiesta, $dataFineRichiesta, $newPosition, $id);
            } else {
                $stmt = $db->prepare("UPDATE prenotazioni SET stato=?, data_prenotazione=?, data_scadenza_prenotazione=?, data_inizio_richiesta=?, data_fine_richiesta=? WHERE id=?");
                $stmt->bind_param('sssssi', $stato, $startDt, $endDt, $dataInizioRichiesta, $dataFineRichiesta, $id);
            }
            if (!$stmt->execute()) {
                throw new \RuntimeException('Reservation update failed');
            }
            $stmt->close();

            if ($oldStato === 'attiva' || $stato === 'attiva') {
                $this->reorderQueuePositions($db, $libroId);
            }

            $integrity = new \App\Support\DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                throw new \RuntimeException('Failed to recalculate availability after reservation update.');
            }

            // Cancelling/completing an active reservation frees a slot: promote the next
            // queued reservation(s) right away, exactly like every other release path
            // (LoanApproval, Prestiti, …) — otherwise the next in line waits for the
            // periodic MaintenanceService sweep and the book looks free in the meantime.
            // Anche attiva -> attiva promuove: restringere/spostare la finestra
            // può liberare capacità nel periodo lasciato scoperto. E anche la
            // riattivazione (annullata/completata -> attiva): la prenotazione
            // rientra in coda e, se c'è capacità libera, deve poter convertire
            // subito come una appena creata — non aspettare lo sweep periodico.
            // The promotion itself runs AFTER the commit below: with stato
            // 'attiva' this transaction holds the reader's row lock, and
            // promotion locks other readers' rows
            // (ReservationManager::promoteAfterCommit()).


            if ($oldStato === 'attiva' && $stato === 'annullata') {
                // The update path already rejects archived titles up front (the
                // book row is locked WITH deleted_at IS NULL and the request
                // fails with book_not_found before reaching this point), so this
                // fetch keeps the standard filter: it can only ever see a live
                // book, and the controller-wide soft-delete rule stays intact.
                $notificationStmt = $db->prepare(
                    "SELECT CONCAT(u.nome, ' ', u.cognome) AS utente_nome, u.email, l.titolo
                     FROM utenti u
                     JOIN libri l ON l.id = ? AND l.deleted_at IS NULL
                     WHERE u.id = ?"
                );
                $notificationStmt->bind_param('ii', $libroId, $utenteId);
                $notificationStmt->execute();
                $cancelNotification = $notificationStmt->get_result()->fetch_assoc() ?: null;
                $notificationStmt->close();
            }

            // Audit inside the transaction: after commit a concurrent request
            // could alter the row before the snapshot read, attributing the
            // next state to this operation. A failed audit write never aborts
            // the transaction (recordBookEvent swallows its own errors).
            \App\Support\ActivityLog::recordReservationEvent(
                $db,
                $id,
                $stato === 'annullata' ? 'reservation.cancelled' : 'reservation.updated',
                $activityBefore,
                source: 'admin'
            );
            $db->commit();

            // Post-commit: una promozione fallita non deve trasformare un update
            // già durevole in error=update_failed né sopprimere l'email di
            // annullamento qui sotto (promoteAfterCommit() non lancia mai).
            if ($oldStato === 'attiva' || $reactivating) {
                ReservationManager::promoteAfterCommit($db, $libroId);
            }
            if ($cancelNotification !== null && !empty($cancelNotification['email'])) {
                try {
                    $notificationService = new \App\Support\NotificationService($db);
                    // Motivo nel locale del DESTINATARIO (#360 parity), non in
                    // quello della sessione admin che sta annullando.
                    $sent = $notificationService->sendReservationCancelledNotification(
                        (string) $cancelNotification['email'],
                        [
                            'utente_nome' => (string) $cancelNotification['utente_nome'],
                            'libro_titolo' => (string) $cancelNotification['titolo'],
                            'motivo' => $notificationService->translateInLocale(
                                'Annullata dalla biblioteca',
                                $notificationService->resolveRecipientLocale((string) $cancelNotification['email'])
                            ),
                        ]
                    );
                    if (!$sent) {
                        \App\Support\SecureLogger::warning("ReservationsAdminController: cancellation email failed for reservation {$id}");
                    }
                } catch (\Throwable $notificationError) {
                    \App\Support\SecureLogger::warning(
                        "ReservationsAdminController: cancellation notification failed for reservation {$id}",
                        ['error' => $notificationError->getMessage()]
                    );
                }
            }
            return $response->withHeader('Location', url('/admin/reservations') . '?updated=1')->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            return $response->withHeader('Location', url('/admin/reservations/edit/' . $id) . '?error=update_failed')->withStatus(302);
        }
    }

    public function createForm(Request $request, Response $response, mysqli $db): Response
    {
        // Get all books for dropdown
        $libri = [];
        $result = $db->query("SELECT id, titolo FROM libri WHERE deleted_at IS NULL ORDER BY titolo");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $libri[] = $row;
            }
        }

        // Users for the dropdown, within the borrower scope: a custom role is
        // offered reader accounts only, the ones store() accepts
        // (Permissions::mayActOnBorrower), and never sees an administrator's
        // or a Staff account's name and email. Administrators and Staff get
        // every active account, as before.
        $utenti = [];
        $result = $db->query("SELECT id, CONCAT(nome, ' ', cognome) as nome_completo, email FROM utenti WHERE stato = 'attivo'"
            . \App\Support\Permissions::accountScopeSql('', \App\Support\Permissions::SCOPE_BORROWER)
            . " ORDER BY nome, cognome");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $utenti[] = $row;
            }
        }

        $defaultLoanDays = (new \App\Services\CirculationPolicy($db))->defaults()->durationDays;

        ob_start();
        $title = "Crea Prenotazione - Admin";
        require __DIR__ . '/../Views/prenotazioni/crea_prenotazione.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function store(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);

        // CSRF validated by CsrfMiddleware

        $libroId = (int) ($data['libro_id'] ?? 0);
        $utenteId = (int) ($data['utente_id'] ?? 0);
        $dataPrenotazione = trim((string) ($data['data_prenotazione'] ?? ''));
        $dataScadenza = trim((string) ($data['data_scadenza'] ?? ''));

        // Date range for the requested loan period (critical for availability calculations)
        $dataInizioRichiesta = trim((string) ($data['data_inizio_richiesta'] ?? ''));
        $dataFineRichiesta = trim((string) ($data['data_fine_richiesta'] ?? ''));

        // Validation
        if ($libroId <= 0 || $utenteId <= 0) {
            return $response->withHeader('Location', url('/admin/reservations/create') . '?error=missing_data')->withStatus(302);
        }

        foreach ([$dataPrenotazione, $dataScadenza, $dataInizioRichiesta, $dataFineRichiesta] as $postedDate) {
            if ($postedDate !== '' && !\App\Support\DateHelper::isISODateFormat($postedDate)) {
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=invalid_date')->withStatus(302);
            }
        }

        // Set default dates in the application timezone.
        $today = \App\Support\DateHelper::today();

        // Same rule as update(): a new reservation looks ahead. A window that
        // is already over could only become a loan request dated in the past,
        // so it is refused; a past start with a later end starts today.
        if ($dataScadenza !== '' && $dataScadenza < $today) {
            return $response->withHeader('Location', url('/admin/reservations/create') . '?error=past_dates')->withStatus(302);
        }
        if ($dataPrenotazione === '' || $dataPrenotazione < $today) {
            $dataPrenotazione = $today;
        }

        // The same open start day and return day as the reader's request.
        $dataPrenotazioneDate = \App\Support\LibraryCalendar::requestStartDay($db, $dataPrenotazione, $libroId);
        $dataScadenzaDate = $dataScadenza;
        $dataPrenotazione = $dataPrenotazioneDate . ' 00:00:00';

        if (empty($dataScadenza)) {
            // Durata di default allineata all'impostazione admin loan_duration_days
            // (stesso valore mostrato dalla view), non più 30 giorni hardcoded.
            $loanDays = (new \App\Services\CirculationPolicy($db))->forLoan($utenteId, $libroId)->durationDays;
            // The default duration starts from the requested start date, not
            // from today (critical for future reservations).
            $dataScadenzaDate = \App\Support\LibraryCalendar::requestDueDate($db, $dataPrenotazioneDate, $loanDays, (int) $libroId);
            $dataScadenza = $dataScadenzaDate . ' 23:59:59';
        } else {
            $dataScadenzaDate = $dataScadenza; // Keep date only for loan period
            // Normalize an inverted range when both dates are posted (#252), mirroring
            // the data_*_richiesta clamp below.
            if ($dataScadenzaDate < $dataPrenotazioneDate) {
                $dataScadenzaDate = $dataPrenotazioneDate;
            }
            $dataScadenzaDate = \App\Support\LibraryCalendar::requestDueDate($db, $dataScadenzaDate, 0, $libroId);
            $dataScadenza = $dataScadenzaDate . ' 23:59:59';
        }

        // Derive data_inizio_richiesta from data_prenotazione if not explicitly provided
        // This ensures the loan period matches the reservation dates from the form
        if (empty($dataInizioRichiesta)) {
            $dataInizioRichiesta = $dataPrenotazioneDate;
        }

        // Derive data_fine_richiesta from data_scadenza if not explicitly provided
        if (empty($dataFineRichiesta)) {
            $dataFineRichiesta = $dataScadenzaDate;
        }

        // Normalize inverted date range (defensive check)
        if ($dataFineRichiesta < $dataInizioRichiesta) {
            $dataFineRichiesta = $dataInizioRichiesta;
        }
        // The requested window can be posted on its own: same rule.
        if ($dataFineRichiesta < $today) {
            return $response->withHeader('Location', url('/admin/reservations/create') . '?error=past_dates')->withStatus(302);
        }
        $dataInizioRichiesta = \App\Support\LibraryCalendar::requestStartDay($db, max($today, $dataInizioRichiesta), $libroId);
        $dataFineRichiesta = \App\Support\LibraryCalendar::requestDueDate($db, max($dataInizioRichiesta, $dataFineRichiesta), 0, $libroId);

        $db->begin_transaction();
        try {
            $lockStmt = $db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockStmt->bind_param('i', $libroId);
            $lockStmt->execute();
            $bookExists = (bool) $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();
            if (!$bookExists) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=book_not_found')->withStatus(302);
            }

            // Canonical lock order: book -> reader -> duplicate checks
            // (why: see PrestitiController::store()).
            $userLockStmt = $db->prepare('SELECT id FROM utenti WHERE id = ? FOR UPDATE');
            $userLockStmt->bind_param('i', $utenteId);
            $userLockStmt->execute();
            $userLockStmt->close();

            $dupReservationStmt = $db->prepare("
                SELECT id
                FROM prenotazioni
                WHERE libro_id = ? AND utente_id = ? AND stato = 'attiva'
                LIMIT 1
                FOR UPDATE
            ");
            $dupReservationStmt->bind_param('ii', $libroId, $utenteId);
            $dupReservationStmt->execute();
            if ($dupReservationStmt->get_result()->fetch_assoc()) {
                $dupReservationStmt->close();
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=duplicate')->withStatus(302);
            }
            $dupReservationStmt->close();

            $dupLoanStmt = $db->prepare("
                SELECT id
                FROM prestiti
                WHERE libro_id = ? AND utente_id = ? AND (
                    (attivo = 0 AND stato = 'pendente')
                    OR (attivo = 1 AND stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                )
                LIMIT 1
                FOR UPDATE
            ");
            $dupLoanStmt->bind_param('ii', $libroId, $utenteId);
            $dupLoanStmt->execute();
            if ($dupLoanStmt->get_result()->fetch_assoc()) {
                $dupLoanStmt->close();
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=duplicate')->withStatus(302);
            }
            $dupLoanStmt->close();

            // Borrower scope on the write as well as on the picker (createForm):
            // a custom role queues reservations for reader accounts only (the
            // app's create delegates here too). Same answer as an account that
            // does not exist.
            if (!\App\Support\Permissions::mayActOnBorrower($db, $utenteId, true)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=user_not_found')->withStatus(302);
            }
            // Separation of duties: an operator who is not an administrator
            // never queues a reservation for their own account from the desk.
            if (\App\Support\SelfDealingGuard::blocks($utenteId)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=' . \App\Support\SelfDealingGuard::ERROR)->withStatus(302);
            }
            $eligibilityError = \App\Support\LoanEligibility::checkUser($db, $utenteId, true);
            if ($eligibilityError !== null) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=' . rawurlencode($eligibilityError))->withStatus(302);
            }

            // Circulation rules of the patron type, under the user lock.
            // Consultation-only material is never queued; the reservation
            // limits can be overridden by the staff with an explicit flag.
            $circulation = new \App\Services\CirculationPolicy($db);
            $reservationPolicy = $circulation->forLoan($utenteId, $libroId);
            $policyError = !$reservationPolicy->loanable
                ? 'not_loanable'
                : (($data['force_limits'] ?? '') === '1' ? null : $circulation->reservationLimitError($reservationPolicy->user, $utenteId, queue: true));
            if ($policyError !== null) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=' . $policyError)->withStatus(302);
            }

            // Capacity gate (the decision): a waitlist reservation occupies one
            // capacity unit for its promised period, so reject it when the book is
            // already at capacity for that window (counting other commitments).
            // A place in the queue does not promise that an overdue copy is back.
            // Other readers' state (account, card, debt, limits) is read without
            // locks (lockPatronRows: false), as reserve() reads it: this
            // transaction holds its own reader's row, and locking the rows of the
            // readers queued on the title made two such requests wait on each
            // other's reader until one failed (tests/flows-review-recalc-patron-lock).
            // The title's reservations and loans are still locked and current.
            $capacity = new \App\Services\CapacityService($db, lockingReads: true, lockPatronRows: false);
            // Senza righe in `copie` la promozione non può mai convertire la
            // coda (seleziona solo copie fisiche): rifiuta a monte.
            if (!$capacity->hasPhysicalCopies($libroId)) {
                $db->rollback();
                return $response->withHeader('Location', url('/admin/reservations/create') . '?error=capacity_full')->withStatus(302);
            }
            if (!$capacity->hasFreeCapacity($libroId, $dataInizioRichiesta, $dataFineRichiesta, excludeUserId: $utenteId, forQueue: true)) {
                $db->rollback();
                // The form explains the refusal with the longest window still
                // possible from the requested start (LoanWindow).
                $blocked = array_filter([$capacity->firstUnavailableDateInRange($libroId, $dataInizioRichiesta, $dataFineRichiesta, $utenteId, forQueue: true)]);
                $query = http_build_query(['error' => 'capacity_full'] + \App\Support\LoanWindow::redirectParams($dataInizioRichiesta, $blocked, \App\Support\LibraryCalendar::forDb($db), \App\Support\LibraryCalendar::requestScope($db, (int) $libroId)));
                return $response->withHeader('Location', url('/admin/reservations/create') . '?' . $query)->withStatus(302);
            }

            $stmt = $db->prepare("SELECT COALESCE(MAX(queue_position), 0) + 1 as position FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva'");
            $stmt->bind_param('i', $libroId);
            $stmt->execute();
            $result = $stmt->get_result();
            $queuePosition = (int) (($result->fetch_assoc()['position'] ?? 1));
            $stmt->close();

            $stmt = $db->prepare("INSERT INTO prenotazioni (libro_id, utente_id, data_prenotazione, data_scadenza_prenotazione, data_inizio_richiesta, data_fine_richiesta, queue_position, stato) VALUES (?, ?, ?, ?, ?, ?, ?, 'attiva')");
            $stmt->bind_param('iissssi', $libroId, $utenteId, $dataPrenotazione, $dataScadenza, $dataInizioRichiesta, $dataFineRichiesta, $queuePosition);
            if (!$stmt->execute()) {
                throw new \RuntimeException('Reservation insert failed');
            }
            $reservationId = (int) $db->insert_id;
            $stmt->close();

            $integrity = new \App\Support\DataIntegrity($db);
            if (!$integrity->recalculateBookAvailability($libroId, insideTransaction: true)) {
                throw new \RuntimeException('Failed to recalculate availability after reservation creation.');
            }

            // Audit inside the transaction (see update() for the rationale).
            \App\Support\ActivityLog::recordReservationEvent(
                $db,
                $reservationId,
                'reservation.created',
                action: 'inserimento',
                source: 'admin'
            );

            $db->commit();
            // A reservation that can be served now (a copy on the shelf, the
            // window starting today) turns into a loan request at once, as a
            // reader's own request does, instead of waiting in the queue for
            // the next maintenance sweep. AFTER the commit: the transaction
            // holds the reader's row lock, and promotion locks other readers'
            // rows (ReservationManager::promoteAfterCommit()).
            ReservationManager::promoteAfterCommit($db, $libroId);
            return $response->withHeader('Location', url('/admin/reservations') . '?created=1')->withStatus(302);

        } catch (\Throwable $e) {
            $db->rollback();
            return $response->withHeader('Location', url('/admin/reservations/create') . '?error=save_failed')->withStatus(302);
        }
    }

    private function reorderQueuePositions(mysqli $db, int $libroId): void
    {
        $stmt = $db->prepare("
            SELECT id
            FROM prenotazioni
            WHERE libro_id = ? AND stato = 'attiva'
            ORDER BY queue_position ASC, id ASC
        ");
        $stmt->bind_param('i', $libroId);
        $stmt->execute();
        $result = $stmt->get_result();

        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int) $row['id'];
        }
        $stmt->close();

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
        $offset = max((int) $maxStmt->get_result()->fetch_row()[0], count($ids));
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
        $updateStmt = $db->prepare("UPDATE prenotazioni SET queue_position = ? WHERE id = ?");
        foreach ($ids as $reservationId) {
            $updateStmt->bind_param('ii', $position, $reservationId);
            $updateStmt->execute();
            $position++;
        }
        $updateStmt->close();
    }
}
