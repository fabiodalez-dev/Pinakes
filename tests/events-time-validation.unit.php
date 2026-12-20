<?php
declare(strict_types=1);

/**
 * The event time and date are validated by value, not only by format: "12:60" or
 * "25:00" used to pass the HH:MM pattern and reach the database, where
 * MariaDB in strict mode refused the write with a 500 instead of the form
 * showing its validation error. An empty field is "no time" (NULL), and a
 * valid time with spaces around it is still valid once trimmed.
 *
 * Run: php tests/events-time-validation.unit.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Controllers\EventsController;

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    $checks++;
    echo "OK {$label}\n";
};

foreach (['00:00', '09:30', '12:30', '23:59', '18:45:00', '23:59:59'] as $time) {
    $check(EventsController::isValidEventTime($time), "{$time} is a valid time");
}

foreach (['12:60', '24:00', '25:00', '99:99', '12:30:60', '9:30', '12:3', '12-30', '12:30pm', '', ' 12:30 ', "12:30\n"] as $time) {
    $check(!EventsController::isValidEventTime($time), json_encode($time) . ' is refused');
}

// The controller trims before validating, so the form's " 12:30 " is kept.
$check(EventsController::isValidEventTime(trim(' 12:30 ')), 'a valid time with outer spaces is valid once trimmed');
$check(!EventsController::isValidEventTime(trim(' 12:60 ')), 'an out-of-range time with outer spaces is still refused');

// The date is checked by value too: 2026-02-31 matched the format, and with
// strict SQL the INSERT threw an error 500.
foreach (['2026-02-28', '2028-02-29', '2030-12-31', '1999-01-01'] as $date) {
    $check(EventsController::isValidEventDate($date), "{$date} is a valid date");
}
foreach (['2026-02-31', '2027-02-29', '2026-13-01', '2026-00-10', '2026-04-31', '26-02-01', '2026-2-1', '', "2026-02-28\n", '2026/02/28'] as $date) {
    $check(!EventsController::isValidEventDate($date), json_encode($date) . ' is refused');
}

// Both the create and the update path go through the same check.
$source = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/EventsController.php');
$check(substr_count($source, 'self::isValidEventTime($eventTime)') === 2, 'create and update both validate through isValidEventTime()');
$check(!preg_match('/preg_match\(\'\/\^\\\\d\{2\}:\\\\d\{2\}/', $source), 'no format-only time pattern is left in the controller');
$check(substr_count($source, 'self::isValidEventDate((string) $eventDate)') === 2, 'create and update both validate the date through isValidEventDate()');

echo "SUCCESS {$checks} checks\n";
