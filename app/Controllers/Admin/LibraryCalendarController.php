<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Models\SettingsRepository;
use App\Support\DateHelper;
use App\Support\Holidays\CustomHolidays;
use App\Support\Holidays\HolidayCalculator;
use App\Support\Holidays\HolidayPresets;
use App\Support\LibraryCalendar;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Admin page /admin/calendar: the days the library is closed.
 *
 * Weekly closed days (loans.closed_weekdays), closure intervals with yearly
 * recurrence and optional branch, the national holiday presets (a country,
 * optionally a region, and the holidays the library ticks), the yearly
 * closures switched on and off, the library's own holidays (any calendar,
 * optionally for one branch), ICS import and a monthly preview. AdminAuthMiddleware also admits staff; like
 * the settings pages, every action is reserved to Permissions::mayConfigure().
 */
class LibraryCalendarController
{
    private const MAX_ICS_BYTES = 1048576;

    /** @var list<int> rows the last store() / storeCustom() / importIcs() call on this instance inserted */
    private array $createdIds = [];

    /**
     * Ids of the rows the last successful store(), storeCustom() or
     * importIcs() on this instance inserted (empty when it inserted nothing).
     * The redirect carries no id, so a caller that runs the action in-process
     * (the Mobile API) reads them here instead of guessing them by comparing
     * the table before and after, which would also catch a row another
     * operator added at the same moment.
     *
     * @return list<int>
     */
    public function createdIds(): array
    {
        return $this->createdIds;
    }

    /** The row the last successful store() or storeCustom() inserted, null when none. */
    public function createdId(): ?int
    {
        return $this->createdIds[0] ?? null;
    }

