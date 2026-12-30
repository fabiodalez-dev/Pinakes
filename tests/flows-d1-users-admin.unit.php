<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — user management in the backend.
 *
 * M4.  Staff may edit only their own account (UsersController::update refuses
 *      the rest with an empty 403), yet "Modifica" was offered on every row of
 *      the list and on every reader record. And the "waiting for approval"
 *      box listed every suspended account: readers the administrator had
 *      suspended or deleted came back as registrations to approve.
 * M5.  The create form stored any password (no length or complexity rule, and
 *      bcrypt silently truncates past 72 bytes) and any string as an email;
 *      create, edit and the reader's own profile left lengths and dates to the
 *      database, which answered with a generic "db error".
 * M3e. Two messages told the operator to "send the invitation again from the
 *      user's record", an action that does not exist.
 *
 * Real controllers and views against a disposable database holding copies of
 * the tables involved; outgoing mail goes to a closed local port.
 *
 * Run: php tests/flows-d1-users-admin.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\ProfileController;
use App\Controllers\UsersController;
use App\Support\I18n;
use Slim\Psr7\Response as SlimResponse;

$errorLog = tempnam(sys_get_temp_dir(), 'flowsd1');
ini_set('error_log', (string) $errorLog);
I18n::setLocale('it_IT');

$sandbox = flowsSandbox('users', [
    'utenti', 'user_sessions', 'prestiti', 'movimenti_lettore', 'feedback', 'languages', 'system_settings', 'plugins', 'plugin_hooks',
    'email_templates', 'email_delivery_outbox', 'registrazione_campi', 'utenti_campi_valori', 'ruoli', 'tipologie_lettore', 'libri', 'import_logs',
]);
$db = $sandbox['db'];

$as = static function (int $id, string $tipo): void {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $_SESSION['user'] = ['id' => $id, 'tipo_utente' => $tipo, 'stato' => 'attivo', 'email' => 'flows-op@example.invalid', 'name' => 'Flows Operator'];
};
$errorOf = static function (\Psr\Http\Message\ResponseInterface $r): string {
    parse_str((string) parse_url($r->getHeaderLine('Location'), PHP_URL_QUERY), $q);
    return (string) ($q['error'] ?? '');
};
$countByEmail = static function (string $email) use ($db): int {
    $stmt = $db->prepare('SELECT COUNT(*) FROM utenti WHERE email = ?');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n;
};

