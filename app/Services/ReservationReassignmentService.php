<?php
declare(strict_types=1);

namespace App\Services;

use mysqli;
use App\Support\NotificationService;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;

/**
 * Servizio per la riassegnazione automatica delle prenotazioni.
 * Gestisce i casi in cui una copia diventa disponibile/non disponibile
 * e deve essere riassegnata a un'altra prenotazione in coda.
 */
class ReservationReassignmentService
{
    private mysqli $db;
    private NotificationService $notificationService;
    private bool $externalTransaction = false;
    private bool $transactionOwned = false;

    /**
     * Notifiche da inviare dopo il commit della transazione esterna.
     * @var array<array{type: string, prestitoId: int, reason?: string}>
     */
    private array $deferredNotifications = [];

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        $this->notificationService = new NotificationService($db);
    }

    /**
     * Indica che le operazioni sono già dentro una transazione esterna.
     * Quando true, il servizio non aprirà/chiuderà transazioni proprie
     * e le notifiche vengono differite (da inviare dopo il commit esterno).
     */
    public function setExternalTransaction(bool $external): self
    {
        $this->externalTransaction = $external;
        return $this;
    }

    /**
     * Invia tutte le notifiche differite.
     * Da chiamare DOPO il commit della transazione esterna.
     */
    public function flushDeferredNotifications(): void
    {
        foreach ($this->deferredNotifications as $notification) {
            try {
                if ($notification['type'] === 'copy_available') {
                    $this->notifyUserCopyAvailable($notification['prestitoId']);
                } elseif ($notification['type'] === 'copy_unavailable') {
                    $this->notifyUserCopyUnavailable($notification['prestitoId'], $notification['reason'] ?? 'unknown');
                }
            } catch (\Throwable $e) {
                SecureLogger::error(__('Errore invio notifica differita'), [
                    'type' => $notification['type'],
                    'prestito_id' => $notification['prestitoId'],
                    'error' => $e->getMessage()
                ]);
            }
        }
        $this->deferredNotifications = [];
    }

    /**
     * Verifica se ci sono notifiche differite in attesa.
     */
    public function hasDeferredNotifications(): bool
    {
        return !empty($this->deferredNotifications);
    }

    /**
     * Verifica se siamo già dentro una transazione.
     * Compatible with both MySQL and MariaDB.
     */
    private function isInTransaction(): bool
    {
        if ($this->externalTransaction) {
            return true;
        }
        return $this->transactionOwned;
    }

    /**
     * Inizia una transazione solo se non siamo già in una.
     */
    private function beginTransactionIfNeeded(): bool
    {
        if ($this->isInTransaction()) {
            return false; // Non abbiamo iniziato noi
        }
        if (!$this->db->begin_transaction()) {
            throw new \RuntimeException('Failed to start transaction');
        }
        $this->transactionOwned = true;
        return true; // Abbiamo iniziato noi
    }

    /**
     * Commit solo se abbiamo iniziato noi la transazione.
     */
    private function commitIfOwned(bool $ownTransaction): void
    {
        if ($ownTransaction) {
            $this->db->commit();
            $this->transactionOwned = false;
        }
    }

    /**
     * Rollback solo se abbiamo iniziato noi la transazione.
     */
    private function rollbackIfOwned(bool $ownTransaction): void
    {
        if ($ownTransaction) {
            $this->db->rollback();
            $this->transactionOwned = false;
        }
    }

    /**
     * Riassegna prenotazioni (prestiti con stato='prenotato') a una nuova copia disponibile.
     * Da chiamare quando viene aggiunta una copia o una copia torna disponibile.
     *
     * @return bool true se un candidato è stato agganciato alla copia: il
     *              chiamante può richiamare per servire, con la stessa copia,
     *              anche gli hold successivi a finestre disgiunte.
     */
    public function reassignOnNewCopy(int $libroId, int $newCopiaId): bool
    {
        $ownTransaction = $this->beginTransactionIfNeeded();
        try {
            // CI-SOFT-DELETE-EXEMPT: an existing hold must be released/reassigned even if its book is deleted.
            $lockBook = $this->db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lockBook->bind_param('i', $libroId);
            $lockBook->execute();
            $lockBook->close();

            // Cheap advisory pre-filter after the canonical book lock: only rows
            // that are currently copyless or pinned to an operationally unavailable
            // copy enter the locking batch. The authoritative state re-check happens
            // below after both prestiti and copie rows have been locked.
            // BUG8/D13 parity con activateScheduledLoans: un hold con finestra
            // interamente trascorsa (non ancora cullato dal cron) non deve
            // ricevere la copia rientrata prima di candidati validi — la
            // terrebbe impegnata solo fino alla scadenza del pickup.
            // A pending request that already holds a copy (automatic approval
            // binds one before approving) follows it like a promoted
            // reservation. A manual request never held one and is not given
            // one here: it stays copy-less in the staff review queue.
            $today = \App\Support\DateHelper::today();
            $calendar = \App\Support\LibraryCalendar::forDb($this->db);
            $candidateFloor = $calendar->hasRules() ? '1000-01-01' : $today;
            $prefilterStmt = $this->db->prepare("
                SELECT p.id
                FROM prestiti p
                LEFT JOIN copie c ON p.copia_id = c.id
                WHERE p.libro_id = ?
                  AND ( (p.attivo = 1 AND p.stato IN ('prenotato', 'da_ritirare'))
                        OR (p.attivo = 0 AND p.stato = 'pendente'
                            AND (p.origine = 'prenotazione' OR p.copia_id IS NOT NULL)) )
                  AND (p.copia_id IS NULL
                       OR c.stato IN ('perso','danneggiato','manutenzione','in_restauro','in_trasferimento'))
                  AND p.data_scadenza >= ?
                ORDER BY p.created_at ASC, p.id ASC
            ");
            $prefilterStmt->bind_param('is', $libroId, $candidateFloor);
            $prefilterStmt->execute();
            $prefilterResult = $prefilterStmt->get_result();
            $candidateIds = [];
            while ($row = $prefilterResult->fetch_assoc()) {
                $candidateIds[] = (int) $row['id'];
            }
            $prefilterStmt->close();
            if ($candidateIds === []) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }

            // Lock the pre-filtered prestiti as one deterministic FIFO batch and
            // re-assert their lifecycle state. No copy row is locked yet.
            $candidatePlaceholders = implode(',', array_fill(0, count($candidateIds), '?'));
            $candidateLockStmt = $this->db->prepare("
                SELECT id, copia_id, utente_id, data_prestito, data_scadenza
                FROM prestiti
                WHERE libro_id = ? AND id IN ({$candidatePlaceholders})
                  AND ( (attivo = 1 AND stato IN ('prenotato', 'da_ritirare'))
                        OR (attivo = 0 AND stato = 'pendente'
                            AND (origine = 'prenotazione' OR copia_id IS NOT NULL)) )
                  AND data_scadenza >= ?
                ORDER BY created_at ASC, id ASC
                FOR UPDATE
            ");
            $candidateParams = array_merge([$libroId], $candidateIds, [$candidateFloor]);
            $candidateTypes = 'i' . str_repeat('i', count($candidateIds)) . 's';
            $candidateLockStmt->bind_param($candidateTypes, ...$candidateParams);
            $candidateLockStmt->execute();
            $candidateResult = $candidateLockStmt->get_result();
            $candidates = $candidateResult ? $candidateResult->fetch_all(MYSQLI_ASSOC) : [];
            $candidateLockStmt->close();
            if ($candidates === []) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }

            // One policy-owned current read provides the canonical open-state
            // predicate and normalized user/copy identity for every candidate.
            // The result answers same-borrower and overlap checks without N+1.
            $multiplicityPolicy = new \App\Support\LoanMultiplicityPolicy($this->db);
            $targetCommitments = $multiplicityPolicy->lockOpenCopyCommitments(
                $libroId,
                copyId: $newCopiaId
            );

            // Lock the target and every candidate's currently pinned copy in one
            // ascending-ID batch. All prestiti locks above are therefore complete
            // before the first copie lock (libri -> prestiti -> copie).
            $copyIds = [$newCopiaId => true];
            foreach ($candidates as $candidate) {
                if ($candidate['copia_id'] !== null) {
                    $copyIds[(int) $candidate['copia_id']] = true;
                }
            }
            $copyIds = array_keys($copyIds);
            sort($copyIds, SORT_NUMERIC);
            $copyPlaceholders = implode(',', array_fill(0, count($copyIds), '?'));
            // `lendable` is CirculationPolicy's own predicate (always true
            // before the 0.9.0 schema or with the consultation module off).
            $lendableSql = (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('');
            $copyLockStmt = $this->db->prepare("
                SELECT id, stato, ({$lendableSql}) AS lendable
                FROM copie
                WHERE libro_id = ? AND id IN ({$copyPlaceholders})
                ORDER BY id ASC
                FOR UPDATE
            ");
            $copyParams = array_merge([$libroId], $copyIds);
            $copyTypes = str_repeat('i', count($copyParams));
            $copyLockStmt->bind_param($copyTypes, ...$copyParams);
            $copyLockStmt->execute();
            $copyResult = $copyLockStmt->get_result();
            $copiesById = [];
            $targetLendable = false;
            while ($copy = $copyResult->fetch_assoc()) {
                $copiesById[(int) $copy['id']] = (string) $copy['stato'];
                if ((int) $copy['id'] === $newCopiaId) {
                    $targetLendable = (int) $copy['lendable'] === 1;
                }
            }
            $copyLockStmt->close();

            $targetCopyState = $copiesById[$newCopiaId] ?? null;
            if ($targetCopyState === null || !in_array($targetCopyState, ['disponibile', 'prenotato'], true)) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }
            // A copy kept for in-house consultation is never promised to a
            // reader, whichever path put it back on the shelf (a state edit,
            // a new copy, a return): every other allocator filters it out with
            // the same predicate, read here under the copy's row lock.
            if (!$targetLendable) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }

            $nonLendableStates = ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento'];
            $reservation = null;
            $dueDate = null;
            $capacity = new CapacityService($this->db, lockingReads: true);
            foreach ($candidates as $candidate) {
                // Authoritative blocked-state re-check from the locked copy batch.
                // A row whose original copy became usable is no longer a candidate.
                $currentCopyId = $candidate['copia_id'] !== null ? (int) $candidate['copia_id'] : null;
                if ($currentCopyId !== null) {
                    $currentCopyState = $copiesById[$currentCopyId] ?? null;
                    if ($currentCopyState === null || !in_array($currentCopyState, $nonLendableStates, true)) {
                        continue;
                    }
                }

                if (\App\Support\LoanMultiplicityPolicy::candidateConflictsWithOpenCommitments(
                    (int) $candidate['id'],
                    (int) $candidate['utente_id'],
                    (string) $candidate['data_prestito'],
                    (string) $candidate['data_scadenza'],
                    $targetCommitments,
                    $today
                )) {
                    continue;
                }
                $originalBranch = $calendar->hasRules()
                    ? \App\Support\LibraryCalendar::reservationBranch($this->db, $libroId, $currentCopyId) : null;
                $promisedEnd = $calendar->nextOpenDay((string) $candidate['data_scadenza'], $originalBranch);
                if ($promisedEnd < $today) {
                    continue;
                }
                $dueDate = $capacity->reservationDueDateForCopy($libroId, $newCopiaId, (string) $candidate['data_prestito'], $promisedEnd, (int) $candidate['id']);
                if ($dueDate === null) {
                    continue;
                }
                $reservation = $candidate;
                break;
            }
            if ($reservation === null) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }

            // Aggiorna il prestito/prenotazione con la nuova copia
            $stmt = $this->db->prepare("
                UPDATE prestiti
                SET copia_id = ?, data_scadenza = ?
                WHERE id = ?
            ");
            $stmt->bind_param('isi', $newCopiaId, $dueDate, $reservation['id']);
            $stmt->execute();
            $stmt->close();

            // Derive the physical-copy state from every commitment instead of
            // forcing 'prenotato'. This matters when a copy has another,
            // non-overlapping current loan: 'prestato' has priority until that
            // loan is returned, while the future hold remains linked correctly.
            if (!(new \App\Support\DataIntegrity($this->db))->recalculateBookAvailability($libroId, true)) {
                throw new \RuntimeException("Failed to recalculate availability for libro_id={$libroId}");
            }

            // Se la prenotazione aveva una vecchia copia assegnata, dobbiamo verificare
            // se quella copia ora deve cambiare stato?
            // Generalmente no, perché se era "bloccata" significa che la vecchia copia
            // era occupata (es. 'prestato') o danneggiata. Quindi il suo stato non cambia.
            // Se fosse stata 'disponibile', non avremmo selezionato la prenotazione come "bloccata".

            $this->commitIfOwned($ownTransaction);

            // Notifica l'utente DOPO il commit
            // Se siamo in transazione esterna, differisci la notifica
            if ($this->externalTransaction) {
                $this->deferredNotifications[] = [
                    'type' => 'copy_available',
                    'prestitoId' => (int) $reservation['id']
                ];
            } else {
                $this->notifyUserCopyAvailable((int) $reservation['id']);
            }

            return true;

        } catch (\Throwable $e) {
            $this->rollbackIfOwned($ownTransaction);
            // In transazione esterna rilanciamo: altrimenti il proprietario farebbe
            // commit() di uno stato parziale (es. copia_id aggiornato ma stato copia
            // non impostato a 'prenotato') (CRITICAL #157).
            if ($this->externalTransaction) {
                throw $e;
            }
            SecureLogger::error(__('Errore riassegnazione copia'), [
                'libro_id' => $libroId,
                'copia_id' => $newCopiaId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Gestisce la perdita di una copia (es. segnata come persa/danneggiata).
     * Cerca di riassegnare la prenotazione a un'altra copia se possibile.
     */
    public function reassignOnCopyLost(int $copiaId): bool
    {
        // Trova un impegno HOLDING "futuro" su questa copia da riassegnare. Include
        // 'da_ritirare' (ritiro in attesa) oltre a 'prenotato' (BUG7b/D12): perdere
        // la copia di un ritiro in attesa deve riassegnarlo, non lasciarlo bloccato.
        // La finestra deve essere ancora valida (data_scadenza >= oggi): riassegnare
        // un hold già scaduto ne riattiverebbe di fatto la finestra su una nuova
        // copia — quello va lasciato alla scadenza/pulizia, non alla riassegnazione.
        $today = \App\Support\DateHelper::today();
        $calendar = \App\Support\LibraryCalendar::forDb($this->db);
        $originalBranch = $calendar->hasRules() ? \App\Support\LibraryCalendar::branchOfCopy($this->db, $copiaId) : null;
        $candidateFloor = $calendar->hasRules() ? '1000-01-01' : $today;
        $reservation = $this->usableHoldOnCopy($copiaId, $today);

        if ($reservation === null) {
            return false;
        }

        $libroId = (int) $reservation['libro_id'];
        $reservationId = (int) $reservation['id'];
        $resStart = (string) $reservation['data_prestito'];
        $resEnd = $calendar->nextOpenDay((string) $reservation['data_scadenza'], $originalBranch);
        $excludedCopies = [$copiaId]; // Copie da escludere dalla ricerca
        // The allocator pre-filters overlaps, so retries are only needed when a
        // concurrent transaction claims a candidate between lookup and lock.
        // A fixed limit of five used to give up even when a sixth physical copy
        // was free for the requested period.
        $maxRetries = 1000;

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            // Cerca un'altra copia disponibile per questo libro
            $nextCopyId = $this->findAvailableCopyExcluding(
                $libroId,
                $excludedCopies,
                $reservationId,
                (int) $reservation['utente_id'],
                $resStart,
                $resEnd,
                $today
            );

            if (!$nextCopyId) {
                // Nessuna copia disponibile
                return $this->handleNoCopyAvailable($reservationId, $copiaId, $resEnd);
            }

            // Riassegna
            $ownTransaction = $this->beginTransactionIfNeeded();
            try {
                // CI-SOFT-DELETE-EXEMPT: retrying an existing hold must serialize a deleted book's circulation rows.
                $lockBook = $this->db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
                $lockBook->bind_param('i', $libroId);
                $lockBook->execute();
                $lockBook->close();

                $lockReservation = $this->db->prepare("
                    SELECT id, copia_id, utente_id, data_prestito, data_scadenza
                    FROM prestiti
                    WHERE id = ? AND libro_id = ? AND copia_id = ?
                      AND data_scadenza >= ?
                      AND ( (attivo = 1 AND stato IN ('prenotato','da_ritirare'))
                            OR (attivo = 0 AND stato = 'pendente') )
                    FOR UPDATE
                ");
                $lockReservation->bind_param('iiis', $reservationId, $libroId, $copiaId, $candidateFloor);
                $lockReservation->execute();
                $currentReservation = $lockReservation->get_result()->fetch_assoc();
                $lockReservation->close();
                if (!$currentReservation) {
                    $this->rollbackIfOwned($ownTransaction);
                    return false;
                }
                $resStart = (string) $currentReservation['data_prestito'];
                $resEnd = $calendar->nextOpenDay((string) $currentReservation['data_scadenza'], $originalBranch);
                if ($resEnd < $today) {
                    $this->rollbackIfOwned($ownTransaction);
                    return false;
                }

                $committedCopyIds = (new \App\Support\LoanMultiplicityPolicy($this->db))
                    ->committedCopyIds($libroId, (int) $currentReservation['utente_id'], $reservationId);
                if (in_array($nextCopyId, $committedCopyIds, true)) {
                    $this->rollbackIfOwned($ownTransaction);
                    $excludedCopies[] = $nextCopyId;
                    continue;
                }

                // Lock della nuova copia e verifica stato (race condition protection)
                $stmt = $this->db->prepare("SELECT id, stato FROM copie WHERE id = ? FOR UPDATE");
                $stmt->bind_param('i', $nextCopyId);
                $stmt->execute();
                $copyStatus = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                // A copy currently 'prestato' is a valid target for a disjoint
                // future hold. Operationally unavailable states never are.
                if (!$copyStatus || in_array($copyStatus['stato'], ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento'], true)) {
                    $this->rollbackIfOwned($ownTransaction);
                    // Aggiungi questa copia alle escluse e riprova
                    $excludedCopies[] = $nextCopyId;
                    continue;
                }

                // Non riassegnare a una copia con un impegno HOLDING sovrapposto al
                // periodo della prenotazione: eviterebbe un SIGNAL del trigger di
                // overlap (BUG7b/D12). Overlap inclusivo.
                $ovl = $this->db->prepare("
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
                $ovl->bind_param('iisss', $nextCopyId, $reservationId, $resEnd, $today, $resStart);
                $ovl->execute();
                $hasOverlap = (bool) $ovl->get_result()->fetch_row();
                $ovl->close();
                if ($hasOverlap) {
                    $this->rollbackIfOwned($ownTransaction);
                    $excludedCopies[] = $nextCopyId;
                    continue;
                }
                $dueDate = (new CapacityService($this->db, lockingReads: true))
                    ->reservationDueDateForCopy($libroId, $nextCopyId, $resStart, $resEnd, $reservationId);
                if ($dueDate === null) {
                    $this->rollbackIfOwned($ownTransaction);
                    $excludedCopies[] = $nextCopyId;
                    continue;
                }

                // Aggiorna prenotazione
                $stmt = $this->db->prepare("UPDATE prestiti SET copia_id = ?, data_scadenza = ? WHERE id = ?");
                $stmt->bind_param('isi', $nextCopyId, $dueDate, $reservationId);
                $stmt->execute();
                $stmt->close();

                // Recompute instead of forcing 'prenotato': if the replacement
                // is physically out on a non-overlapping current loan it must
                // remain 'prestato' until return.
                if (!(new \App\Support\DataIntegrity($this->db))->recalculateBookAvailability($libroId, true)) {
                    throw new \RuntimeException("Failed to recalculate availability for libro_id={$libroId}");
                }

                $this->commitIfOwned($ownTransaction);

                return true;

            } catch (\Throwable $e) {
                $this->rollbackIfOwned($ownTransaction);
                // In transazione esterna un'eccezione genuina (la race "copia non
                // più disponibile" usa 'continue', non il catch) avvelena la
                // transazione del chiamante: rilanciamo invece di proseguire i
                // tentativi, così il proprietario fa rollback (CRITICAL #157).
                if ($this->externalTransaction) {
                    throw $e;
                }
                SecureLogger::error(__('Errore riassegnazione copia persa'), [
                    'copia_id' => $copiaId,
                    'reservation_id' => $reservationId,
                    'attempt' => $attempt + 1,
                    'error' => $e->getMessage()
                ]);
                // Aggiungi questa copia alle escluse e riprova
                $excludedCopies[] = $nextCopyId;
            }
        }

        // Esauriti i tentativi
        SecureLogger::warning(__('Esauriti tentativi riassegnazione copia'), [
            'copia_id' => $copiaId,
            'reservation_id' => $reservationId,
            'attempts' => $maxRetries
        ]);
        return $this->handleNoCopyAvailable($reservationId, $copiaId, $resEnd);
    }

    /**
     * The first hold on this copy that can still be used. Any pending row
     * bound to the copy counts, whatever its origin: a promoted reservation
     * and a request automatic approval bound to this copy hold it alike.
     *
     * @return array<string,mixed>|null
     */
    private function usableHoldOnCopy(int $copiaId, string $today, bool $lockingRead = false): ?array
    {
        $calendar = \App\Support\LibraryCalendar::forDb($this->db);
        $originalBranch = $calendar->hasRules() ? \App\Support\LibraryCalendar::branchOfCopy($this->db, $copiaId) : null;
        $candidateFloor = $calendar->hasRules() ? '1000-01-01' : $today;
        $lock = $lockingRead ? ' FOR UPDATE' : '';
        $stmt = $this->db->prepare("
            SELECT id, libro_id, utente_id, data_prestito, data_scadenza
            FROM prestiti
            WHERE copia_id = ?
            AND data_scadenza >= ?
            AND ( (attivo = 1 AND stato IN ('prenotato', 'da_ritirare'))
                  OR (attivo = 0 AND stato = 'pendente') )
            ORDER BY data_prestito ASC, id ASC{$lock}
        ");
        $stmt->bind_param('is', $copiaId, $candidateFloor);
        $stmt->execute();
        $rows = $stmt->get_result();
        $reservation = null;
        while ($candidate = $rows->fetch_assoc()) {
            if ($calendar->nextOpenDay((string) $candidate['data_scadenza'], $originalBranch) >= $today) {
                $reservation = $candidate;
                break;
            }
        }
        $stmt->close();

        return $reservation;
    }

    /** Reassign all still-usable holds without spinning on already expired rows. */
    public function reassignAllOnCopyLost(int $copyId): void
    {
        for ($guard = 0; $guard < 1000; $guard++) {
            if (!$this->reassignOnCopyLost($copyId)) {
                // A refused update (for example a trigger restoring the
                // assignment) must not look like the end of the queue.
                if ($this->usableHoldOnCopy($copyId, \App\Support\DateHelper::today(), lockingRead: true) !== null) {
                    throw new \RuntimeException('Hold could not be moved from copy ' . $copyId);
                }
                return;
            }
        }
        throw new \RuntimeException('Holds still on copy ' . $copyId . ' after reassignment');
    }

    /**
     * Gestisce il caso in cui non ci sono copie disponibili per una prenotazione.
     */
    private function handleNoCopyAvailable(int $reservationId, int $lostCopyId, string $promisedEnd): bool
    {
        // Meglio impostare copia_id a NULL per indicare "in coda senza copia" o "in attesa"
        // E notificare l'utente che è tornato in lista d'attesa
        $lookup = $this->db->prepare('SELECT libro_id FROM prestiti WHERE id = ?');
        $lookup->bind_param('i', $reservationId);
        $lookup->execute();
        $row = $lookup->get_result()->fetch_assoc();
        $lookup->close();
        if (!$row) {
            return false;
        }
        $libroId = (int) $row['libro_id'];

        $ownTransaction = $this->beginTransactionIfNeeded();
        try {
            // CI-SOFT-DELETE-EXEMPT: releasing an unassignable hold must work for a deleted book.
            $lockBook = $this->db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lockBook->bind_param('i', $libroId);
            $lockBook->execute();
            $lockBook->close();

            $current = $this->db->prepare('SELECT data_scadenza FROM prestiti WHERE id = ? AND libro_id = ? AND copia_id = ? FOR UPDATE');
            $current->bind_param('iii', $reservationId, $libroId, $lostCopyId);
            $current->execute();
            $storedEnd = $current->get_result()->fetch_row()[0] ?? null;
            $current->close();
            if ($storedEnd === null) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }
            if ($promisedEnd > $storedEnd) {
                $capacity = new CapacityService($this->db, lockingReads: true);
                // On a same-day handover the reopening day was never occupied
                // by this hold. Storing the adjusted date as an inclusive raw
                // end would reserve that day even though no copy was assigned.
                if ((new \App\Models\SettingsRepository($this->db))->allowsSameDayHandover()
                    || !$capacity->hasFreeCapacity($libroId, \App\Support\LibraryCalendar::shift((string) $storedEnd, 1), $promisedEnd, excludePrestitoId: $reservationId)) {
                    $promisedEnd = (string) $storedEnd;
                }
            }

            $stmt = $this->db->prepare("
                UPDATE prestiti
                SET copia_id = NULL, data_scadenza = GREATEST(data_scadenza, ?),
                    stato = IF(stato = 'da_ritirare', 'prenotato', stato),
                    pickup_deadline = NULL
                WHERE id = ? AND libro_id = ? AND copia_id = ?
                  AND ( (attivo = 1 AND stato IN ('prenotato','da_ritirare'))
                        OR (attivo = 0 AND stato = 'pendente') )
            ");
            $stmt->bind_param('siii', $promisedEnd, $reservationId, $libroId, $lostCopyId);
            $stmt->execute();
            $updated = $stmt->affected_rows;
            $stmt->close();
            if ($updated < 1) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }

            $this->commitIfOwned($ownTransaction);

            // Notifica DOPO il commit
            // Se siamo in transazione esterna, differisci la notifica
            if ($this->externalTransaction) {
                $this->deferredNotifications[] = [
                    'type' => 'copy_unavailable',
                    'prestitoId' => $reservationId,
                    'reason' => 'lost_copy'
                ];
            } else {
                $this->notifyUserCopyUnavailable($reservationId, 'lost_copy');
            }
            return true;

        } catch (\Throwable $e) {
            $this->rollbackIfOwned($ownTransaction);
            // In transazione esterna rilanciamo per non far committare al chiamante
            // un copia_id azzerato a metà (CRITICAL #157).
            if ($this->externalTransaction) {
                throw $e;
            }
            SecureLogger::error(__('Errore gestione copia non disponibile'), [
                'reservation_id' => $reservationId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Quando un libro viene restituito, controlla se ci sono prenotazioni in attesa
     * e assegna la copia restituita alla prossima prenotazione.
     */
    public function reassignOnReturn(int $copiaId): bool
    {
        // 1. Trova il libro
        $stmt = $this->db->prepare("SELECT libro_id FROM copie WHERE id = ?");
        $stmt->bind_param('i', $copiaId);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$res) {
            return false;
        }
        $libroId = (int) $res['libro_id'];

        // 2. Cerca la prenotazione più vecchia SENZA copia assegnata (o assegnata a copia non disp)
        // Nota: reassignOnNewCopy fa esattamente questo logicamente: prende una copia disponibile (questa)
        // e cerca chi ne ha bisogno. Ripeti finché aggancia: la stessa copia può
        // servire più hold a finestre DISGIUNTE (una sola assegnazione per
        // chiamata lasciava i successivi copyless fino allo sweep del cron).
        // Ogni aggancio riduce i candidati copyless, quindi il loop termina;
        // il bound è solo una cintura di sicurezza.
        $assignedAny = false;
        for ($i = 0; $i < 50; $i++) {
            if (!$this->reassignOnNewCopy($libroId, $copiaId)) {
                break;
            }
            $assignedAny = true;
        }
        return $assignedAny;
    }

    /**
     * Trova una copia disponibile escludendo una lista di copie.
     * @param int $libroId ID del libro
     * @param array<int> $excludeCopiaIds Array di ID copie da escludere
     */
    private function findAvailableCopyExcluding(
        int $libroId,
        array $excludeCopiaIds,
        int $reservationId,
        int $userId,
        string $startDate,
        string $endDate,
        string $applicationToday
    ): ?int
    {
        $sql = "
            SELECT c.id
            FROM copie c
            WHERE c.libro_id = ?
            AND c.stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
            AND " . (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('c') . "
            AND NOT EXISTS (
                SELECT 1
                FROM prestiti own
                WHERE own.copia_id = c.id
                  AND own.libro_id = ?
                  AND own.utente_id = ?
                  AND own.id <> ?
                  AND (
                      (own.attivo = 0 AND own.stato = 'pendente')
                      OR (own.attivo = 1 AND own.stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                  )
            )
            AND NOT EXISTS (
                SELECT 1
                FROM prestiti p
                WHERE p.copia_id = c.id
                  AND p.id <> ?
                  AND p.data_prestito <= ?
                  AND (p.stato = 'in_ritardo'
                       OR (p.stato = 'in_corso' AND p.data_scadenza < ?)
                       OR p.data_scadenza >= ?)
                  AND (
                      (p.attivo = 1 AND p.stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                      OR (p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL)
                  )
            )
        ";
        // DELIBERATE divergence from the three canonical #384 allocators: this
        // is a REASSIGNMENT (an already-promised hold being repointed after its
        // copy became unavailable), not a new request that can route to the
        // waitlist instead. Here the alternative to stacking date-disjoint
        // holds onto the replacement copy is cancelling them, so the overlap
        // test stays date-based (open-ended overdue included) and disjoint
        // preceding commitments remain valid targets — see the sibling comment
        // above ("a copy currently 'prestato' is a valid target for a disjoint
        // future hold") and tests/loan-edge-cases.unit.php which encodes this.
        $params = [$libroId, $libroId, $userId, $reservationId, $reservationId, $endDate, $applicationToday, $startDate];
        $types = 'iiiiisss';

        if (!empty($excludeCopiaIds)) {
            $placeholders = implode(',', array_fill(0, count($excludeCopiaIds), '?'));
            $sql .= " AND c.id NOT IN ($placeholders)";
            foreach ($excludeCopiaIds as $id) {
                $params[] = $id;
                $types .= "i";
            }
        }

        // #384 preference, identical to the canonical allocators: prefer a copy
        // with no later commitment (or whose next one is furthest away) so this
        // reassignment never makes an existing scheduled loan depend on this
        // borrower returning on time. `future.id <> ?` excludes the very hold
        // being repointed, which may still reference its old binding.
        $sql .= "
            ORDER BY COALESCE((
                SELECT MIN(future.data_prestito)
                FROM prestiti future
                WHERE future.copia_id = c.id
                  AND future.id <> ?
                  AND future.data_prestito > ?
                  AND (
                      (future.attivo = 1 AND future.stato IN ('in_corso','da_ritirare','prenotato','in_ritardo'))
                      OR (future.stato = 'pendente' AND future.copia_id IS NOT NULL)
                  )
            ), '9999-12-31') DESC,
            c.id ASC
            LIMIT 1";
        $params[] = $reservationId;
        $types .= 'i';
        $params[] = $endDate;
        $types .= 's';

        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $res ? (int) $res['id'] : null;
    }

    /**
     * Notifica l'utente che la copia prenotata è disponibile per il ritiro.
     */
    private function notifyUserCopyAvailable(int $prestitoId): void
    {
        // Recupera dati necessari per la notifica
        $stmt = $this->db->prepare("
            SELECT p.id, p.utente_id, p.libro_id, p.copia_id, p.data_prestito, p.data_scadenza,
                   u.email, u.nome as utente_nome,
                   l.titolo as libro_titolo, l.isbn13, l.isbn10
            FROM prestiti p
            JOIN utenti u ON p.utente_id = u.id
            JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
            WHERE p.id = ?
        ");
        $stmt->bind_param('i', $prestitoId);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$data || empty($data['email'])) {
            SecureLogger::warning(__('Impossibile notificare utente: dati mancanti'), [
                'prestito_id' => $prestitoId
            ]);
            return;
        }

        // Recupera autore principale
        $authorStmt = $this->db->prepare("
            SELECT " . \App\Support\AuthorName::displaySql('a') . " AS nome
            FROM autori a
            JOIN libri_autori la ON a.id = la.autore_id
            WHERE la.libro_id = ? AND la.ruolo IN ('principale', 'co-autore')
            ORDER BY la.ruolo = 'principale' DESC
            LIMIT 1
        ");
        $authorStmt->bind_param('i', $data['libro_id']);
        $authorStmt->execute();
        $author = $authorStmt->get_result()->fetch_assoc();
        $authorStmt->close();

        $isbn = $data['isbn13'] ?: $data['isbn10'] ?: '';

        $bookLink = book_url(['id' => $data['libro_id'], 'titolo' => $data['libro_titolo'] ?? '', 'autore' => $author['nome'] ?? '']);

        // #360 parity: date nella lingua del destinatario, non d/m/Y hard-coded.
        // I fallback testuali seguono lo stesso criterio: locale del
        // DESTINATARIO (translateInLocale), non quello della sessione corrente.
        $recipientLocale = $this->notificationService->resolveRecipientLocale((string) $data['email']);
        $variables = [
            'utente_nome' => $data['utente_nome'] ?: $this->notificationService->translateInLocale('Utente', $recipientLocale),
            'libro_titolo' => $data['libro_titolo'] ?: $this->notificationService->translateInLocale('Libro', $recipientLocale),
            'libro_autore' => $author['nome'] ?? $this->notificationService->translateInLocale('Autore sconosciuto', $recipientLocale),
            'libro_isbn' => $isbn,
            'data_inizio' => $data['data_prestito'] ? $this->notificationService->formatEmailDate((string) $data['data_prestito'], false, $recipientLocale) : '',
            'data_fine' => $data['data_scadenza'] ? $this->notificationService->formatEmailDate(\App\Support\LibraryCalendar::dueDate($this->db, (string) $data['data_scadenza'], $data['copia_id'] !== null ? (int) $data['copia_id'] : null), false, $recipientLocale) : '',
            // Emailed links: TrustedLink, never the request Host; null
            // becomes a plain-text pointer (EmailService).
            'book_url' => \App\Support\TrustedLink::fromAppUrl($bookLink),
            'profile_url' => \App\Support\TrustedLink::build(RouteTranslator::route('profile'))
        ];

        $sent = $this->notificationService->sendReservationBookAvailable($data['email'], $variables);

        if ($sent) {
            SecureLogger::info(__('Notifica prenotazione disponibile inviata'), [
                'prestito_id' => $prestitoId,
                'utente_id' => $data['utente_id']
            ]);
        } else {
            SecureLogger::warning(__('Invio notifica prenotazione fallito'), [
                'prestito_id' => $prestitoId,
                'utente_id' => $data['utente_id']
            ]);
        }
    }

    /**
     * Notifica l'utente che la copia prenotata non è più disponibile.
     */
    private function notifyUserCopyUnavailable(int $prestitoId, string $reason): void
    {
        // Recupera dati necessari
        $stmt = $this->db->prepare("
            SELECT p.id, p.utente_id, u.email, u.nome as utente_nome,
                   l.titolo as libro_titolo
            FROM prestiti p
            JOIN utenti u ON p.utente_id = u.id
            JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
            WHERE p.id = ?
        ");
        $stmt->bind_param('i', $prestitoId);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$data || empty($data['email'])) {
            SecureLogger::warning(__('Impossibile notificare utente copia non disponibile'), [
                'prestito_id' => $prestitoId,
                'reason' => $reason
            ]);
            return;
        }

        // Chiave sorgente (italiana) del motivo: la versione per l'EMAIL viene
        // resa nel locale del DESTINATARIO via translateInLocale, quella per la
        // notifica in-app degli admin resta nel locale di sessione (sotto).
        $reasonSource = match ($reason) {
            'lost_copy' => 'La copia assegnata è stata segnalata come persa o danneggiata',
            'expired' => 'La prenotazione è scaduta',
            default => 'La copia non è più disponibile'
        };
        $reasonText = match ($reason) {
            'lost_copy' => __('La copia assegnata è stata segnalata come persa o danneggiata'),
            'expired' => __('La prenotazione è scaduta'),
            default => __('La copia non è più disponibile')
        };
        $recipientLocale = $this->notificationService->resolveRecipientLocale((string) $data['email']);
        $reasonForEmail = $this->notificationService->translateInLocale($reasonSource, $recipientLocale);

        // Email all'utente la cui copia è diventata indisponibile (GAP-3).
        // Eseguito in modo differito (questo metodo è chiamato da
        // flushDeferredNotifications dopo il commit), quindi nessuna I/O in transazione.
        try {
            // sendCopyUnavailableNotification reports soft failures by returning
            // false (not only by throwing): handle that case too, otherwise a
            // silently undelivered email leaves no operational trace.
            $sent = $this->notificationService->sendCopyUnavailableNotification($data['email'], [
                'utente_nome' => $data['utente_nome'],
                'libro_titolo' => $data['libro_titolo'],
                'motivo' => $reasonForEmail,
            ]);
            if ($sent === false) {
                SecureLogger::warning(__('Email copia non disponibile non inviata'), [
                    'prestito_id' => $prestitoId,
                ]);
            }
        } catch (\Throwable $e) {
            SecureLogger::warning(__('Email copia non disponibile fallita'), [
                'prestito_id' => $prestitoId,
                'error' => $e->getMessage()
            ]);
        }

        // Crea notifica in-app per gli admin
        $this->notificationService->createNotification(
            'general',
            __('Prenotazione: copia non disponibile'),
            \sprintf(
                __('Prenotazione per "%s" (utente: %s) messa in attesa. %s.'),
                $data['libro_titolo'],
                $data['utente_nome'],
                $reasonText
            ),
            '/admin/loans',
            $prestitoId
        );

        SecureLogger::info(__('Notifica copia non disponibile creata'), [
            'prestito_id' => $prestitoId,
            'utente_id' => $data['utente_id'],
            'reason' => $reason
        ]);
    }

}
