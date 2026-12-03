<?php
declare(strict_types=1);

/**
 * Users table: the "Modifica" link is offered exactly on the rows whose edit
 * form opens.
 *
 * The table is drawn in the browser from /api/utenti. It used to decide the
 * link with a rule of its own ("everyone but Staff edits every row"), while
 * the edit form decides with UserRoleAssignment::canEdit(): a custom role
 * edits plain readers only, Staff its own account only. Each row of the API
 * now carries `can_edit`, computed by the server's rule, and the view shows
 * the link from it. Asserted: for every operator kind and every row the list
 * returns, `can_edit` is true exactly when UsersController::editForm() does
 * not answer 403.
 *
 * Run: php tests/users-list-edit-link.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\UsersController;
use App\Controllers\UtentiApiController;
use App\Support\I18n;
use Slim\Psr7\Response as SlimResponse;

$errorLog = tempnam(sys_get_temp_dir(), 'userslink');
ini_set('error_log', (string) $errorLog);
I18n::setLocale('it_IT');

$sandbox = flowsSandbox('userslink', [
    'utenti', 'user_sessions', 'prestiti', 'movimenti_lettore', 'feedback', 'languages', 'system_settings',
    'email_templates', 'email_delivery_outbox', 'registrazione_campi', 'utenti_campi_valori', 'ruoli', 'tipologie_lettore', 'libri',
]);
$db = $sandbox['db'];

try {
    $db->query("INSERT INTO ruoli (nome, permessi) VALUES ('Flows users manager', '[\"backend.access\",\"users.manage\"]')");
    $roleId = (int) $db->insert_id;

    $admin = flowsUser($db, 'ul-admin', 'admin');
    $staff = flowsUser($db, 'ul-staff', 'staff');
    $manager = flowsUser($db, 'ul-manager', 'standard', ['ruolo_id' => (string) $roleId]);
    $reader = flowsUser($db, 'ul-reader');
    $premium = flowsUser($db, 'ul-premium', 'premium');
    $digital = flowsUser($db, 'ul-digital', 'standard', ['accesso_digitale' => '1']);
    $otherRole = flowsUser($db, 'ul-role', 'standard', ['ruolo_id' => (string) $roleId]);

    $sessions = [
        'admin' => ['id' => $admin, 'tipo_utente' => 'admin', 'stato' => 'attivo'],
        'staff' => ['id' => $staff, 'tipo_utente' => 'staff', 'stato' => 'attivo'],
        'custom users manager' => ['id' => $manager, 'tipo_utente' => 'standard', 'stato' => 'attivo',
            'ruolo_id' => $roleId, 'permissions' => ['backend.access', 'users.manage']],
    ];

    foreach ($sessions as $label => $user) {
        flowsSection("As {$label}");
        $_SESSION['user'] = $user;
        $response = (new UtentiApiController())->list(flowsRequest('GET', '/api/utenti', [], [], ['draw' => '1', 'start' => '0', 'length' => '100']), new SlimResponse(), $db);
        $rows = json_decode((string) $response->getBody(), true)['data'] ?? [];
        flowsCheck($rows !== [], "the list answers ({$label})");
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $_SESSION['user'] = $user;
            try {
                $status = (new UsersController())->editForm(flowsRequest('GET', '/admin/users/edit/' . $id), new SlimResponse(), $db, $id)->getStatusCode();
            } catch (\Throwable $e) {
                // Past the permission gate; the page itself is not under test.
                $status = 200;
            }
            $opens = $status !== 403;
            $flag = $row['can_edit'] ?? null;
            flowsCheck($flag === $opens,
                "row {$id} ({$row['tipo_utente']}): link " . ($flag === true ? 'shown' : ($flag === false ? 'hidden' : 'undecided')) . ', form ' . ($opens ? 'opens' : 'answers 403'));
        }
    }
} catch (\Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $sandbox['drop']();
    @unlink((string) $errorLog);
}

flowsFinish();
