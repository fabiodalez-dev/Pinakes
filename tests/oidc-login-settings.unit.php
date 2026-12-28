<?php
declare(strict_types=1);

/**
 * OpenID Connect sign-in (issue #98): saving the settings and turning the
 * plugin off, against sign-ins under way and against a failure half way.
 *
 * In a disposable database: withdrawing types touches every account, and the
 * failure needs a second connection that sees committed rows.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';
require dirname(__DIR__) . '/storage/plugins/oidc-login/wrapper.php';

use App\Plugins\OidcLogin\AccountLinker;
use App\Plugins\OidcLogin\OidcException;
use App\Support\HookManager;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
    $ok ? $passed++ : $failed++;
};
$reason = static function (callable $work): string {
    try {
        $work();
        return 'accepted';
    } catch (OidcException $e) {
        return $e->reason;
    }
};

$_ENV['PLUGIN_ENCRYPTION_KEY'] = bin2hex(random_bytes(16));
$sandbox = hardeningSandboxDb('oidc');
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured — this suite is mandatory\n");
    exit(1);
}
register_shutdown_function($sandbox['drop']);
$db = $sandbox['db'];
$db->query('SET SESSION innodb_lock_wait_timeout = 1');

const A = 'https://a.example/realm';
const B = 'https://b.example/realm';

$db->query("INSERT INTO plugins (name, display_name, version, is_active, path, main_file, installed_at) VALUES ('oidc-login', 'OIDC', '1.0.0', 1, 'oidc-login', 'wrapper.php', NOW())");
$pluginId = (int) $db->insert_id;
$plugin = new OidcLoginPlugin($db, new HookManager($db));
$plugin->setPluginId($pluginId);
$plugin->onInstall();
$verifyIssuer = new ReflectionMethod($plugin, 'checkAnswerIssuer');
$discovery = ['issuer' => A, 'authorization_response_iss_parameter_supported' => true];
foreach ([A => 'accepted', B => OidcException::STATE, '' => OidcException::STATE] as $answer => $expected) {
    $query = $answer === '' ? [] : ['iss' => $answer];
    $check($reason(static fn () => $verifyIssuer->invoke($plugin, $query, $discovery)) === $expected, "issuer promised by discovery, received '$answer'");
}
$check($plugin->hasSettingsPage() && is_file($plugin->getSettingsViewPath()), 'settings view is available after installation');
$check(!$plugin->testConnection()['ok'], 'a connection cannot be tested without provider settings');
$app = Slim\Factory\AppFactory::create();
$plugin->registerRoutes($app);
$routes = [];
foreach ($app->getRouteCollector()->getRoutes() as $route) {
    $routes[$route->getPattern()] = $route->getMethods();
}
foreach (['start' => 'GET', 'callback' => 'GET', 'link' => 'POST', 'unlink' => 'POST'] as $action => $verb) {
    $check(($routes["/auth/oidc/$action"] ?? []) === [$verb], "OIDC $action accepts only $verb");
}
$check($plugin->loginErrorMessage('fallback', 'oidc_' . OidcException::STATE) !== 'fallback'
    && $plugin->loginErrorMessage('fallback', 'external') === 'fallback', 'only OIDC failures change the login message');
$_SESSION['oidc_id_token'] = ['token' => 'previous'];
$plugin->forgetProviderSession();
$check(!isset($_SESSION['oidc_id_token']), 'new password sign-in clears old provider session');
$check(str_ends_with($plugin::redirectUri(), '/auth/oidc/callback') && str_ends_with($plugin::postLogoutUri(), '/login'), 'callback and sign-out point back to this site');
ob_start();
$plugin->renderLoginButton(null);
$check(ob_get_clean() === '', 'no sign-in button without provider settings');

$plugin->onActivate();

$revision = static fn (): string => (string) $db->query("SELECT setting_value FROM plugin_settings WHERE plugin_id = {$pluginId} AND setting_key = 'revision'")->fetch_row()[0];
$save = static fn (string $issuer, array $more = []): ?string => $plugin->saveSettings($more + [
    'issuer' => $issuer, 'client_id' => 'pinakes', 'client_secret' => 'made-up', 'groups_staff' => 'residents', 'create_users' => '1', 'on_group_loss' => 'revert',
]);
$type = static fn (int $id): string => (string) $db->query("SELECT tipo_utente FROM utenti WHERE id = {$id}")->fetch_row()[0];
$linker = new AccountLinker($db);
$member = static function (string $name) use ($db, $linker): array {
    $id = hardeningSeedUser($db, "{$name}@example.invalid", 'Passw0rd!');
    $linker->linkOwn($id, A, "s-{$name}", 0);
    return [$id, $linker->resolve(A, ['sub' => "s-{$name}"], false, false)['identity']];
};
$map = ['staff' => ['residents']];
$enter = static fn (AccountLinker $with, array $who) => $with->admit($who[0], $who[1], ['residents'], $map, false, true);

echo "A. A sign-in and the settings it began with\n";
$check($save(A) === null, 'settings saved');
$anna = $member('anna');
$enter($plugin->linkerFor($revision()), $anna);
$check($type($anna[0]) === 'staff', 'same settings: let in, with the type of the group');

$late = $plugin->linkerFor($revision());
$check($save(A, ['groups_staff' => 'others', 'groups_premium' => '']) === null && $save(A, ['groups_staff' => '']) === null && $type($anna[0]) === 'standard', 'list emptied: the type is taken back');
$check($reason(fn () => $enter($late, $anna)) === OidcException::STATE && $type($anna[0]) === 'standard', 'a sign-in that began before does not give it again');

$save(A);
$enter($plugin->linkerFor($revision()), $anna);
$late = $plugin->linkerFor($revision());
$users = (int) $db->query('SELECT COUNT(*) FROM utenti')->fetch_row()[0];
$plugin->onDeactivate();
$check($type($anna[0]) === 'standard', 'plugin turned off: the type is taken back');
$check($reason(fn () => $enter($late, $anna)) === OidcException::STATE && $type($anna[0]) === 'standard', 'nor after the plugin was turned off');
$check($reason(fn () => $enter($plugin->linkerFor($revision()), $anna)) === OidcException::STATE, 'nor one that reads its settings while the plugin is off');
$check($reason(fn () => $late->resolve(A, ['sub' => 's-new', 'email' => 'new@example.invalid', 'email_verified' => true], false, true)) === OidcException::STATE
    && (int) $db->query('SELECT COUNT(*) FROM utenti')->fetch_row()[0] === $users, 'no account is created');
$check($reason(fn () => $late->linkOwn(hardeningSeedUser($db, 'late@example.invalid', 'Passw0rd!'), A, 's-late', 0)) === OidcException::STATE, 'and none is linked');
$plugin->onActivate();
$check($reason(fn () => $enter($late, $anna)) === OidcException::STATE, 'turning it on again does not revive an old sign-in');
$enter($plugin->linkerFor($revision()), $anna);
$check($type($anna[0]) === 'staff', 'a new one works');

echo "B. A change of provider that fails half way\n";
$other = hardeningSandboxConnect($sandbox['name']);
$bruno = $member('bruno');
$enter($plugin->linkerFor($revision()), $bruno);
$other->begin_transaction();
$other->query("SELECT id FROM utenti WHERE id = {$bruno[0]} FOR UPDATE")->free();
$check($save(B) !== null, 'an account is locked by somebody else: the error is shown');
$check($plugin->getSettings()['issuer'] === A && $type($anna[0]) === 'staff' && $type($bruno[0]) === 'staff', 'nothing changed, neither the settings nor any type');
$other->rollback();
$check($save(B) === null && $plugin->getSettings()['issuer'] === B, 'saved again: the provider changes');
$check($type($anna[0]) === 'standard' && $type($bruno[0]) === 'standard', 'and no type of the old provider is left, although the new one can give the same');

echo "C. Turning off that fails half way\n";
$plugin->onActivate();
$enter($plugin->linkerFor($revision()), $anna);
$enter($plugin->linkerFor($revision()), $bruno);
$before = $revision();
$other->begin_transaction();
$other->query("SELECT id FROM utenti WHERE id = {$bruno[0]} FOR UPDATE")->free();
$thrown = false;
try {
    $plugin->onDeactivate();
} catch (\Throwable) {
    $thrown = true;
}
$hooks = (int) $db->query("SELECT COUNT(*) FROM plugin_hooks WHERE plugin_id = {$pluginId}")->fetch_row()[0];
$check($thrown && $revision() === $before && $hooks > 0 && $type($anna[0]) === 'staff', 'the plugin stays on as it was');
$other->rollback();
$plugin->onDeactivate();
$check($type($anna[0]) === 'standard' && $type($bruno[0]) === 'standard', 'and the second try takes everything back');

echo "D. Two at the same moment\n";
$active = static fn (): int => (int) $db->query("SELECT is_active FROM plugins WHERE id = {$pluginId}")->fetch_row()[0];
$check($active() === 0, 'turned off with the types and the hooks, in one act: nothing is left to PluginManager to finish');
$check($save(B) === null && $revision() === '', 'saved while off: sign-ins stay closed');
$plugin->onActivate();
$check($active() === 1 && $revision() !== '', 'turned on: open');
/** Something else happens right after the settings were read. */
$meanwhile = static function (callable $then) use ($db, $pluginId): OidcLoginPlugin {
    $late = new class($db, new HookManager($db)) extends OidcLoginPlugin {
        public ?\Closure $then = null;
        public function getSettings(): array
        {
            $settings = parent::getSettings();
            [$then, $this->then] = [$this->then, null];
            if ($then !== null) {
                $then();
            }
            return $settings;
        }
    };
    $late->setPluginId($pluginId);
    $late->then = $then(...);
    return $late;
};
$input = static fn (string $issuer): array => ['issuer' => $issuer, 'client_id' => 'pinakes', 'client_secret' => 'made-up', 'groups_staff' => 'residents', 'on_group_loss' => 'revert'];
$save(A);
$error = $meanwhile(static function () use ($save, $linker, $plugin, $revision, $enter, $bruno, &$carla): void {
    $save(B);
    $id = hardeningSeedUser($GLOBALS['db'], 'carla@example.invalid', 'Passw0rd!');
    $linker->linkOwn($id, B, 's-carla', 0);
    $carla = [$id, $linker->resolve(B, ['sub' => 's-carla'], false, false)['identity']];
    $enter($plugin->linkerFor($revision()), $carla);
})->saveSettings($input(A));
$check($error !== null && $plugin->getSettings()['issuer'] === B && $type($carla[0]) === 'staff', 'the second of two saves is refused: it would keep the types of a provider it never saw', (string) $error);
$check($save(A) === null && $type($carla[0]) === 'standard', 'saved again, they go');
$error = $meanwhile(static fn () => $plugin->onDeactivate())->saveSettings($input(A));
$check($error !== null && $revision() === '', 'a save that crosses the turning off does not open the sign-ins again');
$plugin->onActivate();

