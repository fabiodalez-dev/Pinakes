<?php
/**
 * OpenID Connect sign-in: settings page.
 *
 * @var OidcLoginPlugin|null $pluginInstance
 */
declare(strict_types=1);

$plugin = $pluginInstance ?? ($GLOBALS['plugins']['oidc-login'] ?? null);
if (!$plugin instanceof OidcLoginPlugin) {
    return;
}
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$successMessage = null;
$errorMessage = null;
$posted = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!\App\Support\Csrf::validate(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        $errorMessage = __('Token CSRF non valido.');
    } else {
        $errorMessage = $plugin->saveSettings($_POST);
        if ($errorMessage !== null) {
            $posted = $_POST; // keep what was typed
        } elseif (isset($_POST['test_connection'])) {
            $test = $plugin->testConnection();
            $test['ok'] ? $successMessage = $test['message'] : $errorMessage = $test['message'];
        } else {
            $successMessage = __('Impostazioni salvate correttamente.');
        }
    }
}

$settings = $plugin->getSettings();
$hasSecret = $settings['client_secret'] !== '';
unset($settings['client_secret']);
if ($posted !== null) {
    foreach (array_keys($settings) as $key) {
        $settings[$key] = is_string($posted[$key] ?? null) ? $posted[$key] : '';
    }
}

$cardClass = 'bg-white border border-gray-200 rounded-2xl overflow-hidden max-sm:!bg-transparent max-sm:!rounded-none max-sm:!shadow-none max-sm:!border-0';
$inputClass = 'block w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500 text-sm py-3 px-4';
$labelClass = 'block text-sm font-medium text-gray-700 mb-2';
$helpClass = 'mt-2 text-xs text-gray-600';

$cardHeader = static function (string $icon, string $title) use ($e): void { ?>
            <div class="border-b border-gray-200 px-6 py-4">
                <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
                    <i class="fas <?= $e($icon) ?> text-gray-500"></i>
                    <?= $e($title) ?>
                </h2>
            </div>
<?php };
$textField = static function (string $name, string $label, string $help = '', string $placeholder = '') use ($e, $settings, $inputClass, $labelClass, $helpClass): void { ?>
                <div>
                    <label for="<?= $e($name) ?>" class="<?= $labelClass ?>"><?= $e($label) ?></label>
                    <input type="text" id="<?= $e($name) ?>" name="<?= $e($name) ?>" value="<?= $e($settings[$name]) ?>" placeholder="<?= $e($placeholder) ?>" autocomplete="off" class="<?= $inputClass ?>">
                    <?php if ($help !== ''): ?><p class="<?= $helpClass ?>"><?= $e($help) ?></p><?php endif; ?>
                </div>
<?php };
$switchField = static function (string $name, string $label, string $help) use ($e, $settings): void { ?>
                <div>
                    <label for="<?= $e($name) ?>" class="flex items-start gap-3 text-sm font-medium text-gray-700">
                        <input type="checkbox" id="<?= $e($name) ?>" name="<?= $e($name) ?>" value="1" <?= $settings[$name] !== '' && $settings[$name] !== '0' ? 'checked' : '' ?> class="mt-0.5 rounded border-gray-300 text-blue-600">
                        <span><?= $e($label) ?></span>
                    </label>
                    <p class="mt-1 text-xs text-gray-600"><?= $e($help) ?></p>
                </div>
<?php };
$groupField = static function (string $name, string $label) use ($e, $settings, $inputClass, $labelClass): void { ?>
                <div>
                    <label for="<?= $e($name) ?>" class="<?= $labelClass ?>"><?= $e($label) ?></label>
                    <textarea id="<?= $e($name) ?>" name="<?= $e($name) ?>" rows="3" class="<?= $inputClass ?>"><?= $e($settings[$name]) ?></textarea>
                </div>
<?php };
?>

<div class="max-w-4xl mx-auto py-6 px-4 max-sm:!py-3">
    <?php
