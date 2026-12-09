<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SettingsRepository;

/**
 * The days the library is closed, and every date rule that depends on them.
 *
 * Sources: the weekly closed days (`loans.closed_weekdays`, a comma list
 * of 0 = Sunday … 6 = Saturday), the `calendario_chiusure` table (one row
 * per closed interval, optionally recurring every year, optionally for one
 * branch only), and the selected national holiday rules, evaluated for any
 * requested year. With none configured every day is open, and each method
 * returns exactly what the code did before the calendar existed: that is the
 * zero-config equivalence the loan paths rely on.
 *
 * All arithmetic runs on Y-m-d strings in UTC. A calendar day has no time of
 * day, so a DST change in app.timezone can never make a day last 23 or 25
 * hours here. "Today" is never computed in this class: callers pass
 * DateHelper::today() (the app timezone).
 *
 * The two static funnels, dueDate() and pickupDeadline(), are the only entry
 * points the loan code uses. A later CirculationPolicy computes durations; the
 * final date still goes through here.
 */
final class LibraryCalendar
{
    /**
     * Upper bound on the scans, so an all-closed setup cannot loop forever.
     * A scan steps over a one-off closure in one go (closedThrough()), so the
     * bound only has to outlast the day-by-day part: closed weekdays and
     * yearly closures, each shorter than a year. A one-off closure may span
     * MAX_ONCE_SPAN_DAYS, far more than this: it is never walked.
     */
    private const MAX_SCAN_DAYS = 1100;

    /**
     * Longest yearly closure (days between start and end). 363, not 364: a
     * 364-day span such as 03-01 → 02-28 leaves only 02-29 open, so in three
     * years out of four it would close every day. 363 always leaves at least
     * one month-day that exists every year.
     */
    public const MAX_YEARLY_SPAN_DAYS = 363;

    /** Longest one-off closure: ten years. */
    public const MAX_ONCE_SPAN_DAYS = 3660;

    /** @var array<int, true> */
    private array $closedWeekdays = [];

    /** @var list<array{start: string, end: string, yearly: bool, sede: ?int, excludedYears: array<int, true>}> */
    private array $closures = [];

    /** @var list<array<string, mixed>> selected holiday rules, evaluated for any year (dataset countries: the years of their file) */
    private array $holidayRules;

    /** @var array<int, array<string, array<int|string, true>>> per year: date => branches ('*' = every branch) */
    private array $holidayDates = [];

    /** @var array<int, array<string, array<int|string, true>>> adjacent source years used to build holidayDates */
    private array $holidaySourceDates = [];

    /** @var array<int, self> per-connection cache, keyed by spl_object_id */
    private static array $instances = [];

    private const REVISION_STEP = 3660;

    /** @var array<int, ?int> branchOfCopy() memo: copy id => sede_id (null when none) */
    private array $copyBranches = [];

    /**
     * @param list<int>|array<int, int> $closedWeekdays 0 = Sunday … 6 = Saturday
     * @param list<array{data_inizio?: string, data_fine?: string, start?: string, end?: string, ricorrente_annuale?: int|string|bool, yearly?: bool, sede_id?: int|string|null, sede?: int|null, eccezioni_annuali?: ?string, excludedYears?: list<int>}> $closures
     * @param list<array<string, mixed>> $holidayRules
     */
    public function __construct(array $closedWeekdays = [], array $closures = [], array $holidayRules = [])
    {
        $this->holidayRules = $holidayRules;
        foreach ($closedWeekdays as $weekday) {
            $weekday = (int) $weekday;
            if ($weekday >= 0 && $weekday <= 6) {
                $this->closedWeekdays[$weekday] = true;
            }
        }
        // Seven closed weekdays would leave no day to move a date to. Treat
        // that misconfiguration as "no weekly closure" rather than letting
        // every due date run to the scan limit.
        if (count($this->closedWeekdays) === 7) {
            $this->closedWeekdays = [];
        }
        foreach ($closures as $row) {
            $start = (string) ($row['data_inizio'] ?? $row['start'] ?? '');
            $end = (string) ($row['data_fine'] ?? $row['end'] ?? $start);
            if (!DateHelper::isISODateFormat($start) || !DateHelper::isISODateFormat($end)) {
                continue;
            }
            if ($end < $start) {
                [$start, $end] = [$end, $start];
            }
            $sede = $row['sede_id'] ?? $row['sede'] ?? null;
            // A yearly closure repeats its month-day span, which only makes
            // sense for a span shorter than a year. A longer row (the form
            // refuses one; an old import may have stored one) is applied once,
            // as the interval it names, instead of closing every day.
            $yearly = (bool) ($row['ricorrente_annuale'] ?? $row['yearly'] ?? false)
                && self::spanDays($start, $end) <= self::MAX_YEARLY_SPAN_DAYS;
            $excluded = $row['excludedYears'] ?? json_decode($row['eccezioni_annuali'] ?? '[]', true);
            $excludedYears = [];
            if ($yearly && is_array($excluded)) {
                foreach ($excluded as $year) {
                    if (is_int($year) && $year >= 1 && $year <= 9999) {
                        $excludedYears[$year] = true;
                    }
                }
            }
            $this->closures[] = [
                'start' => $start,
                'end' => $end,
                'yearly' => $yearly,
                'excludedYears' => $excludedYears,
                'sede' => ($sede === null || $sede === '' || (int) $sede <= 0) ? null : (int) $sede,
            ];
        }
    }

    /**
     * Add a manual closure without discarding the computed holiday dates.
     * @param array{data_inizio:string, data_fine:string, ricorrente_annuale:int, sede_id:?int, eccezioni_annuali?: ?string} $row
     */
    public function withAdditionalClosure(array $row): self
    {
        $next = clone $this;
        $next->closures = array_merge($this->closures, (new self([], [$row]))->closures);
        return $next;
    }

    /** The calendar stored in the database (settings + closures table). */
    public static function fromDatabase(\mysqli $db, bool $configuration = false): self
    {
        // Closures calendar module off (Settings -> Loans; also off in
        // catalogue mode): an empty calendar, so due dates, pickup deadlines
        // and fine days are those of a library open every day, as before
        // 0.9.0. The stored closures stay for when it is switched back on.
        if (!$configuration && !Features::enabled('closures_calendar')) {
            return new self([], []);
        }
        // A selection that cannot be read falls back to the stored closure rows,
        // as the other loaders fall back instead of failing a due date.
        try {
            $presetRules = Holidays\HolidayPresets::calendarRules($db);
        } catch (\Throwable $e) {
            SecureLogger::warning('Calendar: holiday selection not read: ' . $e->getMessage());
            $presetRules = null;
        }
        // The library's own holidays (any calendar, optionally for one branch) join the presets.
        try {
            $customRules = Holidays\CustomHolidays::calendarRules($db);
        } catch (\Throwable $e) {
            SecureLogger::warning('Calendar: custom holidays not read: ' . $e->getMessage());
            $customRules = [];
        }
        return new self(self::loadClosedWeekdays($db), self::loadClosures($db, $presetRules !== null), array_merge($presetRules ?? [], $customRules));
    }

    /**
     * One calendar per connection and request. Writers call reset() after a
     * change so the same request sees it.
     */
    public static function forDb(\mysqli $db): self
    {
        $key = spl_object_id($db);
        return self::$instances[$key] ??= self::fromDatabase($db);
    }

    public static function reset(): void
    {
        self::$instances = [];
        self::$warningForColumn = [];
        self::$annualExceptionsColumn = null;
    }

    /** @var array<int, bool> spl_object_id(db) => prestiti.warning_sent_for exists */
    private static array $warningForColumn = [];

    /**
     * Whether prestiti.warning_sent_for exists (migrate_0.9.0.sql, also added
     * by NotificationService::addNotificationColumns()). Without it the
     * due-soon reminder works as before: one flag, no day remembered.
     */
    public static function hasWarningSentFor(\mysqli $db): bool
    {
        $key = spl_object_id($db);
        if (!isset(self::$warningForColumn[$key])) {
            try {
                $r = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prestiti' AND COLUMN_NAME = 'warning_sent_for'");
                self::$warningForColumn[$key] = $r instanceof \mysqli_result && (int) $r->fetch_row()[0] > 0;
            } catch (\Throwable) {
                return false;
            }
        }
        return self::$warningForColumn[$key];
    }

    // ── Funnels used by the loan code ───────────────────────────────────────

