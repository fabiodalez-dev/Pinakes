<?php
declare(strict_types=1);

/**
 * The last-administrator guard of the user edit form decides on the row as
 * it is under lock, not as it was read when the request started.
 *
 * UsersController::update() read the edited account outside any transaction
 * and decided from that read whether the edit takes an administrator out of
 * the set that can sign in. If, between that read and the save, another
 * request promoted the edited account to administrator and demoted the only
 * other one, the guard was skipped: the save turned the account back into a
 * reader and the installation was left without an administrator.
 *
 * The interleaving is reproduced with a connection whose prepare() runs a
 * hook on a second connection just before the edit's UPDATE is prepared,
 * i.e. after the initial read and before the transaction.
 *
 * Run: php tests/users-last-admin-stale-read.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\UsersController;
use App\Support\I18n;
use Slim\Psr7\Response as SlimResponse;

I18n::setLocale('it_IT');
$sandbox = flowsSandbox('lastadminrace', [
    'utenti', 'user_sessions', 'prestiti', 'movimenti_lettore', 'feedback', 'languages', 'system_settings', 'plugins', 'plugin_hooks',
    'email_templates', 'email_delivery_outbox', 'registrazione_campi', 'utenti_campi_valori', 'ruoli', 'tipologie_lettore', 'libri',
]);
$db = $sandbox['db'];

$s = hardeningDbSettings();
$useSocket = $s['socket'] !== '' && file_exists($s['socket']);
$racing = new class (
    $useSocket ? 'localhost' : ($s['host'] !== '' ? $s['host'] : '127.0.0.1'),
    $s['user'],
    $s['pass'],
    $sandbox['name'],
    $useSocket ? 0 : $s['port'],
    $useSocket ? $s['socket'] : null
) extends mysqli {
    public ?Closure $beforeSave = null;
    /** delete(): runs just before the row lock of the transaction is prepared */
    public ?Closure $beforeDeleteLock = null;
    public function prepare(string $query): mysqli_stmt|false
    {
        if ($this->beforeSave !== null && preg_match('/^\s*UPDATE\s+utenti\s+SET\s+nome\b/i', $query) === 1) {
            $hook = $this->beforeSave;
            $this->beforeSave = null;
            $hook();
        }
        if ($this->beforeDeleteLock !== null && preg_match('/^\s*SELECT\b.*\bFROM\s+utenti\s+WHERE\s+id\s*=\s*\?\s+FOR\s+UPDATE/is', $query) === 1) {
            $hook = $this->beforeDeleteLock;
            $this->beforeDeleteLock = null;
            $hook();
        }
        return parent::prepare($query);
    }
};
$racing->set_charset('utf8mb4');

