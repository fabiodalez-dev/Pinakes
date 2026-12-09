<?php
declare(strict_types=1);

namespace App\Services;

use mysqli;

/**
 * CapacityService — the single authority for book-level capacity (issue
 * fix/loan-state-bugs). Every reader that asks "is this book free for a period?"
 * routes through here so the occupancy predicate cannot drift across controllers.
 *
 * ── CANONICAL OCCUPANCY RULE (two enforcement layers, never mixed) ────────────
 *
 * HOLDING set (per-copy, Layer 1 — what occupies a *specific* copy):
 *     HOLDING(p) :=
 *         ( p.attivo = 1 AND p.stato IN ('prenotato','da_ritirare','in_corso','in_ritardo') )
 *      OR ( p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL )
 * Enforced by DB triggers + per-copy allocators. The waitlist (prenotazioni)
 * never participates here — it has no copia_id.
 *
 * OCC (book-level capacity, Layer 2 — how many simultaneous commitments):
 *     OCC(b,[s,e]) := per-day MAX over [s,e] of (
 *           COUNT(HOLDING loans of b overlapping the day)
 *         + COUNT(active prenotazioni of b overlapping the day) )
 *     where the reservation interval bounds are
 *       R_START(r) := COALESCE(r.data_inizio_richiesta, DATE(r.data_scadenza_prenotazione))
 *       R_END(r) := COALESCE(r.data_fine_richiesta, DATE(r.data_scadenza_prenotazione), r.data_inizio_richiesta)
 * Inclusive overlap: start_a <= end_b AND end_a >= start_b.
 *
 * Free capacity for [s,e] iff OCC(b,[s,e]) < copie_totali(b) for EVERY day in [s,e].
 * copie_totali(b) = COUNT of copie rows whose stato is lendable
 *                   (NOT IN perso, danneggiato, manutenzione, in_restauro, in_trasferimento).
 *
 * THE DECISION: a prenotazioni row (stato='attiva') with period
 * [R_START, R_END] occupies exactly one capacity unit for that
 * period, counted in OCC up to copie_totali. It is *soft* (gates capacity,
 * blocks new commitments) but does not pin a physical copy. The bare prestiti
 * request (stato='pendente', copia_id IS NULL) is unbounded and does NOT occupy.
 */
final class CapacityService
{
    /** Circulation rules, resolved once per instance (the settings rows are cached there). */
    private ?CirculationPolicy $circulation = null;

    /**
     * $lockingReads is for writers holding the book row in a transaction.
     * Current reads must see commitments confirmed after an earlier calendar
     * read established a REPEATABLE READ snapshot on the same connection.
     *
     * $lockPatronRows = false keeps those locking reads on the title's own
     * rows (its reservations, loans, copies, calendar) but reads the state of
     * the readers holding them (account, card, debt, loan limit, material
     * rules) without locks, from the transaction's read view. For callers
     * that already hold their OWN reader's row lock: locking every other
     * reader with a reservation on the title made two such requests wait on
     * each other's reader until one failed (see
     * tests/flows-review-recalc-patron-lock.unit.php). Used by
     * DataIntegrity's availability recount (a display cache the next recount
     * rewrites) and by the capacity gates that place or move a queue
     * reservation, as reserve() always did with plain reads: a reservation
     * binds no copy, and another reader's pause changing meanwhile is the
     * same soft overlap a later reactivation produces anyway. Gates that
     * hand out a copy (approval, promotion, pickup) keep the default.
     */
    public function __construct(private mysqli $db, private bool $lockingReads = false, private bool $lockPatronRows = true) {}

    /** Whether reads about the readers behind the title's commitments take locks. */
    private function lockingPatronReads(): bool
    {
        return $this->lockingReads && $this->lockPatronRows;
    }

