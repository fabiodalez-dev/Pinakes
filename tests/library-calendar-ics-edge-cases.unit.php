<?php
declare(strict_types=1);

/**
 * LibraryCalendar::parseIcs() reads what calendar apps really export beyond
 * DTSTART/DTEND/RRULE/EXDATE:
 *
 *  A. DURATION instead of DTEND: DTSTART;VALUE=DATE:20261224 + DURATION:P14D
 *     is fourteen closed days, not one;
 *  B. STATUS:CANCELLED: a cancelled event closes nothing;
 *  C. RECURRENCE-ID: an event that overrides one occurrence of a recurring
 *     event replaces that occurrence instead of closing a second day.
 *
 * Pure function, no database: the time zone is passed in.
 *
 * Run: php tests/library-calendar-ics-edge-cases.unit.php
 */

use App\Support\LibraryCalendar;

require dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$eq = static function (mixed $actual, mixed $expected, string $label) use (&$passed, &$failed): void {
    if ($actual === $expected) {
        $passed++;
        echo "OK   {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL {$label}\n       expected " . json_encode($expected) . "\n       actual   " . json_encode($actual) . "\n";
};

/** The events of a calendar holding these VEVENT bodies, read in $timezone. */
$eventsIn = static function (string $timezone, string ...$events): array {
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
    foreach ($events as $body) {
        $ics .= "BEGIN:VEVENT\r\n" . str_replace("\n", "\r\n", trim($body)) . "\r\nEND:VEVENT\r\n";
    }
    $ics .= "END:VCALENDAR\r\n";
    return LibraryCalendar::parseIcs($ics, 1000, $timezone);
};
$parseIn = static fn (string $timezone, string ...$events): array => array_map(
    static fn (array $e): array => [$e['start'], $e['end'], $e['yearly']],
    $eventsIn($timezone, ...$events)
);
/** The same, read in Europe/Rome. */
$parse = static fn (string ...$events): array => $parseIn('Europe/Rome', ...$events);

// ── A. DURATION ────────────────────────────────────────────────────────────
$eq($parse("DTSTART;VALUE=DATE:20261224\nDURATION:P14D\nSUMMARY:Christmas"), [['2026-12-24', '2027-01-06', false]],
    'A1 an all-day event of P14D closes fourteen days');
$eq($parse("DURATION:P14D\nSUMMARY:Christmas\nDTSTART;VALUE=DATE:20261224"), [['2026-12-24', '2027-01-06', false]],
    'A2 DURATION before DTSTART is read all the same');
$eq($parse("DTSTART;VALUE=DATE:20261224\nDURATION:P2W"), [['2026-12-24', '2027-01-06', false]],
    'A3 a duration in weeks');
$eq($parse("DTSTART;VALUE=DATE:20261224\nDURATION:P1D"), [['2026-12-24', '2026-12-24', false]],
    'A4 P1D is the one day of DTSTART');
$eq($parse("DTSTART:20261224T100000\nDURATION:PT2H"), [['2026-12-24', '2026-12-24', false]],
    'A5 two hours in the morning stay on the day');
$eq($parse("DTSTART:20261224T220000\nDURATION:PT2H"), [['2026-12-24', '2026-12-24', false]],
    'A6 ending at midnight does not close the next day, as a DTEND at midnight');
$eq($parse("DTSTART:20261224T090000\nDURATION:P1DT12H"), [['2026-12-24', '2026-12-25', false]],
    'A7 a day and a half reaches the next day');
// The night the clocks go back (25 October 2026 in Europe/Rome) lasts 25
// hours: 24 elapsed hours from 00:30 end at 23:30 of the same day.
$eq($parse("DTSTART:20261025T003000\nDURATION:PT24H"), [['2026-10-25', '2026-10-25', false]],
    'A8 the time part is elapsed time: PT24H across the end of DST stays on the day');
$eq($parse("DTSTART:20261025T003000\nDURATION:P1D"), [['2026-10-25', '2026-10-26', false]],
    'A9 while P1D is a calendar day, and reaches the same time of the next one');
$eq($parse("DTSTART:20261224T230000Z\nDURATION:PT1H"), [['2026-12-25', '2026-12-25', false]],
    'A8 the duration starts from the local day of a UTC DTSTART');
// 22:30 UTC on 28 March 2026 is 23:30 in Rome; a day later in UTC is 22:30
// UTC on the 29th, which after the clocks go forward is 00:30 on the 30th.
// Adding the day on Rome's clock instead would stop at 23:30 on the 29th.
$eq($parse("DTSTART:20260328T223000Z\nDURATION:P1D"), [['2026-03-28', '2026-03-30', false]],
    'A8b a UTC DTSTART adds its days in UTC, across the start of DST');
// 18:30 in New York on 7 March is 00:30 on the 8th in Rome. New York's
// clocks go forward on the 8th, so a day later there is 18:30 EDT, 23:30 in
// Rome: still the 8th. A day on Rome's clock would reach 00:30 on the 9th.
$eq($parse("DTSTART;TZID=America/New_York:20260307T183000\nDURATION:P1D"), [['2026-03-08', '2026-03-08', false]],
    'A8c a TZID DTSTART adds its days on its own clock (New York changes on 8 March)');
// A DATE has no time and no zone: its days are counted on the calendar. In
// Africa/Cairo the clocks went forward at midnight on 24 April 2009, so that
// day has no 00:00: an end worked out as a local time lands on 01:00, which
// no longer reads as "midnight, the day before is the last one".
$eq($parseIn('Africa/Cairo', "DTSTART;VALUE=DATE:20090423\nDURATION:P1D"), [['2009-04-23', '2009-04-23', false]],
    'A8d an all-day P1D is one day also when the next midnight does not exist (Cairo, 24 April 2009)');
$eq($parseIn('Africa/Cairo', "DTSTART;VALUE=DATE:20090423\nDURATION:P2D"), [['2009-04-23', '2009-04-24', false]],
    'A8e and P2D is two');
$eq($parseIn('Africa/Cairo', "DTSTART;VALUE=DATE:20090424\nDURATION:P1D"), [['2009-04-24', '2009-04-24', false]],
    'A8f an all-day P1D that starts on the day with no midnight is that day');
$eq($parseIn('Africa/Cairo', "DTSTART;VALUE=DATE:20090423\nDURATION:P1D\nRRULE:FREQ=YEARLY"), [['2009-04-23', '2009-04-23', true]],
    'A8g the same for a yearly all-day event');
$eq($parse("DTSTART;VALUE=DATE:20261224\nDTEND;VALUE=DATE:20261226\nDURATION:P14D"), [['2026-12-24', '2026-12-25', false]],
    'A9 a DTEND, when present, is what counts');
foreach (['-P3D', 'P', '14D', 'PT', 'P1Y', 'garbage'] as $i => $invalid) {
    $eq($parse("DTSTART;VALUE=DATE:20261224\nDURATION:{$invalid}"), [['2026-12-24', '2026-12-24', false]],
        "A10.{$i} an unusable duration ({$invalid}) leaves the single day");
}
$eq($parse("DTSTART;VALUE=DATE:20260815\nDURATION:P3D\nRRULE:FREQ=YEARLY"), [['2026-08-15', '2026-08-17', true]],
    'A11 a yearly event keeps its duration');

$alarm = LibraryCalendar::parseIcs(
    "BEGIN:VCALENDAR\nBEGIN:VEVENT\nDTSTART;VALUE=DATE:20261224\nSUMMARY:Closed\n"
    . "BEGIN:VALARM\nACTION:EMAIL\nTRIGGER:-PT30M\nREPEAT:2\nDURATION:P2D\nSUMMARY:Reminder\nEND:VALARM\n"
    . "END:VEVENT\nEND:VCALENDAR\n",
    1000,
    'Europe/Rome'
);
$eq($alarm, [['start' => '2026-12-24', 'end' => '2026-12-24', 'description' => 'Closed', 'yearly' => false]],
    "A12 an alarm's DURATION and SUMMARY are not the event's");

// ── B. STATUS ──────────────────────────────────────────────────────────────
$eq($parse("DTSTART;VALUE=DATE:20261224\nSTATUS:CANCELLED\nSUMMARY:Called off"), [],
    'B1 a cancelled event is not a closure');
$eq($parse("STATUS:cancelled \nDTSTART;VALUE=DATE:20261224"), [],
    'B2 whatever its case and wherever it stands in the event');
$eq($parse("DTSTART;VALUE=DATE:20261224\nSTATUS:CONFIRMED", "DTSTART;VALUE=DATE:20261226\nSTATUS:TENTATIVE", "DTSTART;VALUE=DATE:20261228\nSTATUS:CANCELLED"),
    [['2026-12-24', '2026-12-24', false], ['2026-12-26', '2026-12-26', false]],
    'B3 confirmed and tentative events are still imported');

// ── C. RECURRENCE-ID ───────────────────────────────────────────────────────
$master = "UID:xmas@example\nDTSTART;VALUE=DATE:20261224\nRRULE:FREQ=YEARLY\nSUMMARY:Closed";
$eq($parse($master), [['2026-12-24', '2026-12-24', true]],
    'C0 control: the recurring event alone is one yearly closure');
$moved = "UID:xmas@example\nRECURRENCE-ID;VALUE=DATE:20261224\nDTSTART;VALUE=DATE:20261227\nSUMMARY:Closed (moved)";
$eq($parse($master, $moved), [['2026-12-24', '2026-12-24', true], ['2026-12-27', '2026-12-27', false]],
    'C1 an occurrence moved to another day closes that day, not both');
$eq($parse($moved, $master), [['2026-12-27', '2026-12-27', false], ['2026-12-24', '2026-12-24', true]],
    'C2 the same when the override comes first in the file');
$eq($parse($master, "UID:xmas@example\nRECURRENCE-ID;VALUE=DATE:20261224\nDTSTART;VALUE=DATE:20261224\nSUMMARY:Closed (renamed)"),
    [['2026-12-24', '2026-12-24', true], ['2026-12-24', '2026-12-24', false]],
    'C3 an override that keeps the day preserves the series and provides the individual occurrence');
$later = "UID:xmas@example\nRECURRENCE-ID;VALUE=DATE:20271224\nDTSTART;VALUE=DATE:20271227";
$laterEvents = $eventsIn('Europe/Rome', $master, $later);
$eq($laterEvents[0]['excludedYears'] ?? null, [2027], 'C4 the moved occurrence excludes only 2027');
$calendar = new LibraryCalendar([], $laterEvents);
$eq(array_map($calendar->isOpen(...), ['2026-12-24', '2027-12-24', '2027-12-27', '2028-12-24', '2038-12-24']),
    [false, true, false, false, false], 'C4b the moved annual closure resumes in 2028 and keeps recurring');
$cancelled = $eventsIn('Europe/Rome', $master, "UID:xmas@example\nRECURRENCE-ID;VALUE=DATE:20261224\nSTATUS:CANCELLED");
$calendar = new LibraryCalendar([], $cancelled);
$eq(array_map($calendar->isOpen(...), ['2026-12-24', '2027-12-24']),
    [true, false], 'C5 cancelling the first occurrence leaves the following ones');
$eq($parse($master, "UID:other@example\nRECURRENCE-ID;VALUE=DATE:20261224\nDTSTART;VALUE=DATE:20261227"),
    [['2026-12-24', '2026-12-24', true], ['2026-12-27', '2026-12-27', false]],
    'C6 the override of another event leaves this one yearly');
$timedMaster = "UID:late@example\nDTSTART;TZID=Europe/Rome:20261224T090000\nDTEND;TZID=Europe/Rome:20261224T180000\nRRULE:FREQ=YEARLY";
$eq($parse($timedMaster, "UID:late@example\nRECURRENCE-ID;TZID=Europe/Rome:20261224T090000\nDTSTART;TZID=Europe/Rome:20261228T090000\nDTEND;TZID=Europe/Rome:20261228T180000"),
    [['2026-12-24', '2026-12-24', true], ['2026-12-28', '2026-12-28', false]],
    'C7 a timed occurrence is matched by its date and time');
$eq($parse($moved), [['2026-12-27', '2026-12-27', false]],
    'C8 an override whose recurring event is not in the file is its own day');

$wrapped = $eventsIn('Europe/Rome',
    "UID:new-year\nDTSTART;VALUE=DATE:20261230\nDTEND;VALUE=DATE:20270103\nRRULE:FREQ=YEARLY\nEXDATE;VALUE=DATE:20271230");
$calendar = new LibraryCalendar([], $wrapped);
$eq(array_map($calendar->isOpen(...), ['2026-12-30', '2027-01-02', '2027-12-31', '2028-01-02', '2029-01-02']),
    [false, false, true, true, false], 'C9 a cross-year exception reopens the whole occurrence, including January');
$eq($calendar->nextOpenDay('2028-01-01'), '2028-01-01', 'C9b a forward scan does not jump across an excluded occurrence');
$eq($calendar->nextOpenDay('2029-01-01'), '2029-01-03', 'C9c a forward scan still jumps across subsequent occurrences');

$timed = $eventsIn('Europe/Rome',
    "UID:ny\nDTSTART;TZID=America/New_York:20260308T193000\nRRULE:FREQ=YEARLY\nEXDATE;TZID=America/New_York:20270308T193000,20280308T183000");
$eq($timed[0]['excludedYears'] ?? null, [2027], 'C10 timed exceptions match DTSTART in its own time zone and time of day');

echo "\n{$passed} PASS, {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
