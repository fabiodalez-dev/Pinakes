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
    'utenti', 'user_sessions', 'prestiti', 'movimenti_lettore', 'feedback', 'languages', 'system_settings',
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
    public function prepare(string $query): mysqli_stmt|false
    {
        if ($this->beforeSave !== null && preg_match('/^\s*UPDATE\s+utenti\s+SET\s+nome\b/i', $query) === 1) {
            $hook = $this->beforeSave;
            $this->beforeSave = null;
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
} finally {
    $racing->close();
    ($sandbox['drop'])();
}

flowsFinish();