    /**
     * Lendable physical copies of a book (the capacity ceiling). If the book has
     * per-copy rows, count the lendable ones; otherwise fall back to the legacy
     * libri.copie_totali (NULL → 1, explicit 0 → 0), matching
     * ReservationsController::getBookTotalCopies and the overbooked auditor so a
     * legacy book without copie rows is not spuriously blocked by every gate.
     */
    public function totalCopies(int $libroId): int
    {
        $lock = $this->lockingReads ? ' FOR UPDATE' : '';
        $stmt = $this->db->prepare("SELECT COUNT(*) AS total FROM copie WHERE libro_id = ?" . $lock);
        $stmt->bind_param('i', $libroId);
        $stmt->execute();
        $copyRows = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
        $stmt->close();

        if ($copyRows > 0) {
            $stmt = $this->db->prepare(
                "SELECT COUNT(*) AS total FROM copie
                 WHERE libro_id = ?
                   AND stato NOT IN ('perso','danneggiato','manutenzione','in_restauro','in_trasferimento')
                   AND " . ($this->circulation ??= new CirculationPolicy($this->db))->lendableCopySql('') . $lock
            );
            $stmt->bind_param('i', $libroId);
            $stmt->execute();
            $lendable = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
            $stmt->close();
            return $lendable;
        }

        // No per-copy rows: legacy fallback to libri.copie_totali (NULL → 1, 0 → 0).
        $stmt = $this->db->prepare("SELECT IFNULL(copie_totali, 1) AS total FROM libri WHERE id = ? AND deleted_at IS NULL" . $lock);
        $stmt->bind_param('i', $libroId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row !== null ? (int) $row['total'] : 0;
    }

    /**
     * True se il libro ha almeno una riga in `copie`. Un libro legacy senza
     * copie fisiche registrate supera il gate di capacità tramite il fallback
     * copie_totali, ma la promozione della coda seleziona SOLO da `copie`:
     * una prenotazione accettata non convertirebbe mai (fallirebbe in silenzio
     * a ogni run fino alla scadenza). I gate di CREAZIONE prenotazione usano
     * questo check per rifiutare a monte; i prestiti legacy copyless esistenti
     * non passano di qui e restano gestiti dal fallback.
     */
    public function hasPhysicalCopies(int $libroId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM copie WHERE libro_id = ? LIMIT 1");
        $stmt->bind_param('i', $libroId);
        $stmt->execute();
        $hasRows = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $hasRows;
    }

    /**
     * OCC(b,[s,e]) — the peak simultaneous occupancy over the inclusive interval
     * [$start,$end], counting HOLDING loans + active reservations. Excludes the
     * row/user being decided (so a gate can ignore the very commitment it is about
     * to create or move).
     *
     * @param string $start Y-m-d inclusive
     * @param string $end   Y-m-d inclusive
     */
    public function occupiedCount(
        int $libroId,
        string $start,
        string $end,
        ?int $excludePrestitoId = null,
        ?int $excludeReservationId = null,
        ?int $excludeUserId = null,
        ?int $excludeReservationsAfterQueuePos = null,
        ?string $excludeQueueTailStartingBy = null,
        bool $forQueue = false
    ): int {
        $intervals = array_merge(
            $this->holdingLoanIntervals($libroId, $start, $end, $excludePrestitoId, $excludeUserId, forQueue: $forQueue),
            $this->activeReservationIntervals($libroId, $start, $end, $excludeReservationId, $excludeUserId, $excludeReservationsAfterQueuePos, $excludeQueueTailStartingBy)
        );
        return $this->sweepPeak($intervals);
    }

    /**
     * True iff OCC(b,[s,e]) < totalCopies(b) for every day in [s,e].
     * A queue entry never binds a copy; forQueue counts a late copy through
     * today only. Promotion and lending still block that copy until return.
     *
     * @phpstan-impure Reads live prestiti/prenotazioni/copie state: two identical
     * calls can legitimately differ (e.g. a pre-lock check vs a post-lock recheck
     * inside a transaction), so the result must never be treated as memoisable.
     */
    public function hasFreeCapacity(
        int $libroId,
        string $start,
        string $end,
        ?int $excludePrestitoId = null,
        ?int $excludeReservationId = null,
        ?int $excludeUserId = null,
        ?int $excludeReservationsAfterQueuePos = null,
        ?string $excludeQueueTailStartingBy = null,
        bool $forQueue = false
    ): bool {
        $total = $this->totalCopies($libroId);
        if ($total <= 0) {
            return false;
        }
        $occ = $this->occupiedCount($libroId, $start, $end, $excludePrestitoId, $excludeReservationId, $excludeUserId, $excludeReservationsAfterQueuePos, $excludeQueueTailStartingBy, $forQueue);
        return $occ < $total;
    }

    /**
     * Earliest open day on or after $from with at least one free capacity unit.
     *
     * Uses the same canonical HOLDING/reservation intervals as every write
     * gate, then sweeps only their boundary events. Open-ended overdue loans
     * are clamped to the horizon without a release event, so no guessed return
     * date is exposed while a physical copy is still out.
     */
    public function firstAvailableDate(int $libroId, string $from): ?string
    {
        try {
            $fromDate = new \DateTimeImmutable($from);
        } catch (\Throwable) {
            return null;
        }
        if ($fromDate->format('Y-m-d') !== $from) {
            return null;
        }

        $total = $this->totalCopies($libroId);
        if ($total <= 0) {
            return null;
        }
        $calendar = \App\Support\LibraryCalendar::forDb($this->db);
        $branch = $calendar->hasRules() ? \App\Support\LibraryCalendar::requestScope($this->db, $libroId) : null;
        $copyBranches = $calendar->hasRules() ? $this->mixedLendingCopyBranches($libroId) : [];
        $copyIntervals = [];
        $trackCopy = $copyBranches === [] ? null : static function (int $copyId, string $start, string $end) use (&$copyIntervals): void {
            $copyIntervals[$copyId][] = [$start, $end];
        };

        // Keep one day available for finite end+1 events. Any interval clamped
        // to this horizon is effectively open-ended for application purposes.
        $horizon = '9999-12-30';
        $intervals = array_merge(
            $this->holdingLoanIntervals($libroId, $from, $horizon, null, null, onCopyInterval: $trackCopy),
            $this->activeReservationIntervals($libroId, $from, $horizon, null, null)
        );
        foreach ($copyIntervals as &$held) {
            sort($held);
        }
        unset($held);
        $firstOpen = static function (string $start, string $end) use ($calendar, $branch, $copyBranches, $copyIntervals): ?string {
            return $copyBranches === []
                ? $calendar->firstOpenDayBetween($start, $end, $branch)
                : self::firstFreeOpenCopyDay($calendar, $start, $end, $copyBranches, $copyIntervals);
        };
        /** @var array<string, int> $events */
        $events = [];
        foreach ($intervals as [$start, $end]) {
            $events[$start] = ($events[$start] ?? 0) + 1;
            if ($end < $horizon) {
                $release = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
                $events[$release] = ($events[$release] ?? 0) - 1;
            }
        }
        ksort($events, SORT_STRING);

        $occupied = 0;
        $cursor = $from;
        foreach ($events as $date => $delta) {
            // Search only this free segment. If it is entirely closed, the
            // first open day could already belong to the next borrower.
            if ($date > $cursor && $occupied < $total) {
                $open = $firstOpen($cursor, \App\Support\LibraryCalendar::shift($date, -1));
                if ($open !== null) {
                    return $open;
                }
            }
            $occupied += $delta;
            $cursor = $date;
        }

        // Remaining occupants have no known release date.
        return $occupied < $total ? $firstOpen($cursor, $horizon) : null;
    }

    /** @return array<int, ?int> physical copies in titles with more than one branch calendar */
    private function mixedLendingCopyBranches(int $bookId): array
    {
        $lendable = ($this->circulation ??= new CirculationPolicy($this->db))->lendableCopySql('');
        $stmt = $this->db->prepare("SELECT id, sede_id FROM copie WHERE libro_id = ? AND {$lendable}
                                   AND stato NOT IN ('perso','danneggiato','manutenzione','in_restauro','in_trasferimento')");
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $copies = [];
        foreach ($rows as $row) {
            $copies[(int) $row['id']] = $row['sede_id'] === null ? null : (int) $row['sede_id'];
        }
        return count(array_unique($copies, SORT_REGULAR)) > 1 ? $copies : [];
    }

    /**
     * @param array<int, ?int> $branches
     * @param array<int, list<array{string,string}>> $intervals
     */
    private static function firstFreeOpenCopyDay(\App\Support\LibraryCalendar $calendar, string $start, string $end, array $branches, array $intervals): ?string
    {
        $first = null;
        foreach ($branches as $copyId => $branch) {
            $cursor = $start;
            $last = $first === null ? $end : \App\Support\LibraryCalendar::shift($first, -1);
            foreach ($intervals[$copyId] ?? [] as [$heldFrom, $heldThrough]) {
                if ($heldThrough < $cursor) {
                    continue;
                }
                if ($heldFrom > $cursor) {
                    $open = $calendar->firstOpenDayBetween($cursor, min($last, \App\Support\LibraryCalendar::shift($heldFrom, -1)), $branch);
                    if ($open !== null) {
                        $first = $open;
                        continue 2;
                    }
                }
                if ($heldThrough >= $last) {
                    continue 2;
                }
                $cursor = \App\Support\LibraryCalendar::shift($heldThrough, 1);
            }
            $first = $calendar->firstOpenDayBetween($cursor, $last, $branch) ?? $first;
        }
        return $first;
    }

    /**
     * Every day in [$start,$end] that has NO free capacity, computed from a
     * SINGLE load of the loan/reservation intervals plus an in-memory per-day
     * count — instead of one hasFreeCapacity() call (and its queries) per day.
     * Used to enrich a rejection payload after a whole-range check already
     * failed, so a 90-day request no longer fires ~360 extra queries.
     *
     * @return list<string> Y-m-d dates lacking capacity, ascending
     */
    public function unavailableDatesInRange(
        int $libroId,
        string $start,
        string $end,
        ?int $excludeUserId = null,
        ?int $excludePrestitoId = null,
        ?int $excludeReservationId = null,
        bool $forQueue = false
    ): array {
        $days = $this->enumerateDays($start, $end);
        if ($days === []) {
            return [];
        }
        $total = $this->totalCopies($libroId);
        if ($total <= 0) {
            return $days; // nothing lendable → every requested day conflicts
        }

        // The same exclusions hasFreeCapacity() takes, so a refusal explained
        // from this list (LoanWindow) never counts the row being approved,
        // edited or moved as its own conflict.
        $intervals = array_merge(
            $this->holdingLoanIntervals($libroId, $start, $end, $excludePrestitoId, $excludeUserId, forQueue: $forQueue),
            $this->activeReservationIntervals($libroId, $start, $end, $excludeReservationId, $excludeUserId)
        );

        $conflicts = [];
        foreach ($days as $day) {
            $count = 0;
            foreach ($intervals as [$s, $e]) {
                if ($s <= $day && $day <= $e) {
                    $count++;
                }
            }
            if ($count >= $total) {
                $conflicts[] = $day;
            }
        }
        return $conflicts;
    }

    /**
     * The start of the first commitment on one physical copy that begins after
     * $afterDate, excluding one loan: the same rows the per-copy overlap checks
     * of renew(), bulkExtend() and NCIP RenewItem count (holding states, and a
     * reservation-conversion pending that already holds the copy). With two
     * or more copies the book-level gate can pass while the loan's own copy is
     * needed by a later loan; this names the day it is needed from.
     */
    public function firstCopyCommitmentAfter(int $copiaId, int $excludePrestitoId, string $afterDate): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT MIN(data_prestito) AS first_start FROM prestiti
             WHERE copia_id = ? AND id <> ? AND data_prestito > ?
               AND ((attivo = 1 AND stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                    OR (attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL))"
        );
        $stmt->bind_param('iis', $copiaId, $excludePrestitoId, $afterDate);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $first = $row['first_start'] ?? null;

        return is_string($first) && $first !== '' ? substr($first, 0, 10) : null;
    }

    /**
     * Both limits on a renewal: book capacity and commitments on its assigned
     * copy. A capacity refusal can occur later than the copy's own conflict;
     * the proposed shorter renewal must respect the earlier of the two.
     *
     * @return list<string> First capacity/copy conflicts inside (currentDue, proposedDue].
     */
    public function renewalConflictDates(int $libroId, int $loanId, ?int $copiaId, string $currentDue, string $proposedDue): array
    {
        $extensionStart = (new \DateTimeImmutable($currentDue))->modify('+1 day')->format('Y-m-d');
        $blocked = array_filter([$this->firstUnavailableDateInRange($libroId, $extensionStart, $proposedDue, null, $loanId)]);
        if ($copiaId !== null) {
            $copyFrom = $this->firstCopyCommitmentAfter($copiaId, $loanId, $currentDue);
            if ($copyFrom !== null && $copyFrom <= $proposedDue) {
                $blocked[] = $copyFrom;
            }
        }
        $blocked = array_values(array_unique($blocked));
        sort($blocked, SORT_STRING);
        return $blocked;
    }

    /**
     * First fully occupied day, without enumerating the requested calendar.
     * Staff can request very long ranges: refusal details only need the first
     * conflict, so their cost must depend on commitments rather than days.
     */
    public function firstUnavailableDateInRange(
        int $libroId,
        string $start,
        string $end,
        ?int $excludeUserId = null,
        ?int $excludePrestitoId = null,
        ?int $excludeReservationId = null,
        bool $forQueue = false
    ): ?string {
        if ($end < $start) {
            return null;
        }
        $total = $this->totalCopies($libroId);
        if ($total <= 0) {
            return $start;
        }
        $intervals = array_merge(
            $this->holdingLoanIntervals($libroId, $start, $end, $excludePrestitoId, $excludeUserId, forQueue: $forQueue),
            $this->activeReservationIntervals($libroId, $start, $end, $excludeReservationId, $excludeUserId)
        );
        $events = [];
        foreach ($intervals as [$from, $to]) {
            $events[$from] = ($events[$from] ?? 0) + 1;
            // No release event is needed beyond the requested horizon. This
            // also avoids computing a five-digit year after 9999-12-31.
            if ($to < $end) {
                $after = $this->nextDay($to);
                $events[$after] = ($events[$after] ?? 0) - 1;
            }
        }
        ksort($events, SORT_STRING);
        $occupied = 0;
        foreach ($events as $day => $delta) {
            $occupied += $delta;
            if ($occupied >= $total) {
                return $day;
            }
        }
        return null;
    }

    /**
     * @return list<string> Y-m-d days from $start to $end inclusive.
     */
    private function enumerateDays(string $start, string $end): array
    {
        try {
            $cur = new \DateTimeImmutable($start);
            $stop = new \DateTimeImmutable($end);
        } catch (\Throwable) {
            return [];
        }
        if ($cur > $stop) {
            return [];
        }
        $days = [];
        $oneDay = new \DateInterval('P1D');
        while ($cur <= $stop) {
            $days[] = $cur->format('Y-m-d');
            $cur = $cur->add($oneDay);
        }
        return $days;
    }

    /**
     * HOLDING loan intervals overlapping [$start,$end], clamped to the window.
     * @param (callable(int, string, string): void)|null $onCopyInterval
     * @return list<array{0:string,1:string}>
     */
    private function holdingLoanIntervals(int $libroId, string $start, string $end, ?int $excludePrestitoId, ?int $excludeUserId, ?int $copyId = null, ?callable $onCopyInterval = null, bool $forQueue = false): array
    {
        // An unreturned overdue loan has no known end yet. Its contractual due
        // date is in the past, but the physical copy remains out of the library:
        // clamp it to the requested window end instead of freeing capacity after
        // data_scadenza. This mirrors the DB trigger and the public calendar.
        // #366 residual: a loan overdue BY DATE but not yet flipped by the
        // maintenance sweep ('in_corso' with data_scadenza < today) is the very
        // same unreturned copy — treat it exactly like 'in_ritardo' (one branch,
        // one clamp, never both on the same row: the OR selects a single case).
        $today = \App\Support\DateHelper::today();
        $hasCalendar = \App\Support\LibraryCalendar::forDb($this->db)->hasRules();
        $useRawDue = $hasCalendar ? '0' : '1';
        $openEnded = "(p.attivo = 1 AND (p.stato = 'in_ritardo' OR ({$useRawDue} = 1 AND p.stato = 'in_corso' AND p.data_scadenza < ?)))";
        $sql = "SELECT GREATEST(p.data_prestito, ?) AS s,
                       LEAST(CASE
                           WHEN {$openEnded} THEN ?
                           ELSE p.data_scadenza
                       END, ?) AS e,
                       IF(p.attivo = 1, p.data_scadenza, NULL) AS stored_due,
                       p.stato AS loan_state,
                       p.libro_id AS loan_book,
                       p.copia_id AS stored_copy
                FROM prestiti p
                WHERE p.libro_id = ?
                  AND p.data_prestito <= ?
                  AND ({$openEnded} OR p.data_scadenza >= ?)
                  AND ( (p.attivo = 1 AND p.stato IN ('prenotato','da_ritirare','in_corso','in_ritardo'))
                        OR (p.attivo = 0 AND p.stato = 'pendente' AND p.copia_id IS NOT NULL) )";
        $types = 'ssssisss';
        // A loan whose stored day is closed ends on the next open day, which the
        // reader is told, even when the move was refused and the row kept its
        // date. With a calendar, a stored day before the window can still reach it.
        $params = [$start, $today, $forQueue ? $today : $end, $end, $libroId, $end, $today, $hasCalendar ? '1000-01-01' : $start];
        if ($excludePrestitoId !== null) {
            $sql .= ' AND p.id <> ?';
            $types .= 'i';
            $params[] = $excludePrestitoId;
        }
        if ($excludeUserId !== null) {
            $sql .= ' AND p.utente_id <> ?';
            $types .= 'i';
            $params[] = $excludeUserId;
        }
        if ($copyId !== null) {
            $sql .= ' AND p.copia_id = ?';
            $types .= 'i';
            $params[] = $copyId;
        }
        return $this->fetchIntervals($sql, $types, $params, $end, today: $today, onCopyInterval: $onCopyInterval, forQueue: $forQueue);
    }

    /** Whether this physical copy has a commitment in the inclusive window. */
    public function copyHasHoldingLoan(int $libroId, int $copyId, string $start, string $end, ?int $excludeLoanId = null): bool
    {
        return $this->holdingLoanIntervals($libroId, $start, $end, $excludeLoanId, null, $copyId) !== [];
    }

    /** Effective due day when both this copy and the title can honor the window. */
    public function reservationDueDateForCopy(int $bookId, int $copyId, string $start, string $storedDue, ?int $excludeLoanId = null): ?string
    {
        $calendar = \App\Support\LibraryCalendar::forDb($this->db);
        if (!$calendar->hasRules()) {
            // Without rules nextOpenDay() is the identity: the same inverted
            // window the calendar branch refuses below is refused here too.
            return $storedDue < $start ? null : $storedDue;
        }
        $branch = \App\Support\LibraryCalendar::branchOfCopy($this->db, $copyId);
        $due = $calendar->nextOpenDay($storedDue, $branch);
        if ($due < $start || !$calendar->isOpen($due, $branch)
            || $this->copyHasHoldingLoan($bookId, $copyId, $start, $due, $excludeLoanId)) {
            return null;
        }
        if ($due > $storedDue && !$this->hasFreeCapacity($bookId, \App\Support\LibraryCalendar::shift($storedDue, 1), $due, excludePrestitoId: $excludeLoanId)) {
            return null;
        }
        return $due;
    }

    /**
     * Calendar occupancy uses the same eligibility and effective dates as writes.
     * @return list<array{0:string,1:string}>
     */
    public function reservationIntervalsInRange(int $libroId, string $start, string $end, ?int $excludeUserId = null): array
    {
        return $this->activeReservationIntervals($libroId, $start, $end, null, $excludeUserId);
    }

    /**
     * Active reservation intervals overlapping [$start,$end], clamped to the window.
     * @return list<array{0:string,1:string}>
     */
    private function activeReservationIntervals(int $libroId, string $start, string $end, ?int $excludeReservationId, ?int $excludeUserId, ?int $excludeReservationsAfterQueuePos = null, ?string $excludeQueueTailStartingBy = null): array
    {
        // Canonical 3-step coalesce chain for the reservation end (no 2-step variants).
        $rEnd = 'COALESCE(r.data_fine_richiesta, DATE(r.data_scadenza_prenotazione), r.data_inizio_richiesta)';
        // Start falls back to the reservation deadline for legacy 'attiva' rows whose
        // data_inizio_richiesta is NULL (nullable column). For normal rows the COALESCE
        // returns data_inizio_richiesta unchanged, so this is behaviour-preserving; it
        // stops such legacy holds from vanishing from the occupancy peak while
        // promotion uses the same fallback day.
        $rStart = 'COALESCE(r.data_inizio_richiesta, DATE(r.data_scadenza_prenotazione))';
        // A reservation belonging to a currently ineligible patron is paused,
        // not allowed to consume scarce capacity and starve eligible readers.
        // The same applies while the patron is already at the configured active
        // loan limit. The reservation stays active and regains its FIFO priority
        // automatically once the account becomes eligible again.
        $today = \App\Support\DateHelper::today();
        $circulation = $this->circulation ??= new CirculationPolicy($this->db);
        $hasCalendar = \App\Support\LibraryCalendar::forDb($this->db)->hasRules();
        $hasLoanLimit = $circulation->anyTotalLoanLimit();
        $limitSql = $hasLoanLimit ? $circulation->totalLoanLimitSql('u') : '0';
        $patronLocks = $this->lockingPatronReads();
        // With patron locks the reader's row is joined, so the statement's
        // locking clause covers it too. Without them every reference to the
        // reader goes through a subquery on `utenti`: a locking outer read
        // does not lock the rows of a nested subquery (MySQL and MariaDB
        // alike), which reads them from the read view instead, while the
        // reservation rows themselves are still locked and current.
        $patron = static fn (string $condition): string => $patronLocks
            ? $condition
            : "EXISTS (SELECT 1 FROM utenti u WHERE u.id = r.utente_id AND {$condition})";
        $limitFields = $hasCalendar && $hasLoanLimit
            ? ", r.utente_id AS reservation_user, r.data_inizio_richiesta AS requested_start, "
                . ($patronLocks ? $limitSql : "(SELECT {$limitSql} FROM utenti u WHERE u.id = r.utente_id)") . ' AS loan_limit'
            : '';
        $sql = "SELECT GREATEST($rStart, ?) AS s, LEAST($rEnd, ?) AS e, $rEnd AS reservation_due{$limitFields}
                FROM prenotazioni r
                " . ($patronLocks ? 'JOIN utenti u ON u.id = r.utente_id' : '') . "
                WHERE r.libro_id = ?
                  AND r.stato = 'attiva'
                  AND " . $patron(\App\Support\LoanEligibility::eligibleUserWhere('u', $this->db, $patronLocks)) . "
                  AND $rStart IS NOT NULL
                  AND $rStart <= ?
                  AND $rEnd >= ?";
        $types = 'ssisss';
        // A stored end before this window can still reach it after a closure.
        // Filter on the effective end in fetchIntervals(), after resolving the
        // book's branch, just as promotion does with requestDueDate().
        $params = [$start, $end, $libroId, $today, $end, $hasCalendar ? '1000-01-01' : $start];
        $materialRefused = $circulation->materialRefusedReservationUserIds($libroId, $this->lockingReads, $patronLocks);
        $legacyFloor = $hasLoanLimit || $materialRefused !== []
            ? \App\Support\LibraryCalendar::legacyReservationDeadlineFloor($this->db, $today, $libroId)
            : $today;
        if ($hasLoanLimit) {
            // A locking outer read does not lock a nested subquery, which would
            // still count from the transaction's snapshot: lock it too, in the
            // syntax MySQL and MariaDB both accept inside a subquery.
            $countLock = $patronLocks ? ' LOCK IN SHARE MODE' : '';
            // Future reservations reserve capacity against overlapping commitments.
            // Once they become promotable, promotion and approval enforce the total
            // active-loan cap (including future scheduled loans). Use the SHARED
            // promotable-now predicate (not a bare rStart <= today): for legacy
            // rows with data_inizio_richiesta NULL the COALESCE'd rStart is the
            // FUTURE deadline, but the promotion gate considers them promotable
            // today — the two predicates must stay identical by construction, or
            // an unpromotable-at-cap legacy head would keep occupying capacity
            // and freeze the queue (the very bug this branch fixes).
            $sql .= ' AND ' . $patron("({$limitSql} <= 0 OR (
                        SELECT COUNT(*)
                        FROM prestiti cap
                        WHERE cap.utente_id = r.utente_id
                          AND cap.attivo = 1
                          AND cap.stato IN (" . CirculationPolicy::ACTIVE_LOAN_STATES_SQL . ")
                          AND (" . \App\Support\LoanEligibility::promotableReservationWhere('r') . "
                          OR (" . self::loanOverlapsReservationSql($rStart, $rEnd) . ")){$countLock}
                      ) < {$limitSql})");
            $types .= 'sss';
            $params[] = $today;
            $params[] = $legacyFloor;
            $params[] = $today;
        }
        // Same pause as queue promotion for the per-material rules: a
        // promotable reservation of a patron the matrix refuses for this
        // title does not hold capacity (ReservationManager skips it too).
        if ($materialRefused !== []) {
            $sql .= ' AND NOT (r.utente_id IN (' . implode(',', array_map('intval', $materialRefused)) . ')
                      AND ' . \App\Support\LoanEligibility::promotableReservationWhere('r') . ')';
            $types .= 'ss';
            $params[] = $today;
            $params[] = $legacyFloor;
        }
        if ($excludeReservationId !== null) {
            $sql .= ' AND r.id <> ?';
            $types .= 'i';
            $params[] = $excludeReservationId;
        }
        if ($excludeUserId !== null) {
            $sql .= ' AND r.utente_id <> ?';
            $types .= 'i';
            $params[] = $excludeUserId;
        }
        // Promotion gate (#157): when promoting the queue head, the waitlist
        // entries BEHIND it must not occupy capacity — they are lower-priority
        // and are promoted in later runs as copies free up. Exclude reservations
        // with a known queue_position strictly greater than the promoted one.
        // NULL queue_position rows still count (conservative — never overbook).
        if ($excludeReservationsAfterQueuePos !== null) {
            $sql .= ' AND NOT (r.queue_position IS NOT NULL AND r.queue_position > ?';
            $types .= 'i';
            $params[] = $excludeReservationsAfterQueuePos;
            // On added days, FIFO still breaks ties in the original period,
            // but does not take a separate window promised to a later reader.
            if ($excludeQueueTailStartingBy !== null) {
                $sql .= " AND $rStart <= ?";
                $types .= 's';
                $params[] = $excludeQueueTailStartingBy;
            }
            $sql .= ')';
        }
        return $this->fetchIntervals($sql, $types, $params, $end, $libroId, $today);
    }

    private static function loanOverlapsReservationSql(string $start, string $end): string
    {
        return "cap.data_prestito <= {$end}
                AND (cap.stato = 'in_ritardo'
                     OR (cap.stato = 'in_corso' AND cap.data_scadenza < ?)
                     OR cap.data_scadenza >= {$start})";
    }

    private function reachesLoanLimit(int $userId, int $limit, string $start, string $end, string $today): bool
    {
        $lock = $this->lockingPatronReads() ? ' LOCK IN SHARE MODE' : '';
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM prestiti cap
             WHERE cap.utente_id = ? AND cap.attivo = 1 AND cap.stato IN (" . CirculationPolicy::ACTIVE_LOAN_STATES_SQL . ")
               AND " . self::loanOverlapsReservationSql('?', '?') . $lock
        );
        $stmt->bind_param('isss', $userId, $end, $today, $start);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();
        return $count >= $limit;
    }

    /**
     * @param string $types
     * @param list<int|string> $params
     * @param (callable(int, string, string): void)|null $onCopyInterval
     * @return list<array{0:string,1:string}>
     */
    private function fetchIntervals(string $sql, string $types, array $params, ?string $windowEnd = null, ?int $reservationBookId = null, ?string $today = null, ?callable $onCopyInterval = null, bool $forQueue = false): array
    {
        if ($this->lockingReads) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->db->prepare($sql);
        $refs = [$types];
        foreach ($params as $k => $v) {
            $refs[] = &$params[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $refs);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        $calendar = \App\Support\LibraryCalendar::forDb($this->db);
        $branch = $reservationBookId !== null && $calendar->hasRules()
            ? \App\Support\LibraryCalendar::requestScope($this->db, $reservationBookId, $this->lockingReads)
            : null;
        while ($row = $res->fetch_assoc()) {
            $s = (string) $row['s'];
            $e = (string) $row['e'];
            $storedDue = (string) ($row['stored_due'] ?? '');
            if ($windowEnd !== null && $storedDue !== '' && $calendar->hasRules() && $row['loan_state'] !== 'in_ritardo') {
                $copyId = $row['stored_copy'] !== null ? (int) $row['stored_copy'] : null;
                $scheduledBookId = $row['loan_state'] === 'prenotato' ? (int) $row['loan_book'] : null;
                $e = $row['loan_state'] === 'in_corso' && $today !== null && \App\Support\LibraryCalendar::isPastDue($this->db, $storedDue, $copyId, $today)
                    ? ($forQueue ? min($today, $windowEnd) : $windowEnd)
                    : min(\App\Support\LibraryCalendar::holdingEnd($this->db, $storedDue, $copyId, $scheduledBookId, $this->lockingReads), $windowEnd);
            }
            if ($windowEnd !== null && isset($row['reservation_due'])) {
                $effectiveEnd = $calendar->nextOpenDay((string) $row['reservation_due'], $branch);
                $e = min($effectiveEnd, $windowEnd);
                // The SQL limit check uses the stored end. Recheck future
                // reservations only when a closure added days and the first
                // check could have missed another loan starting in that gap.
                if ($s <= $e && $today !== null && isset($row['requested_start']) && $row['requested_start'] > $today
                    && (int) $row['loan_limit'] > 0 && $effectiveEnd > $row['reservation_due']
                    && $this->reachesLoanLimit((int) $row['reservation_user'], (int) $row['loan_limit'], (string) $row['requested_start'], $effectiveEnd, $today)
                ) {
                    continue;
                }
            }
            if ($s !== '' && $e !== '' && $s <= $e) {
                $out[] = [$s, $e];
                if ($onCopyInterval !== null && isset($row['stored_copy'])) {
                    $onCopyInterval((int) $row['stored_copy'], $s, $e);
                }
            }
        }
        $stmt->close();
        return $out;
    }

    /**
     * Sweep-line peak: the maximum number of intervals overlapping on any single
     * day. Inclusive bounds → the end event fires on (end + 1 day). Returns 0 for
     * an empty set.
     *
     * @param list<array{0:string,1:string}> $intervals each [startYmd, endYmd]
     */
    private function sweepPeak(array $intervals): int
    {
        if ($intervals === []) {
            return 0;
        }
        /** @var list<array{0:string,1:int}> $events */
        $events = [];
        foreach ($intervals as [$s, $e]) {
            $events[] = [$s, 1];
            $events[] = [$this->nextDay($e), -1];
        }
        // Sort by day. At the same coordinate, process the end event (-1) BEFORE
        // the start event (+1): with half-open [start, end+1) intervals, an
        // interval ending and another starting on the same day do NOT overlap
        // (adjacent ranges [1..10] and [11..20] peak at 1, not 2).
        usort($events, static function (array $a, array $b): int {
            if ($a[0] === $b[0]) {
                return $a[1] <=> $b[1]; // -1 (end) before +1 (start)
            }
            return $a[0] <=> $b[0];
        });
        $running = 0;
        $peak = 0;
        foreach ($events as [, $delta]) {
            $running += $delta;
            if ($running > $peak) {
                $peak = $running;
            }
        }
        return $peak;
    }

    /** Y-m-d of the day after $ymd (string math via DateTime, no TZ ambiguity). */
    private function nextDay(string $ymd): string
    {
        $dt = \DateTime::createFromFormat('Y-m-d', $ymd);
        if ($dt === false) {
            return $ymd;
        }
        $dt->modify('+1 day');
        return $dt->format('Y-m-d');
    }
}