echo "E. The user form and the taking back of types\n";
$enter($plugin->linkerFor($revision()), $anna);
$db->begin_transaction();
$linker->withdrawExcept(['staff']);
$free = true;
try {
    $other->query("SELECT user_id FROM oidc_accounts WHERE user_id = {$anna[0]} FOR UPDATE")->free();
} catch (\mysqli_sql_exception) {
    $free = false;
}
$db->rollback();
$check($free, 'reading the list of types locks nothing: the form locks the account first');
$other->begin_transaction();
$other->query("SELECT user_id FROM oidc_accounts WHERE user_id = {$anna[0]} FOR UPDATE")->free();
$log = ini_set('error_log', '/dev/null');
$answer = $plugin->typeChangedByHand(['ruolo_id' => null, 'accesso_digitale' => 0], $anna[0], 'premium', true, false);
ini_set('error_log', (string) $log);
$check($answer === false, 'a choice that cannot be recorded stops the form');
$other->rollback();
$other->close();

echo "F. A sign-in that is still at the provider\n";
$_SESSION = [];
$_SERVER['HTTP_HOST'] = 'localhost';
$return = static function (string $began) use ($plugin): string {
    $settings = $plugin->getSettings();
    $flow = \App\Plugins\OidcLogin\FlowStore::open(['mode' => 'login', 'provider' => hash('sha256', $settings['issuer'] . "\0" . $settings['client_id']), 'revision' => $began]);
    // The provider says "cancelled": reached only by a flow that is accepted.
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/auth/oidc/callback')->withQueryParams(['state' => $flow['state']]);
    return $plugin->callback($request, (new \Slim\Psr7\Factory\ResponseFactory())->createResponse())->getHeaderLine('Location');
};
$began = $revision();
$check(!str_contains($return($began), 'oidc_state'), 'same settings: goes on', $return($began));
$save(A, ['button_label' => 'Another label']);
$check(str_contains($return($began), 'oidc_state'), 'any save refuses it, also with the same provider');

