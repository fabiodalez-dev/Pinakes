<?php
/** @var array $templates */
/** @var string $templateLocale */
/** @var array<string, string> $templateLocales */
use App\Support\Csrf;
use App\Support\HtmlHelper;

$csrfToken = Csrf::ensureToken();
$settingsSections = require __DIR__ . '/../partials/settings-sections.php';
$activeTab = is_string($activeTab ?? null) && isset($settingsSections[$activeTab]) ? $activeTab : 'general';
?>
<div class="max-w-7xl mx-auto py-6 px-4 max-sm:!py-3">
  <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 id="settings-section-title" class="pk-workspace-header__title text-3xl font-bold text-gray-900 flex items-center gap-3"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>

      <?= HtmlHelper::e($settingsSections[$activeTab]['label']) ?>
    <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

    <p id="settings-section-description" class="mt-2 text-sm text-gray-600">
      <?= HtmlHelper::e($settingsSections[$activeTab]['description']) ?>
    </p>
  <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?><details class="pk-settings-switcher" id="settings-page-menu">
  <summary><i class="fas fa-sliders-h" aria-hidden="true"></i><span><?= __('Sezioni') ?></span><strong data-settings-current-label><?= HtmlHelper::e($settingsSections[$activeTab]['label']) ?></strong><i class="fas fa-chevron-down" aria-hidden="true"></i></summary>
  <nav class="pk-settings-switcher__menu" aria-label="<?= HtmlHelper::e(__('Sezioni delle impostazioni')) ?>">
    <input id="settings-search" type="search" autocomplete="off" placeholder="<?= HtmlHelper::e(__('Cerca nelle impostazioni')) ?>" aria-label="<?= HtmlHelper::e(__('Cerca nelle impostazioni')) ?>">
    <p id="settings-no-results" role="status" hidden><?= __('Nessun risultato trovato') ?></p>
    <?php
    $settingsGroups = [];
    foreach ($settingsSections as $settingsKey => $settingsSection) {
        $settingsGroups[$settingsSection['group']][$settingsKey] = $settingsSection;
    }
    foreach ($settingsGroups as $settingsGroupLabel => $settingsGroupItems): ?>
      <div class="pk-settings-switcher__group">
        <p><?= HtmlHelper::e($settingsGroupLabel) ?></p>
        <?php foreach ($settingsGroupItems as $settingsKey => $settingsSection): ?>
        <a href="<?= HtmlHelper::e(url('/admin/settings') . '?tab=' . $settingsKey) ?>" data-settings-section="<?= HtmlHelper::e($settingsKey) ?>" <?= $activeTab === $settingsKey ? 'aria-current="page"' : '' ?>>
          <i class="fas <?= HtmlHelper::e($settingsSection['icon']) ?>" aria-hidden="true"></i><span><?= HtmlHelper::e($settingsSection['label']) ?></span>
        </a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </nav>
