<?php

namespace App\Controllers;

use mysqli;
use App\Support\RouteTranslator;

/**
 * Manages book reservations and their conversion to loans
 *
 * Handles the reservation queue system, availability checking,
 * and automatic conversion of reservations to loans when books
 * become available and the requested date arrives.
 *
 * @package App\Controllers
 */
class ReservationManager
{
    /** @var mysqli Database connection */
    private $db;

    /**
     * Create a new ReservationManager instance
     *
     * @param mysqli $db Database connection
     */
    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    /** @var \WeakMap<mysqli, bool>|null */
    private static ?\WeakMap $promotionLinkAvailable = null;

    /**
     * Updater's SchemaRepair adds this nullable column to existing installs.
     * Keep the legacy retry path while a database has the older schema.
     */
    public static function hasPromotionLink(mysqli $db): bool
    {
        self::$promotionLinkAvailable ??= new \WeakMap();
        return self::$promotionLinkAvailable[$db] ??= $db->query(
            "SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prenotazioni'
               AND COLUMN_NAME = 'prestito_promosso_id'"
        )->num_rows === 1;
    }

    /** @var bool Internal flag tracking whether we own the current transaction */
    private bool $inTransaction = false;

    /** @var bool Set by the caller when a transaction is already open externally */
    private bool $externalTransaction = false;

    /** @var array<int,array> Notifiche prenotazione da inviare dopo il commit esterno */
    private array $deferredReservationNotifications = [];

    /** @var array<int,array{email: string, variables: array}> Notifiche di scadenza coda (M11) da inviare dopo il commit esterno */
    private array $deferredExpiryNotifications = [];

    /**
     * Dichiara che il chiamante ha già aperto una transazione: in tal caso questo
     * manager NON aprirà una transazione propria (evita il commit implicito di una
     * begin_transaction() annidata). Da chiamare PRIMA di processBookAvailability().
     */
    public function setExternalTransaction(bool $external): void
    {
        $this->externalTransaction = $external;
    }