$source = (string) file_get_contents(dirname(__DIR__) . '/storage/plugins/oidc-login/OidcLoginPlugin.php');
$check(preg_match('/function link\\(.+?unlinkCount\\(.+?password_verify\\(/s', $source) === 1, 'the count of "unlink" is read before the password is checked');

echo "G. Turning on and off through the plugin manager\n";
$manager = new \App\Support\PluginManager($db, new HookManager($db));
$other = hardeningSandboxConnect($sandbox['name']);
$lock = "CONCAT('pinakes_plugin_', LEFT(SHA2(CONCAT(DATABASE(), ':{$pluginId}'), 256), 40))";
$held = $other->query("SELECT GET_LOCK({$lock}, 0)")->fetch_row()[0];
$began = $revision();
$check((int) $held === 1 && $manager->deactivatePlugin($pluginId)['success'] === false && $active() === 1 && $revision() === $began, 'another request is at it: refused, nothing changed');
$other->query("SELECT RELEASE_LOCK({$lock})");
$check($manager->deactivatePlugin($pluginId)['success'] === true && $active() === 0 && $revision() === '', 'then turned off');
$other->query("SELECT GET_LOCK({$lock}, 0)");
$check($manager->activatePlugin($pluginId)['success'] === false && $active() === 0 && $revision() === '', 'an activation waits for its turn too: it cannot fit inside a deactivation');
$other->query("SELECT RELEASE_LOCK({$lock})");
$check($manager->activatePlugin($pluginId)['success'] === true && $active() === 1 && $revision() !== '', 'then turned on');
$repair = new \ReflectionMethod($manager, 'reactivate');
$began = $revision();
$check($repair->invoke($manager, $pluginId, $plugin) === true && $revision() !== $began, 'the upkeep of an active plugin runs its set-up again');
$manager->deactivatePlugin($pluginId);
$check($repair->invoke($manager, $pluginId, $plugin) === false && $active() === 0 && $revision() === '', 'upkeep that read the plugin as active before it was turned off does not turn it on again');
$source = (string) file_get_contents(dirname(__DIR__) . '/app/Support/PluginManager.php');
$check(substr_count($source, '->onActivate()') === 2, 'nothing else runs onActivate() without waiting for its turn');

