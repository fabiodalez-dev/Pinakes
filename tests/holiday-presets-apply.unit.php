<?php
declare(strict_types=1);

/**
 * HolidayPresets::apply() / ensureYears() against a real sandbox database
 * (tables from installer/database/schema.sql): rows per rule, idempotency,
 * unticking removes only that rule, manual and ICS rows untouched, former
 * Italian preset rows adopted, the yearly upkeep, switched-off closures.
 *
 * Needs a user allowed to create the sandbox database (E2E_HOLIDAY_DB,
 * default "<DB_NAME>_holtest"). Run: php tests/holiday-presets-apply.unit.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

use App\Support\Holidays\HolidayPresets;
use App\Support\LibraryCalendar;

$root = dirname(__DIR__);
$env = Dotenv\Dotenv::parse((string) file_get_contents($root . '/.env'));
$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? null);
$sandbox = getenv('E2E_HOLIDAY_DB') ?: preg_replace('/^fabiodal_biblioteca_/', 'fabiodal_', (string) $env['DB_NAME']) . '_holtest';
if (preg_match('/^[A-Za-z0-9_]+$/', $sandbox) !== 1) {
    fwrite(STDERR, "invalid sandbox name\n");
    exit(1);
}

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $label);
    }
    $checks++;
    echo "OK {$label}\n";
};

$schema = (string) file_get_contents($root . '/installer/database/schema.sql');
$ddl = [];
foreach (['sedi', 'system_settings', 'calendario_chiusure'] as $table) {
    if (preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
        fwrite(STDERR, "{$table} not found in schema.sql\n");
        exit(1);
    }
    $ddl[] = $m[0];
}

$admin = new mysqli($env['DB_HOST'] ?? 'localhost', $env['DB_USER'], $env['DB_PASS'] ?? '', '', (int) ($env['DB_PORT'] ?? 3306), $socket);
$exit = 1;
try {
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new mysqli($env['DB_HOST'] ?? 'localhost', $env['DB_USER'], $env['DB_PASS'] ?? '', $sandbox, (int) ($env['DB_PORT'] ?? 3306), $socket);
    $db->set_charset('utf8mb4');
    foreach ($ddl as $statement) {
        $db->query($statement);
    }
    $one = static fn (string $sql): string => (string) ($db->query($sql)->fetch_row()[0] ?? '');
    $count = static fn (string $where = '1=1'): int => (int) $one("SELECT COUNT(*) FROM calendario_chiusure WHERE {$where}");
    $today = '2026-10-29';

    $check(HolidayPresets::schemaReady($db), 'schema.sql has regola_festivita and attiva');
    $check(HolidayPresets::selection($db)['saved'] === false, 'nothing is chosen on a fresh install');

    // Closures that are not presets: by hand, and as an ICS import stores them.
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2026-08-16','2026-08-16','Patrono',1)");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2026-04-06','2026-04-06','Inventario di primavera',0)");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2026-11-02','2026-11-05','ICS inventario',0)");
    $manualSnapshot = static fn (): string => $one("SELECT GROUP_CONCAT(CONCAT_WS('|', id, data_inizio, data_fine, descrizione, ricorrente_annuale, attiva) ORDER BY id) FROM calendario_chiusure WHERE regola_festivita IS NULL");
    $manual = $manualSnapshot();

    // 1. Three Italian holidays: two fixed (one yearly row each), one movable (three years).
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:easter_monday', 'IT:christmas'], $today);
    $check($r === ['added' => 5, 'removed' => 0, 'adopted' => 0], 'apply: 5 rows added (1 + 3 + 1)');
    $check($count("regola_festivita = 'IT:new_year' AND ricorrente_annuale = 1") === 1, 'a fixed holiday is ONE yearly row');
    $check($one("SELECT GROUP_CONCAT(data_inizio ORDER BY data_inizio) FROM calendario_chiusure WHERE regola_festivita = 'IT:easter_monday'") === '2026-04-06,2027-03-29,2028-04-17', 'Easter Monday is dated for 2026, 2027 and 2028');
    $check($one("SELECT descrizione FROM calendario_chiusure WHERE regola_festivita = 'IT:christmas'") === 'Natale', 'the native name is the description');
    $check($count("regola_festivita IS NOT NULL AND sede_id IS NOT NULL") === 0, 'preset rows are for every branch');
    $sel = HolidayPresets::selection($db);
    $check($sel['missing'] === [], 'nothing is missing after a fresh apply');
    // A stored id the table no longer knows (a dataset regeneration accepted
    // with --accept-removed): kept out of the rules, reported as missing.
    $db->query("UPDATE system_settings SET setting_value = '[\"IT:new_year\",\"IT:zz_vanished\",\"IT:easter_monday\",\"IT:christmas\"]' WHERE category = 'calendar' AND setting_key = 'holiday_rules'");
    $stale = HolidayPresets::selection($db);
    $check($stale['rules'] === ['IT:new_year', 'IT:easter_monday', 'IT:christmas'] && $stale['missing'] === ['IT:zz_vanished'], 'a vanished id is reported as missing and not evaluated');
    $check(count(LibraryCalendar::fromDatabase($db, configuration: true)->closedDatesBetween("{$today}", substr($today, 0, 4) . '-12-31')) > 0, 'the calendar still loads with a vanished id in the selection');
    $db->query("UPDATE system_settings SET setting_value = '[\"IT:new_year\",\"IT:easter_monday\",\"IT:christmas\"]' WHERE category = 'calendar' AND setting_key = 'holiday_rules'");
    $sel = HolidayPresets::selection($db);
    $check($sel['saved'] && $sel['country'] === 'IT' && $sel['rules'] === ['IT:new_year', 'IT:easter_monday', 'IT:christmas'], 'the choice is saved');

    // 2. Applying again changes nothing.
    $before = $count();
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:christmas', 'IT:new_year', 'IT:easter_monday'], $today);
    $check($r === ['added' => 0, 'removed' => 0, 'adopted' => 0] && $count() === $before, 'reapplying adds and removes nothing');

    // 3. Unticking removes only that rule.
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:christmas'], $today);
    $check($r['removed'] === 3 && $r['added'] === 0, 'unticking Easter Monday removes its 3 rows');
    $check($count("regola_festivita = 'IT:easter_monday'") === 0 && $count("regola_festivita IN ('IT:new_year','IT:christmas')") === 2, 'the other holidays stay');
    $check($manualSnapshot() === $manual, 'manual and ICS closures are untouched (also the one on Easter Monday 2026)');

    // 4. Unknown and foreign ids are dropped; a regional rule needs its region.
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:christmas', 'IT:nope', 'DE:neujahr'], $today);
    $check($r['added'] === 0 && $count("regola_festivita LIKE 'DE:%'") === 0, 'ids of another country or unknown are ignored');

    // 5. Another country: every Italian row goes, the German ones come.
    $r = HolidayPresets::apply($db, 'DE', 'BE', ['DE:neujahr', 'DE:karfreitag', 'DE:fronleichnam', 'DE:frauentag'], $today);
    $check($count("regola_festivita LIKE 'IT:%'") === 0, 'switching country removes the previous country');
    $check($count("regola_festivita = 'DE:fronleichnam'") === 0, 'Fronleichnam is not stored for Berlin');
    $check($count("regola_festivita = 'DE:frauentag'") === 3 && $count("regola_festivita = 'DE:karfreitag'") === 3, 'Frauentag (from 2019) and Karfreitag are dated per year');
    $check($r['removed'] === 2 && $r['added'] === 7, 'counts: 2 removed, 7 added (1 + 3 + 3)');
    $check(HolidayPresets::selection($db)['rules'] === ['DE:neujahr', 'DE:frauentag', 'DE:karfreitag'], 'the saved choice keeps the table order and only valid ids');
    $check($manualSnapshot() === $manual, 'manual and ICS closures still untouched');

    // 6. Nothing ticked: every preset row goes, nothing else.
    $r = HolidayPresets::apply($db, 'DE', 'BE', [], $today);
    $check($r['removed'] === 7 && $count('regola_festivita IS NOT NULL') === 0 && $manualSnapshot() === $manual, 'select none removes all preset rows and only those');

    // 7. Former Italian preset rows (the 0.9.0 importer, in the language of the
    // install) are adopted, not duplicated; a manual closure on the same day
    // with another name is not.
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2026-12-25','2026-12-25','Natale',1)");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2025-12-26','2025-12-26','Santo Stefano',1)");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2026-01-01','2026-01-01','Neujahr',1)");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2027-03-29','2027-03-29','Ostermontag',0)");
    $legacyIds = $one("SELECT GROUP_CONCAT(id ORDER BY id) FROM calendario_chiusure WHERE descrizione IN ('Natale','Santo Stefano','Neujahr','Ostermontag')");
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:easter_monday', 'IT:christmas', 'IT:st_stephen'], $today);
    $check($r['adopted'] === 4, 'four former preset rows adopted (Italian and German labels, yearly and dated)');
    $check($r['added'] === 2, 'only the missing Easter Mondays (2026, 2028) are added');
    $check($count("ricorrente_annuale = 1 AND DATE_FORMAT(data_inizio, '%m-%d') = '12-25'") === 1, 'Christmas is not duplicated');
    $check($one("SELECT GROUP_CONCAT(id ORDER BY id) FROM calendario_chiusure WHERE regola_festivita IN ('IT:new_year','IT:christmas','IT:st_stephen') OR (regola_festivita = 'IT:easter_monday' AND data_inizio = '2027-03-29')") === $legacyIds, 'the adopted rows keep their ids');
    $check($one("SELECT descrizione FROM calendario_chiusure WHERE regola_festivita = 'IT:new_year'") === 'Capodanno', 'an adopted row takes the native name');
    $check($one("SELECT regola_festivita IS NULL FROM calendario_chiusure WHERE descrizione = 'Inventario di primavera'") === '1', 'a manual closure on Easter Monday with its own name is not adopted');
    $check($manualSnapshot() === $manual, 'and the manual closures are still exactly as they were');
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:easter_monday', 'IT:christmas', 'IT:st_stephen'], $today);
    $check($r === ['added' => 0, 'removed' => 0, 'adopted' => 0], 'after adoption a reapply is a no-op');

    // 7b. A yearly closure named like a former preset but with excluded years
    // (an ICS import with EXDATE) is not adopted: the rule would close the
    // day every year and lose the exceptions. One without exceptions is.
    $check(LibraryCalendar::hasAnnualExceptionsColumn($db), 'the sandbox has eccezioni_annuali');
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale, eccezioni_annuali) VALUES ('2026-01-06','2026-01-06','Epifania',1,'[2027]')");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale, eccezioni_annuali) VALUES ('2026-11-01','2026-11-01','Ognissanti',1,'[]')");
    $withExceptions = $one("SELECT id FROM calendario_chiusure WHERE descrizione = 'Epifania'");
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:epiphany', 'IT:easter_monday', 'IT:all_saints', 'IT:christmas', 'IT:st_stephen'], $today);
    $check($r === ['added' => 1, 'removed' => 0, 'adopted' => 1], 'with exceptions: Epiphany added as a new row, All Saints (empty list) adopted');
    $check($one("SELECT CONCAT_WS('|', regola_festivita IS NULL, eccezioni_annuali) FROM calendario_chiusure WHERE id = {$withExceptions}") === '1|[2027]', 'the closure with exceptions keeps them and stays outside the rule');
    $check($count("regola_festivita = 'IT:epiphany' AND ricorrente_annuale = 1") === 1, 'the rule has its own Epiphany row');
    $r = HolidayPresets::apply($db, 'IT', '', ['IT:new_year', 'IT:easter_monday', 'IT:christmas', 'IT:st_stephen'], $today);
    $check($r['removed'] === 2, 'unticking Epiphany and All Saints removes only their rule rows');
    $check($one("SELECT eccezioni_annuali FROM calendario_chiusure WHERE id = {$withExceptions}") === '[2027]', 'unticking leaves the closure with exceptions alone');
    $db->query("DELETE FROM calendario_chiusure WHERE id = {$withExceptions}");
    $check($manualSnapshot() === $manual, 'back to the manual closures of before');

    // 8. Yearly upkeep: a new year brings the year +2 of each movable holiday.
    $check(HolidayPresets::ensureYears($db, $today) === 0, 'ensureYears in the same year adds nothing');
    $check(HolidayPresets::ensureYears($db, '2027-01-02') === 1, 'in 2027 Easter Monday 2029 is added');
    $check($count("regola_festivita = 'IT:easter_monday' AND data_inizio = '2029-04-02'") === 1, 'Easter Monday 2029 is 2 April');
    $check(HolidayPresets::ensureYears($db, '2027-01-02') === 0, 'ensureYears is idempotent');
    $check($count("regola_festivita = 'IT:easter_monday' AND data_inizio = '2026-04-06'") === 1, 'past years stay as history');

    // 9. A rule with a first year: San Francesco only from 2026.
    HolidayPresets::apply($db, 'IT', '', ['IT:san_francesco'], '2025-06-01');
    $check($one("SELECT GROUP_CONCAT(data_inizio ORDER BY data_inizio) FROM calendario_chiusure WHERE regola_festivita = 'IT:san_francesco'") === '2026-10-04,2027-10-04', 'San Francesco dated from 2026 only');

    // 10. An observed rule of another country, and the region a nation needs.
    HolidayPresets::apply($db, 'US', '', ['US:independence_day'], $today);
    $check($one("SELECT GROUP_CONCAT(data_inizio ORDER BY data_inizio) FROM calendario_chiusure WHERE regola_festivita = 'US:independence_day'") === '2026-07-03,2026-07-04,2027-07-04,2027-07-05,2028-07-04', 'US Independence Day stored on the day itself and the day in lieu');
    HolidayPresets::apply($db, 'GB', '', ['GB:new_year', 'GB:st_patrick'], $today);
    $check(HolidayPresets::selection($db)['region'] === 'ENG' && $count("regola_festivita = 'GB:st_patrick'") === 0, 'the United Kingdom falls back to England and Wales');

    $threw = false;
    try {
        HolidayPresets::apply($db, 'XX', '', [], $today);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    $check($threw, 'an unknown country is refused');

    // 11. A switched-off closure stays stored and closes nothing.
    LibraryCalendar::reset();
    $check(!LibraryCalendar::fromDatabase($db)->isOpen('2027-08-16'), 'the yearly manual closure closes 16 August');
    $db->query("UPDATE calendario_chiusure SET attiva = 0 WHERE descrizione = 'Patrono'");
    $check(LibraryCalendar::fromDatabase($db)->isOpen('2027-08-16'), 'switched off, 16 August is open');
    $check($count("descrizione = 'Patrono'") === 1, 'and the closure is still stored');
    HolidayPresets::apply($db, 'US', '', ['US:independence_day'], $today);
    LibraryCalendar::reset();
    // Friday 3 July is the day in lieu, Saturday 4 July the holiday itself: both close.
    $check(LibraryCalendar::dueDate($db, '2026-07-03') === '2026-07-05', 'a due date on a chosen holiday moves to the next open day');
    $check(LibraryCalendar::dueDate($db, '2026-09-07') === '2026-09-07', 'a due date on an unchosen holiday (Labor Day) stays');

    // 12. The materialised rows are a preview, not a horizon on loan policy.
    $manualBeforeRegressions = $manualSnapshot();
    HolidayPresets::apply($db, 'IT', '', ['IT:easter_monday'], $today);
    $check($count("regola_festivita = 'IT:easter_monday' AND data_inizio = '2029-04-02'") === 0, 'the preview still stores only its three years');
    $check(LibraryCalendar::dueDate($db, '2029-04-02') === '2029-04-03', 'a future due date skips Easter Monday without writing extra rows');
    $check(LibraryCalendar::forDb($db)->openDaysBetween('2029-03-31', '2029-04-03') === 2, 'future fine days skip the selected holiday too');
    \App\Support\Features::override('closures_calendar', false);
    LibraryCalendar::reset();
    $check(LibraryCalendar::dueDate($db, '2029-04-02') === '2029-04-02', 'switching the calendar off also ignores dynamic holidays');
    \App\Support\Features::override('closures_calendar', true);
    LibraryCalendar::reset();
    $check(LibraryCalendar::dueDate($db, '2036-04-14') === '2036-04-15', 'switching it back on immediately covers distant years, before maintenance');
    HolidayPresets::apply($db, 'US', '', ['US:new_year'], $today);
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, regola_festivita) VALUES ('2029-04-02','2029-04-02','Stale preset','IT:easter_monday')");
    LibraryCalendar::reset();
    $check(LibraryCalendar::dueDate($db, '2029-04-02') === '2029-04-02', 'a stale preset row cannot close a holiday absent from the saved selection');
    $check(LibraryCalendar::dueDate($db, '2038-12-31') === '2039-01-02', 'observed New Year is applied in the preceding calendar year beyond the preview, with New Year itself');

    // 13. A UI apply commits after the cron's transaction snapshot was taken.
    // Upkeep must use current locking reads, never reinsert the old country's
    // holidays or duplicate the new country's rows hidden by that snapshot.
    $other = new mysqli($env['DB_HOST'] ?? 'localhost', $env['DB_USER'], $env['DB_PASS'] ?? '', $sandbox, (int) ($env['DB_PORT'] ?? 3306), $socket);
    $other->set_charset('utf8mb4');
    try {
        HolidayPresets::apply($db, 'IT', '', ['IT:easter_monday'], $today);
        $db->begin_transaction();
        $check($one("SELECT setting_value FROM system_settings WHERE category = 'calendar' AND setting_key = 'holiday_country'") === 'IT', 'the cron snapshot starts with Italy');
        HolidayPresets::apply($other, 'US', '', ['US:new_year'], '2030-01-01');
        // Only MariaDB with innodb_snapshot_isolation under REPEATABLE READ
        // must refuse the current read; everywhere else upkeep goes through.
        $expectConflict = false;
        if (str_contains($db->server_info, 'MariaDB')) {
            // Older MariaDB exposes tx_isolation and may not have
            // innodb_snapshot_isolation at all. SHOW omits unknown variables.
            $iso = $db->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('innodb_snapshot_isolation', 'transaction_isolation', 'tx_isolation')");
            $vars = $iso instanceof \mysqli_result ? array_column($iso->fetch_all(MYSQLI_NUM), 1, 0) : [];
            $expectConflict = in_array($vars['innodb_snapshot_isolation'] ?? '', ['ON', '1'], true)
                && ($vars['transaction_isolation'] ?? $vars['tx_isolation'] ?? '') === 'REPEATABLE-READ';
        }
        $conflicted = false;
        try {
            $added = HolidayPresets::ensureYears($db, '2030-01-01');
        } catch (\mysqli_sql_exception $e) {
            // MariaDB with innodb_snapshot_isolation refuses a current read
            // of a row changed after this caller's snapshot (1020). The caller
            // must restart its whole transaction; upkeep must not silently
            // commit or discard its caller's work to hide that conflict.
            if ($e->getCode() !== 1020 || !str_contains($db->server_info, 'MariaDB')) {
                throw $e;
            }
            $conflicted = true;
            $db->rollback();
            $db->begin_transaction();
            $added = HolidayPresets::ensureYears($db, '2030-01-01');
        }
        if ($expectConflict) {
            $check($conflicted, 'MariaDB snapshot isolation: upkeep propagates the 1020 conflict instead of hiding it');
        }
        $check($added === 0, 'upkeep sees the newly committed US selection and its already materialised rows');
        $check(\App\Support\DbAtomic::inTransaction($db), 'upkeep leaves its caller transaction open');
        $db->commit();
        $check(HolidayPresets::selection($db)['country'] === 'US' && $count("regola_festivita = 'IT:easter_monday'") === 0, 'upkeep never restores the old country after a concurrent apply');
        $check($count("regola_festivita = 'US:new_year'") === 3, 'a stale transaction snapshot cannot duplicate the new holiday rows');

        // Both writers contend for the same selection row, including when
        // the maintenance date is the first one not materialised yet.
        $other->begin_transaction();
        $other->query("SELECT setting_value FROM system_settings WHERE category = 'calendar' AND setting_key = 'holiday_rules' FOR UPDATE");
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');
        foreach (['upkeep' => static fn () => HolidayPresets::ensureYears($db, '2033-01-01'), 'apply' => static fn () => HolidayPresets::apply($db, 'IT', '', ['IT:easter_monday'], $today)] as $name => $operation) {
            $blocked = false;
            try {
                $operation();
            } catch (\mysqli_sql_exception $e) {
                $blocked = $e->getCode() === 1205;
            }
            $check($blocked, "{$name} waits on the shared selection lock");
        }
        $other->rollback();
        $db->query('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $check(HolidayPresets::selection($db)['country'] === 'US' && $count("regola_festivita = 'IT:easter_monday'") === 0, 'a lock timeout leaves selection and closure rows unchanged');
        // 2033 (Saturday: also 31 December 2032), 2034 (Sunday: also Monday 2 January) and 2035.
        $check(HolidayPresets::ensureYears($db, '2033-01-01') === 5, 'upkeep can retry successfully after the lock is released');

        // Snapshot writes and the selection itself are one transaction.
        $before = $count("regola_festivita = 'US:new_year'");
        $db->query("CREATE TRIGGER hp_fail_insert BEFORE INSERT ON calendario_chiusure FOR EACH ROW BEGIN IF NEW.regola_festivita = 'IT:easter_monday' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated holiday write failure'; END IF; END");
        $failedApply = false;
        try {
            HolidayPresets::apply($db, 'IT', '', ['IT:easter_monday'], $today);
        } catch (\mysqli_sql_exception) {
            $failedApply = true;
        }
        $db->query('DROP TRIGGER hp_fail_insert');
        $check($failedApply && HolidayPresets::selection($db)['country'] === 'US', 'a failed apply rolls back its selection');
        $check($count("regola_festivita = 'US:new_year'") === $before && $count("regola_festivita = 'IT:easter_monday'") === 0, 'a failed apply restores the previous closures');
        $check($manualSnapshot() === $manualBeforeRegressions, 'future-date reads, concurrent changes and rollbacks preserve every manual and ICS closure');
    } finally {
        $db->rollback();
        $other->rollback();
        $other->close();
    }

    // 14. A stored country that is no longer known is reported, not hidden:
    // the selection reads as unsaved (nothing is applied from it) but names
    // the stored code, and the calendar page receives it for its warning.
    $storedSelection = $one("SELECT GROUP_CONCAT(CONCAT_WS('=', setting_key, setting_value) ORDER BY setting_key SEPARATOR '\n') FROM system_settings WHERE category = 'calendar' AND setting_key IN ('holiday_country', 'holiday_region', 'holiday_rules')");
    try {
        $db->query("UPDATE system_settings SET setting_value = 'xq' WHERE category = 'calendar' AND setting_key = 'holiday_country'");
        $sel = HolidayPresets::selection($db);
        $check($sel['saved'] === false && $sel['rules'] === [], 'an unknown stored country is not a saved selection');
        $check(($sel['unknown_country'] ?? null) === 'XQ', 'the unknown stored country code is reported');
        $check(HolidayPresets::calendarRules($db) === null, 'an unknown stored country still applies no preset rules');
        $preview = new ReflectionMethod(App\Controllers\Admin\LibraryCalendarController::class, 'holidayPreview');
        $preview->setAccessible(true);
        $card = $preview->invoke(new App\Controllers\Admin\LibraryCalendarController(), $db, [], 2026);
        $check(($card['unknown_country'] ?? null) === 'XQ' && $card['saved'] === false, 'the calendar page receives the unknown country for its warning');
        HolidayPresets::apply($db, 'IT', '', ['IT:christmas'], $today);
        $check(HolidayPresets::selection($db)['unknown_country'] === '', 'a known saved country reports no unknown country');
        $db->query("DELETE FROM system_settings WHERE category = 'calendar' AND setting_key IN ('holiday_country', 'holiday_region', 'holiday_rules')");
        $check(HolidayPresets::selection($db)['unknown_country'] === '', 'nothing stored reports no unknown country');
    } finally {
        $db->query("DELETE FROM system_settings WHERE category = 'calendar' AND setting_key IN ('holiday_country', 'holiday_region', 'holiday_rules')");
        foreach (array_filter(explode("\n", $storedSelection)) as $pair) {
            [$key, $value] = explode('=', $pair, 2);
            $restore = $db->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('calendar', ?, ?)");
            $restore->bind_param('ss', $key, $value);
            $restore->execute();
            $restore->close();
        }
    }

    $db->close();
    echo "SUCCESS {$checks} holiday preset checks\n";
    $exit = 0;
} catch (\Throwable $e) {
    echo $e->getMessage() . "\n";
} finally {
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
}
exit($exit);