    /**
     * Invia le notifiche di prenotazione accodate durante una transazione esterna.
     * Da chiamare dal proprietario della transazione DOPO il proprio commit (P2).
     */
    public function flushDeferredNotifications(): void
    {
        $pending = $this->deferredReservationNotifications;
        $this->deferredReservationNotifications = [];
        foreach ($pending as $reservation) {
            try {
                $this->sendReservationNotification($reservation);
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error('Invio notifica prenotazione differita fallito', [
                    'prenotazione_id' => $reservation['id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Stesso pattern per le notifiche di scadenza coda accodate da
        // cancelExpiredReservations() in transazione esterna (M11).
        $pendingExpiry = $this->deferredExpiryNotifications;
        $this->deferredExpiryNotifications = [];
        if ($pendingExpiry !== []) {
            $notificationService = new \App\Support\NotificationService($this->db);
            foreach ($pendingExpiry as $expired) {
                try {
                    if (!$notificationService->sendQueueReservationExpiredNotification($expired['email'], $expired['variables'])) {
                        // Ritorno false = invio fallito senza eccezione: logga
                        // comunque, altrimenti la notifica si perde in silenzio.
                        \App\Support\SecureLogger::warning('Invio notifica scadenza prenotazione differita fallito (send=false)', [
                            'email_hash' => hash('sha256', (string) $expired['email']),
                        ]);
                    }
                } catch (\Throwable $e) {
                    \App\Support\SecureLogger::error('Invio notifica scadenza prenotazione differita fallito', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * Begin transaction only if not already in one.
     *
     * Usa un flag esplicito invece di @@autocommit: begin_transaction()/START
     * TRANSACTION NON modifica @@autocommit in mysqli/MySQL, quindi quel
     * rilevamento era inaffidabile e poteva aprire una transazione annidata
     * dentro quella del chiamante (commit implicito) — TXN-003.
     *
     * @return bool True if we started a new transaction, false if already in one
     */
    private function beginTransactionIfNeeded(): bool
    {
        if ($this->inTransaction || $this->externalTransaction) {
            return false; // Already in transaction, don't start a new one
        }
        if (!$this->db->begin_transaction()) {
            throw new \RuntimeException('Failed to start transaction');
        }
        $this->inTransaction = true;
        return true;
    }

    /**
     * Promote the queue of $bookId AFTER the caller has committed, each
     * promotion in a transaction of its own.
     *
     * For the request paths that lock the row of the reader they act for (the
     * eligibility gate) before they write: promotion locks the row of every
     * reader it considers, so run inside such a transaction it took a second
     * patron row while holding the first. Two requests whose titles' queues
     * are headed by each other's reader then locked the two rows in opposite
     * order, and InnoDB aborted one of them together with what its reader had
     * just asked for. Here no patron lock is held when promotion starts.
     *
     * Never throws: what the caller stored is already durable, and a
     * promotion that cannot be done now (a row busy elsewhere, a failed
     * write) is done by the next release path or maintenance run.
     *
     * @return int reservations turned into loan requests
     */
    public static function promoteAfterCommit(mysqli $db, int $bookId): int
    {
        $promoted = 0;
        try {
            $manager = new self($db);
            while ($promoted < 1000 && $manager->processBookAvailability($bookId)) {
                $promoted++;
            }
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('Queue promotion after commit failed', [
                'libro_id' => $bookId,
                'error' => $e->getMessage(),
            ]);
        }
        return $promoted;
    }

    /**
     * Commit transaction only if we started it
     *
     * @param bool $ownTransaction Whether we started the transaction
     */
    private function commitIfOwned(bool $ownTransaction): void
    {
        if ($ownTransaction) {
            $this->db->commit();
            $this->inTransaction = false;
        }
    }

    /**
     * Rollback transaction only if we started it
     *
     * @param bool $ownTransaction Whether we started the transaction
     */
    private function rollbackIfOwned(bool $ownTransaction): void
    {
        if ($ownTransaction) {
            $this->db->rollback();
            $this->inTransaction = false;
        }
    }

    /**
     * Process reservations when a book becomes available
     *
     * Converts the first date-eligible reservation whose period can be honored.
     * Earlier reservations retain their claim on capacity while waiting.
     *
     * Uses row-level locking (SELECT FOR UPDATE) to prevent race conditions
     * where multiple processes try to convert the same reservation.
     *
     * @param int $bookId The book ID to process reservations for
     * @return bool True if a reservation was successfully converted to a loan
     */
    public function processBookAvailability($bookId)
    {
        // Catalogue-only mode closes the staff loan screens, so promoting the
        // queue here would create a 'pendente' loan (holding a copy) that
        // nobody can approve or reject. Leave the queue untouched: it resumes
        // on the first release path or maintenance run after the mode is
        // switched off. Checked before any transaction or row lock, so a
        // caller's external transaction is not affected. Every caller treats
        // false as "nothing converted" and simply stops its loop.
        if (\App\Support\ConfigStore::isCatalogueMode()) {
            return false;
        }

        // App-timezone "today" (not PHP UTC) so MySQL-stored dates and the
        // eligibility comparison agree across the midnight boundary (#157).
        $today = \App\Support\DateHelper::today();
        $circulation = new \App\Services\CirculationPolicy($this->db);
        $limitSql = $circulation->totalLoanLimitSql('u');
        $ownTransaction = $this->beginTransactionIfNeeded();
        $candidateStmt = null;

        try {
            // Lock the book row first to serialize all reservation processing for this book
            $lockBookStmt = $this->db->prepare("SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $lockBookStmt->bind_param('i', $bookId);
            $lockBookStmt->execute();
            $lockBookResult = $lockBookStmt->get_result();
            $bookRow = $lockBookResult ? $lockBookResult->fetch_assoc() : null;
            $lockBookStmt->close();

            // Soft-deleted or non-existent book: stop before converting any
            // reservation into a loan for a title removed from the catalogue.
            // Without this guard the FOR UPDATE returns zero rows but the flow
            // proceeded anyway (libri queries MUST honour deleted_at IS NULL).
            if ($bookRow === null) {
                $this->commitIfOwned($ownTransaction);
                return false;
            }

            // Get the next date- and borrower-eligible reservation in queue.
            // Eligibility belongs inside the locking query: selecting a fixed
            // batch and discarding invalid patrons afterwards could leave a
            // valid position 26 blocked forever behind 25 suspended accounts.
            // FOR UPDATE (locking/current read): the book-level lock serializes
            // writers that follow the canonical order, but a CALLER's REPEATABLE
            // READ snapshot can predate that lock — a plain read here would then
            // still see a reservation that a competitor cancelled and committed
            // while we waited for the book lock, and promote/email it anyway.
            // The locking read always returns the latest committed row state.
            // Idoneità utente anche in promozione (M7 parity con store/approve):
            // un utente sospeso o con tessera scaduta mentre era in coda non va
            // promosso — la riga diverrebbe 'completata' + pendente con copia
            // che l'approvazione rifiuta comunque (403), bruciando la posizione
            // e tenendo la copia impegnata finché un admin non ripulisce a mano.
            // Le prenotazioni di utenti sospesi restano attive e continuano a
            // impegnare capacità, ma non devono amplificare i lock o rendere
            // irraggiungibile il primo candidato idoneo. Il predicato SQL cerca
            // direttamente il primo idoneo in FIFO; checkUser() rimane il gate
            // autorevole sotto la stessa transazione.
            // Patrons the per-material rules refuse (not loanable for their
            // type, or already at the limit for this material) are skipped
            // like those at their total limit; CapacityService leaves the
            // same reservations out of the occupied capacity.
            $materialRefused = $circulation->materialRefusedReservationUserIds((int) $bookId);
            $materialRefusedSql = $materialRefused === []
                ? ''
                : ' AND r.utente_id NOT IN (' . implode(',', array_map('intval', $materialRefused)) . ')';
            $candidateStmt = $this->db->prepare("
                SELECT r.*, u.email, u.nome, u.cognome
                FROM prenotazioni r
                JOIN utenti u ON r.utente_id = u.id
                WHERE r.libro_id = ? AND r.stato = 'attiva'
                AND " . \App\Support\LoanEligibility::promotableReservationWhere('r') . "
                AND " . \App\Support\LoanEligibility::eligibleUserWhere('u', $this->db) . "{$materialRefusedSql}
                AND ({$limitSql} <= 0 OR (
                    SELECT COUNT(*)
                    FROM prestiti cap
                    WHERE cap.utente_id = r.utente_id
                      AND cap.attivo = 1
                      AND cap.stato IN (" . \App\Services\CirculationPolicy::ACTIVE_LOAN_STATES_SQL . ")
                ) < {$limitSql})
                AND ((? IS NULL AND r.queue_position IS NOT NULL)
                     OR r.queue_position > ? OR (r.queue_position <=> ? AND r.id > ?))
                ORDER BY r.queue_position ASC, r.id ASC
                LIMIT 1
                FOR UPDATE
            ");
            $legacyFloor = \App\Support\LibraryCalendar::legacyReservationDeadlineFloor($this->db, $today, (int) $bookId);
            $position = null;
            $reservationId = 0;
            $candidateStmt->bind_param('isssiiii', $bookId, $today, $legacyFloor, $today, $position, $position, $position, $reservationId);

            while (true) {
                $candidateStmt->execute();
                $result = $candidateStmt->get_result();
                $nextReservation = $result->fetch_assoc();
                $result->free();
                if ($nextReservation === null) {
                    break;
                }
                $position = isset($nextReservation['queue_position']) ? (int) $nextReservation['queue_position'] : null;
                $reservationId = (int) $nextReservation['id'];
                $promotedUserId = (int) $nextReservation['utente_id'];
                $userLock = $this->db->prepare('SELECT id FROM utenti WHERE id = ? FOR UPDATE');
                $userLock->bind_param('i', $promotedUserId);
                $userLock->execute();
                $userLock->close();
                // Locking read under the row lock just taken: this transaction
                // (or the caller's) already has its snapshot, and a plain read
                // would not see a suspension committed since.
                $eligibilityError = \App\Support\LoanEligibility::checkUser(
                    $this->db,
                    $promotedUserId,
                    true
                );
                if ($eligibilityError !== null) {
                    \App\Support\SecureLogger::info('Promozione prenotazione saltata: utente non idoneo', [
                        'prenotazione_id' => (int) $nextReservation['id'],
                        'libro_id' => $bookId,
                        'utente_id' => (int) $nextReservation['utente_id'],
                        'motivo' => $eligibilityError,
                    ]);
                    continue;
                } else {
                    // The SQL predicate avoids head-of-line blocking; this
                    // second check under the user lock closes the race with
                    // approvals for other books (CirculationPolicy limits).
                    $limitError = $circulation->loanLimitError(
                        $circulation->forLoan($promotedUserId, (int) $bookId),
                        $promotedUserId
                    );
                    if ($limitError !== null) {
                        continue;
                    }
                }
                // Check if the desired date range is available. Resolve the canonical
                // R_END once: a legacy prenotazione may have data_fine_richiesta NULL but
                // data_scadenza_prenotazione set — passing the raw NULL would make
                // isDateRangeAvailable() return false and the row would never promote.
                $startDate = $nextReservation['data_inizio_richiesta']
                    ?: (!empty($nextReservation['data_scadenza_prenotazione'])
                        ? substr((string) $nextReservation['data_scadenza_prenotazione'], 0, 10)
                        : null);
                $endDate = $nextReservation['data_fine_richiesta']
                    ?: (!empty($nextReservation['data_scadenza_prenotazione'])
                        ? substr((string) $nextReservation['data_scadenza_prenotazione'], 0, 10)
                        : $startDate);
                if ($nextReservation['data_inizio_richiesta'] === null && $startDate !== null && $startDate <= $today) {
                    // A legacy deadline on a closed day can still be used on
                    // reopening. Start the resulting loan on that usable day.
                    $startDate = \App\Support\LibraryCalendar::requestStartDay($this->db, $startDate, (int) $bookId);
                    if ($startDate > $today) {
                        continue;
                    }
                }
                // Feed both resolved bounds to createLoanFromReservation() too.
                // Legacy rows can have a NULL requested start but a valid legacy
                // deadline; selecting them without normalising the start would
                // still make isDateRangeAvailable() reject them forever.
                $nextReservation['data_inizio_richiesta'] = $startDate;
                // Capacity is checked on the day the loan will end, which a
                // closure can put after the requested one (an open day stays as it is).
                $storedEndDate = (string) $endDate;
                $endDate = \App\Support\LibraryCalendar::requestDueDate($this->db, (string) $endDate, 0, $bookId);
                if ($endDate < $today) {
                    // The window is over, closures included: promoting it
                    // would write a loan request dated in the past and hold
                    // the copy the next reader is waiting for. The row stays
                    // for cancelExpiredReservations(), which tells the reader.
                    continue;
                }
                $nextReservation['data_fine_richiesta'] = $endDate;
                $headQueuePos = isset($nextReservation['queue_position']) ? (int) $nextReservation['queue_position'] : null;

                // Keep FIFO over requests already competing with the head.
                // A later reader's separate window still owns its added days.
                if ($endDate > $storedEndDate && !(new \App\Services\CapacityService($this->db, lockingReads: true))->hasFreeCapacity(
                    $bookId, \App\Support\LibraryCalendar::shift($storedEndDate, 1), $endDate,
                    excludeReservationId: (int) $nextReservation['id'],
                    excludeReservationsAfterQueuePos: $headQueuePos,
                    excludeQueueTailStartingBy: $storedEndDate
                )) {
                    // Leave this hold intact and consider later readers whose
                    // dates fit around it and all other existing commitments.
                    \App\Support\SecureLogger::info('Promozione prenotazione rinviata: la chiusura allunga il periodo su una promessa già fatta', [
                        'prenotazione_id' => (int) $nextReservation['id'],
                        'libro_id' => $bookId,
                        'fine_richiesta' => $storedEndDate,
                        'fine_effettiva' => $endDate,
                    ]);
                    continue;
                }

                // #157: pass the promoted reservation's queue_position so the
                // capacity gate ignores waitlist entries BEHIND it (they would
                // otherwise block the head when the waitlist fully subscribes the
                // copies — e.g. 1 copy + 2 queued reservations promoted 0).
                if ($this->isDateRangeAvailable($bookId, $startDate, $endDate, (int) $nextReservation['id'], $headQueuePos)) {
                    // Snapshot per l'audit PRIMA del claim (riga già lockata FOR
                    // UPDATE): così il diff attiva -> completata è coerente.
                    $activityBefore = \App\Support\ActivityLog::loadReservationSnapshot($this->db, (int) $nextReservation['id']);

                    // Claim the reservation FIRST with a state-guarded UPDATE.
                    // The `AND stato = 'attiva'` guard + affected_rows check is the
                    // last line of defense: if a competitor cancelled/changed this
                    // reservation and committed in the meantime (0 rows touched),
                    // we must NOT create the loan nor queue the "book available"
                    // email — an unguarded UPDATE here resurrected a cancelled
                    // reservation to 'completata' and emailed the user.
                    $claim = $this->db->prepare("UPDATE prenotazioni SET stato = 'completata' WHERE id = ? AND stato = 'attiva'");
                    $claim->bind_param('i', $nextReservation['id']);
                    $claim->execute();
                    $claimed = $claim->affected_rows;
                    $claim->close();
                    if ($claimed !== 1) {
                        // Nothing mutated: skip this reservation entirely.
                        $this->commitIfOwned($ownTransaction);
                        return false;
                    }

                    // Create the loan - check return value to handle race conditions
                    // Note: createLoanFromReservation() handles its own transaction internally
                    // when called standalone, but here we're already in a transaction
                    $loanCreated = $this->createLoanFromReservation($nextReservation, $storedEndDate);

                    if ($loanCreated === null || $loanCreated === false) {
                        // Restore the claim first: with an EXTERNAL transaction we cannot
                        // roll back the owner's work, and leaving the row
                        // 'completata' without its loan would be committed by the
                        // caller (reservation lost). We still hold the row lock,
                        // so this compensating UPDATE cannot race.
                        $unclaim = $this->db->prepare("UPDATE prenotazioni SET stato = 'attiva' WHERE id = ? AND stato = 'completata'");
                        $unclaim->bind_param('i', $nextReservation['id']);
                        $unclaim->execute();
                        $unclaim->close();
                        if ($loanCreated === null) {
                            // No copy can serve this reader; no loan was written.
                            continue;
                        }
                        $this->rollbackIfOwned($ownTransaction);
                        return false;
                    }
                    // The e-mail states this loan's day, not a recomputed one.
                    $nextReservation['prestito_id'] = (int) $loanCreated;
                    if (self::hasPromotionLink($this->db)) {
                        $link = $this->db->prepare('UPDATE prenotazioni SET prestito_promosso_id = ? WHERE id = ?');
                        $link->bind_param('ii', $loanCreated, $nextReservation['id']);
                        $link->execute();
                        $link->close();
                    }

                    // BUG9/D4 double-subtraction fix: the reservation is claimed
                    // 'completata' BEFORE createLoanFromReservation() recalcs, so
                    // the new pendente+copy loan and the waitlist slot are never
                    // both counted. Recalc once more after the allocation settles
                    // so the commitment is counted exactly once.
                    $integrity = new \App\Support\DataIntegrity($this->db);
                    if (!$integrity->recalculateBookAvailability($bookId, true)) {
                        throw new \RuntimeException('Failed to recalculate availability after reservation promotion.');
                    }

                    // Update queue positions for remaining reservations.
                    // Pass the completed reservation's position: the converted
                    // reservation is the lowest *date-eligible* one, which is
                    // not necessarily queue_position = 1 (earlier positions may
                    // have a future start date). Decrementing everything > 1
                    // would collide positions when a non-head reservation is
                    // promoted. Legacy queue_position NULL: (int)NULL = 0 farebbe
                    // decrementare TUTTE le posizioni attive — ricompattiamo
                    // invece l'intera coda (L7).
                    if ($headQueuePos !== null) {
                        $this->updateQueuePositions($bookId, $headQueuePos);
                    } else {
                        $this->reorderQueuePositions($bookId);
                    }

                    // Audit della promozione DENTRO la transazione (stesso
                    // pattern degli altri eventi circolazione): operatore SYSTEM,
                    // source 'promotion'. recordReservationEvent assorbe i propri
                    // errori e non può abortire la promozione.
                    \App\Support\ActivityLog::recordReservationEvent(
                        $this->db,
                        (int) $nextReservation['id'],
                        'reservation.promoted',
                        $activityBefore,
                        source: 'promotion',
                        operatorId: \App\Support\ActivityLog::SYSTEM_OPERATOR,
                        promotedLoanId: (int) $loanCreated
                    );

                    $this->commitIfOwned($ownTransaction);

                    // Se possediamo la transazione (già committata sopra) inviamo subito.
                    // Con una transazione ESTERNA non possiamo inviare ora (il commit del
                    // chiamante non è ancora avvenuto): accodiamo e il chiamante invierà
                    // dopo il proprio commit via flushDeferredNotifications(). Senza questo,
                    // con setExternalTransaction(true) la notifica veniva persa (P2).
                    if ($ownTransaction) {
                        $this->sendReservationNotification($nextReservation);
                    } else {
                        $this->deferredReservationNotifications[] = $nextReservation;
                    }

                    return true;
                }
            }

            $this->commitIfOwned($ownTransaction);
            return false;

        } catch (\Throwable $e) {
            $this->rollbackIfOwned($ownTransaction);
            // Con una transazione del CHIAMANTE (external) non possiamo assorbire
            // l'errore ritornando false: il chiamante farebbe comunque commit() di
            // uno stato parziale (es. prestito creato ma prenotazione ancora
            // 'attiva'). Rilanciamo così è il proprietario a fare rollback. Quando
            // possediamo noi la transazione l'abbiamo già annullata sopra: logghiamo
            // e ritorniamo false come prima (CRITICAL #157).
            if ($this->externalTransaction) {
                throw $e;
            }
            \App\Support\SecureLogger::error('processBookAvailability error', ['error' => $e->getMessage()]);
            return false;
        } finally {
            $candidateStmt?->close();
        }
    }

    /**
     * Check if a date range has available copies (multi-copy aware)
     *
     * Counts loanable copies and overlapping loans to determine
     * if at least one copy is available for the requested period.
     * Note: Does not count reservations, as they use a queue system.
     *
     * @param int $bookId The book ID
     * @param string|null $startDate Start date (Y-m-d format)
     * @param string|null $endDate End date (Y-m-d format)
     * @return bool True if at least one copy is available
     */
    private function isDateRangeAvailable($bookId, $startDate, $endDate, ?int $excludeReservationId = null, ?int $excludeReservationsAfterQueuePos = null)
    {
        if (!$startDate || !$endDate) {
            return false;
        }

        // Canonical capacity gate (CapacityService): OCC counts HOLDING loans AND
        // active reservations — the waitlist occupies one capacity unit for its
        // promised period. This is the promotion gate, so it excludes the
        // reservation being promoted (it would otherwise block its own conversion).
        // Same predicate as the admin creation gate and the overbooked auditor —
        // one source of truth, no drift.
        $capacity = new \App\Services\CapacityService($this->db);
        return $capacity->hasFreeCapacity(
            (int) $bookId,
            (string) $startDate,
            (string) $endDate,
            excludeReservationId: $excludeReservationId,
            excludeReservationsAfterQueuePos: $excludeReservationsAfterQueuePos
        );
    }

    /**
     * Create a pending loan from an approved reservation
     *
     * Finds an available copy, locks it to prevent race conditions,
     * and creates a loan with state 'pendente' and origin 'prenotazione'.
     * The loan requires admin confirmation of physical book pickup.
     *
     * @param array{id?: int|string, libro_id: int, utente_id: int, data_inizio_richiesta: string, data_fine_richiesta: string, queue_position?: int|string|null} $reservation Reservation data
     * @return int|false|null Loan ID on success, null if no copy fits, false on write failure.
     */
    private function createLoanFromReservation($reservation, ?string $storedEndDate = null)
    {
        $bookId = (int) $reservation['libro_id'];
        $startDate = $reservation['data_inizio_richiesta'];
        // Closures calendar: the loan's due date moves to the next open day.
        $endDate = \App\Support\LibraryCalendar::requestDueDate($this->db, (string) $reservation['data_fine_richiesta'], 0, $bookId);

        // Always create as 'pendente' (attivo=0) - requires admin confirmation of physical pickup
        // Origin is 'prenotazione' to distinguish from manual requests
        $newState = 'pendente';
        $origine = 'prenotazione';

        // Start transaction only if not already in one (e.g., called from MaintenanceService)
        // This prevents nested transaction issues with MySQLi
        $ownTransaction = $this->beginTransactionIfNeeded();

        try {
            // Find an available copy for this date range (no overlapping loans).
            // Promotion happens only when the requested start has arrived, so a
            // physically-out ('prestato') copy is intentionally excluded here;
            // it becomes eligible through the return/reassignment path.
            // The NOT EXISTS clause ensures no overlapping loans for the requested dates
            // Note: 'da_ritirare' copies are still 'disponibile' but have a loan reservation
            // Come per gli altri allocatori (approveLoan, activateScheduledLoans,
            // findAvailableCopyExcluding): mai una copia già impegnata dallo
            // STESSO utente per questo titolo, a prescindere dalle date — due
            // righe aperte devono rappresentare due copie fisiche distinte.
            // #366 residual: un 'in_corso' scaduto per data ma non ancora
            // flippato dal cron blocca come 'in_ritardo' (open-ended).
            // #384 multi-copy: fra più copie compatibili, preserva gli impegni
            // futuri già assegnati. Una copia senza impegni successivi viene
            // scelta per prima; altrimenti si usa quella il cui prossimo impegno
            // è più lontano. Così la promozione FIFO non si appoggia alla
            // restituzione puntuale della stessa copia quando una sorella resta
            // completamente libera.
            $today = \App\Support\DateHelper::today();
            $promotedUserId = (int) $reservation['utente_id'];
            $copyStmt = $this->db->prepare("
                SELECT c.id FROM copie c
                WHERE c.libro_id = ?
                AND c.stato IN ('disponibile', 'prenotato')
                AND " . (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('c') . "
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
                    AND (p.stato = 'in_ritardo' OR (p.stato = 'in_corso' AND p.data_scadenza < ?) OR p.data_scadenza >= ?)
                    AND (
                        (p.attivo = 1 AND p.stato IN ('in_corso', 'da_ritirare', 'prenotato', 'in_ritardo'))
                        OR (p.stato = 'pendente' AND p.copia_id IS NOT NULL)  -- pending conversion holds this copy (#157, model A-refined)
                    )
                )
                -- #384 (I1): a preference alone is insufficient. Reject any copy
                -- carrying a PRECEDING commitment (starts on/before this window's
                -- end) so FIFO promotion never binds a copy whose availability
                -- depends on an earlier borrower returning on time. Identical to
                -- the request gate (findAssignableInLibraryCopyThrough) and the
                -- approval Step-2d prior-dependency guard so all three agree.
                AND NOT EXISTS (
                    SELECT 1 FROM prestiti prior
                    WHERE prior.copia_id = c.id
                    AND prior.data_prestito <= ?
                    AND (
                        (prior.attivo = 1 AND prior.stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                        OR (prior.attivo = 0 AND prior.stato = 'pendente' AND prior.copia_id IS NOT NULL)
                    )
                )
                ORDER BY COALESCE((
                    SELECT MIN(future.data_prestito)
                    FROM prestiti future
                    WHERE future.copia_id = c.id
                    AND future.data_prestito > ?
                    AND (
                        (future.attivo = 1 AND future.stato IN ('in_corso', 'da_ritirare', 'prenotato', 'in_ritardo'))
                        OR (future.stato = 'pendente' AND future.copia_id IS NOT NULL)
                    )
                ), '9999-12-31') DESC,
                c.id ASC
            ");
            $copyStmt->bind_param('iiisssss', $bookId, $bookId, $promotedUserId, $endDate, $today, $startDate, $endDate, $endDate);
            $copyStmt->execute();
            $candidates = $copyStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $copyStmt->close();

            $capacity = new \App\Services\CapacityService($this->db, lockingReads: true);
            $hasCalendar = \App\Support\LibraryCalendar::forDb($this->db)->hasRules();
            $copyId = null;
            foreach ($candidates as $candidate) {
                $candidateId = (int) $candidate['id'];
                // Lock copy and re-check overlap to prevent race conditions
                $lockCopyStmt = $this->db->prepare("SELECT id FROM copie WHERE id = ? FOR UPDATE");
                $lockCopyStmt->bind_param('i', $candidateId);
                $lockCopyStmt->execute();
                $lockCopyStmt->close();

                // FOR UPDATE (locking/current read) like approveLoan's final overlap
                // check: with a plain read a caller whose REPEATABLE READ snapshot
                // predates the book lock would miss a loan a competitor just
                // committed on this copy and double-commit the same copia_id.
                $overlapCopyStmt = $this->db->prepare("
                    SELECT 1 FROM prestiti
                    WHERE copia_id = ?
                    AND (
                        (utente_id = ? AND libro_id = ?
                         AND ( (attivo = 0 AND stato = 'pendente')
                               OR (attivo = 1 AND stato IN ('in_corso','da_ritirare','prenotato','in_ritardo')) ))
                        OR (
                            data_prestito <= ?
                            AND (stato = 'in_ritardo' OR (stato = 'in_corso' AND data_scadenza < ?) OR data_scadenza >= ?)
                            AND (
                                (attivo = 1 AND stato IN ('in_corso','da_ritirare','prenotato','in_ritardo'))
                                OR (stato = 'pendente' AND copia_id IS NOT NULL)  -- pending conversion holds this copy (#157, model A-refined)
                            )
                        )
                    )
                    LIMIT 1
                    FOR UPDATE
                ");
                $overlapCopyStmt->bind_param('iiisss', $candidateId, $promotedUserId, $bookId, $endDate, $today, $startDate);
                $overlapCopyStmt->execute();
                $overlapCopy = $overlapCopyStmt->get_result()->fetch_assoc();
                $overlapCopyStmt->close();


                if ($overlapCopy) {
                    continue;
                }

                // A closed return day still occupies the copy through its usable
                // return day. Keeping the old stored date would hide the added
                // days while the loan is pending and shift them back on approval.
                $branchDue = \App\Services\CirculationPolicy::dueDateFor((string) $endDate, 0, $this->db, $candidateId);
                if ($branchDue > $endDate && !$capacity->hasFreeCapacity(
                    $bookId, \App\Support\LibraryCalendar::shift((string) $endDate, 1), $branchDue,
                    excludeReservationsAfterQueuePos: isset($reservation['queue_position']) ? (int) $reservation['queue_position'] : null,
                    excludeQueueTailStartingBy: $storedEndDate ?? (string) $endDate
                )) {
                    continue;
                }
                // The aggregate gate cannot tell whether this specific copy
                // is still held by a loan with a calendar-adjusted return day.
                if ($hasCalendar && $capacity->copyHasHoldingLoan($bookId, $candidateId, (string) $startDate, $branchDue)) {
                    continue;
                }

                $copyId = $candidateId;
                $endDate = $branchDue;
                break;
            }
            if ($copyId === null) {
                $this->rollbackIfOwned($ownTransaction);
                return null;
            }

            // Create loan with copia_id and origine='prenotazione'
            // Copy stays available until admin confirms physical pickup
            $stmt = $this->db->prepare("
                INSERT INTO prestiti (libro_id, utente_id, copia_id, data_prestito, data_scadenza, stato, origine, attivo)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0)
            ");
            $stmt->bind_param(
                'iiissss',
                $reservation['libro_id'],
                $reservation['utente_id'],
                $copyId,
                $startDate,
                $endDate,
                $newState,
                $origine
            );
            $stmt->execute();
            $loanId = $this->db->insert_id;
            $stmt->close();

            // Verify INSERT succeeded (insert_id = 0 means failure)
            if ($loanId <= 0) {
                $this->rollbackIfOwned($ownTransaction);
                return false;
            }

            // Note: Copy status is NOT updated here - it remains 'disponibile'
            // The copy will be marked as 'prestato' when admin approves the pickup
            // via LoanApprovalController::approveLoan()

            // Update book availability (inside transaction)
            $integrity = new \App\Support\DataIntegrity($this->db);
            if (!$integrity->recalculateBookAvailability($bookId, true)) {
                throw new \RuntimeException('Failed to recalculate availability for the promoted reservation.');
            }

            $this->commitIfOwned($ownTransaction);
            return $loanId;

        } catch (\Throwable $e) {
            $this->rollbackIfOwned($ownTransaction);
            // In transazione esterna rilanciamo: assorbire qui lascerebbe il
            // chiamante a fare commit() di un INSERT prestiti parziale (CRITICAL #157).
            if ($this->externalTransaction) {
                throw $e;
            }
            \App\Support\SecureLogger::error('ReservationManager: failed to create loan from reservation', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Decrement queue positions after a reservation is completed
     *
     * Only positions strictly greater than the completed reservation's
     * position are shifted down, so promoting a non-head reservation (when
     * earlier positions are not yet date-eligible) does not corrupt the queue.
     *
     * @param int $bookId The book ID
     * @param int $completedPosition Queue position of the reservation just removed
     * @return void
     */
    private function updateQueuePositions($bookId, int $completedPosition)
    {
        // Two-phase move avoids transient duplicate positions regardless of
        // MySQL's row-update order; the DB trigger enforces uniqueness among
        // active queue rows on every individual row transition.
        // Offset DINAMICO (MAX attivo): un offset fisso può collidere con
        // posizioni residue già oltre l'offset (run interrotti/dati sporchi);
        // pos + MAX è sempre > MAX, quindi sopra ogni posizione esistente.
        $offset = $this->maxActiveQueuePosition((int) $bookId);
        if ($offset <= 0) {
            return; // nessuna posizione attiva da spostare
        }
        $stmt = $this->db->prepare("
            UPDATE prenotazioni
            SET queue_position = queue_position + ?
            WHERE libro_id = ? AND stato = 'attiva' AND queue_position > ?
        ");
        $stmt->bind_param('iii', $offset, $bookId, $completedPosition);
        $stmt->execute();
        $stmt->close();

        $threshold = $completedPosition + $offset;
        $decrement = $offset + 1;
        $stmt = $this->db->prepare("
            UPDATE prenotazioni
            SET queue_position = queue_position - ?
            WHERE libro_id = ? AND stato = 'attiva' AND queue_position > ?
        ");
        $stmt->bind_param('iii', $decrement, $bookId, $threshold);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Highest queue_position among the book's active reservations (0 if none).
     * Read inside the caller's transaction: it is the collision-free base for
     * the temporary shift offsets used by the queue reorder paths.
     */
    private function maxActiveQueuePosition(int $bookId): int
    {
        $stmt = $this->db->prepare("SELECT COALESCE(MAX(queue_position), 0) FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva'");
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $max = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();
        return $max;
    }

    protected function notificationService(): \App\Support\NotificationService
    {
        return new \App\Support\NotificationService($this->db);
    }

    /**
     * Send notification email when reservation book becomes available
     *
     * Sends the truthful 'reservation_awaiting_approval' email template.
     * Updates the notifica_inviata flag only on successful send.
     *
     * @param array{id: int, libro_id: int, email: string, nome: string, cognome: string, data_inizio_richiesta: string, data_fine_richiesta: string} $reservation Reservation data with user info
     * @return bool True if email was sent successfully
     */
    private function sendReservationNotification(array $reservation): bool
    {
        $claimed = false;
        $revertClaim = function () use ($reservation): void {
            $stmt = $this->db->prepare("UPDATE prenotazioni SET notifica_inviata = 0 WHERE id = ?");
            $stmt->bind_param('i', $reservation['id']);
            $stmt->execute();
            $stmt->close();
        };

        try {
            // Claim atomico PRIMA dell'invio (stesso pattern claim-then-send dello
            // sweep): tra il commit del chiamante e il flush differito lo sweep
            // retryUnsentReservationNotifications() (cron/login admin) può leggere
            // la stessa riga completata+notifica_inviata=0 e inviare — senza claim
            // l'utente riceveva l'email 'reservation_book_available' doppia.
            // affected_rows=0 => un altro processo ha già preso in carico (o già
            // inviato) questa notifica. Ripristinato a 0 su invio fallito, così la
            // riga resta eleggibile per il run successivo.
            $claimStmt = $this->db->prepare("UPDATE prenotazioni SET notifica_inviata = 1 WHERE id = ? AND notifica_inviata = 0");
            $claimStmt->bind_param('i', $reservation['id']);
            $claimStmt->execute();
            $claimed = $claimStmt->affected_rows === 1;
            $claimStmt->close();
            if (!$claimed) {
                return false;
            }

            // Get book details
            $stmt = $this->db->prepare("
                SELECT l.titolo, COALESCE(l.isbn13, l.isbn10, '') as isbn,
                       GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . " ORDER BY la.ruolo='principale' DESC, la.ordine_credito SEPARATOR ', ') AS autore
                FROM libri l
                LEFT JOIN libri_autori la ON l.id = la.libro_id AND la.ruolo IN ('principale', 'co-autore')
                LEFT JOIN autori a ON la.autore_id = a.id
                WHERE l.id = ? AND l.deleted_at IS NULL
                GROUP BY l.id, l.titolo, l.isbn13, l.isbn10
            ");
            $stmt->bind_param('i', $reservation['libro_id']);
            $stmt->execute();
            $result = $stmt->get_result();
            $book = $result->fetch_assoc();
            $stmt->close();

            if (!$book) {
                $revertClaim();
                return false;
            }

            $bookLink = book_url([
                'id' => $reservation['libro_id'],
                'titolo' => $book['titolo'] ?? '',
                'autore' => $book['autore'] ?? ''
            ]);

            // #360 parity: formatta le date nella lingua del DESTINATARIO come
            // tutta la pipeline email (warning/overdue/solleciti), non nel
            // locale di installazione.
            $notificationService = $this->notificationService();
            $recipientLocale = $notificationService->resolveRecipientLocale((string) $reservation['email']);

            $variables = [
                'utente_nome' => $reservation['nome'],
                'libro_titolo' => $book['titolo'],
                // Fallback tradotto nel locale del DESTINATARIO (#360 parity),
                // come le date qui sotto: la stringa era hardcoded in italiano.
                'libro_autore' => $book['autore'] ?: $notificationService->translateInLocale('Autore non specificato', $recipientLocale),
                'libro_isbn' => $book['isbn'] ?: 'N/A',
                'data_inizio' => $notificationService->formatEmailDate((string) $reservation['data_inizio_richiesta'], false, $recipientLocale),
                'data_fine' => $notificationService->formatEmailDate($this->noticeDueDate($reservation), false, $recipientLocale),
                // Emailed links: TrustedLink, never the request Host; null
                // becomes a plain-text pointer (EmailService).
                'book_url' => \App\Support\TrustedLink::fromAppUrl($bookLink),
                'profile_url' => \App\Support\TrustedLink::build(RouteTranslator::route('profile'))
            ];
            $success = $notificationService->sendReservationBookAvailable(
                $reservation['email'],
                $variables
            );

            // notifica_inviata è già a 1 dal claim atomico in testa: su invio
            // fallito rilascia il claim, così la riga 'completata' con
            // notifica_inviata=0 viene ripresa da
            // retryUnsentReservationNotifications() al run di manutenzione/cron
            // successivo (M4) — prima nessuno le rileggeva e l'email era persa.
            if (!$success) {
                $revertClaim();
                \App\Support\SecureLogger::warning('ReservationManager: email send failed, will be retried by retryUnsentReservationNotifications() on next maintenance run', [
                    'reservation_id' => (int) $reservation['id'],
                ]);
            }

            return $success;

        } catch (\Throwable $e) {
            if ($claimed) {
                try {
                    $revertClaim();
                } catch (\Throwable $revertError) {
                    \App\Support\SecureLogger::error('ReservationManager: failed to release notification claim', [
                        'reservation_id' => (int) $reservation['id'],
                        'error' => $revertError->getMessage(),
                    ]);
                }
            }
            \App\Support\SecureLogger::error('ReservationManager: failed to send reservation notification', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * The return day the e-mail states: the usable day of the loan the
     * promotion created (its branch, a later calendar move or a refused one
     * included), read from that loan rather than recomputed from the
     * request. The promotion passes the loan id; the retry sweep finds the
     * loan by book, reader, origin and creation time. Without a loan, the day the
     * request would get.
     *
     * @param array<string, mixed> $reservation
     */
    private function noticeDueDate(array $reservation): string
    {
        $bookId = (int) $reservation['libro_id'];
        $loanId = (int) ($reservation['prestito_id'] ?? 0);
        $loan = null;
        if ($loanId > 0) {
            $stmt = $this->db->prepare("SELECT data_scadenza, copia_id FROM prestiti WHERE id = ? AND libro_id = ?");
            $stmt->bind_param('ii', $loanId, $bookId);
        } else {
            // The retry sweep: the promotion created the loan after the
            // reservation was made, in the transaction that completed it, so
            // the loan is the first one this reader got from a reservation of
            // this book since the reservation's creation. created_at never
            // moves; updated_at only moves forward (each failed send reverts
            // the claim and touches it). The reservation is completed before
            // the loan is inserted, after the copy lock and the capacity
            // reads, so the loan can be a few seconds (a lock wait) newer
            // than the completion: the upper bound keeps ten minutes of
            // slack, harmless since the earliest loan wins. Staff may have
            // changed the loan's dates before the retry, so dates play no
            // part in the lookup.
            $userId = (int) $reservation['utente_id'];
            $madeAt = (string) ($reservation['created_at'] ?? '');
            $completedAt = (string) ($reservation['updated_at'] ?? '');
            if ($completedAt === '') {
                $completedAt = \App\Support\DateHelper::now();
            }
            if ($madeAt === '') {
                $madeAt = $completedAt;
                $stmt = $this->db->prepare("
                    SELECT data_scadenza, copia_id FROM prestiti
                    WHERE libro_id = ? AND utente_id = ? AND origine = 'prenotazione'
                      AND data_scadenza IS NOT NULL
                      AND created_at BETWEEN ? - INTERVAL 8 DAY AND ? + INTERVAL 10 MINUTE
                    ORDER BY created_at DESC, id DESC
                    LIMIT 1
                ");
            } else {
                $stmt = $this->db->prepare("
                    SELECT data_scadenza, copia_id FROM prestiti
                    WHERE libro_id = ? AND utente_id = ? AND origine = 'prenotazione'
                      AND data_scadenza IS NOT NULL
                      AND created_at BETWEEN ? AND ? + INTERVAL 10 MINUTE
                    ORDER BY created_at, id
                    LIMIT 1
                ");
            }
            if ($stmt !== false) {
                $stmt->bind_param('iiss', $bookId, $userId, $madeAt, $completedAt);
            }
        }
        if ($stmt !== false) {
            $stmt->execute();
            $loan = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if (is_array($loan) && !empty($loan['data_scadenza'])) {
            $stored = substr((string) $loan['data_scadenza'], 0, 10);
            return \App\Support\LibraryCalendar::dueDate($this->db, $stored, $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null);
        }
        return \App\Support\LibraryCalendar::requestDueDate($this->db, (string) $reservation['data_fine_richiesta'], 0, $bookId);
    }

    /**
     * Ritenta l'invio delle email 'reservation_book_available' fallite (M4).
     *
     * sendReservationNotification() setta notifica_inviata solo a successo, ma la
     * prenotazione è già 'completata' PRIMA dell'invio: senza questo sweep un
     * hiccup SMTP al momento della promozione perdeva l'email per sempre (nessun
     * altro codice rilegge completata + notifica_inviata=0). Finestra di 7 giorni:
     * oltre, l'avviso non è più utile all'utente.
     *
     * The seven days run from the promotion (the creation of the promoted
     * loan): every failed attempt stamps prenotazioni.updated_at again, so that
     * column never ages. And the e-mail says "wait for approval", so it is only
     * due while the promoted loan is still pending: after approval the reader
     * has already been told the book is ready.
     *
     * Da chiamare FUORI da ogni transazione (invia email direttamente):
     * MaintenanceService::runAll() e il cron automatic-notifications.
     *
     * @param int $limit Massimo numero di prenotazioni da riprocessare per run
     * @return int Numero di email inviate con successo
     */
    public function retryUnsentReservationNotifications(int $limit = 20): int
    {
        $limit = max(1, $limit);
        // "Adesso" applicativo (M9) come base della finestra di recupero
        $cutoff = date('Y-m-d H:i:s', strtotime(\App\Support\DateHelper::now() . ' -7 days'));

        // New promotions persist the link in the same transaction as the
        // loan, even if the optional audit write fails. Use audit only to
        // identify a legacy promotion, never a manual completion.
        $linkedLoan = self::hasPromotionLink($this->db) ? 'r.prestito_promosso_id' : 'NULL';
        $stmt = $this->db->prepare("
            SELECT r.*, u.email, u.nome, u.cognome, pr.id AS prestito_id
            FROM prenotazioni r
            JOIN utenti u ON r.utente_id = u.id
            LEFT JOIN log_modifiche promoted ON {$linkedLoan} IS NULL AND promoted.id = (
                SELECT l.id FROM log_modifiche l
                WHERE l.tabella = 'libri' AND l.record_id = r.libro_id
                  AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(l.dati_nuovi), l.dati_nuovi, '{}'), '$._activity.event')) LIKE 'reservation.%'
                  AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(l.dati_nuovi), l.dati_nuovi, '{}'), '$._activity.entity_id')) = CAST(r.id AS CHAR)
                  AND NOT (
                      JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(l.dati_precedenti), l.dati_precedenti, '{}'), '$.stato'))
                      <=> JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(l.dati_nuovi), l.dati_nuovi, '{}'), '$.stato'))
                  )
                ORDER BY l.id DESC LIMIT 1
            ) AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(promoted.dati_nuovi), promoted.dati_nuovi, '{}'), '$._activity.event')) = 'reservation.promoted'
            JOIN prestiti pr ON pr.id = COALESCE(
                {$linkedLoan},
                CAST(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(promoted.dati_nuovi), promoted.dati_nuovi, '{}'), '$._activity.promoted_loan_id')) AS UNSIGNED),
                (
                    SELECT IF(COUNT(*) = 1, MAX(legacy.id), NULL) FROM prestiti legacy
                    WHERE legacy.libro_id = r.libro_id AND legacy.utente_id = r.utente_id AND legacy.origine = 'prenotazione'
                      AND legacy.created_at BETWEEN GREATEST(r.created_at, promoted.data_modifica - INTERVAL 10 MINUTE)
                                                AND promoted.data_modifica
                )
            ) AND pr.libro_id = r.libro_id AND pr.utente_id = r.utente_id AND pr.origine = 'prenotazione'
            WHERE r.stato = 'completata' AND r.notifica_inviata = 0
              AND pr.attivo = 0 AND pr.stato = 'pendente'
              AND COALESCE(r.data_inizio_richiesta, DATE(r.data_scadenza_prenotazione)) IS NOT NULL
              AND pr.created_at >= ?
            ORDER BY r.updated_at ASC
            LIMIT ?
        ");
        $stmt->bind_param('si', $cutoff, $limit);
        $stmt->execute();
        $result = $stmt->get_result();
        $reservations = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();

        $sentCount = 0;
        if ($reservations === []) {
            return 0;
        }

        // Claim-then-send (stesso pattern di warning/overdue): i tre percorsi
        // che invocano questo sweep (cron automatic-notifications, cron
        // full-maintenance e runIfNeeded() da login admin) usano lock diversi
        // e possono girare in overlap. Il claim atomico vive DENTRO
        // sendReservationNotification() — così copre anche il flush differito
        // post-commit, che prima inviava senza claim e in overlap con questo
        // sweep raddoppiava l'email; su invio fallito è sempre lui a
        // rilasciare il claim, così la riga resta eleggibile al run dopo.
        foreach ($reservations as $reservation) {
            // Normalizza entrambi gli estremi come CapacityService: le righe
            // legacy possono avere start/fine NULL ma una scadenza valida.
            $reservation['data_inizio_richiesta'] = $reservation['data_inizio_richiesta']
                ?: substr((string) $reservation['data_scadenza_prenotazione'], 0, 10);
            $reservation['data_fine_richiesta'] = $reservation['data_fine_richiesta']
                ?: (!empty($reservation['data_scadenza_prenotazione'])
                    ? substr((string) $reservation['data_scadenza_prenotazione'], 0, 10)
                    : $reservation['data_inizio_richiesta']);

            if ($this->sendReservationNotification($reservation)) {
                $sentCount++;
            }
        }

        return $sentCount;
    }

    /**
     * Check if book is available for loan (multi-copy aware)
     *
     * @param int $bookId The book ID
     * @param string|null $startDate Start date of the requested period (Y-m-d format). Defaults to today.
     * @param string|null $endDate End date of the requested period (Y-m-d format). Defaults to startDate.
     * @return bool True if at least one copy is available for the entire requested period
     */
    public function isBookAvailableForImmediateLoan($bookId, ?string $startDate = null, ?string $endDate = null, ?int $excludeUserId = null): bool
    {
        // Default to today (app timezone, M9): date('Y-m-d') usa la timezone del
        // processo e a cavallo della mezzanotte sbaglierebbe il giorno richiesto.
        $startDate = $startDate ?: \App\Support\DateHelper::today();
        $endDate = $endDate ?: $startDate;

        // Validate date format and ensure start <= end
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            return false;
        }
        if ($startDate > $endDate) {
            return false;
        }

        // First check if ANY copies exist in the copie table for this book
        // This distinguishes between "no records" vs "all copies lost/damaged"
        $existStmt = $this->db->prepare("SELECT COUNT(*) as total FROM copie WHERE libro_id = ?");
        $existStmt->bind_param('i', $bookId);
        $existStmt->execute();
        $totalCopiesExist = (int) ($existStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $existStmt->close();

        if ($totalCopiesExist > 0) {
            // Copies exist in copie table - count only loanable ones.
            $totalStmt = $this->db->prepare("
                SELECT COUNT(*) as total FROM copie
                WHERE libro_id = ? AND stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                  AND " . (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('') . "
            ");
            $totalStmt->bind_param('i', $bookId);
            $totalStmt->execute();
            $totalCopies = (int) ($totalStmt->get_result()->fetch_assoc()['total'] ?? 0);
            $totalStmt->close();

            // If all copies are lost/damaged, book is unavailable
            if ($totalCopies === 0) {
                return false;
            }
        } else {
            // No copies in copie table - fallback to libri.copie_totali for legacy data
            $fallbackStmt = $this->db->prepare("SELECT IFNULL(copie_totali, 1) AS copie_totali FROM libri WHERE id = ? AND deleted_at IS NULL");
            $fallbackStmt->bind_param('i', $bookId);
            $fallbackStmt->execute();
            $fallbackResult = $fallbackStmt->get_result();
            $fallbackRow = $fallbackResult !== false ? $fallbackResult->fetch_assoc() : null;
            $fallbackStmt->close();

            // If book doesn't exist or is soft-deleted, return false
            if ($fallbackRow === null) {
                return false;
            }
            $totalCopies = (int) $fallbackRow['copie_totali'];

            if ($totalCopies === 0) {
                return false;
            }
        }

        // Canonical OCC (CapacityService): per-day peak of HOLDING loans + active
        // reservations over the requested period, using the canonical 3-step
        // coalesce chain and the full HOLDING predicate (incl. the pendente+copy
        // holder). excludeUserId drops the requesting user's own commitments so
        // they are not blocked by themselves. Replaces the previous naive
        // loans+reservations sum and the 2-step coalesce.
        $capacity = new \App\Services\CapacityService($this->db);
        $occupied = $capacity->occupiedCount(
            (int) $bookId,
            (string) $startDate,
            (string) $endDate,
            excludeUserId: $excludeUserId
        );

        // Multi-copy: available if peak occupancy is below the (possibly legacy) capacity.
        return $occupied < $totalCopies;
    }

    /**
     * Cancel reservations that have passed their expiration date
     *
     * Marks reservations as 'annullata' when data_scadenza_prenotazione
     * is in the past, reorders queue positions for affected books and
     * notifies the affected users (M11: prima la scadenza era silenziosa).
     * A row without a stored deadline (imports, legacy data) expires at the
     * end of its last requested day: promotion refuses a window that is over,
     * so such a row would otherwise wait in the queue forever.
     *
     * Uses transaction to ensure atomic update and queue reordering; le
     * notifiche partono solo DOPO il commit (differite via
     * flushDeferredNotifications() quando la transazione è esterna).
     *
     * @return int Number of reservations cancelled
     */
    public function cancelExpiredReservations(): int
    {
        // Closures calendar: a queue reservation does not lose its place on a
        // day the library is closed (same rule as checkExpiredReservations()).
        if (!\App\Support\LibraryCalendar::forDb($this->db)->isOpen(\App\Support\DateHelper::today())) {
            return 0;
        }
        $ownTransaction = false;
        $expiryNotifications = [];

        try {
            // "Adesso" nel timezone applicativo come parametro bound (M9): NOW()
            // dipende dalla session timezone del client DB (il cron forzava UTC,
            // il web non imposta nulla). Un unico valore condiviso da SELECT e
            // UPDATE garantisce anche che le due query vedano le stesse righe.
            $now = \App\Support\DateHelper::now();
            $today = substr($now, 0, 10);
            // Candidate rows: a stored deadline that has passed or, without
            // one, a last requested day before today. Bound to (now, today).
            $expiringSql = "(
                    data_scadenza_prenotazione < ?
                    OR (data_scadenza_prenotazione IS NULL
                        AND COALESCE(data_fine_richiesta, data_inizio_richiesta) >= '1000-01-01'
                        AND COALESCE(data_fine_richiesta, data_inizio_richiesta) < ?)
                )";
            $deadlineOf = static fn (array $row): string => $row['data_scadenza_prenotazione'] !== null
                ? (string) $row['data_scadenza_prenotazione']
                : (string) ($row['data_fine_richiesta'] ?? $row['data_inizio_richiesta']) . ' 23:59:59';

            // Resolve affected books first, then lock them in deterministic order
            // BEFORE locking reservation rows. The previous reservations->libri
            // order crossed every create/cancel path (libri->prenotazioni).
            // This lookup is a plain read and runs BEFORE the transaction opens
            // (lock-first, as the desk's write paths resolve their book): inside
            // it, it would create the REPEATABLE READ snapshot ahead of the book
            // locks, and the queue renumbering and the availability recount
            // below would not see a reservation or a loan a competitor committed
            // while this sweep waited for a book. The rows to expire are read
            // again under the locks, so a stale candidate list costs nothing.
            $booksStmt = $this->db->prepare("
                SELECT DISTINCT libro_id
                FROM prenotazioni
                WHERE stato = 'attiva'
                  AND {$expiringSql}
                ORDER BY libro_id
            ");
            $booksStmt->bind_param('ss', $now, $today);
            $booksStmt->execute();
            $booksResult = $booksStmt->get_result();
            $affectedBooks = [];
            while ($book = $booksResult->fetch_assoc()) {
                $affectedBooks[] = (int) $book['libro_id'];
            }
            $booksStmt->close();

            if ($affectedBooks === []) {
                return 0;
            }

            $ownTransaction = $this->beginTransactionIfNeeded();

            // CI-SOFT-DELETE-EXEMPT: expiry cleanup must release queues belonging to deleted books too.
            $bookLock = $this->db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            foreach ($affectedBooks as $bookId) {
                $bookLock->bind_param('i', $bookId);
                $bookLock->execute();
                $bookLock->get_result();
            }
            $bookLock->close();
            $bookIdsSql = implode(',', $affectedBooks);

            // First, lock the expiring rows BEFORE updating (FOR UPDATE, solo su
            // prenotazioni: nessuna JOIN qui per non estendere il lock ad altre
            // tabelle) and collect the data needed for queue reordering and for
            // the user notifications (M11).
            $selectStmt = $this->db->prepare("
                SELECT id, libro_id, utente_id, data_scadenza_prenotazione, data_inizio_richiesta, data_fine_richiesta
                FROM prenotazioni
                WHERE stato = 'attiva'
                AND {$expiringSql}
                AND libro_id IN ($bookIdsSql)
                FOR UPDATE
            ");
            $selectStmt->bind_param('ss', $now, $today);
            $selectStmt->execute();
            $result = $selectStmt->get_result();
            $expiring = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
            $selectStmt->close();

            $expiring = array_values(array_filter($expiring, fn (array $row): bool =>
                \App\Support\LibraryCalendar::reservationExpired(
                    $this->db, $deadlineOf($row), (int) $row['libro_id'], $now
                )
            ));
            if ($expiring === []) {
                $this->commitIfOwned($ownTransaction);
                return 0;
            }
            $expiredIdsSql = implode(',', array_map(static fn (array $row): int => (int) $row['id'], $expiring));
            $affectedBooks = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['libro_id'], $expiring)));

            // Snapshot pre-UPDATE per l'audit di ogni riga espirata (righe già
            // lockate): il diff attiva -> annullata deve partire dallo stato vero.
            $expiryAuditBefore = [];
            foreach ($expiring as $row) {
                $expiryAuditBefore[(int) $row['id']] =
                    \App\Support\ActivityLog::loadReservationSnapshot($this->db, (int) $row['id']);
            }

            // Dati utente/titolo per le notifiche, letti ora (prima dell'UPDATE)
            // con le righe già lockate. Libri soft-deleted esclusi: la prenotazione
            // viene comunque annullata ma senza email (convenzione deleted_at).
            $infoStmt = $this->db->prepare("
                SELECT u.email, u.nome, l.titolo
                FROM prenotazioni r
                JOIN utenti u ON r.utente_id = u.id
                JOIN libri l ON r.libro_id = l.id AND l.deleted_at IS NULL
                WHERE r.id = ?
            ");
            foreach ($expiring as $row) {
                $reservationId = (int) $row['id'];
                $infoStmt->bind_param('i', $reservationId);
                $infoStmt->execute();
                $infoResult = $infoStmt->get_result();
                $info = $infoResult ? $infoResult->fetch_assoc() : null;
                if ($info && !empty($info['email'])) {
                    $expiryNotifications[] = [
                        'email' => $info['email'],
                        'variables' => [
                            'utente_nome' => $info['nome'],
                            'libro_titolo' => $info['titolo'],
                            // Raw: formattata da sendQueueReservationExpiredNotification()
                            // The effective deadline expiry used, not a closed stored day.
                            'data_scadenza' => \App\Support\LibraryCalendar::reservationDeadline(
                                $this->db, $deadlineOf($row), (int) $row['libro_id']
                            ),
                        ],
                    ];
                }
            }
            $infoStmt->close();

            // Only the locked rows whose effective, branch-specific deadline
            // has elapsed may expire. The raw date is only a candidate filter.
            $stmt = $this->db->prepare("
                UPDATE prenotazioni
                SET stato = 'annullata'
                WHERE stato = 'attiva'
                AND {$expiringSql}
                AND id IN ($expiredIdsSql)
            ");
            $stmt->bind_param('ss', $now, $today);
            $stmt->execute();
            $cancelledCount = $this->db->affected_rows;
            $stmt->close();

            // Audit DENTRO la transazione: ogni scadenza automatica lascia un
            // evento `reservation.expired` con operatore SYSTEM e source 'sweep'
            // (parità con gli altri sweep di circolazione). Il helper assorbe i
            // propri errori: un audit fallito non annulla lo sweep.
            foreach ($expiring as $row) {
                \App\Support\ActivityLog::recordReservationEvent(
                    $this->db,
                    (int) $row['id'],
                    'reservation.expired',
                    $expiryAuditBefore[(int) $row['id']] ?? [],
                    source: 'sweep',
                    operatorId: \App\Support\ActivityLog::SYSTEM_OPERATOR
                );
            }

            // Reorder queue positions for affected books and refresh their
            // availability (#157): a today-covering active reservation absorbs a
            // copy, so a book freed purely by an expired reservation would keep
            // a stale 'prenotato'/0-availability status until an unrelated event
            // recalculated it. Recalc here, inside the transaction.
            $integrity = new \App\Support\DataIntegrity($this->db);
            foreach ($affectedBooks as $bookId) {
                $this->reorderQueuePositions($bookId);
                if (!$integrity->recalculateBookAvailability($bookId, true)) {
                    throw new \RuntimeException('Failed to recalculate availability after reservation expiry.');
                }
            }

            $this->commitIfOwned($ownTransaction);

            // La capacità liberata dalle scadenze deve promuovere SUBITO la coda
            // dei libri interessati, senza dipendere dall'ordine dei task di
            // runAll (che potrebbe aver già processato questi libri prima dello
            // sweep). Con transazione propria (già committata sopra) ogni
            // processBookAvailability apre/chiude la sua; con transazione
            // ESTERNA gira dentro quella del chiamante e in caso di errore
            // rilancia (il proprietario fa rollback), mentre le notifiche
            // restano differite fino al flush post-commit del chiamante.
            foreach ($affectedBooks as $bookId) {
                try {
                    for ($promoGuard = 0; $promoGuard < 1000 && $this->processBookAvailability($bookId); $promoGuard++) {
                        // promuovi finché la capacità liberata converte la prossima prenotazione
                    }
                } catch (\Throwable $promoError) {
                    if (!$ownTransaction) {
                        // Transazione del chiamante: rilancia, il proprietario
                        // deciderà il rollback.
                        throw $promoError;
                    }
                    // Transazione propria GIÀ committata: un errore di
                    // promozione non deve sopprimere le email di scadenza
                    // dovute per annullamenti ormai persistiti.
                    \App\Support\SecureLogger::warning('Promozione post-scadenza fallita', [
                        'libro_id' => $bookId,
                        'error' => $promoError->getMessage(),
                    ]);
                }
            }

            // Notifiche di scadenza (M11), MAI dentro la transazione: se la
            // possediamo l'abbiamo appena committata e inviamo subito; se è
            // esterna accodiamo e sarà flushDeferredNotifications() a inviare
            // dopo il commit del chiamante (stesso pattern P2).
            if ($expiryNotifications !== []) {
                if ($ownTransaction) {
                    $notificationService = new \App\Support\NotificationService($this->db);
                    foreach ($expiryNotifications as $expired) {
                        try {
                            $notificationService->sendQueueReservationExpiredNotification($expired['email'], $expired['variables']);
                        } catch (\Throwable $notifError) {
                            \App\Support\SecureLogger::warning('Invio notifica scadenza prenotazione fallito', [
                                'error' => $notifError->getMessage(),
                            ]);
                        }
                    }
                } else {
                    foreach ($expiryNotifications as $expired) {
                        $this->deferredExpiryNotifications[] = $expired;
                    }
                }
            }

            return $cancelledCount;

        } catch (\Throwable $e) {
            $this->rollbackIfOwned($ownTransaction);
            // In transazione esterna rilanciamo (stesso pattern di
            // processBookAvailability): assorbire qui lascerebbe il chiamante
            // committare uno stato parziale che rollbackIfOwned non ha annullato.
            if ($this->externalTransaction) {
                throw $e;
            }
            \App\Support\SecureLogger::error('cancelExpiredReservations error', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Reorder queue positions to be sequential starting from 1
     *
     * Called after cancellations to ensure no gaps in queue positions.
     *
     * @param int $bookId The book ID
     * @return void
     */
    private function reorderQueuePositions($bookId)
    {
        // Ordinamento deterministico (P2): le user-variable MySQL in un
        // UPDATE ... ORDER BY non garantiscono l'ordine di assegnazione su MySQL 8 /
        // MariaDB 10.3+. Leggiamo le righe ordinate e riscriviamo queue_position con
        // un loop esplicito (stesso pattern già usato in DataIntegrity).
        $sel = $this->db->prepare("
            SELECT id FROM prenotazioni
            WHERE libro_id = ? AND stato = 'attiva'
            ORDER BY queue_position ASC, id ASC
        ");
        $sel->bind_param('i', $bookId);
        $sel->execute();
        $res = $sel->get_result();
        $ids = [];
        while ($r = $res->fetch_assoc()) {
            $ids[] = (int) $r['id'];
        }
        $sel->close();

        // Offset DINAMICO: un offset fisso può collidere con posizioni residue
        // già oltre l'offset. Deve superare sia il MAX attivo (fase di shift)
        // sia l'ultima posizione finale assegnata (con righe NULL, N può
        // superare il MAX e raggiungere la zona temporanea).
        $offset = max($this->maxActiveQueuePosition((int) $bookId), count($ids));
        if ($offset > 0) {
            $shift = $this->db->prepare("
                UPDATE prenotazioni
                SET queue_position = queue_position + ?
                WHERE libro_id = ? AND stato = 'attiva' AND queue_position IS NOT NULL
            ");
            $shift->bind_param('ii', $offset, $bookId);
            $shift->execute();
            $shift->close();
        }

        $pos = 0;

        $upd = $this->db->prepare("UPDATE prenotazioni SET queue_position = ? WHERE id = ?");
        foreach ($ids as $id) {
            $pos++;
            $upd->bind_param('ii', $pos, $id);
            $upd->execute();
        }
        $upd->close();
    }
}