</details><?php
$workspaceHeader['actions'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

  <div class="pk-settings-content">
      <!-- General Settings -->
      <section data-settings-panel="general" class="settings-panel <?php echo $activeTab === 'general' ? 'block' : 'hidden'; ?>">
        <form action="<?= htmlspecialchars(url('/admin/settings/general'), ENT_QUOTES, 'UTF-8') ?>" method="post" enctype="multipart/form-data" class="space-y-8">
          <input type="hidden" name="csrf_token" value="<?php echo HtmlHelper::e($csrfToken); ?>">
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="space-y-4">
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-id-card-alt text-gray-500"></i>
                <?= __("Identità Applicazione") ?>
              </h2>
              <p class="text-sm text-gray-600"><?= __("Imposta il nome mostrato nel backend e il logo utilizzato nel layout.") ?></p>
            </div>
            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-5 space-y-5 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div>
                <label for="app_name" class="block text-sm font-medium text-gray-700"><?= __("Nome applicazione") ?></label>
                <input type="text"
                       id="app_name"
                       name="app_name"
                       value="<?php echo HtmlHelper::e((string)($appSettings['name'] ?? '')); ?>"
                       class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4" />
              </div>

              <div class="space-y-3">
                <div class="flex items-center justify-between">
                  <label class="block text-sm font-medium text-gray-700"><?= __("Logo") ?></label>
                  <?php if (!empty($appSettings['logo'])): ?>
                    <label class="inline-flex items-center gap-2 text-xs text-red-600 cursor-pointer">
                      <input type="checkbox" name="remove_logo" value="1" class="rounded border-gray-300">
                      <?= __("Rimuovi logo attuale") ?>
                    </label>
                  <?php endif; ?>
                </div>

                <?php $currentLogo = (string)($appSettings['logo'] ?? '');
                      $currentLogoUrl = $currentLogo !== '' ? url($currentLogo) : ''; ?>
                <div id="logo-preview-wrapper"
                     class="flex items-center gap-4 min-w-0 <?php echo $currentLogo === '' ? 'hidden' : ''; ?>"
                     data-original-src="<?php echo HtmlHelper::e($currentLogoUrl); ?>">
                  <img id="logo-preview-image"
                       src="<?php echo $currentLogoUrl !== '' ? HtmlHelper::e($currentLogoUrl) : ''; ?>"
                       alt="<?= htmlspecialchars(__("Anteprima logo"), ENT_QUOTES, 'UTF-8') ?>"
                       class="h-16 object-contain <?php echo $currentLogo === '' ? 'hidden' : ''; ?>">
                  <div id="logo-preview-label" class="text-xs text-gray-500">
                    <?php echo $currentLogo !== '' ? __("Anteprima logo") : __("Nessun logo caricato"); ?>
                  </div>
                </div>

                <!-- Uppy Upload Area -->
                <div id="uppy-logo-upload" class="mb-4"></div>
                <div id="uppy-logo-progress" class="mb-4"></div>
                <!-- Fallback file input (hidden, used by Uppy) -->
                <input type="file"
                       name="app_logo"
                       accept="image/png,image/jpeg,image/webp"
                       style="display: none;"
                       id="logo-file-input">
                <p class="text-xs text-gray-500"><?= __("Consigliato PNG con sfondo trasparente. Formati accettati: PNG, JPG o WebP. Dimensione massima 2MB.") ?></p>
              </div>
            </div>
          </div>

          <!-- Footer Section -->
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="space-y-4">
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-file-alt text-gray-500"></i>
                <?= __("Footer") ?>
              </h2>
              <p class="text-sm text-gray-600"><?= __("Personalizza il testo descrittivo e i link ai social media nel footer del sito") ?></p>
            </div>
            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-5 space-y-5 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div>
                <label for="footer_description" class="block text-sm font-medium text-gray-700"><?= __("Descrizione footer") ?></label>
                <textarea
                  id="footer_description"
                  name="footer_description"
                  rows="3"
                  class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                  placeholder="<?= htmlspecialchars(__('La tua biblioteca digitale...'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e((string)($appSettings['footer_description'] ?? '')); ?></textarea>
                <p class="text-xs text-gray-500 mt-1"><?= __("Testo che apparirà nel footer del sito") ?></p>
              </div>

              <div class="border-t border-gray-200 pt-4">
                <label class="block text-sm font-medium text-gray-700 mb-3">
                  <i class="fab fa-facebook-square mr-1"></i> <?= __("Link Social Media") ?>
                </label>
                <div class="space-y-3">
                  <div>
                    <label for="social_facebook" class="block text-xs text-gray-600 mb-1">
                      <i class="fab fa-facebook mr-1"></i> Facebook
                    </label>
                    <input type="url"
                           id="social_facebook"
                           name="social_facebook"
                           value="<?php echo htmlspecialchars((string)($appSettings['social_facebook'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                           class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('https://facebook.com/tuapagina'), ENT_QUOTES, 'UTF-8') ?>">
                  </div>
                  <div>
                    <label for="social_twitter" class="block text-xs text-gray-600 mb-1">
                      <i class="fab fa-twitter mr-1"></i> Twitter
                    </label>
                    <input type="url"
                           id="social_twitter"
                           name="social_twitter"
                           value="<?php echo htmlspecialchars((string)($appSettings['social_twitter'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                           class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('https://twitter.com/tuoprofilo'), ENT_QUOTES, 'UTF-8') ?>">
                  </div>
                  <div>
                    <label for="social_instagram" class="block text-xs text-gray-600 mb-1">
                      <i class="fab fa-instagram mr-1"></i> Instagram
                    </label>
                    <input type="url"
                           id="social_instagram"
                           name="social_instagram"
                           value="<?php echo htmlspecialchars((string)($appSettings['social_instagram'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                           class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('https://instagram.com/tuoprofilo'), ENT_QUOTES, 'UTF-8') ?>">
                  </div>
                  <div>
                    <label for="social_linkedin" class="block text-xs text-gray-600 mb-1">
                      <i class="fab fa-linkedin mr-1"></i> LinkedIn
                    </label>
                    <input type="url"
                           id="social_linkedin"
                           name="social_linkedin"
                           value="<?php echo htmlspecialchars((string)($appSettings['social_linkedin'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                           class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('https://linkedin.com/company/tuaazienda'), ENT_QUOTES, 'UTF-8') ?>">
                  </div>
                  <div>
                    <label for="social_bluesky" class="block text-xs text-gray-600 mb-1">
                      <i class="fa-brands fa-bluesky mr-1"></i> Bluesky
                    </label>
                    <input type="url"
                           id="social_bluesky"
                           name="social_bluesky"
                           value="<?php echo htmlspecialchars((string)($appSettings['social_bluesky'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                           class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('https://bsky.app/profile/tuoprofilo'), ENT_QUOTES, 'UTF-8') ?>">
                  </div>
                  <div>
                    <label for="social_telegram" class="block text-xs text-gray-600 mb-1">
                      <i class="fa-brands fa-telegram mr-1"></i> Telegram
                    </label>
                    <input type="url"
                           id="social_telegram"
                           name="social_telegram"
                           value="<?php echo htmlspecialchars((string)($appSettings['social_telegram'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                           class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('https://t.me/tuocanale'), ENT_QUOTES, 'UTF-8') ?>">
                  </div>
                </div>
                <p class="text-xs text-gray-500 mt-2">
                  <i class="fas fa-info-circle"></i> <?= __("Lascia vuoto per nascondere il social dal footer") ?>
                </p>
              </div>
            </div>
          </div>

          <div class="pk-form-actions flex justify-end">
            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
              <i class="fas fa-save"></i>
              <?= __("Salva impostazioni generali") ?>
            </button>
          </div>
        </form>
      </section>

      <!-- Email Settings -->
      <section data-settings-panel="email" class="settings-panel <?php echo $activeTab === 'email' ? 'block' : 'hidden'; ?>">
        <form action="<?= htmlspecialchars(url('/admin/settings/email'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-8">
          <input type="hidden" name="csrf_token" value="<?php echo HtmlHelper::e(Csrf::ensureToken()); ?>">

          <div class="grid grid-cols-1 xl:grid-cols-2 gap-6">
            <div class="space-y-4">
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-paper-plane text-gray-500"></i>
                <?= __("Configurazione invio") ?>
              </h2>
              <p class="text-sm text-gray-600"><?= __("Scegli come inviare le email dal sistema. Puoi usare la funzione PHP <code class=\"text-xs bg-gray-100 px-1 py-0.5 rounded\">mail()</code>, PHPMailer o un server SMTP esterno.") ?></p>
            </div>

            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-5 space-y-5 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div>
                <label for="mail_driver" class="block text-sm font-medium text-gray-700"><?= __("Metodo di invio") ?></label>
                <select id="mail_driver" name="mail_driver" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
                  <?php $selectedDriver = (string)($emailSettings['type'] ?? 'mail'); ?>
                  <option value="mail" <?php echo $selectedDriver === 'mail' ? 'selected' : ''; ?>><?= __("PHP mail()") ?></option>
                  <option value="phpmailer" <?php echo $selectedDriver === 'phpmailer' ? 'selected' : ''; ?>><?= __("PHPMailer") ?></option>
                  <option value="smtp" <?php echo $selectedDriver === 'smtp' ? 'selected' : ''; ?>><?= __("SMTP personalizzato") ?></option>
                </select>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label for="from_email" class="block text-sm font-medium text-gray-700"><?= __("Mittente (email)") ?></label>
                  <input type="email" id="from_email" name="from_email" value="<?php echo HtmlHelper::e((string)($emailSettings['from_email'] ?? '')); ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4" placeholder="<?= htmlspecialchars(__('es. noreply@biblioteca.local'), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div>
                  <label for="from_name" class="block text-sm font-medium text-gray-700"><?= __("Mittente (nome)") ?></label>
                  <input type="text" id="from_name" name="from_name" value="<?php echo HtmlHelper::e((string)($emailSettings['from_name'] ?? '')); ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4" placeholder="<?= htmlspecialchars(__('es. Biblioteca Civica'), ENT_QUOTES, 'UTF-8') ?>">
                </div>
              </div>
            </div>
          </div>

          <div id="smtp-settings-card" class="border border-gray-200 rounded-2xl p-5 bg-white max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
            <div class="flex items-center justify-between mb-4">
              <h3 class="text-sm font-semibold text-gray-900 uppercase tracking-wide"><?= __("Server SMTP") ?></h3>
              <span class="text-xs text-gray-500"><?= __("Disponibile con driver SMTP o PHPMailer") ?></span>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label for="smtp_host" class="block text-sm font-medium text-gray-700"><?= __("Host") ?></label>
                <input type="text" id="smtp_host" name="smtp_host" value="<?php echo HtmlHelper::e((string)($emailSettings['smtp_host'] ?? '')); ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4" placeholder="<?= htmlspecialchars(__('smtp.example.com'), ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div>
                <label for="smtp_port" class="block text-sm font-medium text-gray-700"><?= __("Porta") ?></label>
                <input type="number" min="1" id="smtp_port" name="smtp_port" value="<?php echo HtmlHelper::e((string)($emailSettings['smtp_port'] ?? '587')); ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
              </div>
              <div>
                <label for="smtp_username" class="block text-sm font-medium text-gray-700"><?= __("Username") ?></label>
                <input type="text" id="smtp_username" name="smtp_username" value="<?php echo HtmlHelper::e((string)($emailSettings['smtp_username'] ?? '')); ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
              </div>
              <div>
                <label for="smtp_password" class="block text-sm font-medium text-gray-700"><?= __("Password") ?></label>
                <input type="password" id="smtp_password" autocomplete="off" name="smtp_password" placeholder="<?= !empty($emailSettings['smtp_password']) ? '••••••••' : '' ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
              </div>
              <div>
                <label for="smtp_encryption" class="block text-sm font-medium text-gray-700"><?= __("Crittografia") ?></label>
                <?php $encryption = (string)($emailSettings['smtp_security'] ?? 'tls'); ?>
                <select id="smtp_encryption" name="smtp_encryption" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
                  <option value="tls" <?php echo $encryption === 'tls' ? 'selected' : ''; ?>>TLS</option>
                  <option value="ssl" <?php echo $encryption === 'ssl' ? 'selected' : ''; ?>>SSL</option>
                  <option value="none" <?php echo $encryption === 'none' ? 'selected' : ''; ?>><?= __("Nessuna") ?></option>
                </select>
              </div>
            </div>
          </div>

          <div id="phpmailer-note" class="hidden rounded-2xl border border-gray-200 bg-gray-50 p-5 text-sm text-gray-600">
            <div class="flex items-start gap-3">
              <i class="fas fa-info-circle text-base text-gray-500 mt-0.5"></i>
              <div>
                <p class="font-semibold text-gray-800"><?= __("PHPMailer") ?></p>
                <p><?= __("Quando utilizzi PHPMailer il sistema invia le email tramite il server SMTP configurato qui sotto: host, porta e credenziali si applicano anche a questo driver.") ?></p>
              </div>
            </div>
          </div>

          <div class="border-t border-gray-200 pt-5">
            <h3 class="text-sm font-semibold text-gray-900 uppercase tracking-wide"><?= __("Prova invio") ?></h3>
            <p class="text-sm text-gray-500 mt-1 mb-3"><?= __("Invia un'email di prova con le impostazioni attuali e vedi subito se funziona o qual è l'errore. Salva prima le impostazioni.") ?></p>
            <div class="flex flex-col sm:flex-row sm:items-center gap-3">
              <input type="email" id="test_email" placeholder="<?= htmlspecialchars(__('Destinatario (vuoto = la tua email admin)'), ENT_QUOTES, 'UTF-8') ?>" class="flex-1 rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
              <button type="button" id="btn-test-email" class="inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-gray-100 text-gray-900 text-sm font-semibold hover:bg-gray-200 transition-colors whitespace-nowrap">
                <i class="fas fa-paper-plane"></i>
                <?= __("Invia email di prova") ?>
              </button>
            </div>
            <p id="test-email-result" class="mt-3 text-sm hidden"></p>
          </div>

          <div class="pk-form-actions flex justify-end">
            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
              <i class="fas fa-save"></i>
              <?= __("Salva impostazioni email") ?>
            </button>
          </div>
        </form>
        <script<?= csp_nonce_attr() ?>>
          (function () {
            var btn = document.getElementById('btn-test-email');
            if (!btn) { return; }
            var out = document.getElementById('test-email-result');
            var csrf = document.querySelector('section[data-settings-panel="email"] input[name="csrf_token"]');
            btn.addEventListener('click', function () {
              var to = (document.getElementById('test_email') || {}).value || '';
              btn.disabled = true;
              var original = btn.innerHTML;
              // Built from nodes: the translation is text, and the handler does
              // not depend on the layout's escapeHtml() having loaded yet.
              var spinner = document.createElement('i');
              spinner.className = 'fas fa-spinner fa-spin';
              btn.replaceChildren(spinner, ' ', <?= json_encode(__("Invio in corso…"), JSON_HEX_TAG) ?>);
              out.className = 'mt-3 text-sm text-gray-500';
              out.textContent = '';
              var body = 'test_email=' + encodeURIComponent(to);
              if (csrf) { body += '&csrf_token=' + encodeURIComponent(csrf.value); }
              // Client-side timeout: if the SMTP handshake stalls the request never
              // settles, so without this the button would stay disabled with the
              // spinner forever. AbortController rejects the fetch -> catch -> finally.
              var controller = new AbortController();
              var timeoutId = window.setTimeout(function () { controller.abort(); }, 30000);
              fetch(<?= json_encode(url('/admin/settings/email/test'), JSON_HEX_TAG) ?>, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                body: body,
                signal: controller.signal
              }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                .then(function (res) {
                  out.className = 'mt-3 text-sm ' + (res.j.success ? 'text-green-700' : 'text-red-700');
                  out.textContent = res.j.message || (res.j.success ? <?= json_encode(__('Operazione completata'), JSON_HEX_TAG) ?> : <?= json_encode(__('Errore'), JSON_HEX_TAG) ?>);
                })
                .catch(function () {
                  out.className = 'mt-3 text-sm text-red-700';
                  out.textContent = <?= json_encode(__("Richiesta non riuscita. Riprova."), JSON_HEX_TAG) ?>;
                })
                .finally(function () { window.clearTimeout(timeoutId); btn.disabled = false; btn.innerHTML = original; });
            });
          })();
        </script>
      </section>

      <section data-settings-panel="registration" class="settings-panel <?php echo $activeTab === 'registration' ? 'block' : 'hidden'; ?>">
        <form action="<?= htmlspecialchars(url('/admin/settings/registration'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-8">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
          <div class="border border-gray-200 rounded-2xl p-5 bg-white max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
            <h3 class="text-sm font-semibold text-gray-900 uppercase tracking-wide"><?= __("Registrazione utenti") ?></h3>
            <label class="mt-4 flex items-start gap-3 cursor-pointer">
              <input type="checkbox" name="require_admin_approval" value="1" <?php echo !empty($emailSettings['require_admin_approval']) ? 'checked' : ''; ?> class="mt-1 h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
              <span class="text-sm text-gray-700">
                <span class="block font-medium text-gray-900"><?= __("Richiedi l'approvazione dell'amministratore per le nuove registrazioni") ?></span>
                <span class="block text-gray-500 mt-0.5"><?= __("Se attivo, un nuovo utente resta in attesa finché un amministratore non ne approva l'account. Se disattivo, l'account si attiva automaticamente dopo la verifica dell'email.") ?></span>
              </span>
            </label>

            <div class="mt-5 pt-4 border-t border-gray-100">
              <p class="text-sm font-medium text-gray-900"><?= __("Campi obbligatori alla registrazione") ?></p>
              <p class="text-xs text-gray-500 mt-0.5"><?= __("Disattiva i campi che la tua comunità non vuole raccogliere: diventeranno facoltativi nel modulo di registrazione.") ?></p>
              <div class="mt-3 flex flex-wrap gap-x-6 gap-y-2">
                <label class="flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                  <input type="checkbox" name="require_cognome" value="1" <?php echo !empty($emailSettings['require_cognome']) ? 'checked' : ''; ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                  <?= __("Cognome") ?>
                </label>
                <label class="flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                  <input type="checkbox" name="require_telefono" value="1" <?php echo !empty($emailSettings['require_telefono']) ? 'checked' : ''; ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                  <?= __("Telefono") ?>
                </label>
                <label class="flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                  <input type="checkbox" name="require_indirizzo" value="1" <?php echo !empty($emailSettings['require_indirizzo']) ? 'checked' : ''; ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                  <?= __("Indirizzo") ?>
                </label>
              </div>
            </div>

            <div class="mt-5 pt-4 border-t border-gray-100">
              <p class="text-sm font-medium text-gray-900"><?= __("Campi visibili") ?></p>
              <p class="text-xs text-gray-500 mt-0.5"><?= __("Disattiva i campi facoltativi che non vuoi raccogliere: spariranno dal modulo di registrazione, dal profilo utente, dai moduli utente dell'amministrazione e dall'app. I valori già salvati non vengono cancellati.") ?></p>
              <div class="mt-3 flex flex-wrap gap-x-6 gap-y-2">
                <label class="flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                  <input type="checkbox" name="show_sesso" value="1" <?php echo !empty($emailSettings['show_sesso']) ? 'checked' : ''; ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                  <?= __("Sesso") ?>
                </label>
                <label class="flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                  <input type="checkbox" name="show_cod_fiscale" value="1" <?php echo !empty($emailSettings['show_cod_fiscale']) ? 'checked' : ''; ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                  <?= __("Codice Fiscale") ?>
                </label>
              </div>
            </div>

            <div class="mt-5 pt-4 border-t border-gray-100">
              <p class="text-sm font-medium text-gray-900"><?= __("Campi personalizzati") ?></p>
              <p class="text-xs text-gray-500 mt-0.5"><?= __("Campi aggiuntivi definiti da te (es. username Telegram): compaiono nel modulo di registrazione e nel profilo utente.") ?></p>
              <?php $cfTypeLabels = ['text' => __('Testo'), 'textarea' => __('Testo lungo'), 'email' => __('Email'), 'url' => __('URL'), 'number' => __('Numero'), 'checkbox' => __('Casella di spunta')]; ?>
              <?php if (!empty($registrationCustomFields)): ?>
                <div class="mt-3 space-y-2">
                  <?php foreach ($registrationCustomFields as $cf): $cfId = (int) $cf['id']; ?>
                    <div class="pk-setting-row flex-wrap">
                      <input type="text" name="custom_fields[<?= $cfId ?>][etichetta]" value="<?= htmlspecialchars($cf['etichetta'], ENT_QUOTES, 'UTF-8') ?>" maxlength="100"
                        class="pk-cf-label flex-1 min-w-[10rem] px-3 py-2 rounded-lg border border-gray-300 bg-white text-sm text-gray-900">
                      <select name="custom_fields[<?= $cfId ?>][tipo]" class="px-3 py-2 rounded-lg border border-gray-300 bg-white text-sm text-gray-900">
                        <?php foreach ($cfTypeLabels as $tVal => $tLabel): ?>
                          <option value="<?= $tVal ?>" <?= $cf['tipo'] === $tVal ? 'selected' : '' ?>><?= $tLabel ?></option>
                        <?php endforeach; ?>
                      </select>
                      <label class="flex items-center gap-1.5 text-xs text-gray-700 cursor-pointer">
                        <input type="checkbox" name="custom_fields[<?= $cfId ?>][obbligatorio]" value="1" <?= $cf['obbligatorio'] ? 'checked' : '' ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                        <?= __("Obbligatorio") ?>
                      </label>
                      <label class="flex items-center gap-1.5 text-xs text-gray-700 cursor-pointer">
                        <input type="checkbox" name="custom_fields[<?= $cfId ?>][attivo]" value="1" <?= $cf['attivo'] ? 'checked' : '' ?> class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                        <?= __("Attivo") ?>
                      </label>
                      <label class="flex items-center gap-1.5 text-xs text-red-600 cursor-pointer">
                        <input type="checkbox" name="custom_fields[<?= $cfId ?>][delete]" value="1" class="h-4 w-4 rounded border-gray-300 text-red-600 focus:ring-red-500">
                        <?= __("Elimina") ?>
                      </label>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <div class="mt-3 flex flex-wrap items-center gap-2">
                <input type="text" name="new_custom_field_label" maxlength="100" placeholder="<?= htmlspecialchars(__("Etichetta nuovo campo"), ENT_QUOTES, 'UTF-8') ?>"
                  class="pk-cf-label flex-1 min-w-[10rem] px-3 py-2 rounded-lg border border-gray-300 bg-white text-sm text-gray-900">
                <select name="new_custom_field_type" class="px-3 py-2 rounded-lg border border-gray-300 bg-white text-sm text-gray-900">
                  <?php foreach ($cfTypeLabels as $tVal => $tLabel): ?>
                    <option value="<?= $tVal ?>"><?= $tLabel ?></option>
                  <?php endforeach; ?>
                </select>
                <label class="flex items-center gap-1.5 text-xs text-gray-700 cursor-pointer">
                  <input type="checkbox" name="new_custom_field_required" value="1" class="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
                  <?= __("Obbligatorio") ?>
                </label>
              </div>
              <p class="mt-2 text-xs text-gray-500"><?= __("Le modifiche ai campi vengono salvate insieme alle impostazioni di registrazione.") ?></p>
            </div>
          </div>

          <div class="pk-form-actions flex justify-end">
            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
              <i class="fas fa-save"></i>
              <?= __("Salva impostazioni registrazione") ?>
            </button>
          </div>
        </form>
        <script<?= csp_nonce_attr() ?>>
          // Deleting a custom field cascades to every user's stored value —
          // confirm before submitting when any "Elimina" box is checked.
          (function () {
            var form = document.querySelector('form[action$="/admin/settings/registration"]');
            if (!form) return;
            form.addEventListener('submit', function (e) {
              var toDelete = form.querySelectorAll('input[name^="custom_fields"][name$="[delete]"]:checked');
              if (toDelete.length > 0 &&
                  !window.confirm(<?= json_encode(__("Eliminare i campi personalizzati selezionati? I valori salvati dagli utenti per questi campi verranno rimossi definitivamente."), JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>)) {
                e.preventDefault();
              }
            });
          })();
        </script>
      </section>

      <!-- Email Templates -->
      <section data-settings-panel="templates" class="settings-panel <?php echo $activeTab === 'templates' ? 'block' : 'hidden'; ?>">
        <div class="space-y-6">
          <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-envelope-open-text text-gray-500"></i>
                <?= __("Template email") ?>
              </h2>
              <p class="text-sm text-gray-600"><?= __("Personalizza il contenuto delle mail automatiche con l'editor TinyMCE. Usa i segnaposto <code class=\"text-xs bg-gray-100 px-1 py-0.5 rounded\">{{variabile}}</code> per inserire dati dinamici.") ?></p>
            </div>
            <form method="get" action="<?php echo htmlspecialchars(url('/admin/settings'), ENT_QUOTES, 'UTF-8'); ?>" class="flex items-end gap-2">
              <input type="hidden" name="tab" value="templates">
              <div>
                <label for="template-locale" class="block text-xs font-medium text-gray-600 mb-1"><?= __("Lingua dei template") ?></label>
                <select id="template-locale" name="template_locale" class="rounded-lg border-gray-300 text-sm py-2 px-3" data-pk-action="submit-form">
                  <?php foreach ($templateLocales as $localeCode => $localeName): ?>
                    <option value="<?php echo htmlspecialchars((string) $localeCode, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $localeCode === $templateLocale ? ' selected' : ''; ?>>
                      <?php echo htmlspecialchars((string) $localeName, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <noscript>
                <button type="submit" class="rounded-lg bg-gray-900 text-white text-sm px-3 py-2"><?= __("Carica") ?></button>
              </noscript>
            </form>
          </div>

          <div class="space-y-6">
            <?php foreach ($templates as $template): ?>
              <div class="border border-gray-200 rounded-2xl overflow-hidden shadow-sm">
                <div class="bg-gray-50 px-5 py-4 flex flex-col md:flex-row md:items-center md:justify-between gap-6">
                  <div class="flex-1 min-w-0">
                    <h3 class="text-lg font-semibold text-gray-900"><?php echo HtmlHelper::e(__($template['label'])); ?></h3>
                    <p class="text-sm text-gray-600 mt-1"><?php echo HtmlHelper::e(__($template['description'])); ?></p>
                    <?php if (!empty($template['placeholders'])): ?>
                      <?php $placeholderDescriptions = \App\Support\SettingsMailTemplates::placeholderDescriptions(); ?>
                      <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-gray-500">
                        <span class="font-medium text-gray-700"><?= __("Segnaposto:") ?></span>
                        <?php foreach ($template['placeholders'] as $placeholder): ?>
                          <?php $phDescription = $placeholderDescriptions[$placeholder] ?? ''; ?>
                          <span class="inline-flex items-center rounded-lg bg-gray-200/70 px-2 py-1 text-[11px] font-semibold text-gray-700<?= $phDescription !== '' ? ' cursor-help' : '' ?>"<?= $phDescription !== '' ? ' title="' . HtmlHelper::e($phDescription) . '"' : '' ?>>{{<?php echo HtmlHelper::e($placeholder); ?>}}</span>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                  <div class="flex items-center gap-2 text-xs text-gray-500 shrink-0">
                    <i class="fas fa-code text-gray-400"></i>
                    <span class="font-mono"><?php echo HtmlHelper::e($template['name']); ?></span>
                  </div>
                </div>

                <form action="<?php echo HtmlHelper::e(url('/admin/settings/templates/' . rawurlencode($template['name']))); ?>" method="post" class="p-3 md:p-5 space-y-4">
                  <input type="hidden" name="csrf_token" value="<?php echo HtmlHelper::e(Csrf::ensureToken()); ?>">
                  <input type="hidden" name="template_locale" value="<?php echo htmlspecialchars($templateLocale, ENT_QUOTES, 'UTF-8'); ?>">
                  <div>
                    <label class="block text-sm font-medium text-gray-700"><?= __("Oggetto") ?></label>
                    <input type="text" name="subject" value="<?php echo HtmlHelper::e($template['subject']); ?>" class="mt-1 block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
                  </div>
                  <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2"><?= __("Corpo email") ?></label>
                    <textarea name="body" class="tinymce-editor" data-template="<?php echo HtmlHelper::e($template['name']); ?>"><?php echo HtmlHelper::escape($template['body']); ?></textarea>
                  </div>
                  <div class="pk-form-actions flex justify-end">
                    <button type="submit" class="inline-flex items-center gap-2 px-3 py-2 md:px-5 md:py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
                      <i class="fas fa-save"></i>
                      <?= __("Salva template") ?>
                    </button>
                  </div>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

      <!-- CMS Settings -->
      <section data-settings-panel="cms" class="settings-panel <?php echo $activeTab === 'cms' ? 'block' : 'hidden'; ?>">
        <div class="space-y-6">
          <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-file-alt text-gray-500"></i>
                <?= __("Gestione Contenuti (CMS)") ?>
              </h2>
              <p class="text-sm text-gray-600 mt-1"><?= __("Modifica le pagine statiche del sito") ?></p>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-6 hover:border-gray-300 transition-colors max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div class="flex items-start justify-between gap-4">
                <div class="flex-1">
                  <div class="flex items-center gap-3 mb-2">
                    <div class="w-10 h-10 rounded-xl bg-blue-100 flex items-center justify-center">
                      <i class="fas fa-home text-blue-600"></i>
                    </div>
                    <h3 class="text-lg font-semibold text-gray-900"><?= __("Homepage") ?></h3>
                  </div>
                  <p class="text-sm text-gray-600"><?= __("Modifica i contenuti della homepage: hero, sezioni, eventi e invito finale") ?></p>
                  <div class="mt-3 flex items-center gap-2 text-xs text-gray-500">
                    <i class="fas fa-link"></i>
                    <a href="<?= htmlspecialchars(url('/'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 underline"><?= __("Visualizza pagina live") ?></a>
                  </div>
                </div>
              </div>
              <div class="mt-4">
                <a href="<?= htmlspecialchars(url('/admin/cms/home'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors w-full justify-center">
                  <i class="fas fa-edit"></i>
                  <?= __("Modifica Homepage") ?>
                </a>
              </div>
            </div>

            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-6 hover:border-gray-300 transition-colors max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div class="flex items-start justify-between gap-4">
                <div class="flex-1">
                  <div class="flex items-center gap-3 mb-2">
                    <div class="w-10 h-10 rounded-xl bg-green-100 flex items-center justify-center">
                      <i class="fas fa-info-circle text-green-600"></i>
                    </div>
                    <h3 class="text-lg font-semibold text-gray-900"><?= __("Chi Siamo") ?></h3>
                  </div>
                  <p class="text-sm text-gray-600"><?= __("Gestisci il contenuto della pagina Chi Siamo con testo e immagine personalizzati") ?></p>
                  <div class="mt-3 flex items-center gap-2 text-xs text-gray-500">
                    <i class="fas fa-link"></i>
                    <a href="<?= htmlspecialchars(route_path('about'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 underline"><?= __("Visualizza pagina live") ?></a>
                  </div>
                </div>
              </div>
              <div class="mt-4">
                <a href="<?= htmlspecialchars(url('/admin/cms/chi-siamo'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors w-full justify-center">
                  <i class="fas fa-edit"></i>
                  <?= __("Modifica Chi Siamo") ?>
                </a>
              </div>
            </div>

            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-6 hover:border-gray-300 transition-colors max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div class="flex items-start justify-between gap-4">
                <div class="flex-1">
                  <div class="flex items-center gap-3 mb-2">
                    <div class="w-10 h-10 rounded-xl bg-purple-100 flex items-center justify-center">
                      <i class="fas fa-calendar-alt text-purple-600"></i>
                    </div>
                    <h3 class="text-lg font-semibold text-gray-900"><?= __("Eventi") ?></h3>
                  </div>
                  <p class="text-sm text-gray-600"><?= __("Gestisci gli eventi della biblioteca: crea, modifica ed elimina eventi con immagini e descrizioni") ?></p>
                  <div class="mt-3 flex items-center gap-2 text-xs text-gray-500">
                    <i class="fas fa-link"></i>
                    <a href="<?= htmlspecialchars(route_path('events'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 underline"><?= __("Visualizza pagina live") ?></a>
                  </div>
                </div>
              </div>
              <div class="mt-4">
                <a href="<?= htmlspecialchars(url('/admin/cms/events'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors w-full justify-center">
                  <i class="fas fa-edit"></i>
                  <?= __("Gestisci Eventi") ?>
                </a>
              </div>

              <?php
              /** @var array{image_layout?: string} $eventSettings */
              // 'thumb' is no longer offered: it renders as the hero cover,
              // exactly like 'contained', so a stored 'thumb' selects that.
              $eventImageLayoutChoices = [
                  'contained' => __('Copertina accanto al titolo (max 350px) — consigliata'),
                  'banner'    => __('Banner basso a tutta larghezza (max altezza 220px)'),
                  'full'      => __('Originale a tutta larghezza (grande)'),
              ];
              // Null-safe read: a fresh install or a settings table that
              // hasn't been seeded with the row yet would otherwise raise
              // "Undefined array key 'image_layout'". Coalesce to the
              // default preset, then validate against the allow-list so
              // a stale/typo'd setting also falls back gracefully.
              $eventImageLayout = (string)($eventSettings['image_layout'] ?? 'contained');
              if (!isset($eventImageLayoutChoices[$eventImageLayout])) {
                  $eventImageLayout = 'contained';
              }
              ?>
              <div class="mt-5 pt-5 border-t border-gray-200">
                <form action="<?= htmlspecialchars(url('/admin/settings/events'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-3">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                  <div>
                    <label for="event_image_layout" class="block text-sm font-semibold text-gray-900 mb-1">
                      <?= __("Layout immagine evento") ?>
                    </label>
                    <p class="text-xs text-gray-500 mb-2"><?= __("Definisce come viene visualizzata l'immagine di copertina nella pagina di dettaglio dell'evento.") ?></p>
                    <select
                      id="event_image_layout"
                      name="event_image_layout"
                      class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:outline-none focus:ring-2 focus:ring-gray-900"
                    >
                      <?php foreach ($eventImageLayoutChoices as $value => $label): ?>
                        <option
                          value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"
                          <?= $eventImageLayout === $value ? 'selected' : '' ?>
                        ><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <button
                    type="submit"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors w-full justify-center"
                  >
                    <i class="fas fa-save"></i>
                    <?= __("Salva impostazioni eventi") ?>
                  </button>
                </form>
                <div class="mt-5 pt-5 border-t border-gray-200">
                  <p class="text-sm font-semibold text-gray-900 mb-1"><?= __("Intestazione della pagina eventi") ?></p>
                  <p class="text-xs text-gray-600 mb-3"><?= __("Titolo e sottotitolo in cima alla pagina degli eventi, nella lingua selezionata. La pagina mostra esattamente questi testi; un campo vuoto non mostra nulla.") ?></p>
                  <?php
                  $phPage = 'events';
                  $phAction = url('/admin/settings/headers/events');
                  $phButton = __("Salva intestazione degli eventi");
                  $phLocales = $catalogHeaderLocales ?? [];
                  $phTexts = $eventsHeaderTexts ?? [];
                  $phDefaults = $eventsHeaderDefaults ?? [];
                  require __DIR__ . '/partials/page-header-form.php';
                  ?>
                </div>
              </div>
            </div>

            <?php
            /** @var array<string, string> $catalogHeaderLocales */
            /** @var array<string, array{title: ?string, subtitle: ?string}> $catalogHeaderTexts */
            /** @var array<string, array{title: string, subtitle: string}> $catalogHeaderDefaults */
            ?>
            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-6 hover:border-gray-300 transition-colors max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div class="flex items-start justify-between gap-4">
                <div class="flex-1">
                  <div class="flex items-center gap-3 mb-2">
                    <div class="w-10 h-10 rounded-xl bg-amber-100 flex items-center justify-center">
                      <i class="fas fa-book-open text-amber-600"></i>
                    </div>
                    <h3 class="text-lg font-semibold text-gray-900"><?= __("Catalogo") ?></h3>
                  </div>
                  <p class="text-sm text-gray-600"><?= __("Titolo e sottotitolo in cima alla pagina del catalogo, nella lingua selezionata. La pagina mostra esattamente questi testi; un campo vuoto non mostra nulla.") ?></p>
                  <div class="mt-3 flex items-center gap-2 text-xs text-gray-500">
                    <i class="fas fa-link"></i>
                    <a href="<?= htmlspecialchars(route_path('catalog'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 underline"><?= __("Visualizza pagina live") ?></a>
                  </div>
                </div>
              </div>
              <div class="mt-5 pt-5 border-t border-gray-200">
                <?php
                $phPage = 'catalog';
                $phAction = url('/admin/settings/catalog-header');
                $phButton = __("Salva intestazione del catalogo");
                $phLocales = $catalogHeaderLocales;
                $phTexts = $catalogHeaderTexts;
                $phDefaults = $catalogHeaderDefaults;
                require __DIR__ . '/partials/page-header-form.php';
                ?>
              </div>
            </div>
          </div>

          <div class="bg-blue-50 border border-blue-200 rounded-2xl p-5">
            <div class="flex items-start gap-3">
              <i class="fas fa-lightbulb text-blue-600 text-lg mt-0.5"></i>
              <div class="text-sm text-blue-800">
                <p class="font-semibold mb-1"><?= __("Suggerimento") ?></p>
                <p><?= __("Utilizza l'editor TinyMCE per formattare il testo e Uppy per caricare immagini di alta qualità. Le modifiche saranno immediatamente visibili nella pagina pubblica.") ?></p>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- Contacts Settings -->
      <?php include __DIR__ . '/contacts-tab.php'; ?>

      <!-- Privacy Settings -->
      <?php include __DIR__ . '/privacy-tab.php'; ?>

      <!-- Messages Tab -->
      <?php include __DIR__ . '/messages-tab.php'; ?>

      <!-- Label Settings -->
      <section data-settings-panel="labels" class="settings-panel <?php echo $activeTab === 'labels' ? 'block' : 'hidden'; ?>">
        <form action="<?= htmlspecialchars(url('/admin/settings/labels'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-8">
          <input type="hidden" name="csrf_token" value="<?php echo HtmlHelper::e(Csrf::ensureToken()); ?>">

          <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="space-y-4">
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-barcode text-gray-500"></i>
                <?= __("Configurazione Etichette Libri") ?>
              </h2>
              <p class="text-sm text-gray-600">
                <?= __("Seleziona il formato delle etichette da stampare per i libri.") ?>
                <?= __("Il formato scelto verrà utilizzato per generare i PDF delle etichette con codice a barre.") ?>
              </p>
            </div>

            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-5 space-y-5 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <div>
                <label for="label_format" class="block text-sm font-medium text-gray-700 mb-3">
                  <?= __("Formato Etichetta") ?>
                </label>

                <?php
                $currentWidth = (int)($labelSettings['width'] ?? 25);
                $currentHeight = (int)($labelSettings['height'] ?? 38);
                $currentFormat = "{$currentWidth}x{$currentHeight}";

                $labelFormats = [
                  ['width' => 25, 'height' => 38, 'name' => '25×38mm', 'desc' => __("Standard dorso libri (più comune)")],
                  ['width' => 50, 'height' => 25, 'name' => '50×25mm', 'desc' => __("Formato orizzontale per dorso")],
                  ['width' => 70, 'height' => 36, 'name' => '70×36mm', 'desc' => __("Etichette interne grandi (Herma 4630, Avery 3490)")],
                  ['width' => 25, 'height' => 40, 'name' => '25×40mm', 'desc' => __("Standard Tirrenia catalogazione")],
                  ['width' => 34, 'height' => 48, 'name' => '34×48mm', 'desc' => __("Formato quadrato Tirrenia")],
                  ['width' => 52, 'height' => 30, 'name' => '52×30mm', 'desc' => __("Formato biblioteche scolastiche (compatibili A4)")],
                ];
                $presetKeys = array_map(static fn(array $format): string => $format['width'] . 'x' . $format['height'], $labelFormats);
                $isCustomFormat = !in_array($currentFormat, $presetKeys, true);
                ?>

                <div class="space-y-3">
                  <?php foreach ($labelFormats as $format): ?>
                    <?php
                      $formatKey = "{$format['width']}x{$format['height']}";
                      $isSelected = $formatKey === $currentFormat;
                    ?>
                    <label class="flex items-start gap-3 p-4 border-2 rounded-xl cursor-pointer transition-all <?php echo $isSelected ? 'border-gray-900 bg-gray-100' : 'border-gray-200 hover:border-gray-300 bg-white'; ?>">
                      <input type="radio"
                             name="label_format"
                             value="<?php echo HtmlHelper::e($formatKey); ?>"
                             <?php echo $isSelected ? 'checked' : ''; ?>
                             class="mt-1 w-4 h-4 aspect-square shrink-0 text-gray-900 focus:ring-gray-500">
                      <div class="flex-1">
                        <div class="flex flex-col md:flex-row items-start md:items-center gap-2">
                          <span class="font-semibold text-gray-900"><?php echo HtmlHelper::e($format['name']); ?></span>
                          <span class="text-xs text-gray-500">(<?php echo $format['width']; ?>×<?php echo $format['height']; ?>mm)</span>
                        </div>
                        <p class="text-sm text-gray-600 mt-1"><?php echo HtmlHelper::e($format['desc']); ?></p>
                      </div>
                    </label>
                  <?php endforeach; ?>
                  <label class="flex items-start gap-3 p-4 border-2 rounded-xl cursor-pointer transition-all <?php echo $isCustomFormat ? 'border-gray-900 bg-gray-100' : 'border-gray-200 hover:border-gray-300 bg-white'; ?>">
                    <input type="radio" name="label_format" value="custom" <?php echo $isCustomFormat ? 'checked' : ''; ?> class="mt-1 w-4 h-4">
                    <div class="flex-1">
                      <span class="font-semibold text-gray-900"><?= __('Dimensioni personalizzate') ?></span>
                      <div class="grid grid-cols-2 gap-3 mt-3">
                        <label class="text-sm"><?= __('Larghezza (mm)') ?><input type="number" name="custom_width" min="10" max="100" value="<?= $currentWidth ?>" class="form-input mt-1"></label>
                        <label class="text-sm"><?= __('Altezza (mm)') ?><input type="number" name="custom_height" min="10" max="100" value="<?= $currentHeight ?>" class="form-input mt-1"></label>
                      </div>
                    </div>
                  </label>
                </div>
              </div>

              <fieldset class="border-t border-gray-200 pt-5">
                <legend class="font-semibold text-gray-900 mb-3"><?= __('Contenuto etichetta') ?></legend>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <?php foreach ([
                    'show_app_name' => __('Nome applicazione'),
                    'show_title' => __('Titolo libro'),
                    'show_subtitle' => __('Sottotitolo libro'),
                    'show_author_publisher' => __('Autore ed editore'),
                    'show_dewey' => __('Codice Dewey'),
                  ] as $settingKey => $settingLabel): ?>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                      <input type="checkbox" name="<?= $settingKey ?>" value="1" <?= !empty($labelSettings[$settingKey]) ? 'checked' : '' ?> class="rounded border-gray-300">
                      <?= HtmlHelper::e($settingLabel) ?>
                    </label>
                  <?php endforeach; ?>
                </div>
              </fieldset>

              <fieldset class="border-t border-gray-200 pt-5">
                <legend class="font-semibold text-gray-900 mb-1"><?= __('Spaziatura') ?></legend>
                <p class="text-sm text-gray-500 mb-3"><?= __('Il contenuto si adatta automaticamente alle dimensioni dell\'etichetta. Aggiungi un margine interno extra per rifinire il layout.') ?></p>
                <label class="text-sm text-gray-700"><?= __('Margine interno (mm)') ?>
                  <input type="number" name="label_padding" min="0" max="30" step="0.5" value="<?= htmlspecialchars((string) ($labelSettings['padding'] ?? 0), ENT_QUOTES, 'UTF-8') ?>" class="form-input mt-1 w-32">
                </label>
              </fieldset>

              <div class="pk-inline-note">
                <div class="flex gap-2">
                  <i class="fas fa-info-circle text-blue-600 mt-0.5"></i>
                  <div class="text-sm text-blue-800">
                    <p class="font-medium mb-1"><?= __("Nota:") ?></p>
                    <p><?= __("Il formato selezionato verrà applicato a tutte le etichette generate dal sistema.") ?>
                    <?= __("Assicurati che corrisponda al tipo di carta per etichette che utilizzi.") ?></p>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="pk-form-actions flex justify-end">
            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
              <i class="fas fa-save"></i>
              <?= __("Salva impostazioni etichette") ?>
            </button>
          </div>
        </form>
      </section>

      <!-- Card Settings -->
      <?php if (\App\Support\Features::enabled('patron_cards') || \App\Support\Permissions::mayConfigure()) { include __DIR__ . '/cards-tab.php'; } ?>

      <!-- Sharing Settings -->
      <section data-settings-panel="sharing" class="settings-panel <?php echo $activeTab === 'sharing' ? 'block' : 'hidden'; ?>">
        <form action="<?= htmlspecialchars(url('/admin/settings/sharing'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-8">
          <input type="hidden" name="csrf_token" value="<?php echo HtmlHelper::e(Csrf::ensureToken()); ?>">

          <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="space-y-4">
              <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
                <i class="fas fa-share-alt text-gray-500"></i>
                <?= __("Condivisione") ?>
              </h2>
              <p class="text-sm text-gray-600">
                <?= __("Seleziona i pulsanti di condivisione da mostrare nella pagina del libro.") ?>
              </p>

              <!-- Live Preview -->
              <div class="mt-6">
                <h3 class="text-sm font-medium text-gray-700 mb-3"><?= __("Anteprima") ?></h3>
                <div id="sharing-preview" class="flex flex-wrap gap-2 p-4 bg-gray-50 border border-gray-200 rounded-xl min-h-[48px]">
                </div>
              </div>
            </div>

            <div class="bg-gray-50 border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
              <?php
              $enabledProviders = array_filter(array_map('trim', explode(',', (string) \App\Support\ConfigStore::get('sharing.enabled_providers', ''))));
              $allProviders = \App\Support\SharingProviders::all();
              foreach ($allProviders as $slug => $provider):
                  $checked = in_array($slug, $enabledProviders, true);
              ?>
                <label class="flex items-center gap-3 p-3 border rounded-xl cursor-pointer transition-all <?= $checked ? 'border-gray-400 bg-white' : 'border-gray-200 bg-white hover:border-gray-300' ?>">
                  <input type="checkbox"
                         name="sharing_providers[]"
                         value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>"
                         <?= $checked ? 'checked' : '' ?>
                         class="sharing-provider-checkbox w-4 h-4 rounded text-gray-900 focus:ring-gray-500"
                         data-slug="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>"
                         data-icon="<?= htmlspecialchars($provider['icon'], ENT_QUOTES, 'UTF-8') ?>">
                  <span class="pk-share-tile inline-flex items-center justify-center w-8 h-8 rounded-lg text-white text-sm">
                    <i class="<?= htmlspecialchars($provider['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                  </span>
                  <span class="font-medium text-gray-800"><?= htmlspecialchars($provider['name'], ENT_QUOTES, 'UTF-8') ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="pk-form-actions flex justify-end">
            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
              <i class="fas fa-save"></i>
              <?= __("Salva impostazioni condivisione") ?>
            </button>
          </div>
        </form>
      </section>

      <!-- Advanced Settings -->
      <?php include __DIR__ . '/advanced-tab.php'; ?>

      <!-- Loans Settings -->
      <?php include __DIR__ . '/loans-tab.php'; ?>

      <?php if (\App\Support\Permissions::mayConfigure()) { include __DIR__ . '/modules-tab.php'; } ?>

      <!-- Circulation: patron types and rules matrix (administrators only: no data, no panel) -->
      <?php if (is_array($circulationData ?? null)) { include __DIR__ . '/circulation-tab.php'; } ?>
  </div>
</div>

<style<?= csp_nonce_attr() ?>>
  /* Fix radio button size - override contrast-fixes.css */
  input[type="radio"][name="label_format"] {
    width: 1rem !important;
    height: 1rem !important;
    min-height: 1rem !important;
    min-width: 1rem !important;
  }
</style>

<script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('tinymce/tinymce.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script<?= csp_nonce_attr() ?>>
  document.addEventListener('DOMContentLoaded', () => {
    const sections = <?= json_encode($settingsSections, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const links = document.querySelectorAll('[data-settings-section]');
    const panels = document.querySelectorAll('[data-settings-panel]');
    const title = document.getElementById('settings-section-title');
    const description = document.getElementById('settings-section-description');
    const menu = document.getElementById('workspace-settings-menu');
    const navigation = document.getElementById('workspace-navigation');
    const pageMenu = document.getElementById('settings-page-menu');
    const serverSection = <?= json_encode($activeTab, JSON_HEX_TAG | JSON_HEX_AMP) ?>;

    // Index labels and descriptions only. Never read credentials, field
    // values, message bodies or other editable content into the index.
    const search = document.getElementById('settings-search');
    const groups = pageMenu.querySelectorAll('.pk-settings-switcher__group');
    const normalise = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase();
    const settingsIndex = Array.from(pageMenu.querySelectorAll('[data-settings-section]'), link => {
      const key = link.dataset.settingsSection;
      const section = sections[key];
      const panel = Array.from(panels).find(item => item.dataset.settingsPanel === key);
      const labels = panel ? Array.from(panel.querySelectorAll('h2, h3, label[for]'), label => label.textContent) : [];
      return {link, terms: normalise([section.group, section.label, section.description, ...labels].join(' '))};
    });
    function filterSettings() {
      const words = normalise(search.value).trim().split(/\s+/);
      for (const {link, terms} of settingsIndex) link.hidden = !words.every(word => terms.includes(word));
      for (const group of groups) group.hidden = !group.querySelector('a:not([hidden])');
      document.getElementById('settings-no-results').hidden = settingsIndex.some(item => !item.link.hidden);
    }
    search.addEventListener('input', filterSettings);
    search.addEventListener('keydown', event => {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      settingsIndex.find(item => !item.link.hidden)?.link.click();
    });
    pageMenu.addEventListener('toggle', () => {
      if (!pageMenu.open) {
        search.value = '';
        filterSettings();
      } else if (window.matchMedia('(pointer: fine)').matches) {
        search.focus({preventScroll: true});
      }
    });

    function fitSectionMenu(onOpen = false) {
      if (!pageMenu.open) return;
      const summary = pageMenu.querySelector('summary');
      const viewport = window.visualViewport;
      const viewportBottom = viewport ? viewport.height + viewport.offsetTop : window.innerHeight;
      if (onOpen && summary.getBoundingClientRect().bottom > viewportBottom - 180) {
        window.scrollBy({ top: summary.getBoundingClientRect().top - 90, behavior: 'instant' });
      }
      const available = viewportBottom - summary.getBoundingClientRect().bottom - 26;
      pageMenu.style.setProperty('--settings-menu-space', `${Math.max(120, available)}px`);
    }
    pageMenu.addEventListener('toggle', () => fitSectionMenu(true));
    window.addEventListener('resize', () => fitSectionMenu());
    window.visualViewport?.addEventListener('resize', () => fitSectionMenu());

    panels.forEach(panel => {
      panel.id = `settings-panel-${panel.dataset.settingsPanel}`;
      panel.setAttribute('aria-labelledby', 'settings-section-title');
    });

    function activateSection(name) {
      if (!Object.hasOwn(sections, name)) name = 'general';
      links.forEach(link => {
        const active = link.dataset.settingsSection === name;
        link.classList.toggle('pk-nav-current', active);
        if (active) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
      });
      panels.forEach(panel => {
        const active = panel.dataset.settingsPanel === name;
        panel.classList.toggle('hidden', !active);
        panel.classList.toggle('block', active);
      });
      title.textContent = sections[name].label;
      description.textContent = sections[name].description;
      document.querySelector('[data-settings-current-label]').textContent = sections[name].label;
      if (menu) menu.open = true;
      return name;
    }

    links.forEach(link => link.addEventListener('click', event => {
      // Direct URLs continue to support bookmarks, new tabs and no-JS use.
      if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      const name = activateSection(link.dataset.settingsSection);
      pageMenu.open = false;
      const url = new URL(window.location.href);
      url.searchParams.set('tab', name);
      url.hash = '';
      if (url.href !== window.location.href) window.history.pushState({}, '', url);
      // A section change presents its heading, rather than keeping the scroll
      // offset of the previous form or leaving focus inside a hidden panel.
      window.setTimeout(() => {
        window.scrollTo({ top: 0, behavior: 'instant' });
        title.tabIndex = -1;
        title.focus({ preventScroll: true });
      }, window.innerWidth < 1024 ? 180 : 0);
    }));

    const initialUrl = new URL(window.location.href);
    const initialHash = initialUrl.hash.substring(1);
    const legacySectionHash = Object.hasOwn(sections, initialHash);
    const initial = activateSection(legacySectionHash ? initialHash : initialUrl.searchParams.get('tab') || serverSection);
    initialUrl.searchParams.set('tab', initial);
    // A content anchor identifies a form inside the selected section.
    if (legacySectionHash) initialUrl.hash = '';
    window.history.replaceState(window.history.state, '', initialUrl);
    window.addEventListener('popstate', () => {
      const url = new URL(window.location.href);
      activateSection(url.searchParams.get('tab') || url.hash.substring(1) || 'general');
    });

    document.addEventListener('pointerdown', event => {
      if (pageMenu.open && !pageMenu.contains(event.target)) pageMenu.open = false;
    });
    pageMenu.addEventListener('keydown', event => {
      if (event.key !== 'Escape' || !pageMenu.open) return;
      event.preventDefault();
      event.stopPropagation();
      pageMenu.open = false;
      pageMenu.querySelector('summary').focus();
    });
    // Keep the settings parent and current subsection in view on entry.
    requestAnimationFrame(() => {
      if (!menu) return; // Staff can use this page without the admin sidebar group.
      navigation.scrollTop += menu.getBoundingClientRect().top - navigation.getBoundingClientRect().top - 12;
    });

    if (window.tinymce) {
      tinymce.init({
        selector: 'textarea.tinymce-editor',
        // #299: never rewrite URLs against the admin page's base_url — it
        // prefixes links/placeholders with /admin and double-prefixes on re-edit.
        convert_urls: false,
        base_url: <?= json_encode(assetUrl('tinymce'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
        suffix: '.min',
        language: <?= json_encode(tinymce_language(), JSON_HEX_TAG) ?>,
        model: 'dom',
        license_key: 'gpl',
        menubar: false,
        height: 320,
        plugins: 'link lists table code autoresize',
        toolbar: 'undo redo | styles | bold italic underline | alignleft aligncenter alignright | bullist numlist | link table | code',
        style_formats: [
          { title: <?= json_encode(__('Paragraph'), JSON_HEX_TAG) ?>, format: 'p' },
          { title: <?= json_encode(__('Heading 1'), JSON_HEX_TAG) ?>, format: 'h1' },
          { title: <?= json_encode(__('Heading 2'), JSON_HEX_TAG) ?>, format: 'h2' },
          { title: <?= json_encode(__('Heading 3'), JSON_HEX_TAG) ?>, format: 'h3' },
          { title: <?= json_encode(__('Heading 4'), JSON_HEX_TAG) ?>, format: 'h4' },
          { title: <?= json_encode(__('Heading 5'), JSON_HEX_TAG) ?>, format: 'h5' },
          { title: <?= json_encode(__('Heading 6'), JSON_HEX_TAG) ?>, format: 'h6' }
        ],
        branding: false,
        relative_urls: false,
        remove_script_host: false,
        setup: function(editor) {
          // Save TinyMCE content to textarea before form submit
          editor.on('init', function() {
            const form = editor.getElement().closest('form');
            if (form) {
              form.addEventListener('submit', function(e) {
                tinymce.triggerSave();
              });
            }
          });
        },
      });
    }

    const driverSelect = document.getElementById('mail_driver');
    const smtpCard = document.getElementById('smtp-settings-card');
    const phpmailerNote = document.getElementById('phpmailer-note');

    function updateEmailDriverUI() {
      if (!driverSelect) return;
      const value = driverSelect.value;
      if (smtpCard) {
        // 'phpmailer' uses the same DB-stored SMTP host/port/credentials as
        // 'smtp' (see Mailer.php), so the card stays visible for both drivers.
        smtpCard.classList.toggle('hidden', value !== 'smtp' && value !== 'phpmailer');
      }
      if (phpmailerNote) {
        phpmailerNote.classList.toggle('hidden', value !== 'phpmailer');
      }
    }

    if (driverSelect) {
      driverSelect.addEventListener('change', updateEmailDriverUI);
      updateEmailDriverUI();
    }

    const previewWrapper = document.getElementById('logo-preview-wrapper');
    const previewImage = document.getElementById('logo-preview-image');
    const previewLabel = document.getElementById('logo-preview-label');
    const removeLogoCheckbox = document.querySelector('input[name="remove_logo"]');
    const logoFileInput = document.getElementById('logo-file-input');
    const originalLogoSrc = previewWrapper ? previewWrapper.dataset.originalSrc || '' : '';
    let currentLogoPreviewSrc = originalLogoSrc;
    let tempLogoObjectUrl = null;
    let uppyLogoInstance = null;

    const setLogoPreview = (src) => {
      if (!previewWrapper || !previewImage || !previewLabel) return;
      if (src) {
        previewImage.src = src;
        previewWrapper.classList.remove('hidden');
        previewImage.classList.remove('hidden');
        previewLabel.textContent = <?= json_encode(__("Anteprima logo"), JSON_HEX_TAG) ?>;
        currentLogoPreviewSrc = src;
      } else {
        previewImage.src = '';
        previewImage.classList.add('hidden');
        previewLabel.textContent = <?= json_encode(__("Nessun logo caricato"), JSON_HEX_TAG) ?>;
        previewWrapper.classList.add('hidden');
        currentLogoPreviewSrc = '';
      }
    };

    if (!originalLogoSrc) {
      setLogoPreview('');
    }

    if (removeLogoCheckbox) {
      removeLogoCheckbox.addEventListener('change', (event) => {
        if (event.target.checked) {
          if (logoFileInput) {
            logoFileInput.value = '';
          }
          if (tempLogoObjectUrl) {
            URL.revokeObjectURL(tempLogoObjectUrl);
            tempLogoObjectUrl = null;
          }
          setLogoPreview('');
          if (uppyLogoInstance) {
            uppyLogoInstance.reset();
          }
        } else {
          if (currentLogoPreviewSrc) {
            setLogoPreview(currentLogoPreviewSrc);
          } else if (originalLogoSrc) {
            setLogoPreview(originalLogoSrc);
          }
        }
      });
    }

    // Initialize Uppy for logo upload
    if (typeof Uppy !== 'undefined') {
      try {
        const uppyLogo = new Uppy({
          restrictions: {
            maxFileSize: 2 * 1024 * 1024, // 2MB
            maxNumberOfFiles: 1,
            allowedFileTypes: ['image/png', 'image/jpeg', 'image/webp']
          },
          autoProceed: false
        });

        uppyLogoInstance = uppyLogo;

        uppyLogo.use(UppyDragDrop, {
          target: '#uppy-logo-upload',
          note: <?= json_encode(__("PNG, JPG o WebP (max 2MB)"), JSON_HEX_TAG) ?>,
          locale: {
            strings: {
              dropHereOr: <?= json_encode(__("Trascina qui il logo o %{browse}"), JSON_HEX_TAG) ?>,
              dropPasteFiles: <?= json_encode(__("Trascina qui il logo o %{browse}"), JSON_HEX_TAG) ?>,
              browse: <?= json_encode(__("seleziona file"), JSON_HEX_TAG) ?>
            }
          }
        });

        uppyLogo.use(UppyProgressBar, {
          target: '#uppy-logo-progress',
          hideAfterFinish: false
        });

        uppyLogo.on('file-added', (file) => {
          if (removeLogoCheckbox) {
            removeLogoCheckbox.checked = false;
          }

          // Preview via an object URL — works for SVG logos too, which Uppy's
          // ThumbnailGenerator does not rasterise. blob: is allowed by img-src,
          // so no CSP issue (the #292 breakage was a blob: fetch on connect-src).
          let previewSrc = '';
          if (file.data instanceof Blob) {
            if (tempLogoObjectUrl) {
              URL.revokeObjectURL(tempLogoObjectUrl);
            }
            tempLogoObjectUrl = URL.createObjectURL(file.data);
            previewSrc = tempLogoObjectUrl;
            setLogoPreview(previewSrc);
            currentLogoPreviewSrc = previewSrc;
          }

          // Transfer Uppy's File to the hidden input the form submits.
          const dataTransfer = new DataTransfer();
          const normalized = file.data instanceof File
            ? file.data
            : new File([file.data], file.name, { type: file.type });
          dataTransfer.items.add(normalized);
          if (logoFileInput) {
            logoFileInput.files = dataTransfer.files;
          }
        });

        uppyLogo.on('file-removed', () => {
          if (logoFileInput) {
            logoFileInput.value = '';
          }
          if (tempLogoObjectUrl) {
            URL.revokeObjectURL(tempLogoObjectUrl);
            tempLogoObjectUrl = null;
          }
          if (removeLogoCheckbox && removeLogoCheckbox.checked) {
            setLogoPreview('');
            return;
          }
          if (removeLogoCheckbox) {
            removeLogoCheckbox.checked = false;
          }
          if (originalLogoSrc) {
            setLogoPreview(originalLogoSrc);
            currentLogoPreviewSrc = originalLogoSrc;
          } else {
            setLogoPreview('');
          }
        });

        uppyLogo.on('restriction-failed', (file, error) => {
          window.SwalApp.error(
            <?= json_encode(__("Errore Upload"), JSON_HEX_TAG) ?>,
            error.message
          );
        });
      } catch (error) {
        console.error('Error initializing Uppy for logo:', error);
        if (logoFileInput) {
          logoFileInput.style.display = 'block';
        }
      }
    } else {
      // Fallback to regular file input
      if (logoFileInput) {
        logoFileInput.style.display = 'block';
      }
    }

    // Sharing providers live preview
    const sharingPreview = document.getElementById('sharing-preview');
    const sharingCheckboxes = document.querySelectorAll('.sharing-provider-checkbox');
    function updateSharingPreview() {
      if (!sharingPreview) return;
      sharingPreview.replaceChildren();
      sharingCheckboxes.forEach(cb => {
        if (!cb.checked) return;
        const btn = document.createElement('span');
        btn.className = 'pk-share-tile inline-flex items-center justify-center w-9 h-9 rounded-lg text-white text-sm';
        const icon = document.createElement('i');
        icon.className = cb.dataset.icon;
        btn.appendChild(icon);
        sharingPreview.appendChild(btn);
      });
      if (sharingPreview.children.length === 0) {
        const empty = document.createElement('span');
        empty.className = 'text-sm text-gray-400';
        empty.textContent = <?= json_encode(__("Nessun pulsante selezionato"), JSON_HEX_TAG) ?>;
        sharingPreview.appendChild(empty);
      }
    }
    function syncSharingCardState(cb) {
      const label = cb.closest('label');
      if (!label) return;
      if (cb.checked) {
        label.classList.remove('border-gray-200', 'hover:border-gray-300');
        label.classList.add('border-gray-400');
      } else {
        label.classList.remove('border-gray-400');
        label.classList.add('border-gray-200', 'hover:border-gray-300');
      }
    }
    sharingCheckboxes.forEach(cb => {
      cb.addEventListener('change', () => { updateSharingPreview(); syncSharingCardState(cb); });
      syncSharingCardState(cb);
    });
    updateSharingPreview();
  });
</script>