echo "H. A password reset while the plugin is off\n";
$manager->activatePlugin($pluginId);
$link = static fn (int $id): string => (string) $db->query("SELECT linked_by FROM oidc_identities WHERE user_id = {$id}")->fetch_row()[0];
$check($link($anna[0]) !== 'unconfirmed', 'turning off and on changes no link by itself');
$manager->deactivatePlugin($pluginId);
$db->query("UPDATE utenti SET password = 'another hash' WHERE id = {$anna[0]}");
$manager->activatePlugin($pluginId);
$check($link($anna[0]) === 'unconfirmed' && $link($bruno[0]) !== 'unconfirmed', 'a new password in the meantime: that link alone is not trusted any more');
$subject = static fn (int $id): array => ['sub' => (string) $db->query("SELECT subject FROM oidc_identities WHERE user_id = {$id}")->fetch_row()[0]];
$issuerOf = static fn (int $id): string => (string) $db->query("SELECT issuer FROM oidc_identities WHERE user_id = {$id}")->fetch_row()[0];
$refused = '';
try {
    $linker->resolve($issuerOf($anna[0]), $subject($anna[0]), true, true);
} catch (OidcException $e) {
    $refused = $e->getMessage();
}
$check($refused !== '' && $linker->linkState($anna[0], $issuerOf($anna[0])) === 'confirm', 'it opens nothing, and the profile offers to confirm it', $refused);
$linker->linkOwn($anna[0], $issuerOf($anna[0]), $subject($anna[0])['sub'], $linker->unlinkCount($anna[0]));
$check($linker->resolve($issuerOf($anna[0]), $subject($anna[0]), false, false)['user_id'] === $anna[0], 'confirmed by the owner, it works again');
$check($plugin->unlinkOnReset([], $anna[0], [], []) === false, 'a reset page that did not offer to unlink stops, when there is a link');
$check($plugin->unlinkOnReset([], $anna[0], [], ['oidc-login']) === [], 'offered and left empty: the link stays');
$check((int) $other->query("SELECT IS_FREE_LOCK({$lock})")->fetch_row()[0] === 1, 'and the lock is free again');

