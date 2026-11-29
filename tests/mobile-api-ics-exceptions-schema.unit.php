<?php
declare(strict_types=1);

/**
 * Mobile API, calendar import (ICS) on a database whose update has not run
 * yet: calendario_chiusure exists but has no eccezioni_annuali column
 * (0.9.7-beta.2). A file that carries a moved occurrence of a yearly closure
 * cannot be stored there, and the web action refuses it with a flash message.
 *
 *   A. The API answers that refusal as 409 schema_not_ready — the code every
 *      other "run the database update first" refusal of the calendar has —
 *      not as a 422 on the uploaded file, which would tell the operator that
 *      the file is wrong. Nothing is inserted.
 *   B. The same file on the updated database is imported (control: the
 *      refusal of A comes from the missing column and from nothing else).
 *   C. The message of A exists in every bundled catalogue, so a non-Italian
 *      operator does not read Italian.
 *
 * The missing column is played by the connection: the one lookup
 * LibraryCalendar::hasAnnualExceptionsColumn() runs finds nothing. The schema
 * of the database is not touched.
 *
 * Runs against the REAL database of the checkout and only touches rows it
 * creates (descriptions containing zzicx).
 *
 * Run: php tests/mobile-api-ics-exceptions-schema.unit.php
 */

use App\Plugins\MobileApi\Staff090\Controllers\ClosuresCalendarController;
use App\Plugins\MobileApi\Support\AppAuthMiddleware;
use App\Support\DateHelper;
use App\Support\Features;
use App\Support\LibraryCalendar;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'App\\Plugins\\MobileApi\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/storage/plugins/mobile-api/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
// DelegationOutcome lives in Delegation.php.
require_once $root . '/storage/plugins/mobile-api/src/Support/Delegation.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$env = [];
foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) as $line) {
    if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim(trim($value), "\"'");
}

/** A connection that can answer "the eccezioni_annuali column is not there". */
final class ExceptionsColumnDb extends mysqli
{
    public bool $columnMissing = false;

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if ($this->columnMissing && preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+`?calendario_chiusure`?\s/i', $query) === 1
            && str_contains($query, 'eccezioni_annuali')) {
            $query = str_replace('eccezioni_annuali', 'zzicx_no_such_column', $query);
        }

        return parent::query($query, $result_mode);
    }
}

$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
try {
    $db = $socket !== '' && file_exists($socket)
        ? new ExceptionsColumnDb(null, getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''), getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? '')), getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? ''), 0, $socket)
        : new ExceptionsColumnDb(getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'), getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''), getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? '')), getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? ''), (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)));
    $db->set_charset('utf8mb4');
    DateHelper::synchronizeDatabaseSession($db);
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: database unreachable: {$e->getMessage()}\n");
    exit(1);
}
try {
    $ready = LibraryCalendar::hasAnnualExceptionsColumn($db);
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: the calendar schema is missing on this database: {$e->getMessage()}\n");
    exit(1);
}
if (!$ready) {
    fwrite(STDERR, "FAIL: calendario_chiusure.eccezioni_annuali is missing on this database: run the 0.9.7-beta.2 migration\n");
    exit(1);
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    $_SESSION = [];
}
// The operator: an administrator of this run's own (a database built from
// schema.sql has no user 1).
$operatorTag = 'zzicxop' . bin2hex(random_bytes(3));
$opStmt = $db->prepare(
    "INSERT INTO utenti (nome, cognome, email, password, codice_tessera, tipo_utente, stato, email_verificata) VALUES ('Op', 'Zz', ?, 'x', ?, 'admin', 'attivo', 1)"
);
$opEmail = $operatorTag . '@example.test';
$opStmt->bind_param('ss', $opEmail, $operatorTag);
$opStmt->execute();
$operatorId = (int) $db->insert_id;
$opStmt->close();
// The core action is reserved to Permissions::mayConfigure().
$_SESSION['user'] = ['id' => $operatorId, 'tipo_utente' => 'admin', 'stato' => 'attivo'];
Features::override('closures_calendar', true);