try {
    $adminA = flowsUser($db, 'admin-a', 'admin');
    $readerB = flowsUser($db, 'reader-b', 'standard');
    $operator = flowsUser($db, 'operator', 'staff');
    $_SESSION['user'] = ['id' => $adminA, 'tipo_utente' => 'admin', 'stato' => 'attivo', 'email' => 'op@example.invalid', 'name' => 'Op'];

    flowsSection('A. promotion and demotion land between the read and the save');
    $row = flowsUserRow($db, $readerB) ?? [];
    $racing->beforeSave = static function () use ($db, $readerB, $adminA): void {
        // Another request: B becomes an administrator, then A stops being one.
        $db->query("UPDATE utenti SET tipo_utente = 'admin' WHERE id = {$readerB}");
        $db->query("UPDATE utenti SET tipo_utente = 'standard' WHERE id = {$adminA}");
    };
    $body = [
        'nome' => (string) $row['nome'], 'cognome' => (string) $row['cognome'], 'email' => (string) $row['email'],
        'telefono' => '0123456789', 'indirizzo' => 'Via Flows 4', 'tipo_utente' => 'standard', 'stato' => 'attivo',
    ];
    unset($_SESSION['error_message']);
    $r = (new UsersController())->update(flowsRequest('POST', "/admin/users/update/{$readerB}", $body), new SlimResponse(), $racing, $readerB);
    $admins = (int) $db->query("SELECT COUNT(*) FROM utenti WHERE tipo_utente = 'admin' AND stato = 'attivo' AND email_verificata = 1")->fetch_row()[0];
    flowsCheck($admins === 1, 'A.1 an administrator who can sign in is left', "admins={$admins}");
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'error=last_admin'), 'A.2 the edit is refused as "last administrator"', $r->getHeaderLine('Location'));
    flowsCheck((flowsUserRow($db, $readerB)['tipo_utente'] ?? '') === 'admin', 'A.3 B is still the administrator');

    flowsSection('B. control: demoting one of two administrators still works');
    $db->query("UPDATE utenti SET tipo_utente = 'admin' WHERE id = {$adminA}");
    $r = (new UsersController())->update(flowsRequest('POST', "/admin/users/update/{$readerB}", $body), new SlimResponse(), $racing, $readerB);
    flowsCheck((flowsUserRow($db, $readerB)['tipo_utente'] ?? '') === 'standard', 'B.1 B is demoted', $r->getHeaderLine('Location'));

    flowsSection('C. the account is reactivated between the read and the save of a suspension');
    // The form was opened on a suspended account and is saved as suspended
    // (e.g. to fix a phone number). Meanwhile another request reactivates the
    // account and the person signs in with "remember me". This save takes an
    // ACTIVE account out of 'attivo': its devices must go, like any suspension.
    $readerC = flowsUser($db, 'reader-c', 'standard', ['stato' => 'sospeso']);
    $rowC = flowsUserRow($db, $readerC) ?? [];
    $racing->beforeSave = static function () use ($db, $readerC): void {
        $db->query("UPDATE utenti SET stato = 'attivo' WHERE id = {$readerC}");
        $db->query("INSERT INTO user_sessions (utente_id, token_hash, expires_at) VALUES ({$readerC}, SHA2('c-device', 256), NOW() + INTERVAL 30 DAY)");
    };
    $bodyC = [
        'nome' => (string) $rowC['nome'], 'cognome' => (string) $rowC['cognome'], 'email' => (string) $rowC['email'],
        'telefono' => '0123456780', 'indirizzo' => 'Via Flows 5', 'tipo_utente' => 'standard', 'stato' => 'sospeso',
    ];
    $r = (new UsersController())->update(flowsRequest('POST', "/admin/users/update/{$readerC}", $bodyC), new SlimResponse(), $racing, $readerC);
    flowsCheck((flowsUserRow($db, $readerC)['stato'] ?? '') === 'sospeso', 'C.1 the account is saved as suspended', $r->getHeaderLine('Location'));
    $openDevices = (int) $db->query("SELECT COUNT(*) FROM user_sessions WHERE utente_id = {$readerC} AND is_revoked = 0")->fetch_row()[0];
    flowsCheck($openDevices === 0, 'C.2 the device signed in meanwhile is signed out', "open remember-me rows={$openDevices}");

    flowsSection('D. delete: promotion and demotion land between the read and the transaction');
    // A is the only administrator again; the target D starts as a reader.
    $db->query("UPDATE utenti SET tipo_utente = 'admin', stato = 'attivo', email_verificata = 1 WHERE id = {$adminA}");
    $readerD = flowsUser($db, 'reader-d', 'standard');
    $racing->beforeDeleteLock = static function () use ($db, $readerD, $adminA): void {
        // Another request: D becomes an administrator, then A stops being one.
        $db->query("UPDATE utenti SET tipo_utente = 'admin' WHERE id = {$readerD}");
        $db->query("UPDATE utenti SET tipo_utente = 'standard' WHERE id = {$adminA}");
    };
    $r = (new UsersController())->delete(flowsRequest('POST', "/admin/users/delete/{$readerD}", [], ['Accept' => 'application/json']), new SlimResponse(), $racing, $readerD);
    $rowD = flowsUserRow($db, $readerD);
    $admins = (int) $db->query("SELECT COUNT(*) FROM utenti WHERE tipo_utente = 'admin' AND stato = 'attivo' AND email_verificata = 1")->fetch_row()[0];
    flowsCheck($r->getStatusCode() === 409, 'D.1 the delete is refused as "last administrator"', 'HTTP ' . $r->getStatusCode() . ' ' . (string) $r->getBody());
    flowsCheck(is_array($rowD) && ($rowD['stato'] ?? '') === 'attivo' && $admins === 1, 'D.2 D is still there, an administrator who can sign in', "admins={$admins} row=" . json_encode(is_array($rowD) ? ['tipo' => $rowD['tipo_utente'], 'stato' => $rowD['stato']] : null));
} finally {
    $racing->close();
    ($sandbox['drop'])();
}

flowsFinish();
