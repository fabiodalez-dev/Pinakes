<?php
declare(strict_types=1);

/**
 * OpenID Connect sign-in (issue #98): which account an identity gets into,
 * what the groups do to it, and what is stored.
 *
 * Runs on the configured database inside one transaction that is rolled back:
 * no row is left behind. The only thing that stays is the plugin's own table,
 * created by the real ensureSchema().
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';
require dirname(__DIR__) . '/storage/plugins/oidc-login/wrapper.php';

use App\Controllers\AuthController;
use App\Plugins\OidcLogin\AccountLinker;
use App\Plugins\OidcLogin\OidcException;
use App\Support\ConfigStore;
use App\Support\HookManager;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
    $ok ? $passed++ : $failed++;
};
$refused = static function (callable $work, string $reason, string $label) use ($check): void {
    try {
        $work();
        $check(false, $label, 'accepted');
    } catch (OidcException $e) {
        $check($e->reason === $reason, $label, $e->reason . ': ' . $e->getMessage());
    }
};

$settings = hardeningDbSettings();
if ($settings['user'] === '' || $settings['base'] === '') {
    fwrite(STDERR, "FAIL: no database configured — this suite is mandatory\n");
    exit(1);
}
$db = hardeningSandboxConnect($settings['base']);

const ISSUER = 'https://idp.example/realm';

echo "A. Schema\n";
$plugin = new OidcLoginPlugin($db, new HookManager($db));
$check($plugin->ensureSchema()['failed'] === [] && $plugin->ensureSchema()['failed'] === [], 'ensureSchema() is idempotent');
$tables = array_column($db->query("SHOW TABLES LIKE 'oidc%'")->fetch_all(), 0);
sort($tables);
$expected = $plugin->expectedTables();
sort($expected);
$check($tables === $expected, 'expectedTables() names what is created');
$manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/storage/plugins/oidc-login/plugin.json'), true);
$check($manifest['metadata']['optional'] === true, 'the plugin is optional: off until somebody turns it on');

$db->begin_transaction();
register_shutdown_function(static function () use ($db): void {
    try {
        $db->rollback();
    } catch (\Throwable) {
        // the connection is gone, and the transaction with it
    }
});

$run = bin2hex(random_bytes(4));
$user = static fn (string $name, string $type = 'standard', array $extra = []): int => hardeningSeedUser($db, "{$name}-{$run}@example.invalid", 'Passw0rd!', $type, $extra);
$row = static fn (int $id): array => $db->query("SELECT u.*, i.id AS identity_id, i.linked_by, i.subject, a.granted_role FROM utenti u LEFT JOIN oidc_identities i ON i.user_id = u.id LEFT JOIN oidc_accounts a ON a.user_id = u.id WHERE u.id = {$id}")->fetch_assoc();
$claims = static fn (string $subject, string $name, mixed $verified = true, array $extra = []): array => $extra + ['sub' => $subject . $run, 'email' => "{$name}-{$run}@example.invalid", 'email_verified' => $verified];
$linker = new AccountLinker($db);
// Which account and how: the id of the link is only for admit().
$resolve = static fn (mixed ...$args): array => array_diff_key($linker->resolve(...$args), ['identity' => 1]);
$link = static fn (int $id, string $issuer, string $subject) => $linker->linkOwn($id, $issuer, $subject, $linker->unlinkCount($id));
$users = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM utenti')->fetch_row()[0];

echo "B. Both options off\n";
$anna = $user('anna');
$refused(fn () => $linker->resolve(ISSUER, $claims('s-anna', 'anna'), false, false), OidcException::NOT_LINKED, 'same verified address, not linked: refused');

echo "C. Linking by address\n";
foreach (['false' => false, 'missing' => null, 'the text "true"' => 'true', 'the text "false"' => 'false', 'the number 1' => 1] as $label => $value) {
    $refused(fn () => $linker->resolve(ISSUER, $claims('s-anna', 'anna', $value), true, true), OidcException::EMAIL_UNVERIFIED, "email_verified is {$label}: refused");
}
$check($row($anna)['linked_by'] === null, 'nothing was linked meanwhile');
$found = $resolve(ISSUER, ['email' => strtoupper("anna-{$run}@example.invalid")] + $claims('s-anna', 'anna'), true, false);
$check($found === ['user_id' => $anna, 'how' => 'email'] && $row($anna)['linked_by'] === 'email', 'verified address, option on: linked, letter case aside');
$check($resolve(ISSUER, $claims('s-anna', 'moved', false), false, false) === ['user_id' => $anna, 'how' => 'linked'], 'from then on the subject counts, not the address');
$refused(fn () => $linker->resolve(ISSUER, $claims('S-ANNA', 'x', false), false, false), OidcException::NOT_LINKED, 'a subject that differs in letter case is another person');
$refused(fn () => $linker->resolve('https://other.example', $claims('s-anna', 'x', false), false, false), OidcException::NOT_LINKED, 'the same subject at another issuer is another person');
$refused(fn () => $linker->resolve(ISSUER, $claims('s-thief', 'anna'), true, true), OidcException::NOT_LINKED, 'a second identity with the same address does not get in');

$role = $db->query("INSERT INTO ruoli (nome, permessi) VALUES ('oidc-{$run}', '[]')") ? (int) $db->insert_id : 0;
foreach ([
    'administrator' => $user('chief', 'admin'),
    'staff' => $user('clerk', 'staff'),
    'reader with a custom role' => $user('helper', 'standard', ['ruolo_id' => $role]),
    'account whose own address was never verified' => $user('squatter', 'standard', ['email_verificata' => 0]),
] as $label => $id) {
    $name = strstr($row($id)['email'], '-', true);
    $refused(fn () => $linker->resolve(ISSUER, $claims('s-' . $name, $name), true, true), OidcException::NOT_LINKED, "{$label}: never taken over by address");
    $check($row($id)['linked_by'] === null, "{$label}: no link written");
}
$accent = $user('jose');
$count = $users();
$refused(fn () => $linker->resolve(ISSUER, ['email' => "josé-{$run}@example.invalid"] + $claims('s-jose', 'jose'), true, true), OidcException::EMAIL_UNVERIFIED, 'address with a lookalike letter');
$accented = $user('irène');
$refused(fn () => $linker->resolve(ISSUER, $claims('s-irene', 'irene'), true, true), OidcException::NOT_LINKED, 'plain address, the account has the accented one');
$check($row($accented)['linked_by'] === null, 'the accented account is not linked');
$count++;
$check($row($accent)['linked_by'] === null && $users() === $count, 'nothing linked, nothing created');

$db->query("UPDATE utenti SET tipo_utente = 'staff' WHERE id = {$anna}");
$refused(fn () => $linker->resolve(ISSUER, $claims('s-anna', 'anna'), true, true), OidcException::LINK_REQUIRED, 'linked by address, made staff by hand since: refused');
$link($anna, ISSUER, 's-anna' . $run);
$check($linker->resolve(ISSUER, $claims('s-anna', 'anna'), true, true)['user_id'] === $anna, 'until the owner confirms the link while signed in');

echo "D. Linking by the owner\n";
$chief = (int) $db->query("SELECT id FROM utenti WHERE email = 'chief-{$run}@example.invalid'")->fetch_row()[0];
$link($chief, ISSUER, 's-chief' . $run);
$check($linker->resolve(ISSUER, $claims('s-chief', 'x', false), false, false)['user_id'] === $chief, 'an administrator links their own account, no address needed');
$refused(fn () => $link($accent, ISSUER, 's-chief' . $run), OidcException::IDENTITY_TAKEN, 'an identity belongs to one account');
$refused(fn () => $link($chief, ISSUER, 's-chief-2' . $run), OidcException::OTHER_IDENTITY, 'an account has one identity per provider');

echo "E. Creating accounts\n";
$refused(fn () => $linker->resolve(ISSUER, $claims('s-new', 'new'), true, false), OidcException::NOT_LINKED, 'option off: nobody is created');
$approval = (bool) ConfigStore::get('registration.require_admin_approval', true);
$found = $linker->resolve(ISSUER, $claims('s-new', 'new', true, ['given_name' => " Nova\n", 'family_name' => 'Reader', 'groups' => ['bosses'], 'tipo_utente' => 'admin']), false, true);
$new = $row($found['user_id']);
$check($found['how'] === 'created' && $new['tipo_utente'] === 'standard' && $new['nome'] === 'Nova' && $new['cognome'] === 'Reader' && $new['linked_by'] === 'created', 'created as an ordinary reader');
$check($new['stato'] === ($approval ? 'sospeso' : 'attivo') && (int) $new['email_verificata'] === 1, 'state follows the approval of registrations', (string) $new['stato']);
$check(AuthController::signInRefusal(['stato' => 'sospeso'] + $new, 'x') === 'account_suspended', 'not approved yet: not let in');
$check((int) $new['privacy_accettata'] === 0, 'no consent is invented');
$check($resolve(ISSUER, $claims('s-new', 'new'), false, true) === ['user_id' => (int) $new['id'], 'how' => 'linked'], 'the second time it is found, not created again');

echo "F. Groups\n";
$map = ['premium' => ['family'], 'staff' => ['residents'], 'admin' => ['bosses']];
$apply = static function (int $id, array $groups, bool $admin = false, bool $revert = true) use ($linker, $map, $row): array {
    $linker->admit($id, (int) $row($id)['identity_id'], $groups, $map, $admin, $revert);
    return [$row($id)['tipo_utente'], $row($id)['granted_role']];
};
$linked = static function (string $name, string $type = 'standard', array $extra = []) use ($user, $link, $run): int {
    $id = $user($name, $type, $extra);
    $link($id, ISSUER, "s-{$name}" . $run);
    return $id;
};
$reader = $user('reader', 'standard', ['ruolo_id' => $role, 'accesso_digitale' => 1]);
$link($reader, ISSUER, 's-reader' . $run);
$check($apply($reader, ['family']) === ['premium', 'premium'], 'family makes premium');
$check((int) $row($reader)['ruolo_id'] === $role, 'a custom role stays with a reader');
$check($apply($reader, ['residents']) === ['staff', 'staff'], 'residents make staff');
$check($row($reader)['ruolo_id'] === null && (int) $row($reader)['accesso_digitale'] === 0, 'staff has neither custom role nor digital-only access');
$check($apply($reader, ['residents', 'bosses']) === ['staff', 'staff'], 'administrator without the switch: no');
$check($apply($reader, [], false, false) === ['staff', 'staff'], 'group gone, setting "keep"');
$check($apply($reader, []) === ['standard', null], 'group gone, setting "revert"');
$check((int) $row($reader)['ruolo_id'] === $role && (int) $row($reader)['accesso_digitale'] === 1, 'the custom role and the digital access put aside come back');
$db->query("UPDATE utenti SET ruolo_id = NULL WHERE id = {$reader}");

$apply($reader, ['residents']);
$db->query("UPDATE oidc_identities SET linked_by = 'email' WHERE user_id = {$reader}");
$check($linker->resolve(ISSUER, $claims('s-reader', 'reader'), true, false)['user_id'] === $reader, 'a type given by the group does not break a link made by address');
$linker->unlink($reader, true);
$check($row($reader)['tipo_utente'] === 'standard' && $linker->linkState($reader, ISSUER) === 'none', 'unlinking does not keep the type of the group');

echo "G. The last administrator\n";
$db->query("UPDATE utenti SET stato = 'sospeso' WHERE tipo_utente = 'admin'");
$boss = $user('boss');
$link($boss, ISSUER, 's-boss' . $run);
$check($apply($boss, ['bosses'], true) === ['admin', 'admin'], 'administrator through a group, switch on');
$check($apply($boss, [], true) === ['admin', 'admin'], 'group gone, but nobody else could administer: kept');
$user('ghost', 'admin', ['email_verificata' => 0]);
$check($apply($boss, [], true) === ['admin', 'admin'], 'an administrator who cannot sign in does not count');
$linker->unlink($boss, true);
$check($row($boss)['tipo_utente'] === 'admin' && $linker->linkState($boss, ISSUER) === 'none', 'unlinking does not demote the last administrator either');
$link($boss, ISSUER, 's-boss' . $run);
$user('other', 'admin');
$check($apply($boss, [], true) === ['standard', null], 'with another active administrator the type goes away, even after unlinking and linking again');

echo "G2. Types set by a person\n";
$blank = ['ruolo_id' => null, 'accesso_digitale' => 0];
$vip = $linked('vip', 'premium');
$check($apply($vip, ['residents']) === ['staff', 'staff'] && $apply($vip, []) === ['premium', null], 'premium by hand, staff by group: back to premium');
$clerk2 = $linked('clerk2', 'staff');
$check($apply($clerk2, ['bosses'], true) === ['admin', 'admin'] && $apply($clerk2, [], true) === ['staff', null], 'staff by hand, administrator by group: back to staff');
$apply($vip, ['residents']);
$plugin->typeChangedByHand($blank, $vip, 'staff', false, true);
$check($apply($vip, []) === ['staff', null], 'the same type chosen again by a person stays when the group goes');
$form = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/UsersController.php');
$check(preg_match("/Hooks::apply\\('user\\.type\\.changed'.+?!is_array\\(\\\$fields\\).+?throw new.+?\\\$stmt->execute\\(\\);/s", $form) === 1, 'the user form says so in the transaction of the edit, and stops when it is not recorded');

echo "G2b. Types chosen by the holder of the account\n";
$self = $linked('self');
$apply($self, ['residents']);
// As the user form does: the fields that come back go into the same write.
$chooses = static function (int $id, string $type, ?array $sent = null) use ($plugin, $db, $blank): void {
    $fields = $plugin->typeChangedByHand($sent ?? $blank, $id, $type, true, $sent !== null);
    $db->query("UPDATE utenti SET tipo_utente = '{$type}', ruolo_id = " . ($fields['ruolo_id'] ?? 'NULL') . ", accesso_digitale = {$fields['accesso_digitale']} WHERE id = {$id}");
};
$chooses($self, 'premium');
$check($apply($self, []) === ['standard', null], 'staff by group who picks premium for themselves: gone with the group');
$apply($self, ['residents']);
$chooses($self, 'standard');
$check($row($self)['granted_role'] === null && $apply($self, []) === ['standard', null], 'back to what they were: nothing left to take back');
$self2 = $linked('self2', 'staff');
$apply($self2, ['bosses'], true);
$chooses($self2, 'premium');
$check($apply($self2, []) === ['premium', null], 'staff by hand who steps down: stays there, the group gone does not raise them again');

$powers = static fn (int $id): array => [$row($id)['tipo_utente'], (int) $row($id)['ruolo_id'], (int) $row($id)['accesso_digitale']];
$self3 = $linked('self3', 'standard', ['ruolo_id' => $role, 'accesso_digitale' => 1]);
$apply($self3, ['residents']);
$chooses($self3, 'standard');
$check($powers($self3) === ['standard', $role, 1], 'back to a reader\'s type: the custom role and the digital access come back too', json_encode($powers($self3)));
$apply($self3, ['residents']);
$chooses($self3, 'premium');
$check($powers($self3) === ['premium', $role, 1], 'also with a higher reader\'s type');
$check($apply($self3, []) === ['standard', null] && $powers($self3) === ['standard', $role, 1], 'and stay when that one goes with the group');
$db->query("UPDATE utenti SET ruolo_id = NULL WHERE id = {$self3}");
$apply($self3, ['residents']);
$chooses($self3, 'standard', ['ruolo_id' => $role, 'accesso_digitale' => 0]);
$check($powers($self3) === ['standard', $role, 0], 'what the form was given on purpose wins');
$db->query("UPDATE utenti SET accesso_digitale = 1 WHERE id = {$self3}");
$apply($self3, ['residents']);
$check($plugin->showPutAside($blank, $self3) === ['ruolo_id' => $role, 'accesso_digitale' => 1], 'the form of an administrator shows what was put aside');
$check($plugin->keepPutAside(true, $self3, ['ruolo_id' => $role, 'accesso_digitale' => 0]) === true && $plugin->showPutAside($blank, $self3) === ['ruolo_id' => $role, 'accesso_digitale' => 0], 'changed there with the type left as it is, the change is kept');
$check($apply($self3, []) === ['standard', null] && $powers($self3) === ['standard', $role, 0], 'and is what comes back when the group goes');
$plugin->keepPutAside(true, $self3, ['ruolo_id' => null, 'accesso_digitale' => 1]);
$check($plugin->showPutAside($blank, $self3) === $blank && $powers($self3) === ['standard', $role, 0], 'an account with nothing aside gets nothing aside');
$apply($self3, ['residents']);
$chooses($self3, 'standard', $blank);
$check($powers($self3) === ['standard', 0, 0], 'and emptied there, it does not come back');
$check($plugin->showPutAside($blank, $self3) === $blank, 'nothing aside: the form shows the account as it is');

echo "G3. Closing the way the types came from\n";
[$a, $b, $c] = [$linked('wa'), $linked('wb'), $linked('wc', 'staff')];
$apply($a, ['residents']);
$apply($b, ['family']);
$linker->withdrawExcept(['premium']);
$check([$row($a)['tipo_utente'], $row($b)['tipo_utente'], $row($c)['tipo_utente']] === ['standard', 'premium', 'staff'], 'list of one type emptied: only that type is taken back');
$linker->withdrawExcept([]);
$check([$row($b)['tipo_utente'], $row($c)['tipo_utente']] === ['standard', 'staff'], 'all closed: the rest too, never a type set by hand');

echo "G4. Unlinking\n";
$gone = $user('gone');
$linker->resolve(ISSUER, $claims('s-gone', 'gone'), true, false);
$before = $linker->unlinkCount($gone);
$oldLink = (int) $row($gone)['identity_id'];
$linker->unlink($gone, true);
$refused(fn () => $linker->resolve(ISSUER, $claims('s-gone', 'gone'), true, true), OidcException::NOT_LINKED, 'the address alone does not link again what the owner unlinked');
$refused(fn () => $linker->linkOwn($gone, ISSUER, 's-gone' . $run, $before), OidcException::STATE, 'a link asked for before "unlink" does not land after it');
$refused(fn () => $linker->admit($gone, $oldLink, ['residents'], $map, false, true), OidcException::NOT_LINKED, 'nor does a sign-in that had already found the link');
$check($row($gone)['tipo_utente'] === 'standard', 'and it gives no type');
$link($gone, ISSUER, 's-gone' . $run);
$check($linker->resolve(ISSUER, $claims('s-gone', 'gone'), false, false)['user_id'] === $gone, 'the owner can link it again');
$refused(fn () => $linker->admit($gone, $oldLink, ['residents'], $map, false, true), OidcException::NOT_LINKED, 'which does not revive a sign-in that began with the link removed');
$check($plugin->unlinkOnReset([], $gone, ['another'], ['oidc-login']) === [] && $linker->linkState($gone, ISSUER) === 'linked', 'password reset: the link stays when its holder does not ask');
$check($plugin->unlinkOnReset(['another'], $gone, ['oidc-login'], ['oidc-login']) === ['another', 'oidc-login'] && $linker->linkState($gone, ISSUER) === 'none', 'and goes when they do');

echo "G5. A link by address and a custom role\n";
$weak = $user('weak');
$linker->resolve(ISSUER, $claims('s-weak', 'weak'), true, false);
$apply($weak, ['family']);
$check($linker->linkState($weak, rtrim(ISSUER, '/') . '/') === 'linked' && $linker->linkState($weak, 'https://other.example') === 'confirm', 'profile: linked, or to be made again after a change of provider');
$db->query("UPDATE utenti SET ruolo_id = {$role} WHERE id = {$weak}");
$refused(fn () => $linker->resolve(ISSUER, $claims('s-weak', 'weak'), true, false), OidcException::LINK_REQUIRED, 'premium by group with a custom role by hand: refused');
$check($linker->linkState($weak, ISSUER) === 'confirm', 'and the profile offers to confirm the link');
$link($weak, ISSUER, 's-weak' . $run);
$check($linker->linkState($weak, ISSUER) === 'linked' && $linker->linkState($accent, ISSUER) === 'none', 'after which it is an ordinary link');

echo "G6. Powers given by hand while a sign-in is on its way\n";
$raised = $user('raised');
$found = $linker->resolve(ISSUER, $claims('s-raised', 'raised'), true, false);
$db->query("UPDATE utenti SET tipo_utente = 'staff' WHERE id = {$raised}");
$refused(fn () => $linker->admit($raised, $found['identity'], ['bosses'], $map, true, true), OidcException::LINK_REQUIRED, 'a link by address does not reach them, not even through a higher group');
$check($row($raised)['tipo_utente'] === 'staff' && $row($raised)['granted_role'] === null, 'and the type stays as the librarian left it');

echo "H. Refusals shared with the password form\n";
$ok = ['id' => 1, 'stato' => 'attivo', 'email_verificata' => 1];
foreach ([['stato' => 'sospeso'], ['stato' => 'scaduto'], ['email_verificata' => 0]] as $change) {
    $account = $change + $ok;
    $check(AuthController::signInRefusal($account, 'x') !== null && !AuthController::canSignIn($account), 'refused: ' . json_encode($change));
}
$check(AuthController::signInRefusal($ok, 'x') === null, 'active and verified: let in');

echo "I. The secret\n";
$controller = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/PluginController.php');
$check(preg_match("/'oidc-login'\\) \\{\\s+unset\\(\\\$settings\\['client_secret'\\]\\);/", $controller) === 1, 'never handed to the plugin list page');

echo "J. The answer does not wait for the mail server\n";
// On mod_php and CGI the browser leaves only a length-delimited answer while
// the notice is sent; both ways back must be one.
App\Support\AfterResponse::useSapiForTests('apache2handler');
$back = static fn (string $way, mixed ...$args): \Psr\Http\Message\ResponseInterface => (new ReflectionMethod(OidcLoginPlugin::class, $way))->invoke(null, new \Slim\Psr7\Response(), ...$args);
foreach (['toLogin' => ['oidc_state'], 'toProfile' => [true, 'linked']] as $way => $args) {
    $answer = $back($way, ...$args);
    $check($answer->getStatusCode() === 302 && $answer->getHeaderLine('Content-Length') === '0' && $answer->getHeaderLine('Connection') === 'close', "{$way}() ends by its length under mod_php");
}
App\Support\AfterResponse::useSapiForTests(null);

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
