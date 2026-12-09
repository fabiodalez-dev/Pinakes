<?php
declare(strict_types=1);

namespace App\Support;

use mysqli;

class DataIntegrity {
    private mysqli $db;

    public function __construct(mysqli $db) {
        $this->db = $db;
    }

    /**
     * Ricalcola le copie disponibili per tutti i libri.
     *
     * 'updated' counts the availability pass only; the desiderata sweep reports
     * separately in 'desiderata_cleared' so existing callers keep their meaning.
     *
     * @return array{updated:int, errors:list<string>, desiderata_cleared?:int}
     */
    public function recalculateAllBookAvailability(bool $insideTransaction = false): array {
        // The preceding release's web and standalone updaters both load
        // this class from the new tree after copying files. They preserve the
        // statically served sitemap and may already have loaded SchemaRepair.
        if (!$insideTransaction) {
            SitemapCache::withdrawIfPrivate($this->db);
        }
        $results = ['updated' => 0, 'errors' => []];
        // App-timezone "today" (DateHelper), interpolated below instead of the DB's CURDATE():
        // stored dates are app-tz, so CURDATE() (DB session tz) drifts by a day in the window
        // around local midnight. Validated Y-m-d string → safe to interpolate.
        $today = \App\Support\DateHelper::today();
        // Consultation-only copies are never lendable capacity: the public
        // counter excludes them like CapacityService and the allocators do.
        $lendable = (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('c');

        try {
            if (!$insideTransaction) {
                $this->db->begin_transaction();
            }

            // Global maintenance still obeys the circulation lock order. Lock
            // every book deterministically before touching copies; otherwise a
            // bulk copies->books update crosses web requests using books->copies.
            // CI-SOFT-DELETE-EXEMPT: global integrity maintenance locks every book, including restorable deleted rows.
            $lockBooks = $this->db->prepare('SELECT id FROM libri ORDER BY id FOR UPDATE');
            $lockBooks->execute();
            $lockBooks->get_result()->fetch_all(MYSQLI_NUM);
            $lockBooks->close();

            // Aggiorna stato copie basandosi sui prestiti attivi
            // - 'in_corso' e 'in_ritardo' → copia prestata (libro fisicamente fuori)
            // - 'prenotato' e 'da_ritirare' → copia prenotata (libro fisicamente in biblioteca ma riservato)
            // - Nessun prestito attivo → copia disponibile
            // Note: la copia passa a 'prestato' solo dopo confirmPickup()
            // IMPORTANT: Use EXISTS with priority to handle copies with multiple loans
            // (e.g., in_corso + future prenotato). Physical possession takes precedence.
            $stmt = $this->db->prepare("
                UPDATE copie c
                SET c.stato = CASE
                    WHEN EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id AND p.attivo = 1
                        AND p.stato IN ('in_corso', 'in_ritardo')
                    ) THEN 'prestato'
                    WHEN EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id
                        AND ( (p.attivo = 1 AND p.stato IN ('prenotato', 'da_ritirare'))
                              OR (p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL) )
                    ) THEN 'prenotato'
                    ELSE 'disponibile'
                END
                WHERE c.stato IN ('disponibile', 'prestato', 'prenotato')
            ");
            $stmt->execute();
            $stmt->close();

            $scheduledStillHolds = $this->scheduledLoanEndTodaySql($today);
            $unassignedHoldCount = $this->unassignedHoldCountTodaySql($today, $scheduledStillHolds);
            // Ricalcola copie_disponibili e stato per tutti i libri non soft-deleted
            // Conta le copie fisicamente disponibili OGGI:
            // - Include copie 'disponibile' e 'prenotato' (fisicamente in biblioteca)
            // - Esclude quelle con prestiti attivi già iniziati (in_corso, in_ritardo, da_ritirare, prenotato con data <= oggi)
            // - Sottrae le prenotazioni attive che coprono la data odierna (slot-level)
            // - Esclude le copie di sola consultazione (copie.solo_consultazione): non sono
            //   capacità prestabile (CapacityService, allocatori), quindi non contano come
            //   disponibili e non rendono 'disponibile' lo stato del libro. copie_totali
            //   resta il numero di copie fisiche in circolazione, consultazione compresa.
            // Note: 'da_ritirare' conta come slot occupato anche se la copia fisica è ancora in biblioteca
            $stmt = $this->db->prepare("
                UPDATE libri l
                SET copie_disponibili = GREATEST(
                    (
                        SELECT COUNT(*)
                        FROM copie c
                        LEFT JOIN prestiti p ON c.id = p.copia_id
                            AND (
                                ( p.attivo = 1 AND (
                                    p.stato IN ('in_corso', 'in_ritardo', 'da_ritirare')
                                    OR (p.stato = 'prenotato' AND p.data_prestito <= '{$today}' AND {$scheduledStillHolds})
                                ) )
                                OR ( p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL )
                            )
                        WHERE c.libro_id = l.id
                        AND c.stato IN ('disponibile', 'prenotato')
                        AND {$lendable}
                        AND p.id IS NULL
                    ) - {$unassignedHoldCount},
                    0
                ),
                copie_totali = (
                    SELECT COUNT(*)
                    FROM copie c
                    WHERE c.libro_id = l.id
                    AND c.stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                ),
                stato = CASE
                    WHEN GREATEST(
                        (
                            SELECT COUNT(*)
                            FROM copie c
                            LEFT JOIN prestiti p ON c.id = p.copia_id
                                AND (
                                    ( p.attivo = 1 AND (
                                        p.stato IN ('in_corso', 'in_ritardo', 'da_ritirare')
                                        OR (p.stato = 'prenotato' AND p.data_prestito <= '{$today}' AND {$scheduledStillHolds})
                                    ) )
                                    OR ( p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL )
                                )
                            WHERE c.libro_id = l.id
                            AND c.stato IN ('disponibile', 'prenotato')
                            AND {$lendable}
                            AND p.id IS NULL
                        ) - {$unassignedHoldCount},
                        0
                    ) > 0 THEN 'disponibile'
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = l.id AND c.stato = 'prestato') > 0 THEN 'prestato'
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = l.id AND c.stato = 'prenotato') > 0 THEN 'prenotato'
                    -- Copia in biblioteca ma assorbita da una prenotazione attiva → riservata (A1)
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = l.id AND c.stato IN ('disponibile', 'prenotato') AND {$lendable}) > 0 THEN 'prenotato'
                    -- Il libro HA copie ma nessuna è circolante (tutte in manutenzione/
                    -- in_restauro/perso/danneggiato/in_trasferimento) e nessuna è
                    -- prestata/prenotata → non è disponibile. Senza questo ramo lo stato
                    -- resterebbe sul valore precedente (es. 'disponibile' stantio).
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = l.id) > 0 THEN 'non_disponibile'
                    -- A catalogue record with zero physical copies is not lendable.
                    ELSE 'non_disponibile'
                END
                WHERE l.deleted_at IS NULL
            ");
            $stmt->execute();
            $results['updated'] = $this->db->affected_rows;
            $stmt->close();

            if (BookVisibility::hasDesiderata($this->db)) {
                // CI-SOFT-DELETE-EXEMPT: the sweep must reach archived rows too.
                // The invariant it enforces is about the RECORD — a book that
                // owns physical copies is never a request — and soft delete
                // keeps the copie rows. Scoping this to live rows would let an
                // archived book keep the flag and come back flagged when it is
                // restored: BookVisibility would then hide a title the library
                // demonstrably owns. Same reasoning as the per-book sweep below
                // and as DesiderataPlugin::onUninstall().
                //
                // Prepared like every other statement in this method, and its
                // effect reported separately so a failure cannot hide behind
                // $results['updated'], which counts the availability pass only.
                //
                // Clearing the flag publishes the book in the catalogue, so the
                // rows it is about to change are read first — same WHERE, same
                // scope, and every libri row is already locked above, so this
                // is exactly the set the UPDATE will touch — to give each one
                // an audit event. Normally empty: no further query then.
                $fulfilledRequests = $this->loadFulfilledRequests(null);
                $request = $this->db->prepare('UPDATE libri l SET is_desiderata=0' . BookVisibility::catalogueStamp($this->db) . ' WHERE is_desiderata=1 AND EXISTS (SELECT 1 FROM copie c WHERE c.libro_id=l.id)');
                if ($request === false || !$request->execute()) {
                    $results['errors'][] = 'Errore azzeramento desiderata: ' . $this->db->error;
                } else {
                    $results['desiderata_cleared'] = $this->db->affected_rows;
                    $this->recordFulfilledRequests($fulfilledRequests);
                }
                if ($request !== false) {
                    $request->close();
                }
            }

            if (!$insideTransaction) {
                $this->db->commit();
                ContentCache::availabilityChanged();
            } else {
                ContentCache::deferAvailabilityChanged();
            }

        } catch (\Throwable $e) {
            $results['errors'][] = "Errore ricalcolo disponibilità: " . $e->getMessage();
            if ($insideTransaction) {
                throw $e;
            }
            $results['updated'] = 0;
            $this->db->rollback();
        }

        return $results;
    }

    /**
     * The titles among $bookIds that must not be archived, id => title: one
     * with an approved loan or a live queue entry would leave that commitment
     * pointing at a title no list shows any more. The single and the bulk
     * delete both ask here, so the two rules cannot drift apart again.
     *
     * A request still awaiting approval (prestiti 'pendente', attivo = 0) with
     * no copy does not block: it commits nothing, and on an archived title it
     * stays hidden by design (see UserActionsController::reservationsPage).
     * One that holds a copy does: it is a promoted reservation, or a request
     * with a copy set aside, and its reader has been told the book is there.
     * The reservation it came from is 'completata' by then, so nothing else
     * would stop the archive.
     *
     * With $lock the commitments are read with locking reads; the caller holds
     * a transaction and has locked the libri rows first (lock order
     * libri -> prestiti/prenotazioni).
     *
     * @param list<int> $bookIds
     * @return array<int,string>
     */
    public static function booksBlockingDeletion(mysqli $db, array $bookIds, bool $lock = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $bookIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', $ids);
        $suffix = $lock ? ' FOR UPDATE' : '';
        $blocking = [];
        foreach ([
            "SELECT libro_id FROM prestiti WHERE libro_id IN ({$in})
               AND ((attivo = 1 AND stato IN ('in_corso', 'in_ritardo', 'da_ritirare', 'prenotato'))
                    OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL)){$suffix}",
            "SELECT libro_id FROM prenotazioni WHERE libro_id IN ({$in}) AND stato = 'attiva'{$suffix}",
        ] as $sql) {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                throw new \RuntimeException($db->error);
            }
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as $row) {
                $blocking[(int) $row[0]] = '';
            }
            $stmt->close();
        }
        if ($blocking === []) {
            return [];
        }
        $stmt = $db->prepare('SELECT id, titolo FROM libri WHERE id IN (' . implode(',', array_keys($blocking)) . ') AND deleted_at IS NULL');
        if ($stmt === false) {
            throw new \RuntimeException($db->error);
        }
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as $row) {
            $blocking[(int) $row[0]] = (string) $row[1];
        }
        $stmt->close();
        return $blocking;
    }

    /** A copyless scheduled loan takes a title slot until it receives a copy. */
    private function unassignedHoldCountTodaySql(string $today, string $scheduledStillHolds, ?int $bookId = null): string
    {
        $reservationCount = $this->reservationCountTodaySql($today, $bookId);
        return "({$reservationCount} + (SELECT COUNT(*) FROM prestiti p WHERE p.libro_id = l.id AND p.copia_id IS NULL
                      AND p.attivo = 1 AND p.stato = 'prenotato' AND p.data_prestito <= '{$today}' AND {$scheduledStillHolds}))";
    }

    /**
     * The counter uses the same effective intervals and pauses as the booking
     * gates: the count comes from CapacityService itself, with or without
     * calendar rules. A SQL count of every `attiva` row would also count the
     * reservations the gates leave out (reader suspended, card expired, debt
     * block, loan limit, material refused) and show a copy the gate still
     * lends as taken.
     *
     * The cost stays bounded: one indexed read finds the titles that have a
     * live reservation around today at all (usually a handful), and only
     * those go through CapacityService.
     */
    private function reservationCountTodaySql(string $today, ?int $bookId = null): string
    {
        $start = 'COALESCE(pr.data_inizio_richiesta, DATE(pr.data_scadenza_prenotazione))';
        // Without closures a reservation ends on its stored day; with them the
        // effective end can be later, so only the start can narrow the read.
        $stillRunning = LibraryCalendar::forDb($this->db)->hasRules()
            ? ''
            : " AND COALESCE(pr.data_fine_richiesta, DATE(pr.data_scadenza_prenotazione), pr.data_inizio_richiesta) >= '{$today}'";
        $bookFilter = $bookId === null ? '' : ' AND pr.libro_id = ?';
        $stmt = $this->db->prepare("SELECT pr.libro_id FROM prenotazioni pr WHERE pr.stato = 'attiva' AND {$start} <= ?{$stillRunning}{$bookFilter} FOR UPDATE");
        if ($bookId === null) {
            $stmt->bind_param('s', $today);
        } else {
            $stmt->bind_param('si', $today, $bookId);
        }
        $stmt->execute();
        $bookIds = array_unique(array_column($stmt->get_result()->fetch_all(MYSQLI_NUM), 0));
        $stmt->close();
        if ($bookIds === []) {
            return '0';
        }

        // The title's own rows are read current and locked, as the writers of
        // this title lock them. The readers behind its reservations are not:
        // the recount runs inside requests that already hold their OWN
        // reader's row (reserve, change of date, the desk's create and edit,
        // loan requests, approvals), and locking every other reader whose
        // reservation covers today made two such requests on different
        // titles wait for each other's reader, until one failed and lost its
        // write. Their eligibility comes from the read view instead. The
        // number is a display cache (no lending gate decides on it, they all
        // ask CapacityService; besides the catalogue only the wishlist
        // "available again" notice reads it), and a suspension or a payment committed after
        // the read view never triggered a recount anyway: the next write on
        // the title or the maintenance run's full recount corrects it.
        $capacity = new \App\Services\CapacityService($this->db, lockingReads: true, lockPatronRows: false);
        if ($bookId !== null) {
            return (string) count($capacity->reservationIntervalsInRange($bookId, $today, $today));
        }
        $counts = [];
        foreach ($bookIds as $id) {
            $id = (int) $id;
            $count = count($capacity->reservationIntervalsInRange($id, $today, $today));
            if ($count > 0) {
                $counts[] = "WHEN {$id} THEN {$count}";
            }
        }
        return $counts === [] ? '0' : '(CASE l.id ' . implode(' ', $counts) . ' ELSE 0 END)';
    }

    /** Scheduled holds still occupied today after their stored due day. */
    private function scheduledLoanEndTodaySql(string $today, ?int $bookId = null): string
    {
        $raw = "p.data_scadenza >= '{$today}'";
        if (!LibraryCalendar::forDb($this->db)->hasRules()) {
            return $raw;
        }
        $bookFilter = $bookId === null ? '' : ' AND libro_id = ?';
        $stmt = $this->db->prepare("SELECT id, libro_id, copia_id, data_scadenza FROM prestiti
                                  WHERE attivo = 1 AND stato = 'prenotato'
                                    AND data_prestito <= ? AND data_scadenza < ?{$bookFilter} FOR UPDATE");
        if ($bookId === null) {
            $stmt->bind_param('ss', $today, $today);
        } else {
            $stmt->bind_param('ssi', $today, $today, $bookId);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        LibraryCalendar::primeCopyBranches($this->db, array_map(static fn (array $r): int => (int) $r['copia_id'], $rows));
        $extended = [];
        foreach ($rows as $row) {
            $copyId = isset($row['copia_id']) ? (int) $row['copia_id'] : null;
            if (LibraryCalendar::holdingEnd($this->db, (string) $row['data_scadenza'], $copyId, (int) $row['libro_id'], lockingRead: true) >= $today) {
                $extended[] = (int) $row['id'];
            }
        }
        return $extended === [] ? $raw : "({$raw} OR p.id IN (" . implode(',', $extended) . '))';
    }

    /**
     * Ricalcola le copie disponibili per tutti i libri in batch
     * Più efficiente per cataloghi grandi (> 10k libri), evita lock lunghi
     *
     * @param int $chunkSize Numero di libri per batch (default 500)
     * @param callable|null $progressCallback Callback per progress reporting: fn(int $processed, int $total)
     * @return array ['updated' => int, 'errors' => array, 'total' => int]
     */
    public function recalculateAllBookAvailabilityBatched(int $chunkSize = 500, ?callable $progressCallback = null): array {
        // Validate chunkSize to prevent infinite loops
        if ($chunkSize <= 0) {
            throw new \InvalidArgumentException('chunkSize must be greater than 0');
        }

        $results = ['updated' => 0, 'errors' => [], 'total' => 0];

        // Conta totale libri (prepared statement for consistency)
        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM libri WHERE deleted_at IS NULL");
        if ($stmt === false) {
            $error = "Failed to count books: " . $this->db->error;
            error_log("[DataIntegrity] " . $error);
            $results['errors'][] = $error;
            return $results;
        }
        $stmt->execute();
        $countResult = $stmt->get_result();
        $results['total'] = $countResult ? (int)$countResult->fetch_assoc()['total'] : 0;
        $stmt->close();

        if ($results['total'] === 0) {
            return $results;
        }

        // Processa libri in batch (keyset pagination per prestazioni O(1))
        $lastId = 0;
        $processed = 0;

        do {
            $stmt = $this->db->prepare("
                SELECT id FROM libri
                WHERE id > ? AND deleted_at IS NULL
                ORDER BY id
                LIMIT ?
            ");
            $stmt->bind_param('ii', $lastId, $chunkSize);
            $stmt->execute();
            $result = $stmt->get_result();

            $ids = [];
            while ($row = $result->fetch_assoc()) {
                $ids[] = (int)$row['id'];
            }
            $stmt->close();

            if (empty($ids)) {
                break;
            }

            // Aggiorna lastId per il prossimo batch
            $lastId = end($ids);

            // Processa ogni libro nel batch. Suppress the per-book cache
            // invalidation and clear the books-derived caches ONCE per chunk,
            // so a 10k-book recalc doesn't fire 10k invalidations and prevent
            // the shared caches from ever settling.
            $chunkDirty = false;
            foreach ($ids as $bookId) {
                try {
                    if ($this->recalculateBookAvailability($bookId, false, true)) {
                        $results['updated']++;
                        $chunkDirty = true;
                    }
                } catch (\Throwable $e) {
                    $results['errors'][] = "Libro #$bookId: " . $e->getMessage();
                }
                $processed++;
            }
            if ($chunkDirty) {
                ContentCache::availabilityChanged();
            }

            // Report progress
            if ($progressCallback !== null) {
                $progressCallback($processed, $results['total']);
            }

        } while (\count($ids) === $chunkSize);

        return $results;
    }

    /**
     * Ricalcola le copie disponibili per un singolo libro
     * Supports being called inside or outside a transaction
     *
     * @phpstan-impure Mutates and re-reads circulation state in the database.
     */
    public function recalculateBookAvailability(int $bookId, bool $insideTransaction = false, bool $skipCacheInvalidation = false): bool {
        // App-timezone "today" (see recalculateAllBookAvailability) — interpolated in place of
        // the DB CURDATE() so the availability comparisons don't drift around local midnight.
        $today = \App\Support\DateHelper::today();
        $lendable = (new \App\Services\CirculationPolicy($this->db))->lendableCopySql('c');
        try {
            if (!$insideTransaction) {
                $this->db->begin_transaction();
            }

            // Canonical lock order is libri -> prestiti/copie. Standalone
            // recalculation used to update copie first and libri last, crossing
            // every circulation write path and making deadlocks possible. Callers
            // already inside a transaction follow the same order; taking the book
            // lock again is harmless and makes that contract explicit.
            // CI-SOFT-DELETE-EXEMPT: targeted reconciliation must repair a deleted book before a later restore.
            $lockBook = $this->db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lockBook->bind_param('i', $bookId);
            $lockBook->execute();
            $bookExists = (bool) $lockBook->get_result()->fetch_assoc();
            $lockBook->close();
            if (!$bookExists) {
                if (!$insideTransaction) {
                    $this->db->rollback();
                }
                return false;
            }

            // Aggiorna stato copie del libro basandosi sui prestiti attivi
            // - 'in_corso' e 'in_ritardo' → copia prestata (libro fisicamente fuori)
            // - 'prenotato' e 'da_ritirare' → copia prenotata (libro fisicamente in biblioteca ma riservato)
            // - Nessun prestito attivo → copia disponibile
            // Note: la copia passa a 'prestato' solo dopo confirmPickup()
            // IMPORTANT: Use EXISTS with priority to handle copies with multiple loans
            $stmt = $this->db->prepare("
                UPDATE copie c
                SET c.stato = CASE
                    WHEN EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id AND p.attivo = 1
                        AND p.stato IN ('in_corso', 'in_ritardo')
                    ) THEN 'prestato'
                    WHEN EXISTS (
                        SELECT 1 FROM prestiti p
                        WHERE p.copia_id = c.id
                        AND ( (p.attivo = 1 AND p.stato IN ('prenotato', 'da_ritirare'))
                              OR (p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL) )
                    ) THEN 'prenotato'
                    ELSE 'disponibile'
                END
                WHERE c.libro_id = ?
                AND c.stato IN ('disponibile', 'prestato', 'prenotato')
            ");
            $stmt->bind_param('i', $bookId);
            $stmt->execute();
            $stmt->close();

            $scheduledStillHolds = $this->scheduledLoanEndTodaySql($today, $bookId);
            $unassignedHoldCount = $this->unassignedHoldCountTodaySql($today, $scheduledStillHolds, $bookId);
            // Aggiorna copie_disponibili e stato del libro dalla tabella copie
            // Conta le copie fisicamente disponibili OGGI:
            // - Include copie 'disponibile' e 'prenotato' (fisicamente in biblioteca)
            // - Esclude quelle con prestiti attivi già iniziati (in_corso, in_ritardo, da_ritirare, prenotato con data <= oggi)
            // - Sottrae le prenotazioni attive che coprono la data odierna (slot-level)
            // - Esclude le copie di sola consultazione (copie.solo_consultazione): non sono
            //   capacità prestabile (CapacityService, allocatori), quindi non contano come
            //   disponibili e non rendono 'disponibile' lo stato del libro. copie_totali
            //   resta il numero di copie fisiche in circolazione, consultazione compresa.
            // Note: 'da_ritirare' conta come slot occupato anche se la copia fisica è ancora in biblioteca
            $stmt = $this->db->prepare("
                UPDATE libri l
                SET copie_disponibili = GREATEST(
                    (
                        SELECT COUNT(*)
                        FROM copie c
                        LEFT JOIN prestiti p ON c.id = p.copia_id
                            AND (
                                ( p.attivo = 1 AND (
                                    p.stato IN ('in_corso', 'in_ritardo', 'da_ritirare')
                                    OR (p.stato = 'prenotato' AND p.data_prestito <= '{$today}' AND {$scheduledStillHolds})
                                ) )
                                OR ( p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL )
                            )
                        WHERE c.libro_id = ?
                        AND c.stato IN ('disponibile', 'prenotato')
                        AND {$lendable}
                        AND p.id IS NULL
                    ) - {$unassignedHoldCount},
                    0
                ),
                copie_totali = (
                    SELECT COUNT(*)
                    FROM copie c
                    WHERE c.libro_id = ?
                    AND c.stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                ),
                stato = CASE
                    WHEN GREATEST(
                        (
                            SELECT COUNT(*)
                            FROM copie c
                            LEFT JOIN prestiti p ON c.id = p.copia_id
                                AND (
                                    ( p.attivo = 1 AND (
                                        p.stato IN ('in_corso', 'in_ritardo', 'da_ritirare')
                                        OR (p.stato = 'prenotato' AND p.data_prestito <= '{$today}' AND {$scheduledStillHolds})
                                    ) )
                                    OR ( p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL )
                                )
                            WHERE c.libro_id = ?
                            AND c.stato IN ('disponibile', 'prenotato')
                            AND {$lendable}
                            AND p.id IS NULL
                        ) - {$unassignedHoldCount},
                        0
                    ) > 0 THEN 'disponibile'
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = ? AND c.stato = 'prestato') > 0 THEN 'prestato'
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = ? AND c.stato = 'prenotato') > 0 THEN 'prenotato'
                    -- Copia fisicamente in biblioteca ma assorbita da una prenotazione attiva:
                    -- è riservata, non 'disponibile' né stantia (A1). Evita di lasciare il libro
                    -- bloccato su uno stato precedente (es. 'prestato') dopo la restituzione.
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = ? AND c.stato IN ('disponibile', 'prenotato') AND {$lendable}) > 0 THEN 'prenotato'
                    -- Come nel ricalcolo globale: copie presenti ma tutte fuori
                    -- circolazione e nessuna prestata/prenotata → 'non_disponibile'.
                    WHEN (SELECT COUNT(*) FROM copie c WHERE c.libro_id = ?) > 0 THEN 'non_disponibile'
                    ELSE 'non_disponibile'
                END
                WHERE id = ?
            ");
            $stmt->bind_param('iiiiiiii', $bookId, $bookId, $bookId, $bookId, $bookId, $bookId, $bookId, $bookId);
            $result = $stmt->execute();
            $stmt->close();

            // The first physical copy fulfils the request, regardless of its
            // circulation status. Never restore the flag when a copy is removed.
            //
            // CI-SOFT-DELETE-EXEMPT: reached with the ids of archived books too,
            // and that is intended — see the table-wide sibling in
            // recalculateAllBookAvailability(). Adding deleted_at IS NULL here
            // would contradict this method's own contract: a restored book that
            // owns copies would come back flagged, i.e. permanently invisible in
            // the public catalogue.
            if (BookVisibility::hasDesiderata($this->db)) {
                // Guarded like the table-wide sibling in
                // recalculateAllBookAvailability(). prepare() normally THROWS
                // under this app's mysqli reporting, so the false branch is the
                // narrow one — it needs reporting to be disarmed, which is what
                // BackupManager does around an import. But bind_param() on false
                // is a TypeError, and the one raised there would read as a PHP
                // fault rather than the database failure it is. Raising it
                // deliberately routes it into this method's own catch, which
                // already knows whether to roll back or hand the failure to the
                // caller that owns the transaction.
                //
                // Pre-image for the audit event, read with the same WHERE; the
                // availability UPDATE above already holds this row's lock.
                $fulfilledRequests = $this->loadFulfilledRequests($bookId);
                $request = $this->db->prepare('UPDATE libri SET is_desiderata=0' . BookVisibility::catalogueStamp($this->db) . ' WHERE id=? AND is_desiderata=1 AND EXISTS (SELECT 1 FROM copie WHERE libro_id=?)');
                if ($request === false) {
                    throw new \RuntimeException('desiderata flag clear failed to prepare: ' . $this->db->error);
                }
                $request->bind_param('ii', $bookId, $bookId);
                $request->execute();
                $cleared = $request->affected_rows;
                $request->close();
                if ($cleared > 0) {
                    $this->recordFulfilledRequests($fulfilledRequests);
                }
            }

            if (!$insideTransaction) {
                $this->db->commit();
            }

            // Availability feeds the cached catalog facets / home dataset:
            // invalidate only after our own commit. When the caller owns the
            // transaction, defer until request shutdown so no concurrent read
            // can repopulate the cache from pre-commit rows. A batch caller
            // ($skipCacheInvalidation) invalidates once per chunk instead of
            // once per book.
            if ($result && !$skipCacheInvalidation) {
                if ($insideTransaction) {
                    ContentCache::deferAvailabilityChanged();
                } else {
                    ContentCache::availabilityChanged();
                }
            }

            return $result;
        } catch (\Throwable $e) {
            error_log("[DataIntegrity] recalculateBookAvailability({$bookId}) error: " . $e->getMessage());
            if ($insideTransaction) {
                throw $e;
            }
            $this->db->rollback();
            return false;
        }
    }

    /**
     * Rows the desiderata sweep is about to clear, keyed by book id: the
     * scope of the matching UPDATE (one book, or the whole table when
     * $bookId is null). Read before the UPDATE so the audit event carries
     * the real pre-image.
     *
     * Audit only: a failure here is logged and yields no events, it never
     * stops the sweep itself.
     *
     * @return array<int, array<string,mixed>>
     */
    private function loadFulfilledRequests(?int $bookId): array
    {
        $rows = [];
        try {
            if ($bookId === null) {
                // CI-SOFT-DELETE-EXEMPT: mirrors the table-wide desiderata sweep, which deliberately reaches archived rows too.
                $stmt = $this->db->prepare('SELECT l.* FROM libri l WHERE l.is_desiderata=1 AND EXISTS (SELECT 1 FROM copie c WHERE c.libro_id=l.id)');
            } else {
                // CI-SOFT-DELETE-EXEMPT: mirrors the per-book desiderata sweep, which deliberately reaches archived rows too.
                $stmt = $this->db->prepare('SELECT * FROM libri WHERE id=? AND is_desiderata=1 AND EXISTS (SELECT 1 FROM copie WHERE libro_id=?)');
            }
            if ($stmt === false) {
                throw new \RuntimeException($this->db->error);
            }
            if ($bookId !== null) {
                $stmt->bind_param('ii', $bookId, $bookId);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            while ($result && ($row = $result->fetch_assoc())) {
                $rows[(int) $row['id']] = $row;
            }
            $stmt->close();
        } catch (\Throwable $e) {
            SecureLogger::warning('Desiderata sweep audit pre-image failed', [
                'book_id' => $bookId,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
        return $rows;
    }

    /**
     * One book.updated event per request the sweep actually fulfilled: the
     * flag went from 1 to 0 and the book became visible in the catalogue.
     * Written on the same connection, hence inside whatever transaction is
     * open (ours or the caller's) — never committed on its own. Attributed to
     * the system, like every other automatic repair in this class.
     *
     * @param array<int, array<string,mixed>> $beforeRows
     */
    private function recordFulfilledRequests(array $beforeRows): void
    {
        if ($beforeRows === []) {
            return;
        }
        try {
            $ids = implode(',', array_map('intval', array_keys($beforeRows)));
            // CI-SOFT-DELETE-EXEMPT: post-image of rows the desiderata sweep just changed, archived ones included.
            $result = $this->db->query("SELECT * FROM libri WHERE id IN ({$ids})");
            if ($result === false) {
                throw new \RuntimeException($this->db->error);
            }
            while ($after = $result->fetch_assoc()) {
                $id = (int) $after['id'];
                $before = $beforeRows[$id] ?? null;
                if ($before === null || (int) ($after['is_desiderata'] ?? 1) !== 0) {
                    continue;
                }
                ActivityLog::recordBookEvent(
                    $this->db,
                    $id,
                    'aggiornamento',
                    'edit',
                    'book.updated',
                    self::desiderataAuditSnapshot($before),
                    self::desiderataAuditSnapshot($after),
                    operatorId: ActivityLog::SYSTEM_OPERATOR,
                    bookTitle: (string) ($after['titolo'] ?? ''),
                    source: 'repair'
                );
            }
            $result->free();
        } catch (\Throwable $e) {
            SecureLogger::warning('Desiderata sweep audit write failed', [
                'book_ids' => array_keys($beforeRows),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The standard book snapshot plus the two columns this transition changes.
     * ActivityLog::bookSnapshot() leaves them out, so without them the event
     * would render as a change with nothing in it.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function desiderataAuditSnapshot(array $row): array
    {
        $snapshot = ActivityLog::bookSnapshot($row);
        foreach (['is_desiderata', 'catalogued_at'] as $field) {
            if (array_key_exists($field, $row)) {
                $snapshot[$field] = $row[$field];
            }
        }
        return $snapshot;
    }

    /**
     * Verifica la coerenza dei dati nel database
     */
    public function verifyDataConsistency(): array {
        $issues = [];

        // 1. Verifica libri con copie disponibili negative
        $stmt = $this->db->prepare("SELECT id, titolo, copie_totali, copie_disponibili FROM libri WHERE copie_disponibili < 0 AND deleted_at IS NULL");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'negative_copies',
                    'message' => \sprintf(__("Libro '%s' (ID: %d) ha copie disponibili negative: %d"), $row['titolo'], $row['id'], $row['copie_disponibili'])
                ];
            }
        }
        $stmt->close();

        // 2. Verifica libri con più copie disponibili che totali
        $stmt = $this->db->prepare("SELECT id, titolo, copie_totali, copie_disponibili FROM libri WHERE copie_disponibili > copie_totali AND deleted_at IS NULL");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'excess_copies',
                    'message' => \sprintf(__("Libro '%s' (ID: %d) ha più copie disponibili (%d) che totali (%d)"), $row['titolo'], $row['id'], $row['copie_disponibili'], $row['copie_totali'])
                ];
            }
        }
        $stmt->close();

        // 3. Verifica prestiti orfani (senza libro o utente)
        // CI-SOFT-DELETE-EXEMPT: a soft-deleted but existing book is not an orphaned foreign-key target.
        $stmt = $this->db->prepare("
            SELECT p.id, p.libro_id, p.utente_id
            FROM prestiti p
            LEFT JOIN libri l ON p.libro_id = l.id
            LEFT JOIN utenti u ON p.utente_id = u.id
            WHERE l.id IS NULL OR u.id IS NULL
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'orphan_loan',
                    'message' => \sprintf(__("Prestito ID %d riferisce libro/utente inesistente (libro: %d, utente: %d)"), $row['id'], $row['libro_id'], $row['utente_id'])
                ];
            }
        }
        $stmt->close();

        // 4. Verifica prestiti attivi senza data scadenza
        $stmt = $this->db->prepare("
            SELECT id, libro_id, utente_id, stato
            FROM prestiti
            WHERE stato IN ('in_corso', 'in_ritardo')
            AND attivo = 1
            AND (data_scadenza IS NULL OR DATE(data_scadenza) IS NULL OR data_scadenza < '1900-01-01')
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'missing_due_date',
                    'message' => \sprintf(__("Prestito ID %d attivo senza data scadenza"), $row['id'])
                ];
            }
        }
        $stmt->close();

        // 5. Verifica incoerenze stato libro vs copie disponibili
        $stmt = $this->db->prepare("
            SELECT id, titolo, stato, copie_disponibili
            FROM libri
            WHERE ((stato = 'disponibile' AND copie_disponibili = 0)
               OR (stato = 'prestato' AND copie_disponibili > 0))
              AND deleted_at IS NULL
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'status_mismatch',
                    'message' => \sprintf(__("Libro '%s' (ID: %d) ha stato '%s' ma copie disponibili: %d"), $row['titolo'], $row['id'], $row['stato'], $row['copie_disponibili'])
                ];
            }
        }
        $stmt->close();

        // 6. Verifica sovra-prenotazioni/prestiti rispetto alla capacità reale del libro.
        // Sovrapposizioni tra impegni sono lecite se il libro ha copie sufficienti.
        foreach ($this->findOverbookedCirculationPeriods() as $issue) {
            $issues[] = $issue;
        }

        // 7. Verifica duplicati utente/libro tra richieste di prestito e prenotazioni attive.
        $stmt = $this->db->prepare("
            SELECT pr.id AS prenotazione_id, p.id AS prestito_id, pr.libro_id, pr.utente_id
            FROM prenotazioni pr
            JOIN prestiti p ON p.libro_id = pr.libro_id AND p.utente_id = pr.utente_id
            WHERE pr.stato = 'attiva'
              AND (
                    (p.attivo = 0 AND p.stato = 'pendente')
                 OR (p.attivo = 1 AND p.stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
              )
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'duplicate_user_circulation_request',
                    'message' => \sprintf(__("Utente ID %d ha sia prenotazione ID %d sia prestito/richiesta ID %d per il libro %d"), $row['utente_id'], $row['prenotazione_id'], $row['prestito_id'], $row['libro_id']),
                    'severity' => 'error'
                ];
            }
        }
        $stmt->close();

        // 8. Verifica prenotazioni scadute ancora attive. Orologio APPLICATIVO
        // (DateHelper), non NOW() del server MySQL: ReservationManager::
        // cancelExpiredReservations valuta la stessa scadenza con DateHelper —
        // due orologi diversi sulla stessa riga segnalavano/curavano in disaccordo.
        $stmt = $this->db->prepare("
            SELECT id, libro_id, utente_id, data_scadenza_prenotazione
            FROM prenotazioni
            WHERE stato = 'attiva'
            AND data_scadenza_prenotazione IS NOT NULL
            AND data_scadenza_prenotazione < ?
        ");
        $appNow = \App\Support\DateHelper::now();
        $stmt->bind_param('s', $appNow);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                if (!LibraryCalendar::reservationExpired($this->db, (string) $row['data_scadenza_prenotazione'], (int) $row['libro_id'], $appNow)) {
                    continue;
                }
                $issues[] = [
                    'type' => 'expired_reservation',
                    'message' => \sprintf(__("Prenotazione ID %d scaduta il %s ma ancora attiva"), $row['id'], $row['data_scadenza_prenotazione'])
                ];
            }
        }
        $stmt->close();

        // 9. Verifica queue_position non sequenziali per prenotazioni attive
        $stmt = $this->db->prepare("
            SELECT libro_id, GROUP_CONCAT(queue_position ORDER BY queue_position SEPARATOR ',') as positions
            FROM prenotazioni
            WHERE stato = 'attiva'
            GROUP BY libro_id
            HAVING COUNT(*) > 1
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $positions = explode(',', $row['positions']);
                $expected = 1;
                $hasGap = false;
                foreach ($positions as $pos) {
                    if ((int)$pos !== $expected) {
                        $hasGap = true;
                        break;
                    }
                    $expected++;
                }
                if ($hasGap) {
                    $issues[] = [
                        'type' => 'queue_position_gap',
                        'message' => \sprintf(__("Libro ID %d ha posizioni coda non sequenziali: %s"), $row['libro_id'], $row['positions'])
                    ];
                }
            }
        }
        $stmt->close();

        // 10. Verifica prestiti pendenti da prenotazione vecchi di più di 7 giorni
        $stmt = $this->db->prepare("
            SELECT id, libro_id, utente_id, data_prestito, DATEDIFF(?, data_prestito) as days_pending
            FROM prestiti
            WHERE stato = 'pendente'
            AND origine = 'prenotazione'
            AND attivo = 0
            AND data_prestito < DATE_SUB(?, INTERVAL 7 DAY)
        ");
        $today = \App\Support\DateHelper::today();
        $stmt->bind_param('ss', $today, $today);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'stale_pending_loan',
                    'message' => \sprintf(__("Prestito ID %d da prenotazione in attesa da %d giorni (libro %d)"), $row['id'], $row['days_pending'], $row['libro_id']),
                    'severity' => 'warning'
                ];
            }
        }
        $stmt->close();

        // 11. Ogni stato terminale deve avere attivo=0. La vecchia verifica
        // copriva solo annullato/scaduto e lasciava invisibili proprio le
        // incoerenze più pericolose (restituito/perso/danneggiato ancora attivi).
        $stmt = $this->db->prepare("
            SELECT id, libro_id, utente_id, stato
            FROM prestiti
            WHERE stato IN ('restituito', 'perso', 'danneggiato', 'annullato', 'scaduto')
            AND attivo = 1
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'terminated_loan_active',
                    'message' => \sprintf(__("Prestito ID %d con stato '%s' ha ancora attivo = 1"), $row['id'], $row['stato']),
                    'severity' => 'error'
                ];
            }
        }
        $stmt->close();

        // 11b. Un prestito aperto non può avere già una data di restituzione;
        // un in_ritardo inattivo è invece il vecchio modello ambiguo che deve
        // convergere a restituito + restituito_in_ritardo.
        $stmt = $this->db->prepare("
            SELECT id, libro_id, stato, attivo, data_restituzione
            FROM prestiti
            WHERE (attivo = 1 AND data_restituzione IS NOT NULL)
               OR (attivo = 0 AND stato = 'in_ritardo')
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'loan_lifecycle_mismatch',
                    'message' => \sprintf(
                        __("Prestito ID %d ha combinazione lifecycle incoerente (stato '%s', attivo=%d, restituzione=%s)"),
                        $row['id'],
                        $row['stato'],
                        $row['attivo'],
                        $row['data_restituzione'] ?? 'NULL'
                    ),
                    'severity' => 'error'
                ];
            }
        }
        $stmt->close();

        // 12. Verifica copie con stato bloccato ma senza prestito attivo corrispondente
        $stmt = $this->db->prepare("
            SELECT c.id AS copia_id, c.libro_id, c.stato AS copia_stato, l.titolo
            FROM copie c
            JOIN libri l ON l.id = c.libro_id AND l.deleted_at IS NULL
            WHERE c.stato IN ('prenotato', 'prestato')
            AND NOT EXISTS (
                SELECT 1 FROM prestiti p
                WHERE p.copia_id = c.id
                AND ( (p.attivo = 1 AND p.stato IN ('in_corso', 'in_ritardo', 'prenotato', 'da_ritirare'))
                      OR (p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL) )
            )
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'stale_copy_state',
                    'message' => \sprintf(__("Copia ID %d del libro '%s' (ID: %d) ha stato '%s' ma nessun prestito attivo la riferisce"), $row['copia_id'], $row['titolo'], $row['libro_id'], $row['copia_stato']),
                    'severity' => 'error'
                ];
            }
        }
        $stmt->close();

        // 12b. La FK garantisce che copia_id esista, non che appartenga allo
        // stesso libro del prestito. I trigger lo impediscono sulle nuove write;
        // il report deve comunque trovare dati legacy o importati prima del fix.
        $stmt = $this->db->prepare("
            SELECT p.id, p.libro_id, p.copia_id, c.libro_id AS copia_libro_id
            FROM prestiti p
            JOIN copie c ON c.id = p.copia_id
            WHERE p.copia_id IS NOT NULL AND c.libro_id <> p.libro_id
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $issues[] = [
                    'type' => 'loan_copy_book_mismatch',
                    'message' => \sprintf(
                        __('Prestito ID %d appartiene al libro %d ma usa la copia %d del libro %d'),
                        $row['id'], $row['libro_id'], $row['copia_id'], $row['copia_libro_id']
                    ),
                    'severity' => 'error'
                ];
            }
        }
        $stmt->close();

        // 13. Verifica configurazione APP_CANONICAL_URL nel .env
        $canonicalUrl = $_ENV['APP_CANONICAL_URL'] ?? getenv('APP_CANONICAL_URL') ?: false;
        $currentUrl = $this->detectCurrentCanonicalUrl();

        if ($canonicalUrl === false) {
            $issues[] = [
                'type' => 'missing_canonical_url',
                'message' => \sprintf(__("APP_CANONICAL_URL non configurato nel file .env. Link nelle email potrebbero non funzionare correttamente. Valore suggerito: %s"), $currentUrl),
                'severity' => 'warning',
                'fix_suggestion' => \sprintf(__("Aggiungi al file .env: APP_CANONICAL_URL=%s"), $currentUrl)
            ];
        } else {
            $canonicalUrl = trim((string)$canonicalUrl);
            if ($canonicalUrl === '') {
                $issues[] = [
                    'type' => 'empty_canonical_url',
                    'message' => \sprintf(__("APP_CANONICAL_URL configurato ma vuoto nel file .env. Link nelle email useranno fallback a HTTP_HOST. Valore suggerito: %s"), $currentUrl),
                    'severity' => 'warning',
                    'fix_suggestion' => \sprintf(__("Imposta nel file .env: APP_CANONICAL_URL=%s"), $currentUrl)
                ];
            } elseif (!filter_var($canonicalUrl, FILTER_VALIDATE_URL)) {
                $issues[] = [
                    'type' => 'invalid_canonical_url',
                    'message' => \sprintf(__("APP_CANONICAL_URL configurato con valore non valido: '%s'. Link nelle email potrebbero non funzionare. Valore suggerito: %s"), $canonicalUrl, $currentUrl),
                    'severity' => 'error',
                    'fix_suggestion' => \sprintf(__("Correggi nel file .env: APP_CANONICAL_URL=%s"), $currentUrl)
                ];
            }
        }

        return $issues;
    }

    /**
     * Trova periodi in cui prestiti e prenotazioni superano le copie prestabili.
     *
     * Il controllo è intenzionalmente a livello libro: le prenotazioni storiche non
     * hanno sempre una copia assegnata, quindi la regola corretta è capacità totale
     * del libro contro impegni simultanei, non semplice sovrapposizione riga-riga.
     *
     * @return array<int, array{type: string, message: string, severity: string}>
     */
    private function findOverbookedCirculationPeriods(): array {
        $issues = [];
        $capacityByBook = [];

        $stmt = $this->db->prepare("
            SELECT l.id, l.titolo, l.copie_totali,
                   COUNT(c.id) AS copy_rows,
                   COALESCE(SUM(CASE
                       WHEN c.stato NOT IN ('perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento')
                       THEN 1 ELSE 0 END), 0) AS loanable_copies
            FROM libri l
            LEFT JOIN copie c ON c.libro_id = l.id
            WHERE l.deleted_at IS NULL
            GROUP BY l.id, l.titolo, l.copie_totali
        ");
        $stmt->execute();
        $booksResult = $stmt->get_result();
        while ($row = $booksResult->fetch_assoc()) {
            $bookId = (int) $row['id'];
            $copyRows = (int) $row['copy_rows'];
            // Capacity fallback for books with no per-copy rows mirrors
            // ReservationsController::getBookTotalCopies: a legacy NULL copie_totali
            // means "untracked" and defaults to 1 loanable copy, while an explicit 0
            // stays 0 (AVAIL-007). Keeping the two readers aligned prevents a legacy
            // book from showing capacity 0 here (→ spurious overbooked) while
            // availability treats it as 1.
            $legacyCapacity = $row['copie_totali'] === null ? 1 : max(0, (int) $row['copie_totali']);
            $capacityByBook[$bookId] = [
                'title' => (string) $row['titolo'],
                'capacity' => $copyRows > 0 ? (int) $row['loanable_copies'] : $legacyCapacity,
            ];
        }
        $stmt->close();

        // Check both commitments that hold a physical copy and the capacity
        // promised to the queue. An overdue copy stays out until return, but
        // does not block a future queue slot; a future loan still needs a copy.
        $eventsByBook = [];
        $addInterval = static function (int $bookId, string $start, string $end, int $physical, int $queue) use (&$eventsByBook): void {
            if ($start > '9999-12-30') {
                return;
            }
            $endExclusive = LibraryCalendar::shift(min(max($start, $end), '9999-12-30'), 1);
            foreach ([$start => 1, $endExclusive => -1] as $date => $sign) {
                $eventsByBook[$bookId][$date][0] = ($eventsByBook[$bookId][$date][0] ?? 0) + $sign * $physical;
                $eventsByBook[$bookId][$date][1] = ($eventsByBook[$bookId][$date][1] ?? 0) + $sign * $queue;
            }
        };
        $applicationToday = DateHelper::today();
        $stmt = $this->db->prepare("
            SELECT libro_id, copia_id, attivo, stato,
                   DATE(data_prestito) AS start_date,
                   DATE(data_scadenza) AS end_date
            FROM prestiti
            WHERE (
                    (attivo = 1 AND stato IN ('prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'))
                    OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL)
                  )
              AND data_prestito IS NOT NULL
              AND data_scadenza IS NOT NULL
        ");
        $stmt->execute();
        $intervalsResult = $stmt->get_result();

        while ($row = $intervalsResult->fetch_assoc()) {
            $bookId = (int) $row['libro_id'];
            if (!isset($capacityByBook[$bookId])) {
                continue;
            }

            $start = substr((string) $row['start_date'], 0, 10);
            $end = substr((string) $row['end_date'], 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
                continue;
            }
            if ((int) $row['attivo'] === 1) {
                $copyId = $row['copia_id'] !== null ? (int) $row['copia_id'] : null;
                $due = LibraryCalendar::dueDate($this->db, $end, $copyId);
                $end = LibraryCalendar::holdingEnd($this->db, $end, $copyId, $row['stato'] === 'prenotato' ? $bookId : null);
                if ($row['stato'] === 'in_ritardo' || ($row['stato'] === 'in_corso' && $due < $applicationToday)) {
                    $addInterval($bookId, $start, '9999-12-30', 1, 0);
                    if ($start <= $applicationToday) {
                        $addInterval($bookId, $start, $applicationToday, 0, 1);
                    }
                    continue;
                }
            }
            $addInterval($bookId, $start, $end, 1, 1);
        }
        $stmt->close();

        // Active waitlist reservations occupy their promised period too (the
        // decision). Read them through CapacityService, so the audit counts
        // exactly the reservations the write gates count: the same legacy-start
        // fallback and end chain, the end moved past closures, and the same
        // pauses (ineligible patron, patron at the loan limit, material rule).
        $capacityService = new \App\Services\CapacityService($this->db);
        $resBooks = $this->db->query("SELECT DISTINCT libro_id FROM prenotazioni WHERE stato = 'attiva'");
        $reservedBookIds = $resBooks instanceof \mysqli_result ? array_map('intval', array_column($resBooks->fetch_all(MYSQLI_NUM), 0)) : [];
        if ($resBooks instanceof \mysqli_result) {
            $resBooks->free();
        }
        foreach ($reservedBookIds as $bookId) {
            if (!isset($capacityByBook[$bookId])) {
                continue;
            }
            foreach ($capacityService->reservationIntervalsInRange($bookId, '1000-01-01', '9999-12-30') as [$start, $end]) {
                $addInterval($bookId, $start, $end, 0, 1);
            }
        }

        foreach ($eventsByBook as $bookId => $events) {
            ksort($events);
            $dates = array_keys($events);
            $physical = $queue = 0;
            $reported = 0;

            foreach ($dates as $idx => $date) {
                $physical += $events[$date][0];
                $queue += $events[$date][1];
                $occupancy = max($physical, $queue);
                $nextDate = $dates[$idx + 1] ?? null;
                if ($nextDate === null || $occupancy <= $capacityByBook[$bookId]['capacity']) {
                    continue;
                }

                $periodEnd = (new \DateTimeImmutable($nextDate))->modify('-1 day')->format('Y-m-d');
                $issues[] = [
                    'type' => 'overbooked_circulation_period',
                    'message' => \sprintf(
                        __("Libro '%s' (ID: %d) ha %d impegni simultanei dal %s al %s, ma solo %d copie prestabili"),
                        $capacityByBook[$bookId]['title'],
                        $bookId,
                        $occupancy,
                        $date,
                        $periodEnd,
                        $capacityByBook[$bookId]['capacity']
                    ),
                    'severity' => 'error',
                ];

                $reported++;
                if ($reported >= 3) {
                    break;
                }
            }
        }

        return $issues;
    }

    /**
     * Rileva l'URL canonico corrente dal server
     */
    private function detectCurrentCanonicalUrl(): string {
        $scheme = 'http';

        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $forwardedProto = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0];
            $scheme = strtolower($forwardedProto) === 'https' ? 'https' : 'http';
        } elseif (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            $scheme = 'https';
        } elseif (!empty($_SERVER['REQUEST_SCHEME'])) {
            $scheme = strtolower((string)$_SERVER['REQUEST_SCHEME']) === 'https' ? 'https' : 'http';
        } elseif (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            $scheme = 'https';
        }

        $host = 'localhost';
        if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
            $host = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST'])[0];
        } elseif (!empty($_SERVER['HTTP_HOST'])) {
            $host = (string)$_SERVER['HTTP_HOST'];
        } elseif (!empty($_SERVER['SERVER_NAME'])) {
            $host = (string)$_SERVER['SERVER_NAME'];
        }

        // Remove port from host if it's already there
        $port = null;
        if (str_contains($host, ':')) {
            [$hostOnly, $portPart] = explode(':', $host, 2);
            $host = $hostOnly;
            $port = is_numeric($portPart) ? (int)$portPart : null;
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_PORT'])) {
            $port = (int)$_SERVER['HTTP_X_FORWARDED_PORT'];
        } elseif (isset($_SERVER['SERVER_PORT']) && is_numeric((string)$_SERVER['SERVER_PORT'])) {
            $port = (int)$_SERVER['SERVER_PORT'];
        }

        $base = $scheme . '://' . $host;
        $defaultPorts = ['http' => 80, 'https' => 443];
        if ($port !== null && $defaultPorts[$scheme] !== $port) {
            $base .= ':' . $port;
        }

        return rtrim($base, '/');
    }

    /**
     * Corregge automaticamente le incoerenze riparabili
     */
    public function fixDataInconsistencies(): array {
        $results = ['fixed' => 0, 'errors' => []];
        // Notifiche raccolte durante la transazione, inviate/flushate POST-commit.
        $expiredQueueEmails = [];
        $repairReservationManager = null;

        try {
            $this->db->begin_transaction();

            // Circulation writes use the canonical libri -> prestiti/copie lock
            // order. Maintenance changes loans and reservations below, so lock
            // every book first and keep those locks until the final canonical
            // recalculation. This avoids crossing concurrent web requests.
            // CI-SOFT-DELETE-EXEMPT: global maintenance locks restorable rows too.
            $lockBooks = $this->db->prepare('SELECT id FROM libri ORDER BY id FOR UPDATE');
            $lockBooks->execute();
            $lockBooks->get_result()->fetch_all(MYSQLI_NUM);
            $lockBooks->close();

            // Reuse the audited transition without committing this repair's
            // transaction or losing the book locks acquired above.
            $results['fixed'] += (new MaintenanceService($this->db))
                ->updateOverdueLoans(insideTransaction: true, source: 'repair');

            // 3b. Correggi tutti gli stati terminali che hanno ancora attivo=1.
            $stmt = $this->db->prepare("
                UPDATE prestiti SET attivo = 0
                WHERE stato IN ('restituito', 'perso', 'danneggiato', 'annullato', 'scaduto')
                AND attivo = 1
            ");
            $stmt->execute();
            $results['fixed'] += $this->db->affected_rows;
            $stmt->close();

            // 4. Annulla solo prenotazioni duplicate dello stesso utente sullo stesso libro.
            // Non cancellare sovrapposizioni tra utenti diversi: con più copie possono
            // essere legittime e vanno valutate con controllo di capacità, non riga-riga.
            // Select-then-update (non più bulk cieco): il repair non deve essere
            // silenzioso — ogni annullamento produce un evento audit
            // reservation.cancelled con source 'repair' e operatore SYSTEM,
            // dentro la stessa transazione della mutazione.
            $dupStmt = $this->db->prepare("
                SELECT DISTINCT r2.id, r2.libro_id
                FROM prenotazioni r2
                JOIN prenotazioni r1
                  ON r1.libro_id = r2.libro_id
                 AND r1.utente_id = r2.utente_id
                 AND r1.id < r2.id
                WHERE r1.stato = 'attiva'
                  AND r2.stato = 'attiva'
            ");
            $dupStmt->execute();
            $dupResult = $dupStmt->get_result();
            $duplicateRows = $dupResult ? $dupResult->fetch_all(MYSQLI_ASSOC) : [];
            $dupStmt->close();

            $repairAffectedBooks = [];
            $cancelOne = $this->db->prepare("
                UPDATE prenotazioni SET stato = 'annullata' WHERE id = ? AND stato = 'attiva'
            ");
            foreach ($duplicateRows as $dup) {
                $dupId = (int) $dup['id'];
                $beforeSnapshot = ActivityLog::loadReservationSnapshot($this->db, $dupId);
                $cancelOne->bind_param('i', $dupId);
                $cancelOne->execute();
                if ($cancelOne->affected_rows === 1) {
                    $results['fixed']++;
                    $repairAffectedBooks[(int) $dup['libro_id']] = true;
                    ActivityLog::recordReservationEvent(
                        $this->db,
                        $dupId,
                        'reservation.cancelled',
                        $beforeSnapshot,
                        source: 'repair',
                        operatorId: ActivityLog::SYSTEM_OPERATOR
                    );
                }
            }
            $cancelOne->close();

            // 5. Annulla prenotazioni scadute — orologio APPLICATIVO (DateHelper),
            // stesso clock di ReservationManager::cancelExpiredReservations e del
            // check n.8 sopra: con NOW() del server la stessa riga poteva risultare
            // scaduta per un percorso e valida per l'altro a cavallo di mezzanotte.
            // Select-then-update anche qui: evento audit + email reservation_expired
            // al lettore (raccolta ora, invio POST-commit — il repair non ha un
            // canale differito proprio).
            $appNow = \App\Support\DateHelper::now();
            $expStmt = $this->db->prepare("
                SELECT id, libro_id, data_scadenza_prenotazione
                FROM prenotazioni
                WHERE stato = 'attiva'
                AND data_scadenza_prenotazione IS NOT NULL
                AND data_scadenza_prenotazione < ?
            ");
            $expStmt->bind_param('s', $appNow);
            $expStmt->execute();
            $expResult = $expStmt->get_result();
            $expiredRows = $expResult ? $expResult->fetch_all(MYSQLI_ASSOC) : [];
            $expStmt->close();

            if ($expiredRows !== []) {
                // Dati destinatario letti PRIMA dell'UPDATE. Libri soft-deleted
                // esclusi dalla sola email (convenzione deleted_at, come il
                // percorso gemello M11 in ReservationManager).
                $infoStmt = $this->db->prepare("
                    SELECT u.email, u.nome, l.titolo
                    FROM prenotazioni r
                    JOIN utenti u ON r.utente_id = u.id
                    JOIN libri l ON r.libro_id = l.id AND l.deleted_at IS NULL
                    WHERE r.id = ?
                ");
                $expireOne = $this->db->prepare("
                    UPDATE prenotazioni SET stato = 'annullata' WHERE id = ? AND stato = 'attiva'
                ");
                foreach ($expiredRows as $exp) {
                    if (!LibraryCalendar::reservationExpired($this->db, (string) $exp['data_scadenza_prenotazione'], (int) $exp['libro_id'], $appNow)) {
                        continue;
                    }
                    $expId = (int) $exp['id'];
                    $beforeSnapshot = ActivityLog::loadReservationSnapshot($this->db, $expId);

                    $infoStmt->bind_param('i', $expId);
                    $infoStmt->execute();
                    $infoResult = $infoStmt->get_result();
                    $info = $infoResult ? $infoResult->fetch_assoc() : null;

                    $expireOne->bind_param('i', $expId);
                    $expireOne->execute();
                    if ($expireOne->affected_rows !== 1) {
                        continue;
                    }
                    $results['fixed']++;
                    $repairAffectedBooks[(int) $exp['libro_id']] = true;
                    // reservation.expired, non .cancelled: la causa è la
                    // scadenza (stesso evento del percorso gemello in
                    // ReservationManager); .cancelled resta ai duplicati sopra.
                    ActivityLog::recordReservationEvent(
                        $this->db,
                        $expId,
                        'reservation.expired',
                        $beforeSnapshot,
                        source: 'repair',
                        operatorId: ActivityLog::SYSTEM_OPERATOR
                    );
                    if ($info && !empty($info['email'])) {
                        $expiredQueueEmails[] = [
                            'email' => (string) $info['email'],
                            'variables' => [
                                'utente_nome' => (string) $info['nome'],
                                'libro_titolo' => (string) $info['titolo'],
                                // Raw: formattata da sendQueueReservationExpiredNotification()
                                // The effective deadline expiry used, not a closed stored day.
                                'data_scadenza' => LibraryCalendar::reservationDeadline(
                                    $this->db, (string) $exp['data_scadenza_prenotazione'], (int) $exp['libro_id']
                                ),
                            ],
                        ];
                    }
                }
                $expireOne->close();
                $infoStmt->close();
            }

            // Promozione post-repair: la capacità liberata dagli annullamenti
            // non deve restare inerte fino al prossimo evento di circolazione.
            // Stesso loop "finché converte" dei release-path di MaintenanceService.
            if ($repairAffectedBooks !== []) {
                $repairReservationManager = new \App\Controllers\ReservationManager($this->db);
                $repairReservationManager->setExternalTransaction(true);
                foreach (array_keys($repairAffectedBooks) as $repairBookId) {
                    for ($promoGuard = 0; $promoGuard < 1000 && $repairReservationManager->processBookAvailability($repairBookId); $promoGuard++) {
                        // continua finché la capacità liberata converte la prossima prenotazione in coda
                    }
                }
            }

            // 6. Riordina queue_position per prenotazioni attive (elimina gaps)
            $bookIds = [];
            $booksResult = $this->db->query("
                SELECT DISTINCT libro_id FROM prenotazioni WHERE stato = 'attiva'
            ");
            if ($booksResult) {
                while ($row = $booksResult->fetch_assoc()) {
                    $bookIds[] = (int)$row['libro_id'];
                }
                $booksResult->free();
            }

            foreach ($bookIds as $bookId) {
                // Ordinamento deterministico (F1): le user-variable MySQL in un
                // UPDATE ... ORDER BY non garantiscono l'ordine di assegnazione su
                // MySQL 8 / MariaDB 10.3+. Leggiamo le righe ordinate e riscriviamo
                // queue_position con un loop esplicito.
                $sel = $this->db->prepare("
                    SELECT id, queue_position FROM prenotazioni
                    WHERE libro_id = ? AND stato = 'attiva'
                    ORDER BY queue_position ASC, id ASC
                ");
                $sel->bind_param('i', $bookId);
                $sel->execute();
                $rowsRes = $sel->get_result();
                $rows = [];
                while ($r = $rowsRes->fetch_assoc()) {
                    $rows[] = ['id' => (int) $r['id'], 'pos' => $r['queue_position'] === null ? null : (int) $r['queue_position']];
                }
                $sel->close();

                // Two-phase move (stesso pattern di ReservationManager): prima le
                // righe attive vanno su posizioni temporanee fuori intervallo, poi
                // si assegnano le posizioni finali — il trigger BEFORE UPDATE
                // rifiuta i duplicati riga per riga durante il riordino.
                // Offset DINAMICO per libro: un offset fisso può collidere con
                // posizioni residue già oltre l'offset; deve superare sia il MAX
                // attivo sia l'ultima posizione finale assegnata (righe NULL
                // incluse in N).
                $maxStmt = $this->db->prepare("SELECT COALESCE(MAX(queue_position), 0) FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva'");
                $maxStmt->bind_param('i', $bookId);
                $maxStmt->execute();
                $offset = max((int) $maxStmt->get_result()->fetch_row()[0], count($rows));
                $maxStmt->close();
                if ($offset > 0) {
                    $shiftStmt = $this->db->prepare("
                        UPDATE prenotazioni
                        SET queue_position = queue_position + ?
                        WHERE libro_id = ? AND stato = 'attiva' AND queue_position IS NOT NULL
                    ");
                    $shiftStmt->bind_param('ii', $offset, $bookId);
                    $shiftStmt->execute();
                    $shiftStmt->close();
                }

                $pos = 0;
                $upd = $this->db->prepare("UPDATE prenotazioni SET queue_position = ? WHERE id = ?");
                foreach ($rows as $row) {
                    $pos++;
                    $upd->bind_param('ii', $pos, $row['id']);
                    $upd->execute();
                    // Conta come "fixed" solo le righe la cui posizione finale
                    // differisce da quella originale (lo shift temporaneo tocca
                    // sempre tutte le righe e falserebbe il conteggio).
                    if ($row['pos'] !== $pos) {
                        $results['fixed']++;
                    }
                }
                $upd->close();
            }

            // Recalculate only after every loan/reservation repair. This is the
            // sole writer of libri.stato/copie_* and guarantees the committed
            // read model describes this transaction's final circulation rows,
            // including active reservation occupancy.
            $availabilityResult = $this->recalculateAllBookAvailability(insideTransaction: true);
            $results['fixed'] += $availabilityResult['updated'];
            $results['errors'] = array_merge($results['errors'], $availabilityResult['errors']);

            $this->db->commit();

            // Notifiche POST-commit, ognuna isolata: un errore di invio non deve
            // entrare nel catch esterno (che farebbe rollback su una transazione
            // già committata). Prima il flush delle promozioni differite, poi le
            // email reservation_expired delle prenotazioni scadute annullate.
            if ($repairReservationManager !== null) {
                try {
                    $repairReservationManager->flushDeferredNotifications();
                } catch (\Throwable $flushErr) {
                    SecureLogger::warning('Flush notifiche differite post-repair fallito', ['error' => $flushErr->getMessage()]);
                }
            }
            if ($expiredQueueEmails !== []) {
                $notificationService = new NotificationService($this->db);
                foreach ($expiredQueueEmails as $expiredEmail) {
                    try {
                        // Il sender può fallire anche senza eccezione (return
                        // false): va loggato comunque, come nel gemello
                        // ReservationManager::flushDeferredNotifications().
                        if (!$notificationService->sendQueueReservationExpiredNotification($expiredEmail['email'], $expiredEmail['variables'])) {
                            SecureLogger::warning('Invio notifica scadenza prenotazione post-repair fallito (send=false)', [
                                'email_hash' => hash('sha256', (string) $expiredEmail['email']),
                            ]);
                        }
                    } catch (\Throwable $notifErr) {
                        SecureLogger::warning('Invio notifica scadenza prenotazione post-repair fallito', ['error' => $notifErr->getMessage()]);
                    }
                }
            }

        } catch (\Throwable $e) {
            $this->db->rollback();
            $results['errors'][] = "Errore correzione dati: " . $e->getMessage();
        }

        // 8. Crea indici mancanti (fuori dalla transazione principale)
        try {
            $indexResult = $this->createMissingIndexes();
            $results['fixed'] += $indexResult['created'];
            $results['indexes_created'] = $indexResult['created'];
            if (!empty($indexResult['errors'])) {
                $results['errors'] = array_merge($results['errors'], $indexResult['errors']);
            }
        } catch (\Throwable $e) {
            $results['errors'][] = "Errore creazione indici: " . $e->getMessage();
        }

        // 9. Crea tabelle di sistema mancanti (update_logs, migrations)
        try {
            $tableResult = $this->createMissingSystemTables();
            $results['fixed'] += $tableResult['created'];
            $results['system_tables_created'] = $tableResult['created'];
            if (!empty($tableResult['errors'])) {
                $results['errors'] = array_merge($results['errors'], $tableResult['errors']);
            }
        } catch (\Throwable $e) {
            $results['errors'][] = "Errore creazione tabelle di sistema: " . $e->getMessage();
        }

        return $results;
    }

    /**
     * Verifica ed aggiorna lo stato di un prestito
     */
    public function validateAndUpdateLoan(int $loanId, bool $insideTransaction = false): array {
        $result = ['success' => false, 'message' => '', 'updated_fields' => []];

        try {
            // Recupera dati prestito
            $stmt = $this->db->prepare("
                SELECT p.*, l.copie_totali, l.stato as libro_stato
                FROM prestiti p
                JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
                WHERE p.id = ?
            ");
            $stmt->bind_param('i', $loanId);
            $stmt->execute();
            $loanResult = $stmt->get_result();

            if ($loanResult->num_rows === 0) {
                $result['message'] = __('Prestito non trovato');
                return $result;
            }

            $loan = $loanResult->fetch_assoc();
            $stmt->close();

            // Un prestito già chiuso (attivo = 0: restituito/scaduto/annullato/...) non
            // ha transizioni di stato applicabili. Restituire subito evita un ricalcolo
            // ridondante su uno stato di copia già mutato dal flusso chiamante (TXN-005).
            if ((int) ($loan['attivo'] ?? 0) === 0) {
                $result['success'] = true;
                $result['message'] = __('Prestito già chiuso, nessun aggiornamento necessario');
                return $result;
            }

            if (!$insideTransaction) {
                $this->db->begin_transaction();
            }
            $updates = [];

            // Verifica stato in ritardo
            // Same rule as the overdue sweep: a due day marked closed later
            // turns late only after the first open day following it.
            if ($loan['stato'] === 'in_corso' && \App\Support\LibraryCalendar::isPastDue(
                $this->db,
                (string) $loan['data_scadenza'],
                $loan['copia_id'] !== null ? (int) $loan['copia_id'] : null,
                \App\Support\DateHelper::today()
            )) {
                $updates['stato'] = 'in_ritardo';
                $result['updated_fields'][] = 'stato -> in_ritardo';
            }

            // Se ci sono aggiornamenti, applicali
            if (!empty($updates)) {
                $setParts = [];
                $params = [];
                $types = '';

                foreach ($updates as $field => $value) {
                    $setParts[] = "$field = ?";
                    $params[] = $value;
                    $types .= 's';
                }

                $params[] = $loanId;
                $types .= 'i';

                $sql = "UPDATE prestiti SET " . implode(', ', $setParts) . " WHERE id = ?";
                $stmt = $this->db->prepare($sql);
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $stmt->close();
            }

            // Aggiorna disponibilità libro
            $this->recalculateBookAvailability($loan['libro_id'], insideTransaction: true);

            if (!$insideTransaction) {
                $this->db->commit();
            }
            $result['success'] = true;
            $result['message'] = __('Prestito validato e aggiornato');

        } catch (\Throwable $e) {
            // Dentro una transazione esterna NON facciamo rollback qui (chiuderebbe
            // la transazione del chiamante): rilanciamo perché sia il chiamante a
            // gestire il rollback atomico (TXN-001).
            if ($insideTransaction) {
                throw $e;
            }
            $this->db->rollback();
            $result['message'] = __('Errore validazione prestito:') . ' ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * Esegue controlli di integrità completi e genera report
     */
    public function generateIntegrityReport(): array {
        $report = [
            'timestamp' => gmdate('Y-m-d H:i:s'),
            'consistency_issues' => $this->verifyDataConsistency(),
            'statistics' => [
                'total_books' => 0,
                'total_loans' => 0,
                'active_loans' => 0,
                'overdue_loans' => 0,
                'books_available' => 0,
                'books_unavailable' => 0
            ]
        ];

        // Statistiche generali (exclude soft-deleted books)
        // Note: 'da_ritirare' conta come prestito attivo (libro riservato)
        $stmt = $this->db->prepare("
            SELECT
                (SELECT COUNT(*) FROM libri WHERE deleted_at IS NULL) as total_books,
                (SELECT COUNT(*) FROM prestiti) as total_loans,
                (SELECT COUNT(*) FROM prestiti WHERE attivo = 1 AND stato IN ('in_corso', 'in_ritardo', 'da_ritirare', 'prenotato')) as active_loans,
                (SELECT COUNT(*) FROM prestiti WHERE attivo = 1 AND stato = 'in_ritardo') as overdue_loans,
                (SELECT COUNT(*) FROM libri WHERE copie_disponibili > 0 AND deleted_at IS NULL) as books_available,
                (SELECT COUNT(*) FROM libri WHERE copie_disponibili = 0 AND deleted_at IS NULL) as books_unavailable
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        $stats = $result ? $result->fetch_assoc() : null;
        $stmt->close();

        if ($stats) {
            $report['statistics'] = array_map('intval', $stats);
        }

        // Add missing indexes check
        $report['missing_indexes'] = $this->checkMissingIndexes();

        // Add missing system tables check
        $report['missing_system_tables'] = $this->checkMissingSystemTables();

        return $report;
    }

    /**
     * Definisce le tabelle di sistema richieste per l'updater
     */
    private function getExpectedSystemTables(): array {
        return [
            'update_logs' => "CREATE TABLE IF NOT EXISTS `update_logs` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `from_version` VARCHAR(20) NOT NULL,
                `to_version` VARCHAR(20) NOT NULL,
                `status` ENUM('started', 'completed', 'failed', 'rolled_back') NOT NULL DEFAULT 'started',
                `backup_path` VARCHAR(500) DEFAULT NULL COMMENT 'Path to backup file',
                `error_message` TEXT,
                `started_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `completed_at` DATETIME DEFAULT NULL,
                `executed_by` INT DEFAULT NULL COMMENT 'User ID who initiated update',
                PRIMARY KEY (`id`),
                KEY `idx_status` (`status`),
                KEY `idx_started` (`started_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Logs all update attempts'",
            'migrations' => "CREATE TABLE IF NOT EXISTS `migrations` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `version` VARCHAR(20) NOT NULL COMMENT 'Version number (e.g., 0.3.0)',
                `filename` VARCHAR(255) NOT NULL COMMENT 'Migration filename',
                `batch` INT NOT NULL DEFAULT 1 COMMENT 'Batch number for rollback',
                `executed_at` DATETIME DEFAULT CURRENT_TIMESTAMP COMMENT 'When migration was executed',
                PRIMARY KEY (`id`),
                UNIQUE KEY `unique_version` (`version`),
                KEY `idx_batch` (`batch`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Tracks executed database migrations'",
        ];
    }

    /**
     * Verifica quali tabelle di sistema sono mancanti
     */
    public function checkMissingSystemTables(): array {
        $expected = $this->getExpectedSystemTables();
        $missing = [];

        foreach ($expected as $tableName => $createSql) {
            // Defense-in-depth: validate identifier format even though source is hardcoded
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $tableName)) {
                continue;
            }
            // Escape LIKE metacharacters (underscore matches any single char in LIKE)
            $likeEscaped = str_replace(['%', '_'], ['\\%', '\\_'], $tableName);
            $result = $this->db->query("SHOW TABLES LIKE '$likeEscaped'");
            if (!$result || $result->num_rows === 0) {
                $missing[] = [
                    'table' => $tableName,
                    'create_sql' => $createSql,
                ];
            }
            if ($result instanceof \mysqli_result) {
                $result->free();
            }
        }

        return $missing;
    }

    /**
     * Crea le tabelle di sistema mancanti
     */
    public function createMissingSystemTables(): array {
        $missing = $this->checkMissingSystemTables();
        $results = ['created' => 0, 'errors' => [], 'details' => []];

        foreach ($missing as $table) {
            $tableName = $table['table'];
            $createSql = $table['create_sql'];

            try {
                if ($this->db->query($createSql)) {
                    $results['created']++;
                    $results['details'][] = [
                        'success' => true,
                        'table' => $tableName,
                        'message' => \sprintf(__("Tabella %s creata"), $tableName)
                    ];
                } else {
                    $results['errors'][] = \sprintf(__("Errore creazione tabella %s:"), $tableName) . ' ' . $this->db->error;
                    $results['details'][] = [
                        'success' => false,
                        'table' => $tableName,
                        'message' => $this->db->error
                    ];
                }
            } catch (\Throwable $e) {
                $results['errors'][] = \sprintf(__("Eccezione creazione tabella %s:"), $tableName) . ' ' . $e->getMessage();
                $results['details'][] = [
                    'success' => false,
                    'table' => $tableName,
                    'message' => $e->getMessage()
                ];
            }
        }

        return $results;
    }

    /**
     * Definisce gli indici di ottimizzazione attesi
     * Basato su installer/database/indexes_optimization.sql
     */
    private function getExpectedIndexes(): array {
        return [
            // TABELLA: libri
            'libri' => [
                'idx_created_at' => ['columns' => ['created_at']],
                'idx_isbn10' => ['columns' => ['isbn10']],
                'idx_genere_scaffale' => ['columns' => ['genere_id', 'scaffale_id']],
                'idx_sottogenere_scaffale' => ['columns' => ['sottogenere_id', 'scaffale_id']],
            ],
            // TABELLA: libri_autori (CRITICA - JOIN efficienti)
            'libri_autori' => [
                'idx_libro_autore' => ['columns' => ['libro_id', 'autore_id']],
                'idx_autore_libro' => ['columns' => ['autore_id', 'libro_id']],
                'idx_ordine_credito' => ['columns' => ['ordine_credito']],
                'idx_ruolo' => ['columns' => ['ruolo']],
            ],
            // TABELLA: autori
            'autori' => [
                'idx_nome' => ['columns' => ['nome'], 'prefix_length' => 100],
            ],
            // TABELLA: editori
            'editori' => [
                'idx_nome' => ['columns' => ['nome'], 'prefix_length' => 100],
            ],
            // TABELLA: prestiti
            'prestiti' => [
                'idx_stato_attivo' => ['columns' => ['stato', 'attivo']],
                'idx_data_prestito' => ['columns' => ['data_prestito']],
                'idx_copia_id' => ['columns' => ['copia_id']],
                'idx_origine' => ['columns' => ['origine']],
                'idx_libro_utente' => ['columns' => ['libro_id', 'utente_id']],
            ],
            // TABELLA: utenti
            'utenti' => [
                'idx_nome' => ['columns' => ['nome'], 'prefix_length' => 50],
                'idx_cognome' => ['columns' => ['cognome'], 'prefix_length' => 50],
                'idx_nome_cognome' => ['columns' => ['nome', 'cognome'], 'prefix_length' => 50],
                'idx_tipo_utente' => ['columns' => ['tipo_utente']],
            ],
            // TABELLA: generi
            'generi' => [
                'idx_nome' => ['columns' => ['nome'], 'prefix_length' => 50],
            ],
            // TABELLA: posizioni
            'posizioni' => [
                'idx_scaffale_mensola' => ['columns' => ['scaffale_id', 'mensola_id']],
            ],
            // TABELLA: copie
            'copie' => [
                'idx_numero_inventario' => ['columns' => ['numero_inventario']],
            ],
            // TABELLA: prenotazioni
            'prenotazioni' => [
                'idx_libro_id' => ['columns' => ['libro_id']],
                'idx_utente_id' => ['columns' => ['utente_id']],
                'idx_stato' => ['columns' => ['stato']],
                'idx_stato_libro' => ['columns' => ['stato', 'libro_id']],
                'idx_queue_position' => ['columns' => ['queue_position']],
            ],
        ];
    }

    /**
     * Verifica quali indici sono mancanti rispetto a quelli attesi
     */
    public function checkMissingIndexes(): array {
        $expected = $this->getExpectedIndexes();
        $missing = [];

        foreach ($expected as $table => $indexes) {
            // Defense-in-depth: validate table name format even though source is hardcoded
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table)) {
                continue;
            }
            // Verifica se la tabella esiste (escape LIKE metacharacters)
            $escapedTable = str_replace(['%', '_'], ['\\%', '\\_'], $table);
            $tableCheck = $this->db->query("SHOW TABLES LIKE '$escapedTable'");
            if (!$tableCheck || $tableCheck->num_rows === 0) {
                continue; // Salta tabelle che non esistono
            }
            if ($tableCheck instanceof \mysqli_result) {
                $tableCheck->free();
            }

            // Ottieni gli indici esistenti per questa tabella
            $existingIndexes = [];
            $indexResult = $this->db->query("SHOW INDEX FROM `$table`");
            if ($indexResult) {
                while ($row = $indexResult->fetch_assoc()) {
                    $indexName = $row['Key_name'];
                    if (!isset($existingIndexes[$indexName])) {
                        $existingIndexes[$indexName] = [];
                    }
                    $existingIndexes[$indexName][] = $row['Column_name'];
                }
                $indexResult->free();
            }

            // Confronta con gli indici attesi
            foreach ($indexes as $indexName => $indexDef) {
                if (!isset($existingIndexes[$indexName])) {
                    $missing[] = [
                        'table' => $table,
                        'index_name' => $indexName,
                        'columns' => $indexDef['columns'],
                        'prefix_length' => $indexDef['prefix_length'] ?? null,
                    ];
                }
            }
        }

        return $missing;
    }

    /**
     * Crea gli indici mancanti
     */
    public function createMissingIndexes(): array {
        $missing = $this->checkMissingIndexes();
        $results = ['created' => 0, 'errors' => [], 'details' => []];

        $identifierPattern = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';
        foreach ($missing as $index) {
            $table = $index['table'];
            $indexName = $index['index_name'];
            $columns = $index['columns'];
            $prefixLength = $index['prefix_length'] ?? null;

            // Defense-in-depth: validate all identifiers before interpolation
            if (!preg_match($identifierPattern, $table) || !preg_match($identifierPattern, $indexName)) {
                continue;
            }

            // Costruisci la definizione delle colonne
            $columnDefs = [];
            $validColumns = true;
            foreach ($columns as $col) {
                if (!preg_match($identifierPattern, $col)) {
                    $validColumns = false;
                    break;
                }
                if ($prefixLength !== null) {
                    $columnDefs[] = "`$col`(" . (int) $prefixLength . ")";
                } else {
                    $columnDefs[] = "`$col`";
                }
            }
            if (!$validColumns) {
                continue;
            }
            $columnStr = implode(', ', $columnDefs);

            $sql = "ALTER TABLE `$table` ADD INDEX `$indexName` ($columnStr)";

            try {
                if ($this->db->query($sql)) {
                    $results['created']++;
                    $results['details'][] = [
                        'success' => true,
                        'table' => $table,
                        'index' => $indexName,
                        'message' => \sprintf(__("Indice %s creato su %s"), $indexName, $table)
                    ];
                } else {
                    $results['errors'][] = \sprintf(__("Errore creazione %s su %s:"), $indexName, $table) . ' ' . $this->db->error;
                    $results['details'][] = [
                        'success' => false,
                        'table' => $table,
                        'index' => $indexName,
                        'message' => $this->db->error
                    ];
                }
            } catch (\Throwable $e) {
                $results['errors'][] = \sprintf(__("Eccezione creazione %s su %s:"), $indexName, $table) . ' ' . $e->getMessage();
                $results['details'][] = [
                    'success' => false,
                    'table' => $table,
                    'index' => $indexName,
                    'message' => $e->getMessage()
                ];
            }
        }

        return $results;
    }

    /**
     * Genera lo script SQL per creare gli indici mancanti
     */
    public function generateMissingIndexesSQL(): string {
        $missing = $this->checkMissingIndexes();

        if (empty($missing)) {
            return "-- Nessun indice mancante. Il database è già ottimizzato.\n";
        }

        $sql = "-- =====================================================\n";
        $sql .= "-- SCRIPT INDICI MANCANTI - Generato automaticamente\n";
        $sql .= "-- Data: " . date('Y-m-d H:i:s') . "\n";
        $sql .= "-- =====================================================\n\n";

        $currentTable = '';
        foreach ($missing as $index) {
            $table = $index['table'];
            $indexName = $index['index_name'];
            $columns = $index['columns'];
            $prefixLength = $index['prefix_length'] ?? null;

            if ($currentTable !== $table) {
                $sql .= "\n-- TABELLA: $table\n";
                $currentTable = $table;
            }

            // Costruisci la definizione delle colonne
            $columnDefs = [];
            foreach ($columns as $col) {
                if ($prefixLength !== null) {
                    $columnDefs[] = "`$col`(" . (int) $prefixLength . ")";
                } else {
                    $columnDefs[] = "`$col`";
                }
            }
            $columnStr = implode(', ', $columnDefs);

            $sql .= "ALTER TABLE `$table` ADD INDEX `$indexName` ($columnStr);\n";
        }

        $sql .= "\n-- Fine script\n";

        return $sql;
    }
}
