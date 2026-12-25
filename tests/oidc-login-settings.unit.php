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
$other->close();

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