    public function index(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        $query = $request->getQueryParams();
        [
            'today' => $today, 'month' => $month, 'branches' => $branches, 'previewSede' => $previewSede,
            'calendar' => $calendar, 'closedWeekdays' => $closedWeekdays, 'closures' => $closures,
            'yearlyClosures' => $yearlyClosures, 'monthStart' => $monthStart, 'monthEnd' => $monthEnd,
            'monthClosed' => $monthClosed, 'prevMonth' => $prevMonth, 'nextMonth' => $nextMonth,
            'currentYear' => $currentYear, 'holidays' => $holidays, 'customHolidays' => $customHolidays,
            'customSchema' => $customSchema,
        ] = self::viewData($db, $query);

        $editId = isset($query['edit']) && is_numeric($query['edit']) ? (int) $query['edit'] : 0;
        $editing = null;
        foreach ($closures as $row) {
            // A preset row changes with the selection, never by hand.
            if ((int) $row['id'] === $editId && ($row['regola_festivita'] ?? null) === null) {
                $editing = $row;
            }
        }
        $customEditId = isset($query['custom_edit']) && is_numeric($query['custom_edit']) ? (int) $query['custom_edit'] : 0;
        $customEditing = $customEditId > 0 ? CustomHolidays::find($db, $customEditId) : null;
        $customDraft = $_SESSION['custom_holiday_draft'] ?? null;
        unset($_SESSION['custom_holiday_draft']);
        if (is_array($customDraft) && (int) ($customDraft['id'] ?? 0) === ($customEditing !== null ? $customEditId : 0)) {
            $customEditing = $customDraft;
        }

        ob_start();
        require __DIR__ . '/../../Views/admin/calendar.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * What the calendar page shows, for the page and for the Mobile API: the
     * month asked for (`month` = YYYY-MM, this month otherwise) with its closed
     * days for the branch in `sede` (every branch otherwise), the weekly closed
     * days, every closure row, the yearly ones added by hand, the holiday
     * preset card (`holiday_country`, `holiday_region`, `holiday_year`), the
     * library's own holidays and the branches.
     *
     * @param array<mixed> $query
     * @return array{today: string, month: string, branches: array<int, string>, previewSede: ?int, calendar: LibraryCalendar,
     *               closedWeekdays: list<int>, closures: list<array<string, mixed>>, yearlyClosures: list<array<string, mixed>>,
     *               monthStart: string, monthEnd: string, monthClosed: array<string, int>, prevMonth: string, nextMonth: string,
     *               currentYear: int, holidays: array<string, mixed>, customHolidays: list<array<string, mixed>>, customSchema: bool}
     */
    public static function viewData(\mysqli $db, array $query): array
    {
        $self = new self();
        $today = DateHelper::today();
        $month = is_string($query['month'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $query['month']) === 1
            ? $query['month']
            : substr($today, 0, 7);
        $branches = $self->branches($db);
        $previewSede = isset($query['sede']) && is_numeric($query['sede']) && isset($branches[(int) $query['sede']]) ? (int) $query['sede'] : null;

        $calendar = LibraryCalendar::fromDatabase($db, configuration: true);
        $closures = $self->closures($db);
        $yearlyClosures = array_values(array_filter(
            $closures,
            static fn (array $row): bool => (int) $row['ricorrente_annuale'] === 1 && ($row['regola_festivita'] ?? null) === null
        ));

        $monthStart = $month . '-01';
        $monthEnd = (new \DateTimeImmutable($monthStart, new \DateTimeZone('UTC')))->modify('last day of this month')->format('Y-m-d');
        $currentYear = (int) substr($today, 0, 4);

        return [
            'today' => $today,
            'month' => $month,
            'branches' => $branches,
            'previewSede' => $previewSede,
            'calendar' => $calendar,
            'closedWeekdays' => $calendar->closedWeekdays(),
            'closures' => $closures,
            'yearlyClosures' => $yearlyClosures,
            'monthStart' => $monthStart,
            'monthEnd' => $monthEnd,
            'monthClosed' => array_flip($calendar->closedDatesBetween($monthStart, $monthEnd, $previewSede)),
            'prevMonth' => (new \DateTimeImmutable($monthStart, new \DateTimeZone('UTC')))->modify('-1 month')->format('Y-m'),
            'nextMonth' => (new \DateTimeImmutable($monthStart, new \DateTimeZone('UTC')))->modify('+1 month')->format('Y-m'),
            'currentYear' => $currentYear,
            'holidays' => $self->holidayPreview($db, $query, $currentYear),
            'customHolidays' => CustomHolidays::all($db),
            'customSchema' => CustomHolidays::schemaReady($db),
        ];
    }

    public function saveWeekdays(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        // No field (every box unticked) reopens the whole week; anything that
        // is not a list of weekdays 0-6 is refused whole, never half-saved.
        $raw = $data['closed_weekdays'] ?? [];
        if (!is_array($raw)) {
            $_SESSION['error_message'] = __('Giorno della settimana non valido.');
            return $this->back($response);
        }
        $days = [];
        foreach ($raw as $value) {
            if (!is_scalar($value) || !ctype_digit((string) $value) || (int) $value > 6) {
                $_SESSION['error_message'] = __('Giorno della settimana non valido.');
                return $this->back($response);
            }
            $days[(int) $value] = (int) $value;
        }
        if (count($days) === 7) {
            $_SESSION['error_message'] = __('Almeno un giorno della settimana deve restare aperto.');
            return $this->back($response);
        }
        ksort($days);
        $error = $this->commitChange($db, function () use ($db, $days): ?string {
            (new SettingsRepository($db))->set('loans', 'closed_weekdays', implode(',', $days));
            // The yearly closures may leave open only days that fall on the
            // newly closed weekdays.
            return $this->yearCoverageError($db, ['start' => '', 'end' => '', 'description' => '', 'yearly' => true, 'sede' => null], array_values($days)) !== null
                ? __('Con questi giorni di chiusura settimanale e le chiusure annuali la biblioteca resterebbe chiusa tutto l\'anno: almeno un giorno deve restare aperto.')
                : null;
        });
        $_SESSION[$error === null ? 'success_message' : 'error_message'] = $error ?? __('Giorni di chiusura settimanale salvati.');
        return $this->back($response);
    }

    public function store(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        $row = $this->validatedClosure($db, (array) $request->getParsedBody());
        if (is_string($row)) {
            $_SESSION['error_message'] = $row;
            return $this->back($response);
        }
        $insertedId = null;
        $error = $this->commitChange($db, function () use ($db, $row, &$insertedId): ?string {
            $insertedId = $this->insertClosure($db, $row);
            return $this->yearCoverageError($db, $row);
        });
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $this->back($response);
        }
        $this->createdIds = $insertedId !== null ? [$insertedId] : [];
        $_SESSION['success_message'] = __('Chiusura aggiunta.');
        return $this->back($response, substr($row['start'], 0, 7));
    }

    public function update(Request $request, Response $response, \mysqli $db, int $id): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        if (!$this->closureExists($db, $id)) {
            $_SESSION['error_message'] = __('Chiusura non trovata.');
            return $this->back($response);
        }
        if ($this->isPresetRow($db, $id)) {
            $_SESSION['error_message'] = __('Le festività si modificano dalla selezione delle festività nazionali.');
            return $this->back($response);
        }
        $row = $this->validatedClosure($db, (array) $request->getParsedBody());
        if (is_string($row)) {
            $_SESSION['error_message'] = $row;
            return $this->back($response, null, $id);
        }
        // The days this edit removes had moved due dates forward. The same
        // choice as on delete: undo_extensions=1 brings them back, otherwise
        // the readers keep them (commitChange()).
        $undoExtensions = (((array) $request->getParsedBody())['undo_extensions'] ?? null) === '1';
        $error = $this->commitChange($db, function () use ($db, $row, $id): ?string {
            // Again under the lock: a closure another operator deleted since
            // the check above would make the UPDATE touch no row and still
            // report "updated".
            if (!$this->closureExists($db, $id)) {
                return __('Chiusura non trovata.');
            }
            $sede = $row['sede'];
            $yearly = $row['yearly'] ? 1 : 0;
            if (LibraryCalendar::hasAnnualExceptionsColumn($db)) {
                // Keep imported exceptions while edits keep the same annual span.
                $stmt = $db->prepare(
                    "UPDATE calendario_chiusure SET eccezioni_annuali = CASE
                         WHEN ricorrente_annuale = 1 AND ? = 1
                          AND DATE_FORMAT(data_inizio, '%m-%d') = DATE_FORMAT(?, '%m-%d')
                          AND DATE_FORMAT(data_fine, '%m-%d') = DATE_FORMAT(?, '%m-%d')
                         THEN eccezioni_annuali ELSE NULL END,
                         data_inizio = ?, data_fine = ?, descrizione = ?, ricorrente_annuale = ?, sede_id = ? WHERE id = ?"
                );
                $stmt->bind_param('isssssiii', $yearly, $row['start'], $row['end'], $row['start'], $row['end'], $row['description'], $yearly, $sede, $id);
            } else {
                $stmt = $db->prepare('UPDATE calendario_chiusure SET data_inizio = ?, data_fine = ?, descrizione = ?, ricorrente_annuale = ?, sede_id = ? WHERE id = ?');
                $stmt->bind_param('sssiii', $row['start'], $row['end'], $row['description'], $yearly, $sede, $id);
            }
            $stmt->execute();
            $stmt->close();
            return $this->yearCoverageError($db, $row);
        }, undoExtensions: $undoExtensions, editedClosure: ['id' => $id] + $row);
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $this->back($response, null, $id);
        }
        $_SESSION['success_message'] = __('Chiusura aggiornata.');
        return $this->back($response, substr($row['start'], 0, 7));
    }

    public function delete(Request $request, Response $response, \mysqli $db, int $id): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        if ($this->isPresetRow($db, $id)) {
            $_SESSION['error_message'] = __('Le festività si modificano dalla selezione delle festività nazionali.');
            return $this->back($response);
        }
        $data = (array) $request->getParsedBody();
        $undoExtensions = ($data['undo_extensions'] ?? null) === '1';
        $deleted = false;
        $error = $this->commitChange($db, static function () use ($db, $id, &$deleted): ?string {
            $stmt = $db->prepare('DELETE FROM calendario_chiusure WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $deleted = $stmt->affected_rows > 0;
            $stmt->close();
            return $deleted ? null : __('Chiusura non trovata.');
        }, removedClosureId: $id, undoExtensions: $undoExtensions);
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $this->back($response);
        }
        $_SESSION[$deleted ? 'success_message' : 'error_message'] = $deleted ? __('Chiusura eliminata.') : __('Chiusura non trovata.');
        return $this->back($response);
    }

    /** Add a holiday of the library's own (Settings → Calendar → custom holidays). */
    public function storeCustom(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        return $this->saveCustom($request, $response, $db, null);
    }

    public function updateCustom(Request $request, Response $response, \mysqli $db, int $id): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        if (CustomHolidays::find($db, $id) === null) {
            $_SESSION['error_message'] = __('Festività non trovata.');
            return $this->backToCustom($response);
        }
        return $this->saveCustom($request, $response, $db, $id);
    }

    public function deleteCustom(Request $request, Response $response, \mysqli $db, int $id): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        // Under the calendar lock and in one transaction with the due-date
        // and pickup moves, as every other calendar write (commitChange()).
        $deleted = false;
        $error = $this->commitChange($db, static function () use ($db, $id, &$deleted): ?string {
            $deleted = CustomHolidays::schemaReady($db) && CustomHolidays::delete($db, $id);
            return null;
        });
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $this->backToCustom($response);
        }
        $_SESSION[$deleted ? 'success_message' : 'error_message'] = $deleted ? __('Festività eliminata.') : __('Festività non trovata.');
        return $this->backToCustom($response);
    }

    /** Switch a custom holiday on or off without deleting it. */
    public function toggleCustom(Request $request, Response $response, \mysqli $db, int $id): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        // Read and flipped under the calendar lock: two requests that both
        // read "off" before either held it would both write "on".
        $active = null;
        $error = $this->commitChange($db, function () use ($db, $id, &$active): ?string {
            $row = CustomHolidays::find($db, $id);
            if ($row === null) {
                return __('Festività non trovata.');
            }
            $active = (int) $row['attiva'] !== 1;
            CustomHolidays::setActive($db, $id, $active);
            return $active ? $this->yearCoverageError($db, ['start' => '', 'end' => '', 'description' => '', 'yearly' => true, 'sede' => $row['sede_id'] !== null ? (int) $row['sede_id'] : null]) : null;
        });
        if ($error !== null || $active === null) {
            $_SESSION['error_message'] = $error ?? __('Festività non trovata.');
            return $this->backToCustom($response);
        }
        $_SESSION['success_message'] = $active ? __('Festività riattivata.') : __('Festività sospesa.');
        return $this->backToCustom($response);
    }

    private function saveCustom(Request $request, Response $response, \mysqli $db, ?int $id): Response
    {
        if (!CustomHolidays::schemaReady($db)) {
            $_SESSION['error_message'] = __('Le tabelle del calendario non sono ancora state create: completa l\'aggiornamento del database.');
            return $this->backToCustom($response);
        }
        $data = (array) $request->getParsedBody();
        $row = CustomHolidays::validate($data, array_keys($this->branches($db)));
        if (is_string($row)) {
            $_SESSION['error_message'] = $row;
            // The form comes back with what was typed, not empty or with the stored values.
            $_SESSION['custom_holiday_draft'] = CustomHolidays::draft($data, $id ?? 0);
            return $this->backToCustom($response, $id);
        }
        $savedId = 0;
        $error = $this->commitChange($db, function () use ($db, $row, $id, &$savedId): ?string {
            // An edit of a holiday deleted while this request waited for the
            // lock says so, instead of "updated" for a row that is gone.
            if ($id !== null && CustomHolidays::find($db, $id) === null) {
                return __('Festività non trovata.');
            }
            $savedId = CustomHolidays::save($db, $row, $id);
            return $row['attiva'] === 1
                ? $this->yearCoverageError($db, ['start' => '', 'end' => '', 'description' => '', 'yearly' => true, 'sede' => $row['sede_id']])
                : null;
        });
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            $_SESSION['custom_holiday_draft'] = CustomHolidays::draft($data, $id ?? 0);
            return $this->backToCustom($response, $id);
        }
        if ($id === null) {
            $this->createdIds = [$savedId];
        }
        $_SESSION['success_message'] = $id === null ? __('Festività aggiunta.') : __('Festività aggiornata.');
        return $this->backToCustom($response);
    }

    private function backToCustom(Response $response, ?int $editId = null): Response
    {
        $target = url('/admin/calendar') . ($editId !== null ? '?custom_edit=' . $editId : '') . '#calendar-custom';
        return $response->withHeader('Location', $target)->withStatus(302);
    }

    /**
     * Apply the holidays ticked for a country (and region): the selection is
     * saved, rows of unticked holidays are removed, missing ones added.
     * Closures added by hand or from an ICS file are not touched.
     */
    public function importPreset(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        $country = is_string($data['country'] ?? null) ? strtoupper(trim($data['country'])) : '';
        if (HolidayCalculator::country($country) === null) {
            $_SESSION['error_message'] = __('Paese non valido.');
            return $this->back($response);
        }
        $region = HolidayCalculator::normaliseRegion($country, is_string($data['region'] ?? null) ? trim($data['region']) : '');
        if (!HolidayPresets::schemaReady($db)) {
            $_SESSION['error_message'] = __("Esegui prima l'aggiornamento del database: manca la colonna delle festività.");
            return $this->backToPreset($response, $country, $region);
        }
        $ids = [];
        foreach (is_array($data['rules'] ?? null) ? $data['rules'] : [] as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }
        $counts = ['added' => 0, 'removed' => 0, 'adopted' => 0];
        $error = $this->commitChange($db, function () use ($db, $country, $region, $ids, &$counts): ?string {
            $counts = HolidayPresets::apply($db, $country, $region, $ids);
            // Like the form: the holidays must not close the last open day
            // the stored yearly closures and weekly closed days left.
            return $counts['added'] + $counts['adopted'] > 0
                ? $this->yearCoverageError($db, ['start' => '', 'end' => '', 'description' => '', 'yearly' => true, 'sede' => null])
                : null;
        });
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $this->backToPreset($response, $country, $region);
        }
        $_SESSION['success_message'] = $counts['adopted'] > 0
            ? __('Festività applicate: %1$d aggiunte, %2$d rimosse, %3$d già presenti riconosciute.', $counts['added'], $counts['removed'], $counts['adopted'])
            : __('Festività applicate: %1$d aggiunte, %2$d rimosse.', $counts['added'], $counts['removed']);
        return $this->backToPreset($response, $country, $region);
    }

    /**
     * Switch the yearly closures added by hand (or from a file) on and off
     * without deleting them: a switched-off closure closes no day.
     */
    public function saveYearly(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        if (!HolidayPresets::schemaReady($db)) {
            $_SESSION['error_message'] = __("Esegui prima l'aggiornamento del database: manca la colonna delle festività.");
            return $this->back($response);
        }
        $data = (array) $request->getParsedBody();
        $ids = static function (mixed $raw): array {
            $out = [];
            foreach (is_array($raw) ? $raw : [] as $value) {
                if (is_scalar($value) && ctype_digit((string) $value)) {
                    $out[(int) $value] = (int) $value;
                }
            }
            return $out;
        };
        $listed = $ids($data['listed'] ?? []);
        $active = $ids($data['active'] ?? []);
        $changed = 0;
        $error = $this->commitChange($db, function () use ($db, $listed, $active, &$changed): ?string {
            $switchedOn = 0;
            $stmt = $db->prepare('UPDATE calendario_chiusure SET attiva = ? WHERE id = ? AND ricorrente_annuale = 1 AND regola_festivita IS NULL AND attiva <> ?');
            foreach ($listed as $id) {
                $flag = isset($active[$id]) ? 1 : 0;
                $stmt->bind_param('iii', $flag, $id, $flag);
                $stmt->execute();
                $rows = max(0, $stmt->affected_rows);
                $changed += $rows;
                $switchedOn += $flag * $rows;
            }
            $stmt->close();
            // A closure switched back on must not close the last open day.
            return $switchedOn > 0
                ? $this->yearCoverageError($db, ['start' => '', 'end' => '', 'description' => '', 'yearly' => true, 'sede' => null])
                : null;
        });
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $response->withHeader('Location', url('/admin/calendar') . '#calendar-yearly')->withStatus(302);
        }
        $_SESSION['success_message'] = __('Chiusure annuali salvate: %d modificate.', $changed);
        $target = url('/admin/calendar') . '#calendar-yearly';
        return $response->withHeader('Location', $target)->withStatus(302);
    }

    public function importIcs(Request $request, Response $response, \mysqli $db): Response
    {
        if ($guard = $this->guard($response, $db)) {
            return $guard;
        }
        $files = $request->getUploadedFiles();
        $file = $files['ics_file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            $_SESSION['error_message'] = __('Seleziona un file ICS da importare.');
            return $this->back($response);
        }
        if (($file->getSize() ?? 0) > self::MAX_ICS_BYTES) {
            $_SESSION['error_message'] = __('Il file ICS supera la dimensione massima di 1 MB.');
            return $this->back($response);
        }
        try {
            $ics = (string) $file->getStream()->getContents();
            // ICS is UTF-8 by the standard, but exports in Windows-1252 /
            // ISO-8859-1 exist: their accented SUMMARY bytes would fail the
            // utf8mb4 INSERT halfway through the import.
            // Unfold first (RFC 5545 3.1): a folded line may split one UTF-8
            // character in two, which the encoding check would take for
            // Windows-1252.
            $ics = (string) preg_replace("/\r?\n[ \t]/", '', $ics);
            if (!mb_check_encoding($ics, 'UTF-8')) {
                $ics = (string) mb_convert_encoding($ics, 'UTF-8', 'Windows-1252');
            }
        } catch (\Throwable $e) {
            SecureLogger::warning('Calendar ICS import: unreadable upload: ' . $e->getMessage());
            $ics = '';
        }
        if (!str_contains(strtoupper($ics), 'BEGIN:VCALENDAR')) {
            $_SESSION['error_message'] = __('Il file non è un calendario ICS valido.');
            return $this->back($response);
        }
        $data = (array) $request->getParsedBody();
        $sede = $this->branchFromInput($db, $data['sede_id'] ?? null);
        if ($sede === false) {
            $_SESSION['error_message'] = __('Sede non trovata.');
            return $this->back($response);
        }
        $added = 0;
        $skipped = 0;
        $rejected = 0;
        $coverageRejected = 0;
        $addedIds = [];
        $events = LibraryCalendar::parseIcs($ics);
        $hasExceptionsColumn = LibraryCalendar::hasAnnualExceptionsColumn($db);
        if (!$hasExceptionsColumn && array_filter($events, static fn (array $event): bool => !empty($event['excludedYears'])) !== []) {
            $_SESSION['error_message'] = __('Esegui prima l\'aggiornamento del database.');
            return $this->back($response);
        }
        $error = $this->commitChange($db, function () use ($db, $events, $sede, $hasExceptionsColumn, &$added, &$addedIds, &$skipped, &$rejected, &$coverageRejected): ?string {
            // The whole-year guard's state, carried from event to event: the
            // yearly rows are read once and each check only looks again at
            // the years whose first open day the new event closes.
            $coverage = null;
            foreach ($events as $event) {
                // The same limits as the form: a yearly event longer than a
                // year would otherwise be stored as a closure of every day.
                if ($this->spanError($event['start'], $event['end'], $event['yearly']) !== null) {
                    $rejected++;
                    continue;
                }
                $row = [
                    'start' => $event['start'],
                    'end' => $event['end'],
                    'description' => $event['description'] !== '' ? $event['description'] : __('Chiusura'),
                    'yearly' => $event['yearly'],
                    'sede' => $sede,
                ];
                $exceptions = empty($event['excludedYears']) ? null : json_encode($event['excludedYears'], JSON_THROW_ON_ERROR);
                if ($this->alreadyClosed($db, $row, $hasExceptionsColumn, $exceptions)) {
                    $skipped++;
                    continue;
                }
                $newId = $this->insertClosure($db, $row, $exceptions);
                // Like the form: yearly rows that together close every day
                // of the year are refused, the event is not kept.
                if ($this->yearCoverageError($db, $row, null, $coverage) !== null) {
                    $this->deleteClosure($db, $newId);
                    $coverageRejected++;
                    continue;
                }
                $added++;
                $addedIds[] = $newId;
            }
            return null;
        });
        if ($error !== null) {
            $_SESSION['error_message'] = $error;
            return $this->back($response);
        }
        $this->createdIds = $addedIds;
        $message = $rejected > 0
            ? __('File ICS importato: %1$d chiusure aggiunte, %2$d già presenti, %3$d scartate perché più lunghe del limite (un anno se annuali, dieci anni altrimenti).', $added, $skipped, $rejected)
            : __('File ICS importato: %1$d chiusure aggiunte, %2$d già presenti.', $added, $skipped);
        // A different cause, a different fix: the span is fine, the yearly
        // rows together would leave no open day.
        if ($coverageRejected > 0) {
            $message .= ' ' . __('%d scartate perché con le altre chiusure annuali lascerebbero la biblioteca chiusa tutto l\'anno.', $coverageRejected);
        }
        $_SESSION['success_message'] = $message;
        return $this->back($response);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────


    /**
     * Every write goes through here, under one named lock (two operators
     * importing at once cannot both pass alreadyClosed()) and one
     * transaction: the write, then the pending pickups whose deadline is now
     * a closed day move to the next open day. A write that returns an error
     * message, or any failure (the deadline move included), rolls the whole
     * change back, so the expiry sweep never reads a calendar whose pickup
     * deadlines were not moved. Null on success, otherwise the message.
     *
     * A closure removed ($removedClosureId) or edited in place
     * ($editedClosure: its id and the new values) is read here, under the
     * lock and before the write, to reconcile the due dates it had moved.
     *
     * @param callable(): ?string $write
     * @param array{id: int, start: string, end: string, description: string, yearly: bool, sede: ?int}|null $editedClosure
     */
    private function commitChange(\mysqli $db, callable $write, ?int $removedClosureId = null, bool $undoExtensions = false, ?array $editedClosure = null): ?string
    {
        $lockName = $this->lockName($db);
        try {
            $stmt = $db->prepare('SELECT GET_LOCK(?, 10)');
            $stmt->bind_param('s', $lockName);
            $stmt->execute();
            $acquired = (int) ($stmt->get_result()->fetch_row()[0] ?? 0) === 1;
            $stmt->close();
        } catch (\Throwable $e) {
            SecureLogger::error('Calendar: lock not available: ' . $e->getMessage());
            return __('Errore di salvataggio. Riprova più tardi.');
        }
        if (!$acquired) {
            return __('Un\'altra modifica del calendario è in corso: riprova tra poco.');
        }
        try {
            $db->begin_transaction();
            try {
                $previous = $removed = $removedCreatedAt = null;
                if ($removedClosureId !== null) {
                    $stmt = $db->prepare('SELECT * FROM calendario_chiusure WHERE id = ?');
                    $stmt->bind_param('i', $removedClosureId);
                    $stmt->execute();
                    $closure = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($closure !== null) {
                        $removedCreatedAt = (string) $closure['created_at'];
                        $removed = [
                            'data_inizio' => (string) $closure['data_inizio'],
                            'data_fine' => (string) $closure['data_fine'],
                            'ricorrente_annuale' => (int) $closure['ricorrente_annuale'],
                            'sede_id' => $closure['sede_id'] === null ? null : (int) $closure['sede_id'],
                            'eccezioni_annuali' => $closure['eccezioni_annuali'] ?? null,
                        ];
                        if ($undoExtensions) {
                            // A suspended closure can still have outstanding extensions.
                            $previous = LibraryCalendar::forDb($db)->withAdditionalClosure($removed);
                        }
                    }
                }
                $beforeEdit = $editedCreatedAt = null;
                if ($editedClosure !== null) {
                    // SELECT *: `attiva` is missing before the holiday-presets migration.
                    $stmt = $db->prepare('SELECT * FROM calendario_chiusure WHERE id = ?');
                    $stmt->bind_param('i', $editedClosure['id']);
                    $stmt->execute();
                    $stored = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    // Only an edit that changes which days an applied closure
                    // closes can free a day: a renamed or suspended one cannot.
                    if ($stored !== null && (int) ($stored['attiva'] ?? 1) === 1 && (
                        (string) $stored['data_inizio'] !== $editedClosure['start']
                        || (string) $stored['data_fine'] !== $editedClosure['end']
                        || ((int) $stored['ricorrente_annuale'] === 1) !== $editedClosure['yearly']
                        || ($stored['sede_id'] === null ? null : (int) $stored['sede_id']) !== $editedClosure['sede']
                    )) {
                        $editedCreatedAt = (string) $stored['created_at'];
                        // Read now, not from an instance cached before the lock.
                        LibraryCalendar::reset();
                        $beforeEdit = LibraryCalendar::forDb($db);
                    }
                }
                $error = $write();
                if ($error === null) {
                    // The due date and deadline moves read the new calendar.
                    LibraryCalendar::reset();
                    if ($beforeEdit !== null) {
                        LibraryCalendar::reconcileEditedClosure($db, $beforeEdit, $undoExtensions, $editedCreatedAt);
                    } elseif ($previous !== null) {
                        LibraryCalendar::reconcileRemovedClosure($db, $previous, undo: true, closureCreatedAt: $removedCreatedAt);
                    } elseif ($removed !== null) {
                        LibraryCalendar::reconcileRemovedClosure($db, new LibraryCalendar([], [$removed]), undo: false, closureCreatedAt: $removedCreatedAt);
                    }
                    LibraryCalendar::extendDueDates($db);
                    LibraryCalendar::extendPickupDeadlines($db);
                    LibraryCalendar::bumpRevision($db);
                    $db->commit();
                    return null;
                }
                $db->rollback();
                return $error;
            } catch (\Throwable $e) {
                $db->rollback();
                SecureLogger::error('Calendar: change not saved: ' . $e->getMessage());
                return __('Errore di salvataggio. Riprova più tardi.');
            }
        } finally {
            // Committed or rolled back, this request reads the stored state.
            LibraryCalendar::reset();
            \App\Support\ConfigStore::clearCache();
            try {
                $release = $db->prepare('SELECT RELEASE_LOCK(?)');
                $release->bind_param('s', $lockName);
                $release->execute();
                $release->get_result();
                $release->close();
            } catch (\Throwable) {
                // Released with the connection anyway.
            }
        }
    }

    /** Schema-scoped and under GET_LOCK()'s 64 characters (see CopyRepository). */
    private function lockName(\mysqli $db): string
    {
        return LibraryCalendar::lockName($db);
    }

    /**
     * Yearly closures repeat every year, so two rows each shorter than a year
     * can still close every day together; nextOpenDay() would then run to its
     * bound and a due date would land on a closed day. Checked after $row is
     * written (inside the transaction), on the yearly rows that apply to its
     * branch, or to the library and to every branch for a row without one,
     * together with weekly closed days and the active holiday rules. The
     * Gregorian weekday/leap-year cycle is 400 years; also include explicit
     * holiday years outside it. Bounded custom rules (1900-2199) and preset
     * dataset years lie inside the default cycle.
     *
     * $state carries the check across the rows of one import. Null on the
     * first call: the stored yearly rows are read once. On success it holds
     * those rows, the weekly days and the first open day found per branch and
     * year; the next call adds its $row (already written, not yet in the
     * state) and looks again only at the years whose first open day that row
     * closes, from that day on: closures only grow during an import, so an
     * earlier day cannot reopen. A failed check leaves $state as it was (the
     * caller deletes the row). Without it every event re-read and rebuilt
     * every yearly row and re-scanned every year from Jan 1, and a large ICS
     * import outlasted the calendar lock other writers wait for.
     *
     * @param array{start: string, end: string, description: string, yearly: bool, sede: ?int} $row
     * @param list<int>|null $closedWeekdays
     * @param array{rows: list<array<mixed>>, calendar: LibraryCalendar, holidays: list<array<string,mixed>>, years: list<int>, open: array<string, string>}|null $state
     */
    private function yearCoverageError(\mysqli $db, array $row, ?array $closedWeekdays = null, ?array &$state = null): ?string
    {
        if (!$row['yearly']) {
            return null;
        }
        $added = null;
        if ($state === null) {
            // A closure switched off (attiva = 0) closes no day; the column
            // exists from the 0.9.0 migration on.
            $hasActive = $db->query("SHOW COLUMNS FROM calendario_chiusure LIKE 'attiva'");
            $activeOnly = ($hasActive instanceof \mysqli_result && $hasActive->num_rows > 0) ? ' AND attiva = 1' : '';
            $presets = HolidayPresets::calendarRules($db);
            $manualOnly = $presets !== null && HolidayPresets::schemaReady($db) ? ' AND regola_festivita IS NULL' : '';
            $result = $db->query('SELECT data_inizio, data_fine, ricorrente_annuale, sede_id FROM calendario_chiusure WHERE ricorrente_annuale = 1' . $activeOnly . $manualOnly);
            $holidays = array_merge($presets ?? [], CustomHolidays::calendarRules($db));
            $currentYear = (int) substr(DateHelper::today(), 0, 4);
            $firstYear = min(1900, $currentYear - 1);
            $years = array_fill_keys(range($firstYear, min(9999, max($firstYear + 399, $currentYear + 27))), true);
            foreach ($holidays as $holiday) {
                $explicit = ($holiday['rule'][0] ?? '') === 'dates' ? $holiday['rule'][1] : [];
                foreach (array_merge($explicit, array_values($holiday['overrides'] ?? [])) as $date) {
                    $year = (int) substr($date, 0, 4);
                    // An observed date or a multi-day holiday can also close
                    // days in the year on either side of the explicit date.
                    for ($y = max(1000, $year - 1); $y <= min(9999, $year + 1); $y++) {
                        $years[$y] = true;
                    }
                }
            }
            ksort($years);
            $rows = $result instanceof \mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
            $weekdays = $closedWeekdays ?? LibraryCalendar::parseWeekdays((new SettingsRepository($db))->get('loans', 'closed_weekdays', ''));
            $next = [
                'rows' => $rows,
                'calendar' => new LibraryCalendar($weekdays, $rows, $holidays),
                'holidays' => $holidays,
                'years' => array_keys($years),
                'open' => [],
            ];
        } else {
            $next = $state;
            $stored = ['data_inizio' => $row['start'], 'data_fine' => $row['end'], 'ricorrente_annuale' => 1, 'sede_id' => $row['sede']];
            $next['rows'][] = $stored;
            $next['calendar'] = $state['calendar']->withAdditionalClosure($stored);
            // The new row alone: does it close a day found open before?
            $added = new LibraryCalendar([], [$stored]);
        }
        $calendar = $next['calendar'];
        $branches = [$row['sede']];
        if ($row['sede'] === null) {
            foreach ($next['rows'] as $stored) {
                if ($stored['sede_id'] !== null) {
                    $branches[] = (int) $stored['sede_id'];
                }
            }
            foreach ($next['holidays'] as $holiday) {
                if (isset($holiday['sede'])) {
                    $branches[] = (int) $holiday['sede'];
                }
            }
        }
        foreach (array_unique($branches, SORT_REGULAR) as $branch) {
            foreach ($next['years'] as $year) {
                $key = ($branch ?? 'library') . '|' . $year;
                $day = $year . '-01-01';
                if (isset($next['open'][$key])) {
                    if ($added !== null && $added->isOpen($next['open'][$key], $branch)) {
                        continue;
                    }
                    $day = LibraryCalendar::shift($next['open'][$key], 1);
                }
                $open = $calendar->firstOpenDayBetween($day, $year . '-12-31', $branch);
                if ($open === null) {
                    return __('Con questa chiusura annuale la biblioteca resterebbe chiusa tutto l\'anno: almeno un giorno deve restare aperto.');
                }
                $next['open'][$key] = $open;
            }
        }
        $state = $next;
        return null;
    }

    private function deleteClosure(\mysqli $db, int $id): void
    {
        $stmt = $db->prepare('DELETE FROM calendario_chiusure WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
    }

    private function guard(Response $response, \mysqli $db): ?Response
    {
        if (!\App\Support\Permissions::mayConfigure()) {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $response->withHeader('Location', url('/admin/dashboard'))->withStatus(302);
        }
        // Files updated before the 0.9.0 migration ran: the closures table is
        // not there yet, and every page and action of the calendar reads it.
        try {
            $res = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendario_chiusure'");
            $ready = $res instanceof \mysqli_result && $res->num_rows > 0;
        } catch (\Throwable) {
            $ready = false;
        }
        if (!$ready) {
            $_SESSION['error_message'] = __('Questa funzione sarà disponibile al termine dell\'aggiornamento del database.');
            return $response->withHeader('Location', url('/admin/dashboard'))->withStatus(302);
        }
        return null;
    }

    private function back(Response $response, ?string $month = null, ?int $editId = null): Response
    {
        $params = [];
        if ($month !== null) {
            $params['month'] = $month;
        }
        if ($editId !== null) {
            $params['edit'] = $editId;
        }
        $target = url('/admin/calendar') . ($params !== [] ? '?' . http_build_query($params) : '');
        return $response->withHeader('Location', $target)->withStatus(302);
    }

    /**
     * @param array<mixed> $data
     * @return array{start: string, end: string, description: string, yearly: bool, sede: ?int}|string
     *         the closure to store, or the error message
     */
    private function validatedClosure(\mysqli $db, array $data): array|string
    {
        $start = is_string($data['data_inizio'] ?? null) ? trim($data['data_inizio']) : '';
        $end = is_string($data['data_fine'] ?? null) ? trim($data['data_fine']) : '';
        if ($end === '') {
            $end = $start;
        }
        if (!DateHelper::isISODateFormat($start) || !DateHelper::isISODateFormat($end)) {
            return __('Data non valida: usa il formato AAAA-MM-GG.');
        }
        $yearly = !empty($data['ricorrente_annuale']);
        if (($error = $this->spanError($start, $end, $yearly)) !== null) {
            return $error;
        }
        $description = is_string($data['descrizione'] ?? null) ? trim($data['descrizione']) : '';
        $description = mb_substr(preg_replace('/\s+/u', ' ', $description) ?? '', 0, 255);
        $sede = $this->branchFromInput($db, $data['sede_id'] ?? null);
        if ($sede === false) {
            return __('Sede non trovata.');
        }
        return ['start' => $start, 'end' => $end, 'description' => $description, 'yearly' => $yearly, 'sede' => $sede];
    }

    /**
     * The limits every closure meets, from the form or from a file: end not
     * before start, a yearly closure within a year, a one-off within ten.
     * Null when the span is fine, otherwise the message for the operator.
     */
    private function spanError(string $start, string $end, bool $yearly): ?string
    {
        if ($end < $start) {
            return __('La data di fine non può precedere la data di inizio');
        }
        $span = LibraryCalendar::spanDays($start, $end);
        if ($span < 0) {
            return __('Data non valida: usa il formato AAAA-MM-GG.');
        }
        if ($yearly && $span > LibraryCalendar::MAX_YEARLY_SPAN_DAYS) {
            return __('Una chiusura annuale non può durare più di un anno.');
        }
        if (!$yearly && $span > LibraryCalendar::MAX_ONCE_SPAN_DAYS) {
            return __('Una chiusura non può durare più di dieci anni.');
        }
        return null;
    }

    private function closureExists(\mysqli $db, int $id): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM calendario_chiusure WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $found;
    }

    /**
     * The branch a form field names: null for "every branch" (field absent,
     * empty or 0), false for anything else that is not an existing branch
     * (an unknown or deleted id, garbage, an array), which the caller refuses
     * instead of storing a closure for every branch.
     */
    private function branchFromInput(\mysqli $db, mixed $raw): int|false|null
    {
        if ($raw === null || $raw === '' || $raw === '0' || $raw === 0) {
            return null;
        }
        return $this->branchFrom($db, $raw) ?? false;
    }

    private function branchFrom(\mysqli $db, mixed $raw): ?int
    {
        if (!is_scalar($raw) || !ctype_digit((string) $raw) || (int) $raw <= 0) {
            return null;
        }
        $id = (int) $raw;
        return isset($this->branches($db)[$id]) ? $id : null;
    }

    /** @param array{start: string, end: string, description: string, yearly: bool, sede: ?int} $row */
    private function insertClosure(\mysqli $db, array $row, ?string $exceptions = null): int
    {
        $yearly = $row['yearly'] ? 1 : 0;
        $sede = $row['sede'];
        if ($exceptions !== null) {
            $stmt = $db->prepare('INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale, sede_id, eccezioni_annuali) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('sssiis', $row['start'], $row['end'], $row['description'], $yearly, $sede, $exceptions);
        } else {
            $stmt = $db->prepare('INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale, sede_id) VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('sssii', $row['start'], $row['end'], $row['description'], $yearly, $sede);
        }
        $stmt->execute();
        $id = (int) $stmt->insert_id;
        $stmt->close();
        return $id;
    }

    /**
     * An identical closure is already stored (same interval, recurrence and
     * branch; yearly rows must also have the same skipped occurrences), so
     * importing a file twice adds nothing. Holiday preset rows do not count:
     * unticking that holiday later removes them, and the day the file
     * names must stay closed.
     *
     * @param array{start: string, end: string, description: string, yearly: bool, sede: ?int} $row
     */
    private function alreadyClosed(\mysqli $db, array $row, bool $hasExceptionsColumn, ?string $exceptions): bool
    {
        $yearly = $row['yearly'] ? 1 : 0;
        $sede = $row['sede'] ?? 0;
        $manual = HolidayPresets::schemaReady($db) ? ' AND regola_festivita IS NULL' : '';
        if ($yearly === 1) {
            $from = substr($row['start'], 5);
            $to = substr($row['end'], 5);
            $matchExceptions = $hasExceptionsColumn ? ' AND eccezioni_annuali <=> ?' : '';
            $stmt = $db->prepare("SELECT 1 FROM calendario_chiusure WHERE ricorrente_annuale = 1 AND DATE_FORMAT(data_inizio, '%m-%d') = ? AND DATE_FORMAT(data_fine, '%m-%d') = ? AND COALESCE(sede_id, 0) = ?{$manual}{$matchExceptions} LIMIT 1");
            if ($hasExceptionsColumn) {
                $stmt->bind_param('ssis', $from, $to, $sede, $exceptions);
            } else {
                $stmt->bind_param('ssi', $from, $to, $sede);
            }
        } else {
            $stmt = $db->prepare("SELECT 1 FROM calendario_chiusure WHERE ricorrente_annuale = 0 AND data_inizio = ? AND data_fine = ? AND COALESCE(sede_id, 0) = ?{$manual} LIMIT 1");
            $stmt->bind_param('ssi', $row['start'], $row['end'], $sede);
        }
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $found;
    }

    /** @return list<array<string, mixed>> */
    private function closures(\mysqli $db): array
    {
        // Before the holiday-presets migration the two columns are missing:
        // every row is a manual, active one.
        $presetColumns = HolidayPresets::schemaReady($db) ? 'c.regola_festivita, c.attiva' : 'NULL AS regola_festivita, 1 AS attiva';
        $result = $db->query("SELECT c.id, c.data_inizio, c.data_fine, c.descrizione, c.ricorrente_annuale, c.sede_id, {$presetColumns}, s.nome AS sede_nome
            FROM calendario_chiusure c LEFT JOIN sedi s ON s.id = c.sede_id
            ORDER BY c.ricorrente_annuale DESC, c.data_inizio, c.data_fine, c.id");
        return $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    }

    private function isPresetRow(\mysqli $db, int $id): bool
    {
        if (!HolidayPresets::schemaReady($db)) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM calendario_chiusure WHERE id = ? AND regola_festivita IS NOT NULL LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $found;
    }

    private function backToPreset(Response $response, string $country, string $region): Response
    {
        $params = ['holiday_country' => $country];
        if ($region !== '') {
            $params['holiday_region'] = $region;
        }
        $target = url('/admin/calendar') . '?' . http_build_query($params) . '#calendar-preset';
        return $response->withHeader('Location', $target)->withStatus(302);
    }

    /**
     * What the holiday card shows: the country / region / preview year asked
     * for in the query (the saved choice otherwise) and, for each holiday,
     * its date in that year and whether it is ticked. Ticked = the saved
     * choice for the saved country and region; for another one the
     * statutory holidays (optional ones stay unticked).
     *
     * @param array<mixed> $query
     * @return array{countries: array<string, string>, country: string, regions: array<string, string>, region: string, years: array{min: int, max: int}, data_years: array{int, int}|null, year: int, list: list<array{id: string, name: string, date: ?string, dates: list<string>, yearly: bool, regional: bool, optional: bool, name_en: string, category: string, estimated: bool, checked: bool}>, saved: bool, schema: bool, unknown_country: string}
     */
    private function holidayPreview(\mysqli $db, array $query, int $currentYear): array
    {
        $selection = HolidayPresets::selection($db);
        $country = is_string($query['holiday_country'] ?? null) ? strtoupper($query['holiday_country']) : '';
        if (HolidayCalculator::country($country) === null) {
            $country = $selection['country'];
        }
        $rawRegion = is_string($query['holiday_region'] ?? null)
            ? $query['holiday_region']
            : ($country === $selection['country'] ? $selection['region'] : '');
        $region = HolidayCalculator::normaliseRegion($country, $rawRegion);
        $years = ['min' => 1900, 'max' => 2199];
        $requestedYear = is_scalar($query['holiday_year'] ?? null) ? filter_var($query['holiday_year'], FILTER_VALIDATE_INT) : false;
        $year = $requestedYear !== false && $requestedYear >= $years['min'] && $requestedYear <= $years['max'] ? $requestedYear : $currentYear;
        $savedHere = $selection['saved'] && $selection['country'] === $country && $selection['region'] === $region;
        $ticked = array_flip($selection['rules']);
        // Before the first selection, a former Italian closure the library
        // suspended starts unticked: applying the defaults keeps it off.
        $suspended = !$selection['saved'] && $country === 'IT' ? array_flip(HolidayPresets::suspendedLegacyRules($db)) : [];
        $list = [];
        foreach (HolidayCalculator::forYear($country, $region, $year) as $holiday) {
            $holiday['checked'] = $savedHere ? isset($ticked[$holiday['id']]) : !$holiday['optional'] && !isset($suspended[$holiday['id']]);
            $list[] = $holiday;
        }
        return [
            'countries' => HolidayCalculator::countryNames(),
            'country' => $country,
            'regions' => HolidayCalculator::regions($country),
            'region' => $region,
            'years' => $years,
            // Countries without a hand-written table: dates from the dataset, for its years only.
            'data_years' => (HolidayCalculator::country($country)['dataset'] ?? false) ? \App\Support\Holidays\HolidayDataset::years($country) : null,
            'year' => $year,
            'list' => $list,
            'saved' => $savedHere,
            'schema' => HolidayPresets::schemaReady($db),
            // Chosen ids the dataset no longer knows: shown whatever country
            // is being previewed, since they are the saved selection's.
            'missing' => $selection['saved'] ? $selection['missing'] : [],
            'missing_country' => HolidayCalculator::countryNames()[$selection['country']] ?? $selection['country'],
            // A stored country no longer known: the page warns instead of
            // silently showing the default country as if nothing was saved.
            'unknown_country' => $selection['unknown_country'],
        ];
    }

    /** @var array<int, string>|null */
    private ?array $branchCache = null;

    /** @return array<int, string> id => name */
    private function branches(\mysqli $db): array
    {
        if ($this->branchCache !== null) {
            return $this->branchCache;
        }
        $this->branchCache = [];
        $result = $db->query('SELECT id, nome FROM sedi ORDER BY nome');
        if ($result !== false) {
            foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
                $this->branchCache[(int) $row['id']] = (string) $row['nome'];
            }
        }
        return $this->branchCache;
    }
}