echo "I. A password reset that began while the plugin was off\n";
$loaded = new \ReflectionProperty(\App\Support\PluginManager::class, 'loadedThisRequest');
$reset = static function (array $known, array $fields = []) use ($db, $anna, $loaded): string {
    $loaded->setValue(null, $known);
    // The hooks of a new request: those of the plugins it has loaded.
    $hooks = new HookManager($db);
    if ($known === []) {
        $hooks->setPluginsLoadedRuntime();
    }
    \App\Support\Hooks::init($hooks);
    $token = bin2hex(random_bytes(16));
    $db->query("UPDATE utenti SET token_reset_password = '" . hash('sha256', $token) . "', data_token_reset = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id = {$anna[0]}");
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/reset-password')
        ->withParsedBody($fields + ['token' => $token, 'password' => 'Str0ngPassword', 'password_confirm' => 'Str0ngPassword']);
    $location = (new \App\Controllers\PasswordController())->reset($request, (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(), $db)->getHeaderLine('Location');
    $loaded->setValue(null, null);
    return $location;
};
$password = static fn (): string => (string) $db->query("SELECT password FROM utenti WHERE id = {$anna[0]}")->fetch_row()[0];
$before = $password();
$check(str_contains($reset([]), 'error=server') && $password() === $before, 'turned on in the meantime: the reset is undone, and the page asks again');
$check(str_contains($reset([$pluginId]), 'error=server') && $password() === $before, 'with the plugin loaded, a page that did not offer to unlink is refused by the plugin');
$check(str_contains($reset([$pluginId], ['close_access_offered' => ['oidc-login']]), 'reset=1') && $password() !== $before, 'and one that did goes through');
$manager->deactivatePlugin($pluginId);
$check(str_contains($reset([]), 'reset=1'), 'and so it does with the plugin off');
$db->begin_transaction();
\App\Support\PluginManager::holdsAllFor($db, 'password.reset');
$other->query('SET SESSION innodb_lock_wait_timeout = 1');
$blocked = false;
try {
    $other->query("UPDATE plugins SET is_active = 1 WHERE id = {$pluginId}");
} catch (\mysqli_sql_exception) {
    $blocked = true;
}
$db->rollback();
$check($blocked, 'until the reset has written, nobody turns the plugin on');

echo "J. A setting saved just before the plugin is turned off\n";
$manager->activatePlugin($pluginId);
$save(A, ['on_group_loss' => 'keep']);
$carla = $member('kept');
$db->query("UPDATE utenti SET tipo_utente = 'staff' WHERE id = {$carla[0]}");
$db->query("INSERT INTO oidc_accounts (user_id, granted_role, own_role) VALUES ({$carla[0]}, 'staff', 'standard') ON DUPLICATE KEY UPDATE granted_role = 'staff', own_role = 'standard'");
// Fires when the row of the plugin is taken: what is read before that is too early.
$db->query("CREATE TRIGGER saved_meanwhile BEFORE UPDATE ON plugins FOR EACH ROW UPDATE plugin_settings SET setting_value = 'revert' WHERE plugin_id = {$pluginId} AND setting_key = 'on_group_loss'");
$manager->deactivatePlugin($pluginId);
$db->query('DROP TRIGGER saved_meanwhile');
$check($type($carla[0]) === 'standard', 'the last choice decides what happens to the types', $type($carla[0]));
$source = (string) file_get_contents(dirname(__DIR__) . '/storage/plugins/oidc-login/OidcLoginPlugin.php');
preg_match('/function unlink\(Response.+?\n    }\n/s', $source, $body);
$check(preg_match('/lockActive\(\).+?getSettings\(\)/s', $body[0] ?? '') === 1 && substr_count($body[0], 'getSettings()') === 1, 'so it does when the owner unlinks');
$other->close();

echo "K. Off, with types kept\n";
$kept = static function (int $id, string $own = 'standard') use ($db): void {
    $db->query("UPDATE utenti SET tipo_utente = 'staff' WHERE id = {$id}");
    $db->query("INSERT INTO oidc_accounts (user_id, granted_role, own_role) VALUES ({$id}, 'staff', '{$own}') ON DUPLICATE KEY UPDATE granted_role = 'staff', own_role = '{$own}'");
};
$manager->activatePlugin($pluginId);
$save(A, ['on_group_loss' => 'keep']);
$kept($carla[0]);
$manager->deactivatePlugin($pluginId);
$check($type($carla[0]) === 'staff' && $save(A, ['on_group_loss' => 'keep']) === null && $type($carla[0]) === 'staff', 'they stay while the setting says so');
$check($save(A) === null && $type($carla[0]) === 'standard', 'saved with the other choice while off, they go: the group on the list gives nothing now', $type($carla[0]));
$kept($carla[0]);
$grant = static fn (): ?string => $db->query("SELECT granted_role FROM oidc_accounts WHERE user_id = {$carla[0]}")->fetch_row()[0];
\App\Support\UserRoleAssignment::forgetGivenType($db, $carla[0]);
$check($grant() === null, 'a type chosen by a librarian while the plugin is off is theirs');
$manager->activatePlugin($pluginId);
$kept($carla[0]);
\App\Support\UserRoleAssignment::forgetGivenType($db, $carla[0]);
$check($grant() === 'staff', 'while it is on, the plugin decides that itself');

echo "L. The files of the plugin are missing\n";
$save(A);
$enter($plugin->linkerFor($revision()), $bruno);
$recovered = $member('recovered');
$enter($plugin->linkerFor($revision()), $recovered);
$check($type($bruno[0]) === 'staff', 'staff by group');
$folder = new \ReflectionProperty($manager, 'pluginsDir');
$real = $folder->getValue($manager);
$folder->setValue($manager, sys_get_temp_dir() . '/no-plugins-' . bin2hex(random_bytes(4)));
$manager->cleanupOrphanPlugins();
$folder->setValue($manager, $real);
$check($active() === 0 && $revision() !== '', 'turned off without the plugin having a say');
$db->query("UPDATE utenti SET password = 'yet another hash' WHERE id = {$recovered[0]}");
$manager->activatePlugin($pluginId);
$check($type($bruno[0]) === 'standard' && $type($recovered[0]) === 'standard', 'turned on again: the types it could not take back go');
$check($link($recovered[0]) === 'unconfirmed' && $link($bruno[0]) === 'owner', 'and only the link of the account with a new password has to be confirmed', $link($bruno[0]));
$enter($plugin->linkerFor($revision()), $bruno);
$repair->invoke($manager, $pluginId, $plugin);
$check($type($bruno[0]) === 'staff', 'the upkeep of a plugin that is on takes nothing back');
$db->query("UPDATE utenti SET password = 'changed while on' WHERE id = {$bruno[0]}");
$repair->invoke($manager, $pluginId, $plugin);
$check($link($bruno[0]) === 'owner', 'nor does it distrust a link');

echo "M. An account saved while the plugin is being turned on\n";
$edit = static function (array $known, array $fields) use ($db, $carla, $loaded): string {
    $loaded->setValue(null, $known);
    \App\Support\Hooks::init(new HookManager($db));
    $row = $db->query("SELECT nome, cognome, email, telefono, indirizzo, tipo_utente, stato FROM utenti WHERE id = {$carla[0]}")->fetch_assoc();
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/users/update')
        ->withParsedBody($fields + array_map('strval', $row) + ['telefono' => '1', 'indirizzo' => 'x']);
    $_SESSION['user'] = ['id' => 999999, 'tipo_utente' => 'admin'];
    $location = (new \App\Controllers\UsersController())->update($request, (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(), $db, $carla[0])->getHeaderLine('Location');
    unset($_SESSION['user']);
    $loaded->setValue(null, null);
    return $location;
};
$phone = static fn (): string => (string) $db->query("SELECT telefono FROM utenti WHERE id = {$carla[0]}")->fetch_row()[0];
$db->query("UPDATE utenti SET tipo_utente = 'standard', telefono = '5550100', indirizzo = 'x' WHERE id = {$carla[0]}");
$where = $edit([], ['telefono' => '5550101']);
$check(!str_contains($where, 'error=') && $phone() === '5550101', 'a new telephone number is saved', $where);
$where = $edit([], ['telefono' => '5550102', 'tipo_utente' => 'premium']);
$check(str_contains($where, 'error=db_error') && $type($carla[0]) === 'standard' && $phone() === '5550101', 'a new type is not, as the plugin has to know of it', $where);
$where = $edit([$pluginId], ['tipo_utente' => 'premium']);
$check(!str_contains($where, 'error=') && $type($carla[0]) === 'premium', 'and it is once the plugin is loaded', $where);

[$subject, $body] = App\Plugins\OidcLogin\LinkNotice::compose();
$check($subject !== '' && str_contains($body, htmlspecialchars($subject, ENT_QUOTES, 'UTF-8')), 'link notice includes the translated subject');
App\Support\AfterResponse::useFinisherForTests(static fn () => true);
try {
    App\Plugins\OidcLogin\LinkNotice::defer($db, 'notice@example.invalid');
    $check(App\Support\AfterResponse::pending() === 1, 'link notification waits for response completion');
    (new ReflectionMethod($plugin, 'notifyNewAccount'))->invoke($plugin, ['id' => $carla[0]]);
    $check(App\Support\AfterResponse::pending() === 2, 'new account notice also waits for response completion');
} finally {
    App\Support\AfterResponse::useFinisherForTests(null);
}
$plugin->onUninstall();
foreach ($plugin->expectedTables() as $table) {
    $check($db->query("SHOW TABLES LIKE '$table'")->num_rows === 1, "uninstall preserves $table");
}

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