try {
    $admin = flowsUser($db, 'adm', 'admin');
    $staff = flowsUser($db, 'stf', 'staff');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M5. Create form: password policy, email, lengths, dates');
    // ─────────────────────────────────────────────────────────────────────
    $as($admin, 'admin');
    $seq = 0;
    /** Post the create form; 'sospeso' keeps the "account approved" mail out of it. */
    $store = static function (array $over) use ($db, &$seq): array {
        $seq++;
        $email = "flows-new-{$seq}@example.invalid";
        $body = array_merge([
            'nome' => 'Nuovo', 'cognome' => 'Utente', 'email' => $email, 'telefono' => '0123456789', 'indirizzo' => 'Via Flows 3',
            'tipo_utente' => 'standard', 'stato' => 'sospeso', 'password' => 'Passw0rd-ok',
        ], $over);
        $r = (new UsersController())->store(flowsRequest('POST', '/admin/users/store', $body), new SlimResponse(), $db);
        return [$r, (string) $body['email']];
    };

    [$r, $email] = $store([]);
    flowsCheck($countByEmail($email) === 1 && $errorOf($r) === '', 'M5.0 a valid form creates the account', $r->getHeaderLine('Location'));

    foreach ([
        ['abc', 'password_too_short', 'M5.1 a 3-character password is refused'],
        ['passwordsenzanumeri', 'password_needs_upper_lower_number', 'M5.2 a password with no upper case or digit is refused'],
        [str_repeat('Aa1', 30), 'password_too_long', 'M5.3 a password longer than 72 bytes is refused'],
    ] as [$password, $key, $label]) {
        [$r, $email] = $store(['password' => $password]);
        flowsCheck($countByEmail($email) === 0 && $errorOf($r) === $key, $label, 'rows=' . $countByEmail($email) . ' error=' . $errorOf($r));
    }
    [$r, $email] = $store(['email' => 'not-an-address']);
    flowsCheck($countByEmail('not-an-address') === 0 && $errorOf($r) === 'invalid_email', 'M5.4 a string that is not an email address is refused',
        'rows=' . $countByEmail('not-an-address') . ' error=' . $errorOf($r));
    [$r, $email] = $store(['data_nascita' => '2020-13-45']);
    flowsCheck($countByEmail($email) === 0 && $errorOf($r) === 'invalid_date', 'M5.5 an impossible birth date is refused with its own message', $errorOf($r));
    [$r, $email] = $store(['data_scadenza_tessera' => 'domani']);
    flowsCheck($countByEmail($email) === 0 && $errorOf($r) === 'invalid_date', 'M5.6 … and so is a card expiry that is not a date', $errorOf($r));
    [$r, $email] = $store(['cod_fiscale' => str_repeat('X', 17)]);
    flowsCheck($countByEmail($email) === 0 && $errorOf($r) === 'invalid_field', 'M5.7 a tax code longer than its column is refused', $errorOf($r));

    $html = (static function () use ($db): string {
        $_GET = ['error' => 'invalid_email'];
        try {
            return (string) (new UsersController())->createForm(flowsRequest('GET', '/admin/users/create'), new SlimResponse(), $db)->getBody();
        } finally {
            $_GET = [];
        }
    })();
    flowsCheck(preg_match('~role="alert">\s*</div>~', $html) !== 1 && str_contains($html, 'Indirizzo email non valido.'),
        'M5.8 the create form words the new refusals (no empty red box)');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M5. Edit form');
    // ─────────────────────────────────────────────────────────────────────
    $target = flowsUser($db, 'edit');
    $original = flowsUserRow($db, $target) ?? [];
    $update = static function (array $over) use ($db, $target): \Psr\Http\Message\ResponseInterface {
        $row = flowsUserRow($db, $target) ?? [];
        $body = array_merge([
            'nome' => (string) $row['nome'], 'cognome' => (string) $row['cognome'], 'email' => (string) $row['email'],
            'telefono' => '0123456789', 'indirizzo' => 'Via Flows 4', 'tipo_utente' => 'standard', 'stato' => 'attivo',
        ], $over);
        unset($_SESSION['error_message']);
        return (new UsersController())->update(flowsRequest('POST', "/admin/users/update/{$target}", $body), new SlimResponse(), $db, $target);
    };
    foreach ([
        [['email' => 'not-an-address'], 'invalid_email', 'email', 'M5.9 an invalid new email is refused'],
        [['nome' => str_repeat('n', 101)], 'name_too_long', 'nome', 'M5.10 a name longer than 100 characters is refused by name'],
        [['telefono' => str_repeat('1', 21)], 'phone_too_long', 'telefono', 'M5.11 a phone number longer than 20 characters is refused by name'],
        [['data_nascita' => '31/12/1990'], 'invalid_date', 'data_nascita', 'M5.12 a birth date in the wrong format is refused by name'],
        [['data_scadenza_tessera' => '2026-02-30'], 'invalid_date', 'data_scadenza_tessera', 'M5.13 an impossible card expiry is refused by name'],
    ] as [$over, $key, $column, $label]) {
        $before = flowsUserRow($db, $target)[$column] ?? null;
        $r = $update($over);
        flowsCheck((flowsUserRow($db, $target)[$column] ?? null) === $before && $errorOf($r) === $key && is_string($_SESSION['error_message'] ?? null),
            $label, 'error=' . $errorOf($r));
    }
    // An address stored before this rule existed must not make the record uneditable.
    $db->query("UPDATE utenti SET email = 'legacy-address' WHERE id = {$target}");
    $r = $update(['nome' => 'Legacy']);
    flowsCheck((flowsUserRow($db, $target)['nome'] ?? '') === 'Legacy' && $errorOf($r) === '',
        'M5.14 a record whose stored email is not a valid address can still be edited (the address is checked when it changes)', $r->getHeaderLine('Location'));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M5. The reader\'s own profile');
    // ─────────────────────────────────────────────────────────────────────
    $reader = flowsUser($db, 'profile');
    $as($reader, 'standard');
    $profile = static function (array $over) use ($db): \Psr\Http\Message\ResponseInterface {
        $body = array_merge(['nome' => 'Lettore', 'cognome' => 'Profilo', 'telefono' => '0123456789', 'indirizzo' => 'Via Flows 5'], $over);
        return (new ProfileController())->update(flowsRequest('POST', '/profilo/aggiorna', $body), new SlimResponse(), $db);
    };
    $r = $profile(['nome' => str_repeat('n', 101)]);
    flowsCheck($errorOf($r) === 'name_too_long' && mb_strlen((string) (flowsUserRow($db, $reader)['nome'] ?? '')) <= 100, 'M5.15 a name too long is refused by name', $errorOf($r));
    $r = $profile(['data_nascita' => 'ieri']);
    flowsCheck($errorOf($r) === 'invalid_field' && flowsIsNull(flowsUserRow($db, $reader), 'data_nascita'), 'M5.16 a birth date that is not a date is refused, not left to the database', $errorOf($r));
    $r = $profile(['telefono' => str_repeat('1', 21)]);
    flowsCheck($errorOf($r) === 'invalid_field', 'M5.17 … and so is a phone number longer than its column', $errorOf($r));
    $r = $profile(['data_nascita' => '1990-12-31']);
    flowsCheck($errorOf($r) === '' && (flowsUserRow($db, $reader)['data_nascita'] ?? '') === '1990-12-31', 'M5.18 a valid profile is still saved', $r->getHeaderLine('Location'));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M4. "Modifica" is offered only where it works');
    // ─────────────────────────────────────────────────────────────────────
    $other = flowsUser($db, 'other');
    $detailsHas = static function (int $viewer, string $tipo, int $id) use ($db, $as): bool {
        $as($viewer, $tipo);
        $html = (string) (new UsersController())->details(flowsRequest('GET', "/admin/users/details/{$id}"), new SlimResponse(), $db, $id)->getBody();
        return str_contains($html, "/admin/users/edit/{$id}");
    };
    flowsCheck($detailsHas($admin, 'admin', $other), 'M4.1 an administrator sees "Modifica utente" on a reader record');
    flowsCheck(!$detailsHas($staff, 'staff', $other), 'M4.2 staff do not: the edit form would answer 403');
    flowsCheck($detailsHas($staff, 'staff', $staff), 'M4.3 staff see it on their own record, which they may edit');

    /** Per row of the list API (what the page's row renderer draws the link from): id => can_edit. */
    $listEditable = static function (int $viewer, string $tipo) use ($db, $as): array {
        $as($viewer, $tipo);
        $response = (new \App\Controllers\UtentiApiController())->list(flowsRequest('GET', '/api/utenti', [], [], ['start' => '0', 'length' => '500']), new SlimResponse(), $db);
        $out = [];
        foreach ((array) (json_decode((string) $response->getBody(), true)['data'] ?? []) as $row) {
            $out[(int) $row['id']] = $row['can_edit'] ?? null;
        }
        return $out;
    };
    $rows = $listEditable($staff, 'staff');
    flowsCheck(($rows[$staff] ?? null) === true && ($rows[$other] ?? null) === false && count(array_filter($rows, static fn ($v): bool => $v === true)) === 1,
        'M4.4 the list offers staff the edit link on their own account only', json_encode([$staff => $rows[$staff] ?? null, $other => $rows[$other] ?? null]));
    $rows = $listEditable($admin, 'admin');
    flowsCheck($rows !== [] && !in_array(false, $rows, true) && !in_array(null, $rows, true), 'M4.5 … and an administrator on every row', json_encode($rows));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M4. The "waiting for approval" box');
    // ─────────────────────────────────────────────────────────────────────
    $pending = flowsUser($db, 'wait-pending', 'standard', ['stato' => 'sospeso', 'email_verificata' => '0']);
    $deleted = flowsUser($db, 'wait-deleted', 'standard', ['stato' => 'sospeso', 'note_utente' => "nota\n[ELIMINATO IL 2026-11-30 10:00:00]"]);
    $signedIn = flowsUser($db, 'wait-suspended', 'standard', ['stato' => 'sospeso', 'data_ultimo_accesso' => '2026-11-01 09:00:00']);
    $borrower = flowsUser($db, 'wait-borrower', 'standard', ['stato' => 'sospeso']);
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, attivo) VALUES (1, {$borrower}, '2026-01-01', '2026-01-31', 'restituito', 0)");
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    $as($admin, 'admin');
    $html = (string) (new UsersController())->index(flowsRequest('GET', '/admin/users'), new SlimResponse(), $db)->getBody();
    $listed = static fn (int $id): bool => str_contains($html, (string) (flowsUserRow($db, $id)['email'] ?? '#'));
    flowsCheck($listed($pending), 'M4.6 a registration waiting for approval is listed');
    flowsCheck(!$listed($deleted), 'M4.7 an account the administrator deleted (kept suspended for its history) is not');
    flowsCheck(!$listed($signedIn), 'M4.8 nor one that had already signed in before being suspended');
    flowsCheck(!$listed($borrower), 'M4.9 nor one that has loans: it was active once');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M3e. No message promises a "send again" action that does not exist');
    // ─────────────────────────────────────────────────────────────────────
    $_GET = ['invite' => 'failed'];
    $html = (string) (new UsersController())->index(flowsRequest('GET', '/admin/users'), new SlimResponse(), $db)->getBody();
    $_GET = [];
    flowsCheck(str_contains($html, "L'invito non è partito") || str_contains($html, 'L&#039;invito non è partito'), 'M3e.0 the "invitation not sent" notice is shown');
    flowsCheck(!str_contains($html, 'invia di nuovo l') && str_contains($html, 'Password dimenticata'),
        'M3e.1 … and points to «Password dimenticata» instead of a button that is not there');
    // The import report: a real run (upload, start with invitations, one
    // block) whose invitation cannot go out (the sandbox SMTP is a closed
    // port), and the line the report gives for it.
    $adminForImport = flowsUser($db, 'm3e-admin', 'admin');
    $as($adminForImport, 'admin');
    $importer = new \App\Controllers\UserImportController();
    $importCall = static function (string $action, array $json) use ($importer, $db): array {
        $request = flowsRequest('POST', '/admin/users/import/' . $action)
            ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream((string) json_encode($json)));
        $response = $importer->{$action}($request, new SlimResponse(), $db);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    };
    $importEmail = 'flows-m3e-import-' . getmypid() . '@example.invalid';
    $csv = tempnam(sys_get_temp_dir(), 'm3eimp');
    file_put_contents($csv, "nome;cognome;email\nFlows;Import;{$importEmail}\n");
    $upload = $importer->upload(flowsRequest('POST', '/admin/users/import/upload')
        ->withUploadedFiles(['csv_file' => new \Slim\Psr7\UploadedFile($csv, 'm3e.csv', 'text/csv', (int) filesize($csv), UPLOAD_ERR_OK)]), new SlimResponse(), $db);
    $preview = json_decode((string) $upload->getBody(), true);
    $previewId = (string) ($preview['preview_id'] ?? ($_SESSION['user_import']['preview_id'] ?? ''));
    [$startStatus] = $importCall('start', ['preview_id' => $previewId, 'mapping' => [0 => 'nome', 1 => 'cognome', 2 => 'email'], 'send_invites' => true]);
    [$chunkStatus, $result] = $importCall('chunk', ['preview_id' => $previewId, 'start' => 0]);
    @unlink($csv);
    $emailLines = array_values(array_filter((array) ($result['errors'] ?? []), static fn ($e): bool => is_array($e) && ($e['type'] ?? '') === 'email'));
    $reportText = implode(' | ', array_map(static fn (array $e): string => (string) ($e['message'] ?? ''), $emailLines));
    flowsCheck($upload->getStatusCode() === 200 && $startStatus === 200 && $chunkStatus === 200 && ($result['created'] ?? null) === 1 && ($result['invite_failed'] ?? null) === 1,
        'M3e.2 an import whose invitation fails creates the reader and counts the failed invitation', json_encode([$upload->getStatusCode(), $startStatus, $chunkStatus, $result]));
    flowsCheck($reportText !== '' && !str_contains($reportText, 'invialo di nuovo dalla scheda'),
        'M3e.3 … and its report line does not name a "send again from the record" action', $reportText);
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $sandbox['drop']();
    @unlink((string) $errorLog);
}

flowsFinish();
