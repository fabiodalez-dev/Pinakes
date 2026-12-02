<?php
declare(strict_types=1);

namespace App\Models;

use mysqli;
use App\Controllers\ReservationManager;
use App\Support\DataIntegrity;
use App\Support\DateHelper;
use App\Support\SecureLogger;

class LoanRepository
{
    public function __construct(private mysqli $db) {}

    public function listRecent(int $limit = 100): array
    {
        $rows = [];
        $sql = "SELECT p.id, l.titolo AS libro_titolo, CONCAT(u.nome,' ',u.cognome) AS utente_nome,
                       " . self::scopedBorrowerEmailSql('u') . " as utente_email, p.copia_id, p.data_prestito, p.data_scadenza, p.data_restituzione, p.stato, p.attivo
                FROM prestiti p
                LEFT JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
                LEFT JOIN utenti u ON p.utente_id = u.id
                ORDER BY p.id DESC
                LIMIT ?";
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param('i', $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row + \App\Support\LibraryCalendar::loanDates($this->db, $row);
        }
        return $rows;
    }

    /**
     * SQL expression for the borrower's email in a loan LIST (utenti aliased
     * $alias): the email itself for administrators and Staff, blank for an
     * account outside the operator's borrower scope otherwise. A custom role
     * that works the loan desk still sees an administrator's or a Staff
     * account's loan (the copy has to come back), never that account's
     * address: the same rule PrestitiController::redactOutOfScopeContact()
     * applies to a single loan, here for the lists and the export.
     * No placeholders: Permissions::accountScopeSql() is literal SQL.
     */
    public static function scopedBorrowerEmailSql(string $alias = 'u'): string
    {
        $scope = \App\Support\Permissions::accountScopeSql($alias, \App\Support\Permissions::SCOPE_BORROWER);
        return $scope === '' ? "{$alias}.email" : "IF(1 = 1{$scope}, {$alias}.email, '')";
    }

    public function getById(int $id, bool $scopeToBorrower = false): ?array
    {
        $sql = "SELECT p.*, l.titolo AS libro, l.sottotitolo AS libro_sottotitolo, l.isbn13, l.isbn10,
                       c.numero_inventario AS copia_inventario,
                       CONCAT(u.nome,' ',u.cognome) AS utente,
                       u.email AS utente_email,
                       u.codice_tessera AS utente_tessera,
                       u.telefono AS utente_telefono,
                       u.indirizzo AS utente_indirizzo,
                       (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . " ORDER BY a.nome SEPARATOR ', ')
                        FROM libri_autori la
                        JOIN autori a ON la.autore_id = a.id
                        WHERE la.libro_id = p.libro_id AND la.ruolo IN ('principale','co-autore')) AS autori
                FROM prestiti p
                LEFT JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
                LEFT JOIN copie c ON p.copia_id = c.id
                LEFT JOIN utenti u ON p.utente_id = u.id
                WHERE p.id=?" . ($scopeToBorrower ? \App\Support\Permissions::accountScopeSql('u', \App\Support\Permissions::SCOPE_BORROWER) : '') . " LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc();
        return $row ? $row + \App\Support\LibraryCalendar::loanDates($this->db, $row) : null;
    }

    /**
     * @deprecated Inserimento prestito senza copia_id/stato/data_scadenza né
     * controllo di overlap/disponibilità: bypassa tutta la logica di prestito e
     * può creare doppi prestiti sulla stessa copia (CONC-04). Usa invece
     * PrestitiController::store() (creazione admin) o
     * ReservationManager::createLoanFromReservation() (da prenotazione), che
     * applicano lock, overlap check e selezione copia.
     *
     * @param array<string,mixed> $data
     */
    public function create(array $data): int
    {
        throw new \LogicException(
            'LoanRepository::create() è disabilitato (CONC-04): bypassa overlap e '
            . 'selezione copia. Usa PrestitiController::store() o '
            . 'ReservationManager::createLoanFromReservation().'
        );
    }