$run = 'zzicx' . bin2hex(random_bytes(3));
$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . PHP_EOL;
    $ok ? $passed++ : $failed++;
};
$rows = static function () use ($db, $run): int {
    $like = "%{$run}%";
    $stmt = $db->prepare('SELECT COUNT(*) FROM calendario_chiusure WHERE descrizione LIKE ?');
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $count = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $count;
};
$payload = static function (\Psr\Http\Message\ResponseInterface $r): array {
    $r->getBody()->rewind();
    return (array) json_decode((string) $r->getBody(), true);
};

register_shutdown_function(static function () use ($db, $run, $operatorId): void {
    Features::resetOverrides();
    $db->columnMissing = false;
    try {
        $like = "%{$run}%";
        $stmt = $db->prepare('DELETE FROM calendario_chiusure WHERE descrizione LIKE ?');
        $stmt->bind_param('s', $like);
        $stmt->execute();
        $stmt->close();
        $db->query('DELETE FROM utenti WHERE id = ' . $operatorId);
    } catch (Throwable $e) {
        fwrite(STDERR, "cleanup: {$e->getMessage()}\n");
    }
});

// A yearly closure whose 2099 occurrence was moved: the series has to store
// 2099 as an exception year.
$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
    . "BEGIN:VEVENT\r\nUID:{$run}@unit\r\nDTSTART;VALUE=DATE:20980821\r\nRRULE:FREQ=YEARLY\r\nSUMMARY:Serie {$run}\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:{$run}@unit\r\nRECURRENCE-ID;VALUE=DATE:20990821\r\nDTSTART;VALUE=DATE:20990824\r\nSUMMARY:Spostata {$run}\r\nEND:VEVENT\r\n"
    . "END:VCALENDAR\r\n";
$events = LibraryCalendar::parseIcs($ics);
$check(array_filter($events, static fn (array $event): bool => !empty($event['excludedYears'])) !== [], 'the file carries an exception year (precondition)');

$import = static function () use ($db, $ics, $operatorId): \Psr\Http\Message\ResponseInterface {
    $stream = (new StreamFactory())->createStream($ics);
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/staff/calendar/import-ics')
        ->withParsedBody(['branch_id' => ''])
        ->withUploadedFiles(['ics_file' => new UploadedFile($stream, 'closures.ics', 'text/calendar', strlen($ics), UPLOAD_ERR_OK)])
        ->withAttribute(AppAuthMiddleware::ATTR_USER, ['id' => $operatorId]);

    return (new ClosuresCalendarController($db))->importIcs($request, new Response());
};

// ── A. Database not updated yet ───────────────────────────────────────────────
echo "A. The exceptions column is missing\n";
$db->columnMissing = true;
$check(LibraryCalendar::hasAnnualExceptionsColumn($db) === false, 'the connection reports the column as missing (precondition)');
$refused = $import();
$db->columnMissing = false;
$body = $payload($refused);
$check(
    $refused->getStatusCode() === 409 && ($body['error']['code'] ?? null) === 'schema_not_ready',
    'the import is refused as 409 schema_not_ready (got HTTP ' . $refused->getStatusCode() . ' ' . json_encode($body['error']['code'] ?? null) . ')'
);
$check(($body['error']['message'] ?? '') === __("Esegui prima l'aggiornamento del database."), 'the message asks for the database update');
$check($rows() === 0, 'nothing was inserted');

// ── B. Database updated ───────────────────────────────────────────────────────
echo "B. The exceptions column is there\n";
$accepted = $import();
$body = $payload($accepted);
$check($accepted->getStatusCode() === 200 && ($body['data']['added'] ?? null) === 2, 'the same file is imported: 2 closures (got HTTP ' . $accepted->getStatusCode() . ')');
$check($rows() === 2, 'both rows are stored');

// ── C. Catalogues ─────────────────────────────────────────────────────────────
echo "C. The message is translated\n";
$key = "Esegui prima l'aggiornamento del database.";
foreach (['it_IT', 'en_US', 'de_DE', 'fr_FR', 'da_DK'] as $locale) {
    $catalogue = (array) json_decode((string) file_get_contents("{$root}/locale/{$locale}.json"), true);
    $text = $catalogue[$key] ?? null;
    $check(
        is_string($text) && $text !== '' && ($locale === 'it_IT' ? $text === $key : $text !== $key),
        "{$locale} has the message" . ($locale === 'it_IT' ? '' : ' in its own language')
    );
}

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