$workspaceHeader = [];
$workspaceHeader['titleOpen'] = '<h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900 flex items-center gap-3">';
$workspaceHeader['title'] = $e(__('Accesso esterno (OpenID Connect)'));
$workspaceHeader['context'] = '<p class="text-gray-600 mt-2">' . $e(__('Accesso con un provider come Authentik o Keycloak, accanto alla password.')) . '</p>';
require dirname(__DIR__, 4) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <?php if ($successMessage !== null): ?>
        <div class="mb-6 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-lg flex items-center gap-2" role="status">
            <i class="fas fa-check-circle"></i>
            <span><?= $e($successMessage) ?></span>
        </div>
    <?php endif; ?>
    <?php if ($errorMessage !== null): ?>
        <div class="mb-6 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg flex items-center gap-2" role="alert">
            <i class="fas fa-exclamation-triangle"></i>
            <span><?= $e($errorMessage) ?></span>
        </div>
    <?php endif; ?>

    <div class="mb-6 bg-blue-50 border border-blue-200 rounded-xl p-5">
        <div class="flex items-start gap-3">
            <i class="fas fa-info-circle text-blue-600 text-xl mt-0.5"></i>
            <div class="flex-1 text-xs text-blue-800 space-y-2">
                <p><?= $e(__("L'accesso con la password resta sempre disponibile: un'impostazione sbagliata qui non chiude fuori nessuno.")) ?></p>
                <p><strong><?= $e(__('Indirizzo di ritorno (redirect URI):')) ?></strong> <code><?= $e(OidcLoginPlugin::redirectUri()) ?></code></p>
                <p><strong><?= $e(__("Indirizzo dopo l'uscita (post logout redirect URI):")) ?></strong> <code><?= $e(OidcLoginPlugin::postLogoutUri()) ?></code></p>
            </div>
        </div>
    </div>

    <form method="post" class="space-y-6">
        <input type="hidden" name="csrf_token" value="<?= $e(\App\Support\Csrf::ensureToken()) ?>">

        <div class="<?= $cardClass ?>">
<?php $cardHeader('fa-server', __('Provider')); ?>
            <div class="p-6 space-y-5 max-sm:!p-0">
<?php
$textField('issuer', __('Indirizzo del provider (issuer)'), __("Deve iniziare con https://. Puoi incollare anche l'indirizzo del documento openid-configuration."), 'https://auth.example.org/application/o/pinakes/');
$textField('client_id', __('Client ID'));
?>
                <div>
                    <label for="client_secret" class="<?= $labelClass ?>"><?= $e(__('Client secret')) ?></label>
                    <input type="password" id="client_secret" name="client_secret" value="" autocomplete="new-password" class="<?= $inputClass ?>" placeholder="<?= $hasSecret ? $e(__('Configurato: lascia vuoto per mantenerlo')) : '' ?>">
                    <p class="<?= $helpClass ?>"><?= $e(__('Viene salvato cifrato e non viene più mostrato. Lascialo vuoto se il provider ha registrato Pinakes come client pubblico.')) ?></p>
                    <?php if ($hasSecret): ?>
                        <label for="client_secret_clear" class="mt-2 flex items-start gap-3 text-sm text-gray-700">
                            <input type="checkbox" id="client_secret_clear" name="client_secret_clear" value="1" class="mt-0.5 rounded border-gray-300 text-blue-600">
                            <span><?= $e(__('Rimuovi il client secret salvato')) ?></span>
                        </label>
                    <?php endif; ?>
                </div>
<?php
$textField('scopes', __('Scope richiesti'), __('Separati da spazi. Alcuni provider vogliono anche "groups" per inviare i gruppi.'), 'openid profile email');
$textField('button_label', __('Testo del pulsante'), __('Nella pagina di accesso. Se vuoto: "Accedi con il tuo account esterno".'));
?>
            </div>
        </div>

        <div class="<?= $cardClass ?>">
<?php $cardHeader('fa-user', __('Account')); ?>
            <div class="p-6 space-y-5 max-sm:!p-0">
                <p class="text-sm text-gray-600"><?= $e(__('Chi ha già un account può sempre collegarlo dal proprio profilo, dopo essere entrato con la password.')) ?></p>