    /**
     * THE due-date rule: a due date that falls on a closed day moves forward
     * to the next open day (plan §13, decision 7). Every place that stores a
     * data_scadenza calls this with the date it computed or received.
     * $copiaId, when known, applies that copy's branch closures too.
     */
    public static function dueDate(\mysqli $db, string $ymd, ?int $copiaId = null): string
    {
        if (!DateHelper::isISODateFormat($ymd)) {
            return $ymd;
        }
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return $ymd;
        }
        return $calendar->nextOpenDay($ymd, self::branchOfCopy($db, $copiaId));
    }

    /**
     * The pickup deadline: $days OPEN days after $from, never past $capAt (the
     * loan's due date). With no closures this is exactly $from + $days.
     */
    public static function pickupDeadline(\mysqli $db, string $from, int $days, ?string $capAt = null, ?int $copiaId = null): string
    {
        $days = max(0, $days);
        $calendar = self::forDb($db);
        $deadline = $calendar->hasRules()
            ? $calendar->addOpenDays($from, $days, self::branchOfCopy($db, $copiaId))
            : self::shift($from, $days);
        if ($capAt !== null && $capAt !== '' && $deadline > $capAt) {
            $deadline = $capAt;
        }
        return $deadline;
    }

    /**
     * Whether a loan due on $dueDate is late on $today: its due date has gone
     * by and so has the first open day on or after it (of the copy's branch).
     * A due day marked closed after the loan was made is not one the reader
     * could use, so the loan turns late only once the next open day has gone
     * by too. Every place that flips a loan to 'in_ritardo' asks this.
     */
    public static function isPastDue(\mysqli $db, string $dueDate, ?int $copiaId, string $today): bool
    {
        $due = substr($dueDate, 0, 10);
        if (!DateHelper::isISODateFormat($due) || $due >= $today) {
            return false;
        }
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return true;
        }
        return $calendar->nextOpenDay($due, self::branchOfCopy($db, $copiaId)) < $today;
    }

    /**
     * Calendar facts shared by web lists and native clients. The persisted
     * date remains available for history and editing; only an outstanding
     * physical loan receives a later usable return day.
     * @param array<string, mixed> $loan
     * @return array{effective_due_at: ?string, is_overdue: bool, due_attention: bool}
     */
    public static function loanDates(\mysqli $db, array $loan, ?string $today = null): array
    {
        $today ??= DateHelper::today();
        $due = !empty($loan['data_scadenza']) ? substr((string) $loan['data_scadenza'], 0, 10) : null;
        $holding = (int) ($loan['attivo'] ?? 1) === 1 && in_array($loan['stato'] ?? '', ['in_corso', 'in_ritardo'], true);
        $copyId = isset($loan['copia_id']) ? (int) $loan['copia_id'] : null;
        // A scheduled loan whose move was refused also ends on the next open day;
        // it cannot be late or due yet, so only the date follows the calendar.
        $scheduled = (int) ($loan['attivo'] ?? 1) === 1 && in_array($loan['stato'] ?? '', ['prenotato', 'da_ritirare'], true);
        $effectiveDue = $due;
        if (($holding || $scheduled) && $due !== null) {
            $calendar = self::forDb($db);
            if ($calendar->hasRules()) {
                $branch = $scheduled && $copyId === null && isset($loan['libro_id'])
                    ? self::requestScope($db, (int) $loan['libro_id'])
                    : self::branchOfCopy($db, $copyId);
                $effectiveDue = $calendar->nextOpenDay($due, $branch);
            }
        }
        return [
            'effective_due_at' => $effectiveDue,
            'is_overdue' => $holding && $due !== null && self::isPastDue($db, $due, $copyId, $today),
            'due_attention' => $holding && $effectiveDue !== null && $effectiveDue <= $today,
        ];
    }

    /**
     * Ids of the loans out that are late on $today by isPastDue(), whatever
     * their stored stato says. Reads prestiti only: a caller that lists or
     * counts titles keeps its own join with libri.
     *
     * @return list<int>
     */
    public static function overdueLoanIds(\mysqli $db, string $today): array
    {
        $stmt = $db->prepare(
            "SELECT id, data_scadenza, copia_id FROM prestiti
             WHERE attivo = 1 AND stato IN ('in_corso', 'in_ritardo') AND data_scadenza < ?"
        );
        if ($stmt === false) {
            throw new \RuntimeException('LibraryCalendar: overdue loans query not prepared');
        }
        $stmt->bind_param('s', $today);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        self::primeCopyBranches($db, array_map(static fn (array $r): int => (int) ($r['copia_id'] ?? 0), $rows));
        $ids = [];
        foreach ($rows as $row) {
            if (self::isPastDue($db, (string) $row['data_scadenza'], $row['copia_id'] !== null ? (int) $row['copia_id'] : null, $today)) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids;
    }

    /**
     * SQL condition, for a row of prestiti already restricted to loans out, that
     * holds when the loan is late by isPastDue(). With no calendar rules that is
     * the plain date comparison, served by the data_scadenza indexes; with rules
     * it is the id list of overdueLoanIds(). Contains no bound parameter.
     */
    public static function overdueLoanCondition(\mysqli $db, string $today, string $alias = 'p'): string
    {
        if (!self::forDb($db)->hasRules()) {
            return "{$alias}.data_scadenza < '" . $db->real_escape_string($today) . "'";
        }
        $ids = self::overdueLoanIds($db, $today);
        return $ids === [] ? '1 = 0' : "{$alias}.id IN (" . implode(',', $ids) . ')';
    }

    /**
     * After a calendar change: an active loan whose due date (today or later)
     * now falls on a closed day of the copy's branch is due on the next open
     * day instead, as if it had been lent after the change: the reader never
     * had that day to bring it back. Covers loans out, waiting for pickup and
     * booked ahead. Each move is recorded in the loan history and re-arms the
     * due-soon reminder for the new date. A move the book cannot take is left
     * out, the loan keeping its date: the next reservation of that copy starts
     * on a day the new date reaches (refused by the overlap trigger), or the
     * added days are promised to a copyless reservation (CapacityService, as
     * a renewal checks). The late-day count already starts from the first
     * open day after a closed due date (FineCalculator::daysLate()), so the
     * reader is not charged for it. A deadlock or lock timeout is thrown: at
     * once inside a caller's transaction (the calendar save rolls back instead
     * of committing), or after the other loans in its own per-loan
     * transactions, as an incomplete run the caller retries.
     *
     * A loan already flipped to 'in_ritardo' whose due date is now a closed
     * day, with no open day after it gone by yet (isPastDue() false), goes
     * back to 'in_corso'; its reminder flags are kept.
     *
     * Past due dates of loans out are not moved. A waiting pickup may still
     * move when the first usable day is today or later, so a retroactive
     * closure cannot make it expire before the reader could collect it. Call before
     * extendPickupDeadlines(), whose cap is the due date. $operatorId is the
     * history operator (ActivityLog::SYSTEM_OPERATOR from maintenance; null =
     * the session user, for a save from the calendar pages). Returns the
     * number of loans moved.
     */
    public static function extendDueDates(\mysqli $db, ?int $operatorId = null): int
    {
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            // The last closure was removed: no date moves, but a reminder
            // that announced a later usable day must announce the stored one.
            self::rearmChangedReminders($db);
            return 0;
        }
        $today = DateHelper::today();
        $stmt = $db->prepare(
            "SELECT p.id, p.libro_id, p.data_scadenza, c.sede_id,
                    (SELECT GROUP_CONCAT(DISTINCT c2.sede_id) FROM copie c2 WHERE c2.libro_id = p.libro_id) AS book_branches
             FROM prestiti p
             LEFT JOIN copie c ON c.id = p.copia_id
             WHERE p.attivo = 1 AND p.stato IN ('in_corso', 'da_ritirare', 'prenotato')
               AND p.data_scadenza IS NOT NULL AND (p.data_scadenza >= ? OR p.stato = 'da_ritirare')"
        );
        if ($stmt === false) {
            return 0;
        }
        $stmt->bind_param('s', $today);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $capacity = new \App\Services\CapacityService($db, lockingReads: true);
        $withWarningDay = self::hasWarningSentFor($db);
        $moved = 0;
        $notMoved = 0;
        foreach ($rows as $row) {
            $due = substr((string) $row['data_scadenza'], 0, 10);
            if (!DateHelper::isISODateFormat($due)) {
                continue;
            }
            // Pre-filter on the scan, before any lock: a loan is a candidate
            // when its due day is closed at its copy's branch or at any other
            // branch holding a copy of the book, since the copy can be
            // replaced by one of those while this save waits for the lock.
            // The decision below is taken on the current row under the lock.
            $branches = [$row['sede_id'] !== null ? (int) $row['sede_id'] : null];
            foreach (explode(',', (string) ($row['book_branches'] ?? '')) as $b) {
                if (ctype_digit(trim($b))) {
                    $branches[] = (int) trim($b);
                }
            }
            $candidate = false;
            foreach (array_unique($branches, SORT_REGULAR) as $branch) {
                if ($calendar->nextOpenDay($due, $branch) > $due) {
                    $candidate = true;
                    break;
                }
            }
            if (!$candidate) {
                continue;
            }
            $id = (int) $row['id'];
            $bookId = (int) $row['libro_id'];
            // The capacity check and the move run with the book row locked, as
            // a reservation's own check does (ReservationsController), so a
            // copyless booking cannot be confirmed for the added days in
            // between. A caller's transaction keeps the lock until it commits;
            // without one (maintenance, autocommit) each loan gets its own.
            // DbAtomic::inTransaction(): @@autocommit alone stays 1 inside begin_transaction().
            $ownTransaction = !DbAtomic::inTransaction($db);
            $changed = false;
            $before = [];
            try {
                if ($ownTransaction) {
                    $db->begin_transaction();
                }
                // CI-SOFT-DELETE-EXEMPT: a lock, not a read for display; an active
                // loan may belong to an archived book and its row is locked all the same.
                // @include-soft-deleted (tests/code-quality.spec.js, check 5).
                $lockBook = $db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
                $lockBook->bind_param('i', $bookId);
                $lockBook->execute();
                $lockBook->get_result();
                $lockBook->close();
                // The copy of a scheduled loan can be replaced while this
                // save waits for the book lock (e.g. the original was lost).
                // Re-read the loan and its current branch with a current read;
                // applying the scan's branch would move an open-day deadline.
                $lockLoan = $db->prepare(
                    "SELECT p.data_scadenza, c.sede_id
                     FROM prestiti p LEFT JOIN copie c ON c.id = p.copia_id
                     WHERE p.id = ? AND p.libro_id = ? AND p.attivo = 1
                       AND p.stato IN ('in_corso', 'da_ritirare', 'prenotato')
                       AND (p.data_scadenza >= ? OR p.stato = 'da_ritirare') FOR UPDATE"
                );
                $lockLoan->bind_param('iis', $id, $bookId, $today);
                $lockLoan->execute();
                $current = $lockLoan->get_result()->fetch_assoc();
                $lockLoan->close();
                if ($current === null) {
                    if ($ownTransaction) { $db->commit(); }
                    continue;
                }
                $due = substr((string) $current['data_scadenza'], 0, 10);
                $next = $calendar->nextOpenDay($due, $current['sede_id'] !== null ? (int) $current['sede_id'] : null);
                if (!DateHelper::isISODateFormat($due) || $next <= $due || $next < $today) {
                    if ($ownTransaction) { $db->commit(); }
                    continue;
                }
                // The calendar scan may already have opened an older MVCC
                // snapshot. Locking capacity reads see the operator who held
                // this book lock before us, including copyless reservations.
                if ($capacity->hasFreeCapacity($bookId, self::shift($due, 1), $next, excludePrestitoId: $id)) {
                    // Current read: the row is locked, but a plain read in the
                    // calendar-save transaction can return its older snapshot.
                    $before = ActivityLog::loadLoanSnapshot($db, $id, lockingRead: true);
                    if ($withWarningDay) {
                        // A reminder that already announced $next (sent after
                        // an earlier refused move) stays sent: the reader was
                        // told this day. Any other reminder is re-armed.
                        // warning_sent is assigned first: it reads the old
                        // warning_sent_for.
                        $update = $db->prepare(
                            "UPDATE prestiti SET data_scadenza = ?,
                                    warning_sent = IF(warning_sent_for <=> ?, warning_sent, 0),
                                    warning_sent_for = IF(warning_sent_for <=> ?, warning_sent_for, NULL)
                             WHERE id = ? AND attivo = 1 AND data_scadenza = ? AND stato IN ('in_corso', 'da_ritirare', 'prenotato')"
                        );
                        $update->bind_param('sssis', $next, $next, $next, $id, $due);
                    } else {
                        $update = $db->prepare(
                            "UPDATE prestiti SET data_scadenza = ?, warning_sent = 0
                             WHERE id = ? AND attivo = 1 AND data_scadenza = ? AND stato IN ('in_corso', 'da_ritirare', 'prenotato')"
                        );
                        $update->bind_param('sis', $next, $id, $due);
                    }
                    $update->execute();
                    $changed = $update->affected_rows > 0;
                    $update->close();
                    if ($changed) {
                        ActivityLog::recordLoanEvent($db, $id, 'loan.due_moved', $before, 'aggiornamento', 'calendar', $operatorId);
                    }
                }
                // A refused move (capacity here, the overlap trigger below)
                // keeps the stored date: rearmChangedReminders() tells the
                // reader the new usable day.
                if ($ownTransaction) {
                    $db->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTransaction) {
                    try {
                        $db->rollback();
                    } catch (\Throwable) {
                    }
                }
                $lockConflict = $e instanceof \mysqli_sql_exception && in_array($e->getCode(), [1020, 1205, 1213], true);
                // Deadlock, lock wait timeout or, on MariaDB with
                // innodb_snapshot_isolation, a row changed since the snapshot
                // (1020) inside a caller's transaction: the server rolled it
                // back (or will), and it must not commit as if the move had
                // worked. Carrying on would give each remaining loan its own
                // committed transaction, moved for a closure no longer saved.
                if ($lockConflict && !$ownTransaction) {
                    throw $e;
                }
                // The overlap trigger refusing the move (SIGNAL, errno 1644,
                // its overlap message): the next reservation of that copy
                // starts on a day the new date reaches. Expected, not a
                // failure: the loan keeps its date. Any other 1644 (a copy of
                // another book, a start after the due date) is a row to fix
                // and counts as not moved below.
                if ($e instanceof \mysqli_sql_exception && $e->getCode() === 1644
                    && str_contains($e->getMessage(), 'sovrapposto')) {
                    continue;
                }
                // Any other failure, or a lock conflict in its own transaction:
                // that loan is rolled back alone, the others are still moved,
                // and the run reports itself incomplete at the end so the
                // caller can retry it and tell the librarian.
                $notMoved++;
                SecureLogger::warning('Calendar: due date of loan ' . $id . ' not moved: ' . $e->getMessage());
                continue;
            }
            if ($changed) {
                $moved++;
            }
        }

        self::reconcileOverdue($db, $today, $operatorId);
        self::rearmChangedReminders($db);
        if ($notMoved > 0) {
            // Loans already moved are not touched again by a retry (their due
            // date is open now), so a second run only finishes these.
            throw new \RuntimeException("Calendar: {$notMoved} due date(s) not moved ({$moved} moved)");
        }
        return $moved;
    }

    /**
     * An explicit undo compares against the calendar including the removed
     * closure. An ordinary removal records the dates that closure had granted,
     * so a later undo of a different closure cannot retract them.
     */
    public static function reconcileRemovedClosure(
        \mysqli $db,
        self $comparison,
        bool $undo,
        ?string $closureCreatedAt = null
    ): void
    {
        $calendar = self::forDb($db);
        $today = DateHelper::today();
        $withWarningDay = self::hasWarningSentFor($db);
        foreach (self::loansWithMovedDueDate($db, $today) as $row) {
            $id = (int) $row['id'];
            $bookId = (int) $row['libro_id'];
            $branch = $row['sede_id'] === null ? null : (int) $row['sede_id'];
            $due = (string) $row['data_scadenza'];
            $removed = $undo ? null : $comparison;
            $anchor = self::dueDateAnchor($db, $bookId, $id, $due, $branch, $removed, $closureCreatedAt);
            if ($anchor === null || ($undo && $calendar->nextOpenDay($anchor, $branch) >= $comparison->nextOpenDay($anchor, $branch))) {
                continue;
            }

            self::withBookLock($db, $bookId, static function () use ($db, $calendar, $comparison, $undo, $removed, $closureCreatedAt, $today, $id, $bookId, $withWarningDay): void {
                $current = self::lockLoanWithMovedDueDate($db, $id, $bookId, $today);
                if ($current === null) {
                    return;
                }
                $due = (string) $current['data_scadenza'];
                $branch = $current['sede_id'] === null ? null : (int) $current['sede_id'];
                $anchor = self::dueDateAnchor($db, $bookId, $id, $due, $branch, $removed, $closureCreatedAt, lockingRead: true);
                if ($anchor === null) {
                    return;
                }
                if (!$undo) {
                    $snapshot = ActivityLog::loadLoanSnapshot($db, $id, lockingRead: true, strict: true);
                    ActivityLog::recordLoanEvent($db, $id, 'loan.due_preserved', $snapshot, source: 'calendar', strict: true, calendarDueFloor: $anchor);
                    return;
                }

                $target = $calendar->nextOpenDay($anchor, $branch);
                if ($target >= $due || $target >= $comparison->nextOpenDay($anchor, $branch)
                    || $target < max($today, (string) $current['data_prestito']) || !$calendar->isOpen($target, $branch)) {
                    return;
                }

                $before = ActivityLog::loadLoanSnapshot($db, $id, lockingRead: true, strict: true);
                $warning = $withWarningDay
                    ? 'warning_sent = IF(warning_sent_for <=> ?, warning_sent, 0), warning_sent_for = IF(warning_sent_for <=> ?, warning_sent_for, NULL)'
                    : 'warning_sent = 0';
                $update = $db->prepare(
                    "UPDATE prestiti SET data_scadenza = ?, {$warning},
                            pickup_deadline = LEAST(pickup_deadline, ?)
                     WHERE id = ?"
                );
                if ($withWarningDay) {
                    $update->bind_param('ssssi', $target, $target, $target, $target, $id);
                } else {
                    $update->bind_param('ssi', $target, $target, $id);
                }
                $update->execute();
                $update->close();
                ActivityLog::recordLoanEvent($db, $id, 'loan.due_restored', $before, source: 'calendar', strict: true);
            });
        }
    }

    /**
     * A closure edited in place. $previous is the calendar read before the
     * edit; the loans concerned are those whose own day the edited calendar
     * reopens earlier than $previous did, i.e. the loans an undo of the old
     * version would bring back.
     *
     * With $undo they come back, exactly as after a closure deleted as a
     * mistake. Otherwise each keeps its date and the day $previous had given
     * it is recorded as granted, so a later undo cannot retract it: what an
     * ordinary removal records. Days the edit adds are extendDueDates()' work.
     */
    public static function reconcileEditedClosure(
        \mysqli $db,
        self $previous,
        bool $undo,
        ?string $closureCreatedAt = null
    ): void
    {
        if ($undo) {
            self::reconcileRemovedClosure($db, $previous, undo: true, closureCreatedAt: $closureCreatedAt);
            return;
        }
        $calendar = self::forDb($db);
        $today = DateHelper::today();
        foreach (self::loansWithMovedDueDate($db, $today) as $row) {
            $id = (int) $row['id'];
            $bookId = (int) $row['libro_id'];
            $branch = $row['sede_id'] === null ? null : (int) $row['sede_id'];
            $anchor = self::dueDateAnchor($db, $bookId, $id, (string) $row['data_scadenza'], $branch, null, $closureCreatedAt);
            if ($anchor === null || $calendar->nextOpenDay($anchor, $branch) >= $previous->nextOpenDay($anchor, $branch)) {
                continue;
            }

            self::withBookLock($db, $bookId, static function () use ($db, $calendar, $previous, $closureCreatedAt, $today, $id, $bookId): void {
                $current = self::lockLoanWithMovedDueDate($db, $id, $bookId, $today);
                if ($current === null) {
                    return;
                }
                $due = (string) $current['data_scadenza'];
                $branch = $current['sede_id'] === null ? null : (int) $current['sede_id'];
                $anchor = self::dueDateAnchor($db, $bookId, $id, $due, $branch, null, $closureCreatedAt, lockingRead: true);
                if ($anchor === null) {
                    return;
                }
                $granted = $previous->nextOpenDay($anchor, $branch);
                if ($calendar->nextOpenDay($anchor, $branch) >= $granted) {
                    return;
                }
                $snapshot = ActivityLog::loadLoanSnapshot($db, $id, lockingRead: true, strict: true);
                ActivityLog::recordLoanEvent($db, $id, 'loan.due_preserved', $snapshot, source: 'calendar', strict: true, calendarDueFloor: min($due, $granted));
            });
        }
    }

    /**
     * Open loans due after today whose book history holds a calendar move:
     * the only ones a removed or edited closure can still be holding.
     *
     * @return list<array{id: int|string, libro_id: int|string, data_scadenza: string, sede_id: int|string|null}>
     */
    private static function loansWithMovedDueDate(\mysqli $db, string $today): array
    {
        $stmt = $db->prepare(
            "SELECT p.id, p.libro_id, p.data_scadenza, c.sede_id
             FROM prestiti p
             LEFT JOIN copie c ON c.id = p.copia_id
             WHERE p.attivo = 1 AND p.stato IN ('in_corso', 'da_ritirare', 'prenotato')
               AND p.data_scadenza > ?
               AND EXISTS (
                   SELECT 1 FROM log_modifiche l
                   WHERE l.tabella = 'libri' AND l.record_id = p.libro_id
                     AND l.dati_nuovi LIKE '%loan.due_moved%'
               )
             ORDER BY p.libro_id, p.id"
        );
        $stmt->bind_param('s', $today);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * The current row of such a loan, locked. Call it under the book lock.
     * A failed current read must abort the transaction: in particular,
     * MariaDB 1020 may have already rolled it back.
     *
     * @return array{data_prestito: string, data_scadenza: string, sede_id: int|string|null}|null
     */
    private static function lockLoanWithMovedDueDate(\mysqli $db, int $id, int $bookId, string $today): ?array
    {
        $stmt = $db->prepare(
            "SELECT p.data_prestito, p.data_scadenza, c.sede_id
             FROM prestiti p LEFT JOIN copie c ON c.id = p.copia_id
             WHERE p.id = ? AND p.libro_id = ? AND p.attivo = 1 AND p.data_scadenza > ?
               AND p.stato IN ('in_corso', 'da_ritirare', 'prenotato') FOR UPDATE"
        );
        $stmt->bind_param('iis', $id, $bookId, $today);
        $stmt->execute();
        $current = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($current) ? $current : null;
    }

    /**
     * Walk backwards through moves and partial restores. A manual due-date
     * change breaks the chain, and on undo so does a move older than the
     * removed closure. On undo return the earliest day still allowed; on
     * ordinary removal return any new floor granted by the removed rule.
     */
    private static function dueDateAnchor(
        \mysqli $db,
        int $bookId,
        int $loanId,
        string $due,
        ?int $branch,
        ?self $removed,
        ?string $closureCreatedAt,
        bool $lockingRead = false
    ): ?string {
        $stmt = $db->prepare(
            "SELECT dati_precedenti, dati_nuovi, data_modifica FROM log_modifiche
             WHERE tabella = 'libri' AND record_id = ? AND dati_nuovi LIKE '%loan.%'
             ORDER BY id DESC" . ($lockingRead ? ' LOCK IN SHARE MODE' : '')
        );
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $entries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $current = $due;
        $moved = false;
        $floor = $newFloor = null;
        foreach ($entries as $entry) {
            $after = json_decode((string) $entry['dati_nuovi'], true);
            $prior = json_decode((string) $entry['dati_precedenti'], true);
            $event = $after['_activity']['event'] ?? '';
            if (!str_starts_with((string) $event, 'loan.') || (int) ($after['_activity']['entity_id'] ?? 0) !== $loanId) {
                continue;
            }
            $to = (string) ($after['data_scadenza'] ?? '');
            $from = (string) ($prior['data_scadenza'] ?? '');
            if ($to !== $current || !DateHelper::isISODateFormat($from)) {
                break;
            }
            if ($from === $to) {
                $savedFloor = (string) ($after['_activity']['calendar_due_floor'] ?? '');
                if ($event === 'loan.due_preserved' && DateHelper::isISODateFormat($savedFloor)) {
                    $floor = max($floor, $savedFloor);
                }
                continue;
            }
            if (!(($event === 'loan.due_moved' && $from < $to) || ($event === 'loan.due_restored' && $from > $to))) {
                break;
            }
            // An undo retracts only what the removed closure can have granted:
            // a move recorded before that closure existed came from another
            // rule (a weekly closed day since reopened, an earlier closure),
            // and the reader keeps the day that rule promised.
            if ($removed === null && $closureCreatedAt !== null && $event === 'loan.due_moved'
                && $entry['data_modifica'] < $closureCreatedAt) {
                break;
            }
            $moved = $moved || $event === 'loan.due_moved';
            if ($removed !== null && $event === 'loan.due_moved' && $entry['data_modifica'] >= $closureCreatedAt) {
                $newFloor = max($newFloor, $removed->grantedDueFloor($from, $to, $branch));
            }
            $current = $from;
        }
        if ($removed !== null) {
            return $newFloor !== null && $newFloor > $floor && $newFloor <= $due ? $newFloor : null;
        }
        $anchor = max($current, $floor);
        return $moved && $anchor < $due ? $anchor : null;
    }

    /** The removed rule in isolation: preserve only the part of a move it could have granted. */
    private function grantedDueFloor(string $from, string $to, ?int $branch): ?string
    {
        $rule = $this->closures[0] ?? null;
        if ($rule === null || ($rule['sede'] !== null && $rule['sede'] !== $branch) || !$this->isOpen($to, $branch)) {
            return null;
        }
        $last = self::shift($to, -1);
        if (!$rule['yearly']) {
            return max($from, $rule['start']) <= min($last, $rule['end']) ? self::shift($rule['end'], 1) : null;
        }
        // A recurring closure has an occurrence in the preceding year. Stop
        // at the start of this move if it didn't cross that occurrence.
        for ($i = 0; $i < 366 && $last >= $from; $i++, $last = self::shift($last, -1)) {
            if (!$this->isOpen($last, $branch)) {
                return self::shift($last, 1);
            }
        }
        return null;
    }

    /**
     * extendDueDates() after a calendar change already committed (a page save,
     * the module switched on): a deadlock or lock timeout is retried once.
     * False when the moves are still incomplete, so the page can say so: the
     * next maintenance pass moves what is left.
     */
    public static function extendDueDatesAfterSave(\mysqli $db): bool
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                self::reset();
                self::extendDueDates($db);
                return true;
            } catch (\Throwable $e) {
                SecureLogger::warning('Calendar: due dates not extended (attempt ' . $attempt . '): ' . $e->getMessage());
            }
        }
        return false;
    }

    /**
     * 'in_ritardo' loans that a calendar change made not late yet (their due
     * day is now closed and no open day after it has gone by) go back to
     * 'in_corso', so the record, the lists and the reader's page agree with
     * the overdue sweep, which will flip them again after that open day.
     */
    private static function reconcileOverdue(\mysqli $db, string $today, ?int $operatorId): void
    {
        $stmt = $db->prepare(
            "SELECT id, libro_id, data_scadenza, copia_id FROM prestiti
             WHERE attivo = 1 AND stato = 'in_ritardo' AND data_scadenza IS NOT NULL AND data_scadenza < ?"
        );
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('s', $today);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            $copyId = $row['copia_id'] !== null ? (int) $row['copia_id'] : null;
            if (self::isPastDue($db, (string) $row['data_scadenza'], $copyId, $today)) {
                continue;
            }
            $id = (int) $row['id'];
            $due = (string) $row['data_scadenza'];
            self::withBookLock($db, (int) $row['libro_id'], static function () use ($db, $id, $due, $operatorId): void {
                $before = ActivityLog::loadLoanSnapshot($db, $id, lockingRead: true);
                $update = $db->prepare("UPDATE prestiti SET stato = 'in_corso' WHERE id = ? AND attivo = 1 AND stato = 'in_ritardo' AND data_scadenza = ?");
                $update->bind_param('is', $id, $due);
                $update->execute();
                $changed = $update->affected_rows > 0;
                $update->close();
                if ($changed) {
                    ActivityLog::recordLoanEvent($db, $id, 'loan.updated', $before, 'aggiornamento', 'calendar', $operatorId);
                }
            });
        }
    }

    /**
     * A due-soon reminder already sent announces a day; when the usable day
     * of that loan is now a different one, the reminder is re-armed so the
     * reader is told the new day once. That covers a move refused by
     * capacity or by the overlap trigger (the usable day goes later) and a
     * closure removed after such a refusal (it goes back to the stored day).
     * A row warned before warning_sent_for existed is taken to announce its
     * stored date. The flags are cleared only if they still name the day read
     * here, so a reminder claimed meanwhile for the new day is kept.
     */
    private static function rearmChangedReminders(\mysqli $db): void
    {
        if (!self::hasWarningSentFor($db)) {
            return;
        }
        $stmt = $db->prepare(
            "SELECT id, libro_id, data_scadenza, copia_id, warning_sent_for FROM prestiti
             WHERE attivo = 1 AND stato IN ('in_corso', 'in_ritardo') AND warning_sent = 1
               AND data_scadenza IS NOT NULL"
        );
        if ($stmt === false) {
            return;
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        self::primeCopyBranches($db, array_map(static fn (array $r): int => (int) ($r['copia_id'] ?? 0), $rows));
        foreach ($rows as $row) {
            $due = substr((string) $row['data_scadenza'], 0, 10);
            $announced = $row['warning_sent_for'] !== null ? substr((string) $row['warning_sent_for'], 0, 10) : null;
            $usable = self::dueDate($db, $due, $row['copia_id'] !== null ? (int) $row['copia_id'] : null);
            if ($usable === ($announced ?? $due)) {
                continue;
            }
            $id = (int) $row['id'];
            self::withBookLock($db, (int) $row['libro_id'], static function () use ($db, $id, $due, $announced): void {
                $rearm = $db->prepare(
                    "UPDATE prestiti SET warning_sent = 0, warning_sent_for = NULL
                     WHERE id = ? AND attivo = 1 AND data_scadenza = ? AND warning_sent = 1 AND warning_sent_for <=> ?"
                );
                $rearm->bind_param('iss', $id, $due, $announced);
                $rearm->execute();
                $rearm->close();
            });
        }
    }

    /**
     * Runs a change to a loan with its book row locked first, the order desk
     * operations use. A caller's transaction keeps the lock until it commits;
     * without one the change gets its own.
     */
    private static function withBookLock(\mysqli $db, int $bookId, callable $change): void
    {
        $ownTransaction = !DbAtomic::inTransaction($db);
        if ($ownTransaction) {
            $db->begin_transaction();
        }
        try {
            // CI-SOFT-DELETE-EXEMPT: a lock, not a read for display; an active
            // loan may belong to an archived book and its row is locked all the same.
            // @include-soft-deleted (tests/code-quality.spec.js, check 5).
            $lock = $db->prepare('SELECT id FROM libri WHERE id = ? FOR UPDATE');
            $lock->bind_param('i', $bookId);
            $lock->execute();
            $lock->get_result();
            $lock->close();
            $change();
            if ($ownTransaction) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $db->rollback();
            }
            throw $e;
        }
    }

    /**
     * Records that the calendar's rules changed. The personal feed adds this to
     * SEQUENCE, so it keeps rising when a change brings an event's end back: each
     * step is larger than the days a closure can have added to that end.
     */
    public static function bumpRevision(\mysqli $db): void
    {
        $step = self::REVISION_STEP;
        $db->query(
            "INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('library_calendar', 'revision', '{$step}')
             ON DUPLICATE KEY UPDATE setting_value = CAST(setting_value AS UNSIGNED) + {$step}"
        );
    }

    /** Last bumpRevision() value, 0 when the calendar has never changed. */
    public static function revision(\mysqli $db): int
    {
        $result = $db->query("SELECT setting_value FROM system_settings WHERE category = 'library_calendar' AND setting_key = 'revision'");
        $row = $result instanceof \mysqli_result ? $result->fetch_row() : null;
        return $row !== null ? (int) $row[0] : 0;
    }

    /**
     * Last day a loan with this stored due date keeps its book: the usable
     * return day the reader is told, or the day before it when the library hands
     * the book over on that day itself. Both capacity and the request calendar read it.
     */
    public static function holdingEnd(\mysqli $db, string $storedDue, ?int $copiaId, ?int $scheduledBookId = null, bool $lockingRead = false): string
    {
        $calendar = self::forDb($db);
        $usable = $copiaId === null && $scheduledBookId !== null && $calendar->hasRules()
            ? $calendar->nextOpenDay($storedDue, self::requestScope($db, $scheduledBookId, $lockingRead))
            : self::dueDate($db, $storedDue, $copiaId);
        if ($usable > $storedDue && (new \App\Models\SettingsRepository($db))->allowsSameDayHandover()) {
            return (new \DateTimeImmutable($usable))->modify('-1 day')->format('Y-m-d');
        }
        return $usable;
    }

    /**
     * The next day at least one branch with a lendable copy can serve a request.
     */
    public static function requestStartDay(\mysqli $db, string $ymd, int $bookId): string
    {
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return $ymd;
        }
        return $calendar->nextOpenDay($ymd, self::requestScope($db, $bookId));
    }

    /**
     * Due date of a request for this book starting on $startYmd and lasting
     * $days: moved past the closures of the same branch requestStartDay() and
     * the request calendar use, so every return day the page offers is accepted.
     */
    public static function requestDueDate(\mysqli $db, string $startYmd, int $days, int $bookId): string
    {
        $due = \App\Services\CirculationPolicy::dueDateFor($startYmd, $days);
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return $due;
        }
        return $calendar->nextOpenDay($due, self::requestScope($db, $bookId));
    }

    /** @return int|list<int>|null Scope before and after a hold is pinned to a copy. */
    public static function reservationBranch(\mysqli $db, int $bookId, ?int $copyId): int|array|null
    {
        return $copyId === null ? self::requestScope($db, $bookId) : self::branchOfCopy($db, $copyId);
    }

    /** @return array{string,string} Effective start and inclusive end for an active queue event. */
    public static function reservationCalendarDates(\mysqli $db, int $bookId, string $start, string $end): array
    {
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return [$start, $end];
        }
        $branch = self::requestScope($db, $bookId);
        $end = $calendar->nextOpenDay($end, $branch);
        return [min($calendar->nextOpenDay($start, $branch), $end), $end];
    }

    /** A closed deadline gives the reader the whole first open day to use it. */
    public static function reservationExpired(\mysqli $db, string $deadline, int $bookId, string $now): bool
    {
        $day = substr($deadline, 0, 10);
        if (!DateHelper::isISODateFormat($day)) {
            return false;
        }
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return $deadline < $now;
        }
        $branch = self::requestScope($db, $bookId);
        if (!$calendar->isOpen(substr($now, 0, 10), $branch)) {
            return false;
        }
        return self::reservationDeadline($db, $deadline, $bookId, $branch) < $now;
    }

    /**
     * The deadline a queue reservation really has: a closed deadline day
     * lasts until the end of the first open day after it, at the book's
     * request branch; an open day (or no calendar) keeps the stored value.
     * Used by expiry and by the expiry e-mail, so both quote the same day.
     */
    public static function reservationDeadline(\mysqli $db, string $deadline, int $bookId, int|array|null $branch = null): string
    {
        $day = substr($deadline, 0, 10);
        $calendar = self::forDb($db);
        if (!DateHelper::isISODateFormat($day) || !$calendar->hasRules()) {
            return $deadline;
        }
        $effective = $calendar->nextOpenDay($day, $branch ?? self::requestScope($db, $bookId));
        return $effective > $day ? $effective . ' 23:59:59' : $deadline;
    }

    /** Oldest stored deadline that can still reach today for a legacy queue row. */
    public static function legacyReservationDeadlineFloor(\mysqli $db, string $today, int $bookId): string
    {
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return $today;
        }
        $previousOpen = $calendar->previousOpenDay(self::shift($today, -1), self::requestScope($db, $bookId));
        return self::shift($previousOpen, 1);
    }

    /** The branch of the book's lendable copies when they all sit in one, otherwise null. */
    public static function requestBranch(\mysqli $db, int $bookId, bool $lockingRead = false): ?int
    {
        $scope = self::requestScope($db, $bookId, $lockingRead);
        return is_int($scope) ? $scope : null;
    }

    /**
     * Open at any branch with a lendable copy. An unlocated copy follows the
     * library calendar, which is also the fallback for titles with no copies.
     *
     * @return int|list<int>|null
     */
    public static function requestScope(\mysqli $db, int $bookId, bool $lockingRead = false): int|array|null
    {
        $branches = self::requestCopyBranches($db, $bookId, $lockingRead);
        if ($branches === [] || in_array(null, $branches, true)) {
            return null;
        }
        $branches = array_map('intval', $branches);
        return count($branches) === 1 ? $branches[0] : $branches;
    }

    /** @return list<?int> Branches of lendable copies, including unlocated copies. */
    public static function requestCopyBranches(\mysqli $db, int $bookId, bool $lockingRead = false): array
    {
        $lendable = (new \App\Services\CirculationPolicy($db))->lendableCopySql('');
        $distinct = $lockingRead ? '' : 'DISTINCT ';
        $lock = $lockingRead ? ' FOR UPDATE' : '';
        $stmt = $db->prepare(
            "SELECT {$distinct}sede_id FROM copie
             WHERE libro_id = ? AND stato NOT IN ('perso','danneggiato','manutenzione','in_restauro','in_trasferimento') AND {$lendable}{$lock}"
        );
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $branches = array_unique(array_column($stmt->get_result()->fetch_all(MYSQLI_NUM), 0), SORT_STRING);
        $stmt->close();
        return array_values(array_map(static fn (mixed $branch): ?int => $branch === null ? null : (int) $branch, $branches));
    }

    /**
     * Days a loan due on $dueDate is late on $today, counting open days only
     * and starting from the first open day on or after a closed due date:
     * the same count as the late fine (FineCalculator::daysLate()), for the
     * notices and recalls that tell the reader how late the item is.
     */
    public static function openDaysLate(\mysqli $db, string $dueDate, ?int $copiaId, string $today): int
    {
        $calendar = self::forDb($db);
        $calculator = $calendar->hasRules()
            ? new \App\Services\FineCalculator(static fn (string $ymd, ?int $branchId = null): bool => $calendar->isOpen($ymd, $branchId))
            : new \App\Services\FineCalculator();
        return $calculator->daysLate(substr($dueDate, 0, 10), $today, self::branchOfCopy($db, $copiaId));
    }

    /**
     * Days late to tell the reader or the staff: 0 while the loan is not late
     * (isPastDue() false), otherwise the open-day count but at least 1. A loan
     * due on the last open day before a closed one is late on that closed day
     * with no open day counted yet: it says "1 day", never "0 days late".
     */
    public static function lateDaysForNotice(\mysqli $db, string $dueDate, ?int $copiaId, string $today): int
    {
        if (!self::isPastDue($db, $dueDate, $copiaId, $today)) {
            return 0;
        }
        return max(1, self::openDaysLate($db, $dueDate, $copiaId, $today));
    }

    /**
     * The named lock every calendar write holds (one per database), also taken
     * by readers that must not act on a calendar being changed.
     */
    public static function lockName(\mysqli $db): string
    {
        $dbName = '';
        try {
            $res = $db->query('SELECT DATABASE()');
            if ($res instanceof \mysqli_result) {
                $dbName = (string) ($res->fetch_row()[0] ?? '');
                $res->free();
            }
        } catch (\Throwable) {
        }
        return 'pinakes-calendar:' . md5($dbName);
    }

    /**
     * After a calendar change: a pickup still waiting whose deadline now falls
     * on a closed day (of the copy's branch) lasts until the next open day,
     * because the reader never had that day to come in. The new deadline is
     * stored in prestiti.pickup_deadline, so every check that reads it (pickup
     * confirmation, the reader's cancellation, the expiry sweep, the expired
     * badges) applies the same rule. A deadline whose next open day is already
     * past is left to the expiry sweep.
     *
     * The deadline never passes the loan's due date (prestiti.data_scadenza):
     * pickupDeadline() caps it there on creation, and confirmPickup() refuses
     * a pickup after the loan window, so an extension past it would promise a
     * day the desk cannot honour. The due date of an existing loan is not
     * moved here; when the cap leaves nothing to add the row is left alone.
     * Returns the number of pickups moved.
     */
    public static function extendPickupDeadlines(\mysqli $db): int
    {
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return 0;
        }
        $today = DateHelper::today();
        $result = $db->query(
            "SELECT p.id, p.libro_id, p.pickup_deadline, p.data_scadenza, c.sede_id
             FROM prestiti p
             LEFT JOIN copie c ON c.id = p.copia_id
             WHERE p.stato = 'da_ritirare' AND p.attivo = 1 AND p.pickup_deadline IS NOT NULL"
        );
        if (!$result instanceof \mysqli_result) {
            return 0;
        }
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();

        // A caller's transaction (calendar save) is all-or-nothing; without
        // one (maintenance) each pickup is reconciled in its own.
        $ownTransaction = !DbAtomic::inTransaction($db);
        $moved = 0;
        $notMoved = 0;
        $lastError = null;
        foreach ($rows as $row) {
            $deadline = substr((string) $row['pickup_deadline'], 0, 10);
            $next = $calendar->pickupDeadlineOnReopening($deadline, $row['data_scadenza'], $row['sede_id'] !== null ? (int) $row['sede_id'] : null, useEffectiveDue: false);
            if ($next <= $deadline || $next < $today) {
                continue;
            }
            $id = (int) $row['id'];
            $bookId = (int) $row['libro_id'];
            try {
                self::withBookLock($db, $bookId, static function () use ($db, $calendar, $today, $id, $bookId, &$moved): void {
                    // The due date or assigned branch can change while waiting for
                    // the book lock. Recompute the cap from the current locked row.
                    $read = $db->prepare(
                        "SELECT p.pickup_deadline, p.data_scadenza, c.sede_id
                         FROM prestiti p LEFT JOIN copie c ON c.id = p.copia_id
                         WHERE p.id = ? AND p.libro_id = ? AND p.stato = 'da_ritirare' AND p.attivo = 1 FOR UPDATE"
                    );
                    $read->bind_param('ii', $id, $bookId);
                    $read->execute();
                    $current = $read->get_result()->fetch_assoc();
                    $read->close();
                    if ($current === null || $current['pickup_deadline'] === null) {
                        return;
                    }
                    $deadline = substr((string) $current['pickup_deadline'], 0, 10);
                    $next = $calendar->pickupDeadlineOnReopening($deadline, $current['data_scadenza'], $current['sede_id'] !== null ? (int) $current['sede_id'] : null, useEffectiveDue: false);
                    if ($next <= $deadline || $next < $today) {
                        return;
                    }
                    $stmt = $db->prepare(
                        "UPDATE prestiti SET pickup_deadline = ?
                         WHERE id = ? AND stato = 'da_ritirare' AND attivo = 1 AND pickup_deadline = ?"
                    );
                    $stmt->bind_param('sis', $next, $id, $deadline);
                    $stmt->execute();
                    $moved += max(0, $stmt->affected_rows);
                    $stmt->close();
                });
            } catch (\Throwable $e) {
                // Inside a caller's transaction the whole save must fail. On
                // its own (maintenance), one contended book must not leave
                // every other pickup unreconciled: the row is rolled back
                // alone and the run reports itself incomplete at the end.
                if (!$ownTransaction) {
                    throw $e;
                }
                $notMoved++;
                $lastError = $e;
                SecureLogger::warning('Calendar: pickup deadline of loan ' . $id . ' not moved: ' . $e->getMessage());
            }
        }
        if ($notMoved > 0) {
            // The last cause rides along: a lock wait (1205) stays visible to
            // a caller that retries on it.
            throw new \RuntimeException("Calendar: {$notMoved} pickup deadline(s) not moved ({$moved} moved)", 0, $lastError);
        }
        return $moved;
    }

    /** A closed pickup day can move forward, up to the loan's return day. */
    public function pickupDeadlineOnReopening(string $deadline, ?string $dueDate, ?int $branch, bool $useEffectiveDue = true): string
    {
        $next = $this->nextOpenDay($deadline, $branch);
        $due = substr($dueDate ?? '', 0, 10);
        if (!DateHelper::isISODateFormat($due)) {
            return $next;
        }
        // Reads can show the reopening day before maintenance reconciles the
        // loan. Writes must keep the pickup deadline inside the stored period.
        $cap = $useEffectiveDue ? $this->nextOpenDay($due, $branch) : $due;
        return max($deadline, min($next, $cap));
    }

    /** The collection deadline shown to readers, even before reconciliation. */
    public static function effectivePickupDeadline(\mysqli $db, ?string $deadline, ?string $due, ?int $copyId): ?string
    {
        if ($deadline === null || $deadline === '') {
            return null;
        }
        $calendar = self::forDb($db);
        return $calendar->hasRules()
            ? $calendar->pickupDeadlineOnReopening(substr($deadline, 0, 10), $due, self::branchOfCopy($db, $copyId))
            : substr($deadline, 0, 10);
    }

    // ── Queries ─────────────────────────────────────────────────────────────

    /** True when weekly closures, closure rows or selected holidays apply. */
    public function hasRules(): bool
    {
        return $this->closedWeekdays !== [] || $this->closures !== [] || $this->holidayRules !== [];
    }

    /**
     * Whether the library is open on $ymd. A branch-specific closure counts
     * only when that branch is asked for; a closure without a branch counts
     * for every branch and for the library as a whole ($sedeId = null).
     */
    public function isOpen(string $ymd, int|array|null $sedeId = null): bool
    {
        if (is_array($sedeId)) {
            foreach ($sedeId as $branch) {
                if ($this->isOpen($ymd, $branch)) {
                    return true;
                }
            }
            return false;
        }
        if (!DateHelper::isISODateFormat($ymd)) {
            return true;
        }
        if ($this->closedWeekdays !== [] && isset($this->closedWeekdays[self::weekday($ymd)])) {
            return false;
        }
        $monthDay = substr($ymd, 5);
        foreach ($this->closures as $closure) {
            if ($closure['sede'] !== null && $closure['sede'] !== $sedeId) {
                continue;
            }
            if ($closure['yearly']) {
                if (self::recurringCovers($closure['start'], $closure['end'], $ymd, $monthDay, $closure['excludedYears'])) {
                    return false;
                }
            } elseif ($ymd >= $closure['start'] && $ymd <= $closure['end']) {
                return false;
            }
        }
        return !$this->isHoliday($ymd, $sedeId);
    }

    /**
     * Selected holidays apply beyond the admin list's materialised years. A
     * rule with 'sede' (a custom holiday of one branch) closes that branch
     * only, like a branch closure.
     */
    private function isHoliday(string $ymd, ?int $sedeId = null): bool
    {
        if ($this->holidayRules === []) {
            return false;
        }
        $year = (int) substr($ymd, 0, 4);
        if (!isset($this->holidayDates[$year])) {
            $dates = [];
            $sources = [];
            // An observed New Year's Day can land on 31 December of the
            // preceding year. Include adjacent source years before filtering.
            for ($sourceYear = max(1, $year - 1); $sourceYear <= min(9999, $year + 1); $sourceYear++) {
                $sourceDates = $this->holidaySourceDates[$sourceYear] ?? $this->holidaysForSourceYear($sourceYear);
                $sources[$sourceYear] = $sourceDates;
                foreach ($sourceDates as $date => $branches) {
                    if ((int) substr($date, 0, 4) === $year) {
                        $dates[$date] = ($dates[$date] ?? []) + $branches;
                    }
                }
            }
            $this->holidaySourceDates = $sources;
            $this->holidayDates[$year] = $dates;
        }
        $branches = $this->holidayDates[$year][$ymd] ?? null;
        return $branches !== null && (isset($branches['*']) || ($sedeId !== null && isset($branches[$sedeId])));
    }

    /** @return array<string, array<int|string, true>> */
    private function holidaysForSourceYear(int $year): array
    {
        $dates = [];
        foreach ($this->holidayRules as $rule) {
            $branch = isset($rule['sede']) && is_int($rule['sede']) ? $rule['sede'] : '*';
            foreach (Holidays\HolidayCalculator::datesOf($rule, $year) as $date) {
                $dates[$date][$branch] = true;
            }
        }
        return $dates;
    }

    /**
     * $ymd itself when open, otherwise the first open day after it. A day
     * inside a dated or yearly closure jumps to the end of that occurrence.
     * If no open day is found within the scan bound, keep the original day.
     */
    public function nextOpenDay(string $ymd, int|array|null $sedeId = null): string
    {
        return $this->firstOpenDayBetween($ymd, '9999-12-31', $sedeId) ?? $ymd;
    }

    /** First open day in the inclusive window, or null if it has none. */
    public function firstOpenDayBetween(string $ymd, string $lastDay, int|array|null $sedeId = null): ?string
    {
        if (is_array($sedeId)) {
            $first = null;
            foreach ($sedeId as $branch) {
                $candidate = $this->firstOpenDayBetween($ymd, $lastDay, $branch);
                if ($candidate !== null && ($first === null || $candidate < $first)) {
                    $first = $candidate;
                }
            }
            return $first;
        }
        if (!DateHelper::isISODateFormat($ymd)) {
            return null;
        }
        $day = $ymd;
        for ($i = 0; $i < self::MAX_SCAN_DAYS && $day <= $lastDay; $i++) {
            if ($this->isOpen($day, $sedeId)) {
                return $day;
            }
            $day = self::shift($this->closedThrough($day, $sedeId) ?? $day, 1);
            if (strlen($day) !== 10) {
                break;
            }
        }
        return null;
    }

    /** Same as nextOpenDay(): the name the loan code reads best with. */
    public function shiftForward(string $ymd, ?int $sedeId = null): string
    {
        return $this->nextOpenDay($ymd, $sedeId);
    }

    /**
     * $ymd itself when open, otherwise the last open day before it: the
     * mirror of nextOpenDay(), jumping to the day before a one-off closure.
     */
    public function previousOpenDay(string $ymd, int|array|null $sedeId = null): string
    {
        if (is_array($sedeId)) {
            $last = null;
            foreach ($sedeId as $branch) {
                $candidate = $this->previousOpenDay($ymd, $branch);
                if ($this->isOpen($candidate, $branch) && ($last === null || $candidate > $last)) {
                    $last = $candidate;
                }
            }
            return $last ?? $ymd;
        }
        if (!DateHelper::isISODateFormat($ymd)) {
            return $ymd;
        }
        $day = $ymd;
        for ($i = 0; $i < self::MAX_SCAN_DAYS; $i++) {
            if ($this->isOpen($day, $sedeId)) {
                return $day;
            }
            $day = self::shift($this->closedFrom($day, $sedeId) ?? $day, -1);
        }
        return $ymd;
    }

    /**
     * The day $n open days after $from ($from itself excluded). A one-off
     * closure on the way is stepped over whole; after the scan bound (every
     * day closed) the plain $from + $n is returned, as before.
     */
    public function addOpenDays(string $from, int $n, ?int $sedeId = null): string
    {
        if (!DateHelper::isISODateFormat($from) || $n <= 0) {
            return $from;
        }
        $day = $from;
        $counted = 0;
        for ($i = 0; $i < self::MAX_SCAN_DAYS && $counted < $n; $i++) {
            $day = self::shift($day, 1);
            if ($this->isOpen($day, $sedeId)) {
                $counted++;
            } else {
                $day = $this->closedThrough($day, $sedeId) ?? $day;
            }
        }
        return $counted < $n ? self::shift($from, $n) : $day;
    }

    /**
     * Closed days in [$from, $to], both included, for the request calendars.
     * The default protects callers from expanding arbitrary long intervals.
     * A request picker with an already bounded horizon can opt into all its days.
     *
     * @return list<string>
     */
    public function closedDatesBetween(string $from, string $to, int|array|null $sedeId = null, int $maxDays = self::MAX_SCAN_DAYS): array
    {
        if (!$this->hasRules() || !DateHelper::isISODateFormat($from) || !DateHelper::isISODateFormat($to) || $to < $from) {
            return [];
        }
        $closed = [];
        $day = $from;
        for ($i = 0; $i < $maxDays && $day <= $to; $i++) {
            if (!$this->isOpen($day, $sedeId)) {
                $closed[] = $day;
            }
            $day = self::shift($day, 1);
        }
        return $closed;
    }

    /**
     * The last day of the closures of $sedeId (or of every branch) that
     * contain $ymd, the latest when several overlap; null when none does (the
     * day is closed by a weekday or a holiday, or open). For a yearly closure
     * it is the last day of the occurrence containing $ymd, so a scan steps
     * over a long annual closure in one move instead of day by day.
     */
    private function closedThrough(string $ymd, ?int $sedeId): ?string
    {
        $through = null;
        $monthDay = substr($ymd, 5);
        foreach ($this->closures as $closure) {
            if ($closure['sede'] !== null && $closure['sede'] !== $sedeId) {
                continue;
            }
            if ($closure['yearly']) {
                if (!self::recurringCovers($closure['start'], $closure['end'], $ymd, $monthDay, $closure['excludedYears'])) {
                    continue;
                }
                $year = (int) substr($ymd, 0, 4);
                $to = substr($closure['end'], 5);
                // A span wrapping over New Year, met in its December part,
                // ends in the following year.
                if ($to < substr($closure['start'], 5) && $monthDay > $to) {
                    $year++;
                }
                if ($year > 9999) {
                    continue;
                }
                // 29 February in a common year: the occurrence ends on the 28th.
                $end = sprintf('%04d-%s', $year, $to);
                if (!DateHelper::isISODateFormat($end)) {
                    $end = sprintf('%04d-02-28', $year);
                }
            } elseif ($ymd >= $closure['start'] && $ymd <= $closure['end']) {
                $end = $closure['end'];
            } else {
                continue;
            }
            if ($through === null || $end > $through) {
                $through = $end;
            }
        }
        return $through;
    }

    /** The first day of the one-off closures containing $ymd (see closedThrough()). */
    private function closedFrom(string $ymd, ?int $sedeId): ?string
    {
        $from = null;
        foreach ($this->closures as $closure) {
            if ($closure['yearly'] || ($closure['sede'] !== null && $closure['sede'] !== $sedeId)) {
                continue;
            }
            if ($ymd >= $closure['start'] && $ymd <= $closure['end'] && ($from === null || $closure['start'] < $from)) {
                $from = $closure['start'];
            }
        }
        return $from;
    }

    /**
     * Open days after $from up to and including $to: the days a late loan
     * counts when closed days do not (fines). 0 when $to <= $from.
     */
    public function openDaysBetween(string $from, string $to, ?int $sedeId = null): int
    {
        if (!DateHelper::isISODateFormat($from) || !DateHelper::isISODateFormat($to) || $to <= $from) {
            return 0;
        }
        if (!$this->hasRules()) {
            return (int) (new \DateTimeImmutable($from, new \DateTimeZone('UTC')))
                ->diff(new \DateTimeImmutable($to, new \DateTimeZone('UTC')))->days;
        }
        $count = 0;
        $day = $from;
        while (true) {
            $day = self::shift($day, 1);
            if ($day > $to) {
                break;
            }
            if ($this->isOpen($day, $sedeId)) {
                $count++;
            }
        }
        return $count;
    }

    /** @return list<int> */
    public function closedWeekdays(): array
    {
        $days = array_keys($this->closedWeekdays);
        sort($days);
        return $days;
    }

    // ── Presets and import ──────────────────────────────────────────────────

    /**
     * Easter Sunday (Gregorian) with the anonymous Meeus/Jones/Butcher
     * algorithm: no dependency on the `calendar` extension.
     */
    public static function easterSunday(int $year): string
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Italian national holidays for $year, from the Italy preset
     * (Holidays\HolidayRules): fixed dates recur every year, movable ones
     * (Easter, Easter Monday) and those that did not always exist are dated
     * for that year only. Names are the Italian ones the preset stores.
     *
     * @return list<array{start: string, end: string, description: string, yearly: bool}>
     */
    public static function italianHolidays(int $year): array
    {
        $holidays = [];
        foreach (Holidays\HolidayCalculator::forYear('IT', '', $year) as $holiday) {
            if ($holiday['date'] === null) {
                continue;
            }
            $holidays[] = ['start' => $holiday['date'], 'end' => $holiday['date'], 'description' => $holiday['name'], 'yearly' => $holiday['yearly']];
        }
        usort($holidays, static fn (array $x, array $y): int => strcmp($x['start'], $y['start']));
        return $holidays;
    }

    /**
     * Closed intervals from an iCalendar file: every VEVENT with a DTSTART.
     * DTEND is exclusive (RFC 5545): for an all-day event the last closed day
     * is the day before it, and so it is for a timed DTEND at midnight (local
     * time) after DTSTART. A plain RRULE:FREQ=YEARLY makes the row recurring;
     * any other recurrence (a bounded one with COUNT/UNTIL, an interval of
     * more than a year, a positional one with BYDAY/BYSETPOS, a BYMONTH or
     * BYMONTHDAY that is not DTSTART's…) is imported as its first occurrence
     * only. For a supported yearly rule, EXDATE and RECURRENCE-ID exclude the
     * named occurrences while preserving the rest of the series. A UTC
     * DATE-TIME (trailing Z) and one with a TZID parameter are read in
     * $timezone (app.timezone by default) before
     * their day is taken. Without a DTEND, a DURATION gives the end the same
     * way. An event with STATUS:CANCELLED closes nothing. An event with a
     * RECURRENCE-ID replaces one occurrence of the recurring event with its
     * UID: it is imported on its own day, once, and that occurrence counts as
     * an EXDATE of the recurring event. The spans are not validated here: the
     * import applies the same limits as the form.
     *
     * @return list<array{start: string, end: string, description: string, yearly: bool, excludedYears?: list<int>}>
     */
    public static function parseIcs(string $ics, int $maxEvents = 1000, ?string $timezone = null): array
    {
        $timezone ??= self::appTimezone();
        // Unfold continuation lines (RFC 5545 §3.1).
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        $ics = preg_replace("/\n[ \t]/", '', $ics) ?? $ics;
        $lines = explode("\n", $ics);
        // An override can stand before or after the event it belongs to.
        $overridden = self::icsOverriddenOccurrences($lines, $timezone);
        $events = [];
        $current = null;
        $nested = 0;
        foreach ($lines as $line) {
            $line = rtrim($line);
            if (strcasecmp($line, 'BEGIN:VEVENT') === 0) {
                $current = ['start' => null, 'startKey' => null, 'startSource' => null, 'startZone' => null, 'end' => null, 'endIsDate' => false, 'endAtMidnight' => false, 'summary' => '', 'rrule' => null, 'exdates' => [],
                    'duration' => null, 'cancelled' => false, 'uid' => null, 'override' => false];
                $nested = 0;
                continue;
            }
            if ($current === null) {
                continue;
            }
            if (strcasecmp($line, 'END:VEVENT') === 0) {
                // The occurrences replaced by an event of their own are gone
                // from this one, as if excluded. An override has none itself.
                if (!$current['override'] && $current['uid'] !== null) {
                    $current['exdates'] += $overridden[$current['uid']] ?? [];
                }
                // RRULE and EXDATE may come before DTSTART: judged at the end.
                $start = $current['start'];
                $yearly = !$current['override'] && $start !== null && $current['rrule'] !== null
                    && self::isPlainYearlyRule($current['rrule'], $start);
                if (!$current['cancelled'] && $start !== null && ($yearly || !isset($current['exdates'][$current['startKey']]))) {
                    $end = $current['end'];
                    if ($end === null) {
                        $end = $current['duration'] === null
                            ? $start
                            : (self::icsDurationEnd((string) $current['startSource'], (string) $current['startZone'], $current['duration'], $timezone) ?? $start);
                    } elseif ($current['endIsDate'] || ($current['endAtMidnight'] && $end > $start)) {
                        $end = self::shift($end, -1);
                    }
                    if ($end < $start) {
                        $end = $start;
                    }
                    $event = [
                        'start' => $start,
                        'end' => $end,
                        'description' => mb_substr(trim($current['summary']), 0, 255),
                        'yearly' => $yearly,
                    ];
                    if ($yearly && $current['exdates'] !== []) {
                        $years = self::icsExcludedYears($start, (string) $current['startSource'], (string) $current['startZone'], $current['exdates']);
                        if ($years !== []) {
                            $event['excludedYears'] = $years;
                        }
                    }
                    $events[] = $event;
                    if (count($events) >= $maxEvents) {
                        break;
                    }
                }
                $current = null;
                continue;
            }
            // A component inside the event (VALARM) has a DURATION and a
            // SUMMARY of its own: they are the alarm's, not the event's.
            if (strncasecmp($line, 'BEGIN:', 6) === 0) {
                $nested++;
                continue;
            }
            if (strncasecmp($line, 'END:', 4) === 0) {
                $nested = max(0, $nested - 1);
                continue;
            }
            if ($nested > 0) {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $rawParams = substr($line, 0, $colon);
            $nameAndParams = strtoupper($rawParams);
            $value = substr($line, $colon + 1);
            $name = explode(';', $nameAndParams)[0];
            if ($name === 'DTSTART' || $name === 'DTEND') {
                $tzid = preg_match('/;TZID=("?)([^;:"]+)\1/i', $rawParams, $tz) === 1 ? $tz[2] : null;
                $parsed = self::icsDateTime($value, $timezone, $tzid);
                if ($parsed === null) {
                    continue;
                }
                $date = $parsed['date'];
                $isDate = (str_contains($nameAndParams, 'VALUE=DATE') && !str_contains($nameAndParams, 'VALUE=DATE-TIME'))
                    || preg_match('/^\d{8}$/', trim($value)) === 1;
                if ($name === 'DTSTART') {
                    $current['start'] = $date;
                    $current['startKey'] = $parsed['key'];
                    $current['startSource'] = $parsed['source'];
                    $current['startZone'] = $parsed['zone'];
                } else {
                    $current['end'] = $date;
                    $current['endIsDate'] = $isDate;
                    $current['endAtMidnight'] = !$isDate && $parsed['midnight'];
                }
            } elseif ($name === 'SUMMARY') {
                $current['summary'] = str_replace(['\\,', '\\;', '\\n', '\\N', '\\\\'], [',', ';', ' ', ' ', '\\'], $value);
            } elseif ($name === 'RRULE') {
                $current['rrule'] = $value;
            } elseif ($name === 'DURATION') {
                $current['duration'] = $value;
            } elseif ($name === 'STATUS') {
                $current['cancelled'] = strcasecmp(trim($value), 'CANCELLED') === 0;
            } elseif ($name === 'UID') {
                $current['uid'] = trim($value);
            } elseif ($name === 'RECURRENCE-ID') {
                $current['override'] = true;
            } elseif ($name === 'EXDATE') {
                $tzid = preg_match('/;TZID=("?)([^;:"]+)\1/i', $rawParams, $tz) === 1 ? $tz[2] : null;
                foreach (explode(',', $value) as $excluded) {
                    $parsed = self::icsDateTime($excluded, $timezone, $tzid);
                    if ($parsed !== null) {
                        $current['exdates'][$parsed['key']] = $parsed;
                    }
                }
            }
        }
        return $events;
    }

    /**
     * UID => the occurrences that a RECURRENCE-ID with that UID replaces.
     * Cancelled overrides count too.
     *
     * @param list<string> $lines unfolded lines
     * @return array<string, array<string, array{date: string, midnight: bool, key: string, source: string, zone: string}>>
     */
    private static function icsOverriddenOccurrences(array $lines, string $timezone): array
    {
        $overridden = [];
        $inEvent = false;
        $nested = 0;
        $uid = $occurrence = null;
        foreach ($lines as $line) {
            $line = rtrim($line);
            if (strcasecmp($line, 'BEGIN:VEVENT') === 0) {
                $inEvent = true;
                $nested = 0;
                $uid = $occurrence = null;
                continue;
            }
            if (!$inEvent) {
                continue;
            }
            if (strcasecmp($line, 'END:VEVENT') === 0) {
                if ($uid !== null && $uid !== '' && $occurrence !== null) {
                    $overridden[$uid][$occurrence['key']] = $occurrence;
                }
                $inEvent = false;
                continue;
            }
            if (strncasecmp($line, 'BEGIN:', 6) === 0) {
                $nested++;
                continue;
            }
            if (strncasecmp($line, 'END:', 4) === 0) {
                $nested = max(0, $nested - 1);
                continue;
            }
            $colon = strpos($line, ':');
            if ($nested > 0 || $colon === false) {
                continue;
            }
            $rawParams = substr($line, 0, $colon);
            $name = strtoupper(explode(';', $rawParams)[0]);
            if ($name === 'UID') {
                $uid = trim(substr($line, $colon + 1));
            } elseif ($name === 'RECURRENCE-ID') {
                $tzid = preg_match('/;TZID=("?)([^;:"]+)\1/i', $rawParams, $tz) === 1 ? $tz[2] : null;
                $occurrence = self::icsDateTime(substr($line, $colon + 1), $timezone, $tzid);
            }
        }
        return $overridden;
    }

    /**
     * Match exceptions on DTSTART's clock, which can change offset from the
     * library clock across years. Stored years refer to the local occurrence
     * start, including a DTSTART that crosses New Year in conversion.
     *
     * @param array<string, array{source: string, zone: string}> $exceptions
     * @return list<int>
     */
    private static function icsExcludedYears(string $start, string $source, string $zone, array $exceptions): array
    {
        $years = [];
        $yearOffset = (int) substr($start, 0, 4) - (int) substr($source, 0, 4);
        foreach ($exceptions as $exception) {
            $candidate = $exception['source'];
            if (strlen($candidate) !== strlen($source)) {
                continue;
            }
            if (strlen($source) > 10 && $exception['zone'] !== $zone) {
                $candidate = (new \DateTimeImmutable($candidate, new \DateTimeZone($exception['zone'])))
                    ->setTimezone(new \DateTimeZone($zone))->format('Y-m-d\TH:i:s');
            }
            if ($candidate >= $source && substr($candidate, 4) === substr($source, 4)) {
                $year = (int) substr($candidate, 0, 4) + $yearOffset;
                $years[$year] = $year;
            }
        }
        sort($years, SORT_NUMERIC);
        return $years;
    }

    /**
     * The last closed day of an event given as DTSTART + DURATION (RFC 5545
     * §3.3.6: weeks, days, hours, minutes, seconds). Like a DTEND the end is
     * exclusive: one that falls on midnight does not close that day. Null for
     * a duration that is not a positive one, which leaves DTSTART's day.
     *
     * The duration runs in DTSTART's own zone (RFC 5545 §3.3.6: a day is a
     * day on that clock), so a UTC DTSTART adds its days in UTC; the end is
     * then converted to $timezone, where the midnight rule applies. A DATE
     * has no time and no zone: its days are counted on the calendar (in UTC,
     * where every day has a midnight), not as local times. In a zone whose
     * clocks go forward at midnight (Africa/Cairo) the day after has no
     * 00:00, and an end worked out there would close a day too many.
     *
     * @param string $source DTSTART as written: date, or date and time
     * @param string $zone   the zone $source is in (icsDateTime()'s 'zone')
     */
    private static function icsDurationEnd(string $source, string $zone, string $duration, string $timezone): ?string
    {
        if (preg_match('/^\+?P(?=\d|T\d)(?:(\d{1,5})W)?(?:(\d{1,6})D)?(?:T(?=\d)(?:(\d{1,6})H)?(?:(\d{1,7})M)?(?:(\d{1,8})S)?)?$/i', trim($duration), $m) !== 1) {
            return null;
        }
        $days = (int) ($m[1] ?? 0) * 7 + (int) ($m[2] ?? 0);
        $seconds = (int) ($m[3] ?? 0) * 3600 + (int) ($m[4] ?? 0) * 60 + (int) ($m[5] ?? 0);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $source) === 1) {
            $zone = 'UTC';
            $timezone = 'UTC';
        }
        try {
            $start = new \DateTimeImmutable($source, new \DateTimeZone($zone));
            // Days are calendar days, the time part is elapsed time: modify()
            // would add it on the wall clock, an hour off across a DST change.
            $end = $start->modify("+{$days} days")->add(new \DateInterval("PT{$seconds}S"))
                ->setTimezone(new \DateTimeZone($timezone));
        } catch (\Throwable $e) {
            return null;
        }
        if ($end <= $start) {
            return null;
        }
        return ($end->format('H:i:s') === '00:00:00' ? $end->modify('-1 day') : $end)->format('Y-m-d');
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /** Y-m-d plus $days, in UTC (no DST: a day is a day). */
    public static function shift(string $ymd, int $days): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($date === false) {
            return $ymd;
        }
        return $days === 0 ? $date->format('Y-m-d') : $date->modify(($days > 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    private static function weekday(string $ymd): int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        return $date === false ? -1 : (int) $date->format('w');
    }

    /** Days between two Y-m-d dates (0 for the same day); -1 when either is not a date. */
    public static function spanDays(string $start, string $end): int
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $start, new \DateTimeZone('UTC'));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $end, new \DateTimeZone('UTC'));
        if ($from === false || $to === false) {
            return -1;
        }
        return (int) $from->diff($to)->days;
    }

    /**
     * A yearly closure repeats its month-day span every year. A span that
     * crosses New Year (12-24 → 01-06) wraps. The constructor keeps only
     * spans shorter than a year recurring, so $ymd is closed only when its
     * month-day falls inside the span: no span closes every day.
     * @param array<int, true> $excludedYears
     */
    private static function recurringCovers(string $start, string $end, string $ymd, string $monthDay, array $excludedYears): bool
    {
        $from = substr($start, 5);
        $to = substr($end, 5);
        $year = (int) substr($ymd, 0, 4);
        if ($to < $from) {
            // January belongs to the occurrence that started the previous year.
            if ($monthDay <= $to) {
                return !isset($excludedYears[$year - 1]);
            }
            return $monthDay >= $from && !isset($excludedYears[$year]);
        }
        return $monthDay >= $from && $monthDay <= $to && !isset($excludedYears[$year]);
    }

    /**
     * True for a rule that repeats the same month-day span every year with
     * no end: FREQ=YEARLY, INTERVAL 1 (or absent), no COUNT/UNTIL, no
     * positional or weekday part. BYMONTH/BYMONTHDAY are accepted only as the
     * restatement of DTSTART ($start, Y-m-d) that calendar apps write: any
     * other value names a different day than the one the row would close.
     */
    private static function isPlainYearlyRule(string $rule, string $start): bool
    {
        $parts = [];
        foreach (explode(';', strtoupper(trim($rule))) as $part) {
            if ($part === '') {
                continue;
            }
            [$key, $val] = array_pad(explode('=', $part, 2), 2, '');
            $parts[$key] = $val;
        }
        if (($parts['FREQ'] ?? '') !== 'YEARLY') {
            return false;
        }
        if (isset($parts['INTERVAL']) && $parts['INTERVAL'] !== '1') {
            return false;
        }
        foreach (['COUNT', 'UNTIL', 'BYDAY', 'BYSETPOS', 'BYWEEKNO', 'BYYEARDAY', 'BYHOUR', 'BYMINUTE', 'BYSECOND'] as $bounded) {
            if (isset($parts[$bounded])) {
                return false;
            }
        }
        // Several months or month-days would be several closures, not one.
        foreach (['BYMONTH', 'BYMONTHDAY'] as $list) {
            if (isset($parts[$list]) && str_contains($parts[$list], ',')) {
                return false;
            }
        }
        if (isset($parts['BYMONTH']) && (!ctype_digit($parts['BYMONTH']) || (int) $parts['BYMONTH'] !== (int) substr($start, 5, 2))) {
            return false;
        }
        if (isset($parts['BYMONTHDAY']) && (!ctype_digit($parts['BYMONTHDAY']) || (int) $parts['BYMONTHDAY'] !== (int) substr($start, 8, 2))) {
            return false;
        }
        return true;
    }

    /**
     * The day of an iCalendar DATE or DATE-TIME, whether that local time is
     * midnight, and the local date and time as one key (the date alone for a
     * DATE) that matches an EXDATE to its DTSTART. A DATE and a floating
     * DATE-TIME are taken as written; a UTC DATE-TIME (trailing Z) or one with
     * a valid TZID is converted to $timezone first, so 20260410T230000Z in
     * Europe/Rome is 2026-04-11. An unknown TZID is read as floating. Anything
     * after the date or time makes the value invalid.
     *
     * 'source' and 'zone' are the value as written and the zone it is in
     * ($timezone for a DATE, a floating time or an unknown TZID), for
     * arithmetic that must run on DTSTART's own clock.
     *
     * @return array{date: string, midnight: bool, key: string, source: string, zone: string}|null
     */
    private static function icsDateTime(string $value, string $timezone, ?string $tzid = null): ?array
    {
        $value = trim($value);
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})?(Z?))?$/i', $value, $m) !== 1) {
            return null;
        }
        $date = "{$m[1]}-{$m[2]}-{$m[3]}";
        if (!DateHelper::isISODateFormat($date)) {
            return null;
        }
        if (($m[4] ?? '') === '') {
            return ['date' => $date, 'midnight' => true, 'key' => $date, 'source' => $date, 'zone' => $timezone];
        }
        $time = sprintf('%s:%s:%s', $m[4], $m[5], ($m[6] ?? '') !== '' ? $m[6] : '00');
        $source = null;
        if (($m[7] ?? '') !== '') {
            $source = 'UTC';
        } elseif ($tzid !== null && $tzid !== '') {
            $source = $tzid;
        }
        if ($source !== null) {
            try {
                $local = (new \DateTimeImmutable($date . 'T' . $time, new \DateTimeZone($source)))
                    ->setTimezone(new \DateTimeZone($timezone));
                return ['date' => $local->format('Y-m-d'), 'midnight' => $local->format('H:i:s') === '00:00:00', 'key' => $local->format('Y-m-d\TH:i:s'),
                    'source' => $date . 'T' . $time, 'zone' => $source];
            } catch (\Throwable $e) {
                // An unknown TZID: the time as written.
            }
        }
        return ['date' => $date, 'midnight' => $time === '00:00:00', 'key' => $date . 'T' . $time, 'source' => $date . 'T' . $time, 'zone' => $timezone];
    }

    /** app.timezone, with the same fallback as DateHelper::today(). */
    private static function appTimezone(): string
    {
        try {
            $tz = (string) ConfigStore::get('app.timezone', 'Europe/Rome');
            new \DateTimeZone($tz);
            return $tz;
        } catch (\Throwable $e) {
            return 'Europe/Rome';
        }
    }

    /**
     * @return list<int>
     */
    public static function parseWeekdays(?string $raw): array
    {
        $days = [];
        foreach (explode(',', (string) $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part <= 6) {
                $days[(int) $part] = (int) $part;
            }
        }
        ksort($days);
        return array_values($days);
    }

    /**
     * Thrown like loadClosures(), never read as "no weekly closure": the
     * calendar would be cached without it and a due date stored on a closed
     * weekday.
     *
     * @return list<int>
     */
    private static function loadClosedWeekdays(\mysqli $db): array
    {
        try {
            return self::parseWeekdays((new SettingsRepository($db))->get('loans', 'closed_weekdays', ''));
        } catch (\Throwable $e) {
            SecureLogger::warning('LibraryCalendar: closed weekdays not readable: ' . $e->getMessage());
            throw new \RuntimeException('LibraryCalendar: closed weekdays not readable', 0, $e);
        }
    }

    /**
     * Before the 0.9.0 migration ran the table does not exist: no closures.
     * Any other failure is thrown, never read as "no closures": an empty
     * calendar would let the loan write that asked for it store a due date
     * on a closed day. forDb() caches nothing for a failed load.
     *
     * @return list<array<string, mixed>>
     */
    private static function loadClosures(\mysqli $db, bool $rulesFromSelection = false): array
    {
        try {
            $exists = $db->query("SHOW TABLES LIKE 'calendario_chiusure'");
            if ($exists === false) {
                throw new \RuntimeException('table lookup failed');
            }
            if ($exists->num_rows === 0) {
                return [];
            }
            // A closure switched off (attiva = 0) stays stored but closes
            // nothing. Before the holiday-presets section of the migration
            // the column is missing and every row counts, as before.
            $hasActive = $db->query("SHOW COLUMNS FROM calendario_chiusure LIKE 'attiva'");
            $filter = ($hasActive instanceof \mysqli_result && $hasActive->num_rows > 0) ? ' WHERE attiva = 1' : '';
            // Once a selection exists it alone defines preset holidays. Old
            // materialised rows cannot reintroduce unticked holidays, and a
            // missing future row cannot make a selected holiday an open day.
            if ($rulesFromSelection) {
                $filter .= ($filter === '' ? ' WHERE ' : ' AND ') . 'regola_festivita IS NULL';
            }
            $exceptions = self::hasAnnualExceptionsColumn($db) ? ', eccezioni_annuali' : '';
            $result = $db->query('SELECT data_inizio, data_fine, ricorrente_annuale, sede_id' . $exceptions . ' FROM calendario_chiusure' . $filter);
            if ($result === false) {
                throw new \RuntimeException('closures query failed');
            }
            return $result->fetch_all(MYSQLI_ASSOC);
        } catch (\Throwable $e) {
            SecureLogger::warning('LibraryCalendar: closures not readable: ' . $e->getMessage());
            throw new \RuntimeException('LibraryCalendar: closures not readable', 0, $e);
        }
    }

    /** @var \WeakMap<\mysqli, true>|null connections where calendario_chiusure.eccezioni_annuali exists */
    private static ?\WeakMap $annualExceptionsColumn = null;

    /**
     * Whether calendario_chiusure.eccezioni_annuali exists
     * (migrate_0.9.7-beta.2.sql). Only a column found is remembered per
     * connection: a migration that adds it later in the same request is seen
     * on the next call. A failed lookup throws, it is never read as "no
     * column".
     */
    public static function hasAnnualExceptionsColumn(\mysqli $db): bool
    {
        self::$annualExceptionsColumn ??= new \WeakMap();
        if (isset(self::$annualExceptionsColumn[$db])) {
            return true;
        }
        $result = $db->query("SHOW COLUMNS FROM calendario_chiusure WHERE Field = 'eccezioni_annuali'");
        if (!$result instanceof \mysqli_result) {
            throw new \RuntimeException('Calendar annual exceptions column lookup failed');
        }
        if ($result->num_rows > 0) {
            self::$annualExceptionsColumn[$db] = true;
            return true;
        }
        return false;
    }

    /**
     * The branch (copie.sede_id) of a copy, null when the copy has none or
     * does not exist. A lookup that fails is thrown, not read as "no branch":
     * the branch's closures would be skipped. One query per copy and
     * connection: the answer is kept on the forDb() calendar, which reset()
     * discards with it.
     */
    public static function branchOfCopy(\mysqli $db, ?int $copiaId): ?int
    {
        if ($copiaId === null || $copiaId <= 0) {
            return null;
        }
        $calendar = self::forDb($db);
        if (array_key_exists($copiaId, $calendar->copyBranches)) {
            return $calendar->copyBranches[$copiaId];
        }
        return $calendar->copyBranches[$copiaId] = self::queryBranchOfCopy($db, $copiaId);
    }

    /**
     * Read the branches of many copies in one query (a page of a loan list),
     * so the per-loan calendar reads that follow hit the cache. Nothing to
     * read when the calendar has no rules: no date then depends on a branch.
     * @param list<int> $copiaIds
     */
    public static function primeCopyBranches(\mysqli $db, array $copiaIds): void
    {
        $calendar = self::forDb($db);
        if (!$calendar->hasRules()) {
            return;
        }
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $copiaIds),
            static fn (int $id): bool => $id > 0 && !array_key_exists($id, $calendar->copyBranches)
        )));
        if ($ids === []) {
            return;
        }
        try {
            $result = $db->query('SELECT id, sede_id FROM copie WHERE id IN (' . implode(',', $ids) . ')');
            if (!$result instanceof \mysqli_result) {
                throw new \RuntimeException('copy branches query failed');
            }
            $found = [];
            while (($row = $result->fetch_row()) !== null) {
                $found[(int) $row[0]] = $row[1] === null ? null : (int) $row[1];
            }
            $result->free();
        } catch (\Throwable $e) {
            SecureLogger::warning('LibraryCalendar: copy branches not readable: ' . $e->getMessage());
            throw new \RuntimeException('LibraryCalendar: copy branches not readable', 0, $e);
        }
        // A missing copy has no branch, as branchOfCopy() answers for it.
        foreach ($ids as $id) {
            $calendar->copyBranches[$id] = $found[$id] ?? null;
        }
    }

    private static function queryBranchOfCopy(\mysqli $db, int $copiaId): ?int
    {
        try {
            $stmt = $db->prepare('SELECT sede_id FROM copie WHERE id = ?');
            if ($stmt === false) {
                throw new \RuntimeException('copy branch query not prepared');
            }
            $stmt->bind_param('i', $copiaId);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result === false) {
                throw new \RuntimeException('copy branch query failed');
            }
            $row = $result->fetch_row();
            $stmt->close();
            return ($row === null || $row[0] === null) ? null : (int) $row[0];
        } catch (\Throwable $e) {
            SecureLogger::warning('LibraryCalendar: copy branch not readable: ' . $e->getMessage());
            throw new \RuntimeException('LibraryCalendar: copy branch not readable', 0, $e);
        }
    }
}