    /**
     * Edit ONLY the user-editable fields of a loan. It deliberately never writes
     * the lifecycle columns (attivo / stato / data_restituzione / restituito_in_ritardo)
     * nor libro_id / copia_id — editing a loan must not resurrect a returned one
     * (BUG1/I1) nor decouple the copy from its book (BUG2/I7). Lifecycle changes
     * go through the dedicated return/approve/cancel paths, never through here.
     *
     * @param array<string,mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $sql = "UPDATE prestiti SET utente_id=?, data_prestito=?, data_scadenza=?, processed_by=? WHERE id=?";
        $stmt = $this->db->prepare($sql);
        $utente_id = (int) ($data['utente_id'] ?? 0);
        // "Oggi" nel timezone applicativo (M9): mai date() (TZ processo, spesso UTC).
        $data_prestito = $data['data_prestito'] ?? DateHelper::today();
        if (isset($data['data_scadenza'])) {
            $data_scadenza = $data['data_scadenza'];
        } else {
            // Fallback dalla setting di durata prestito: il vecchio +14gg
            // hardcoded era metà del default seminato (30) e ignorava la
            // configurazione dell'admin — stesso fix M5b già applicato a renew().
            $policy = (new \App\Services\CirculationPolicy($this->db))->forExistingLoan($id, $utente_id > 0 ? $utente_id : null);
            $data_scadenza = \App\Services\CirculationPolicy::dueDateFor((string) $data_prestito, $policy->durationDays, $this->db);
        }
        $processed_by = $data['processed_by'] ?? null;
        $stmt->bind_param('issii', $utente_id, $data_prestito, $data_scadenza, $processed_by, $id);
        return $stmt->execute();
    }

    public function getActiveLoanByBook(int $bookId): ?array
    {
        $sql = "SELECT p.*, 
                       CONCAT(u.nome, ' ', u.cognome) AS utente_nome,
                       u.email AS utente_email,
                       u.id AS utente_id,
                       CONCAT(staff.nome, ' ', staff.cognome) AS processed_by_name
                FROM prestiti p
                LEFT JOIN utenti u ON p.utente_id = u.id
                LEFT JOIN utenti staff ON p.processed_by = staff.id
                WHERE p.libro_id = ?
                  AND p.attivo = 1
                  AND p.stato IN ('in_corso','in_ritardo')
                ORDER BY p.data_prestito DESC
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $res = $stmt->get_result();
        $loan = $res->fetch_assoc();
        $stmt->close();

        return $loan ? $loan + \App\Support\LibraryCalendar::loanDates($this->db, $loan) : null;
    }

    /**
     * Chiude un prestito APERTO registrandolo come 'restituito'.
     *
     * Guardia di stato (H1): opera SOLO su prestiti con attivo=1 e stato
     * in_corso/in_ritardo. Richiudere un prestito già 'restituito'
     * sovrascriverebbe data_restituzione a oggi e ricalcolerebbe
     * restituito_in_ritardo contro oggi (falso ritardo che inquina storico e
     * statistiche); chiudere un prenotato/da_ritirare/pendente lo
     * registrerebbe come consegnato — quei casi passano dai percorsi dedicati
     * (annullamento/scadenza ritiro), che gestiscono anche la riassegnazione.
     *
     * I parametri expected* sono un optimistic identity guard per protocolli
     * esterni: se forniti, libro e utente risolti prima della transazione devono
     * ancora coincidere con la riga bloccata. In questo modo un CheckIn NCIP non
     * può chiudere un prestito riassegnato durante la finestra TOCTOU.
     *
     * $source finisce nell'evento audit loan.returned: i chiamanti di protocollo
     * (es. NCIP CheckInItem) passano il proprio canale, il default 'manual'
     * preserva il comportamento storico dei percorsi admin.
     *
     * @return bool false se il prestito non esiste, non è chiudibile o non
     *              corrisponde più all'identità attesa.
     */
    public function close(int $id, ?int $expectedBookId = null, ?int $expectedUserId = null, string $source = 'manual', ?int $staffId = null): bool
    {
        // ORDINE DI LOCK CANONICO (P3): determina il libro del prestito con una
        // lettura NON bloccante PRIMA di begin_transaction() (lock-first, MVCC),
        // poi blocca la riga `libri` PRIMA e infine quella del prestito — stesso
        // ordine di store/approveLoan/renew per evitare deadlock. La lettura sta
        // FUORI dalla transazione: sotto REPEATABLE READ la read view nasce alla
        // prima consistent read in transazione, e farla nascere prima del lock
        // renderebbe le SELECT non bloccanti successive (promozione coda,
        // capacity gate) cieche ai commit concorrenti avvenuti durante l'attesa
        // del lock — es. una prenotazione appena annullata verrebbe promossa.
        $lookup = $this->db->prepare('SELECT libro_id FROM prestiti WHERE id=?');
        $lookup->bind_param('i', $id);
        $lookup->execute();
        $lrow = $lookup->get_result()->fetch_assoc();
        $lookup->close();
        if (!$lrow) {
            return false;
        }
        $bookId = (int) $lrow['libro_id'];

        $this->db->begin_transaction();

        try {
            // Lock della riga `libri` per serializzare il ricalcolo della
            // disponibilità. NB: NIENTE filtro deleted_at qui (e nessun bail) —
            // la RESTITUZIONE di un prestito deve sempre poter procedere anche se
            // il libro è stato soft-deleted nel frattempo: la regola soft-delete
            // governa prestabilità/visibilità, non i rientri. Bloccare il close
            // lascerebbe il prestito attivo e la copia occupata per sempre.
            // CI-SOFT-DELETE-EXEMPT: closing a loan must free its copy even after the book was deleted.
            $lockBook = $this->db->prepare('SELECT id FROM libri WHERE id=? FOR UPDATE');
            $lockBook->bind_param('i', $bookId);
            $lockBook->execute();
            $lockBook->close();

            // Poi lock della riga del prestito. Rileggiamo libro_id DALLA RIGA
            // ORA BLOCCATA e lo confrontiamo con quello su cui abbiamo preso il
            // lock di `libri`: la lettura iniziale (126-135) è non bloccante per
            // preservare l'ordine di lock canonico (libri prima di prestiti), ma
            // se libro_id fosse cambiato nel frattempo (TOCTOU) avremmo bloccato
            // e ricalcolato il libro sbagliato. In quel caso (rarissimo: il
            // libro di un prestito non viene riassegnato) abortiamo invece di
            // operare su dati incoerenti.
            $stmt = $this->db->prepare('SELECT libro_id, utente_id, copia_id, data_scadenza, attivo, stato FROM prestiti WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $lockedRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$lockedRow) {
                $this->db->rollback();
                return false;
            }
            if ((int) $lockedRow['libro_id'] !== $bookId) {
                $this->db->rollback();
                return false;
            }
            if (($expectedBookId !== null && (int) $lockedRow['libro_id'] !== $expectedBookId)
                || ($expectedUserId !== null && (int) $lockedRow['utente_id'] !== $expectedUserId)) {
                $this->db->rollback();
                return false;
            }

            // Guardia di stato (H1): solo un prestito ancora aperto è chiudibile
            // (vedi docblock). Verificata QUI, sotto lock, così una restituzione
            // concorrente già committata non viene rielaborata.
            if ((int) $lockedRow['attivo'] !== 1 || !in_array($lockedRow['stato'], ['in_corso', 'in_ritardo'], true)) {
                $this->db->rollback();
                return false;
            }
            $closedCopiaId = $lockedRow['copia_id'] !== null ? (int) $lockedRow['copia_id'] : null;

            // Audit snapshot AFTER the loan lock, inside this repository-managed
            // transaction: taken by the caller before close() it could capture a
            // concurrent transition and misattribute the diff.
            $activityBefore = \App\Support\ActivityLog::loadLoanSnapshot($this->db, $id);

            // Chiude il prestito (restituito + flag ritardo se oltre scadenza, I4/BUG5).
            // "Oggi" nel timezone applicativo (M9), non UTC: a cavallo della
            // mezzanotte gmdate() registrerebbe il giorno sbagliato.
            $today = DateHelper::today();
            $scadenza = (string) ($lockedRow['data_scadenza'] ?? '');
            $ritardo = \App\Support\LibraryCalendar::isPastDue($this->db, $scadenza, $closedCopiaId, $today) ? 1 : 0;
            $stmt = $this->db->prepare('UPDATE prestiti SET attivo=0, data_restituzione=?, stato="restituito", restituito_in_ritardo=? WHERE id=? AND attivo=1');
            $stmt->bind_param('sii', $today, $ritardo, $id);
            if (!$stmt->execute()) {
                throw new \RuntimeException('Impossibile aggiornare lo stato del prestito.');
            }
            $closeAffected = $stmt->affected_rows;
            $stmt->close();
            if ($closeAffected < 1) {
                // La guardia sotto lock rende il caso teorico, ma se l'UPDATE non
                // tocca righe il prestito non era più chiudibile: nessun effetto.
                $this->db->rollback();
                return false;
            }

            // Late fine into the patron ledger, atomic with the close (plan §7).
            // Idempotent (late:<id>) and 0 while fines are disabled.
            // $staffId: the operator who closed the loan, as every other
            // return path records it on the fine (null for an automatic close).
            $lateFineCents = \App\Services\PatronLedger::forDb($this->db)->chargeLateReturn($id, $staffId);

            // Recalculate availability and process reservations INSIDE the transaction
            // This ensures FOR UPDATE locks in processBookAvailability are effective
            $integrity = new DataIntegrity($this->db);
            if (!$integrity->recalculateBookAvailability($bookId, true)) {
                throw new \RuntimeException(__('Impossibile ricalcolare la disponibilità del libro.'));
            }

            // Layer 1: reassign any copy-less 'prenotato' hold to the freed copy
            // (the inverse-gap fix — close() previously promoted only the waitlist).
            $reassignmentService = null;
            if ($closedCopiaId !== null) {
                $reassignmentService = new \App\Services\ReservationReassignmentService($this->db);
                $reassignmentService->setExternalTransaction(true);
                $reassignmentService->reassignOnReturn($closedCopiaId);
            }

            // Layer 2: promote queued waitlist reservations. Loop until none convert
            // (a multi-copy free can promote several). Both queues (D5/BUG10).
            $reservationManager = new ReservationManager($this->db);
            $reservationManager->setExternalTransaction(true); // TXN-003: siamo già in transazione
            for ($promoGuard = 0; $promoGuard < 1000 && $reservationManager->processBookAvailability($bookId); $promoGuard++) {
                // keep promoting while freed capacity converts the next queued reservation
            }

            // Final recalc so libri.copie_disponibili reflects the copy states AFTER
            // Layer-1 reassignment (which can re-bind the freed copy to a 'prenotato'
            // hold without a further recalc when Layer 2 promotes nothing). Without
            // this, the post-commit wishlist gate in PrestitiController::close reads a
            // stale counter and can fire a false "book available" notification.
            // No existence guard here: the book was already locked FOR UPDATE and
            // recalculated successfully above in this same transaction, so it cannot
            // have vanished (recalculateBookAvailability only returns false when the
            // book row is missing).
            if (!$integrity->recalculateBookAvailability($bookId, true)) {
                throw new \RuntimeException('Unable to recalculate final book availability.');
            }

            // Recorded inside the transaction (atomic with the close); the
            // helper swallows its own failures and cannot abort the commit.
            \App\Support\ActivityLog::recordLoanEvent($this->db, $id, 'loan.returned', $activityBefore, source: $source);

            $this->db->commit();

        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        // P2: invia le notifiche accodate durante la transazione esterna (solo sul
        // percorso di successo, post-commit). Ordine: prima il reassignment (Layer 1,
        // copia assegnata a una prenotazione copy-less), poi la promozione waitlist
        // (Layer 2) — stesso ordine temporale in cui sono avvenuti.
        if ($reassignmentService !== null) {
            try {
                $reassignmentService->flushDeferredNotifications();
            } catch (\Throwable $e) {
                SecureLogger::warning('LoanRepository::close reassign flush warning', ['error' => $e->getMessage()]);
            }
        }
        try {
            $reservationManager->flushDeferredNotifications();
        } catch (\Throwable $e) {
            SecureLogger::warning('LoanRepository::close flush notifications warning', ['error' => $e->getMessage()]);
        }

        if ($lateFineCents > 0) {
            try {
                (new \App\Support\NotificationService($this->db))->sendFineChargedNotification($id);
            } catch (\Throwable $e) {
                SecureLogger::warning('LoanRepository::close fine notification warning', ['error' => $e->getMessage()]);
            }
        }

        // validateAndUpdateLoan has its own transaction, call it after main transaction completes
        try {
            $integrity = new DataIntegrity($this->db);
            $integrity->validateAndUpdateLoan($id);
        } catch (\Throwable $e) {
            SecureLogger::warning('DataIntegrity warning (validateAndUpdateLoan)', ['error' => $e->getMessage()]);
        }

        return true;
    }
}