<?php
$switchField('link_by_email', __("Collega al primo accesso l'account con lo stesso indirizzo email"), __("Solo se il provider dichiara verificato l'indirizzo. Attivalo solo se ti fidi di come il provider verifica gli indirizzi. Gli account di amministratori e staff, e quelli con un ruolo personalizzato, non vengono mai collegati così."));
$switchField('create_users', __('Crea un account per chi non ne ha uno'), __("Come lettore standard e solo con un indirizzo verificato. Se le registrazioni richiedono l'approvazione, anche questi account restano in attesa. Il consenso alla privacy non viene registrato: raccoglilo tramite il provider."));
$switchField('provider_logout', __('Esci anche dal provider'), __("All'uscita da Pinakes porta alla pagina di uscita del provider, se ne ha una."));
?>
            </div>
        </div>

        <div class="<?= $cardClass ?>">
<?php $cardHeader('fa-users', __('Gruppi e tipi di utente')); ?>
            <div class="p-6 space-y-5 max-sm:!p-0">
                <p class="text-sm text-gray-600"><?= $e(__('Un gruppo per riga, scritto come lo invia il provider. I gruppi non elencati vengono ignorati; se più gruppi corrispondono vale il tipo più alto. I gruppi vengono letti a ogni accesso con il provider, non tra un accesso e il successivo. Un tipo assegnato a mano non viene mai abbassato. Se tutti gli elenchi sono vuoti nessuno riceve un tipo dai gruppi.')) ?></p>
<?php
$textField('groups_claim', __('Campo che contiene i gruppi'), __('Di solito "groups"; con i ruoli di Keycloak "realm_access.roles", dopo aver attivato in Keycloak l\'invio dei ruoli nell\'ID token o in userinfo.'), 'groups');
$groupField('groups_standard', __('Gruppi per il tipo Standard'));
$groupField('groups_premium', __('Gruppi per il tipo Premium'));
$groupField('groups_staff', __('Gruppi per il tipo Staff'));
$groupField('groups_admin', __('Gruppi per il tipo Amministratore'));
$switchField('allow_admin', __('Permetti ai gruppi di rendere amministratore'), __('Se è spento, i gruppi per Amministratore vengono ignorati. Chi gestisce il provider potrà decidere chi amministra la biblioteca. Chi diventa amministratore così può nominarne altri, che restano tali anche dopo. Prima di disattivare il plugin, verifica che almeno un amministratore conosca la propria password di Pinakes.'));
?>
                <div>
                    <label for="on_group_loss" class="<?= $labelClass ?>"><?= $e(__('Quando un utente non è più nel gruppo')) ?></label>
                    <select id="on_group_loss" name="on_group_loss" class="<?= $inputClass ?>">
                        <option value="revert" <?= $settings['on_group_loss'] !== 'keep' ? 'selected' : '' ?>><?= $e(__('Perde il tipo ricevuto dal gruppo (torna a quello che aveva prima, o a quello più alto dei suoi altri gruppi)')) ?></option>
                        <option value="keep" <?= $settings['on_group_loss'] === 'keep' ? 'selected' : '' ?>><?= $e(__('Mantiene il tipo ricevuto')) ?></option>
                    </select>
                    <p class="<?= $helpClass ?>"><?= $e(__("L'ultimo amministratore attivo non viene mai declassato.")) ?> <?= $e(__('Se perde il tipo, lo perde subito anche quando svuoti il suo elenco, cambi provider, disattivi il plugin o la persona scollega il suo account.')) ?></p>
                </div>
            </div>
        </div>

        <div class="pk-form-actions flex items-center gap-3">
            <button type="submit" name="save_settings" value="1" class="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 transition-colors">
                <i class="fas fa-save"></i>
                <?= $e(__('Salva Impostazioni')) ?>
            </button>
            <button type="submit" name="test_connection" value="1" class="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-gray-100 text-gray-700 text-sm font-semibold hover:bg-gray-200 transition-colors">
                <i class="fas fa-plug"></i>
                <?= $e(__('Salva e prova la connessione')) ?>
            </button>
            <a href="<?= $e(url('/admin/plugins')) ?>" class="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-gray-100 text-gray-700 text-sm font-semibold hover:bg-gray-200 transition-colors">
                <i class="fas fa-arrow-left"></i>
                <?= $e(__('Torna ai Plugin')) ?>
            </a>
        </div>
    </form>
</div>
