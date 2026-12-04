<?php
use App\Support\HtmlHelper;
use App\Support\Csrf;

$csrfToken = Csrf::ensureToken();
$errorKey = (string)($_GET['error'] ?? '');
$availableLocales = isset($availableLocales) && is_array($availableLocales)
    ? $availableLocales
    : \App\Support\I18n::getAvailableLocales();
$selectedLocale = isset($selectedLocale) && is_string($selectedLocale)
    ? $selectedLocale
    : \App\Support\I18n::getInstallationLocale();
?>
<div class="py-8">
  <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-semibold text-gray-900"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= __("Nuovo utente") ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

      <p class="text-sm text-gray-500 mt-1"><?= __("Crea un nuovo profilo amministratore o lettore.") ?></p>
    <?php
$workspaceHeader['context'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <?php if ($errorKey !== ''): ?>
      <div class="mb-6 border border-red-200 bg-red-50 text-red-700 rounded-lg px-4 py-3 text-sm" role="alert">
        <?php if ($errorKey === 'missing_fields'): ?>
          <?= __("Compila tutti i campi obbligatori prima di salvare.") ?>
        <?php elseif ($errorKey === 'email_exists'): ?>
          <?= __("Email già registrata") ?>
        <?php elseif ($errorKey === 'cf_exists'): ?>
          <?= __("Codice fiscale già registrato") ?>
        <?php elseif ($errorKey === 'tessera_exists'): ?>
          <?= __("Codice tessera già assegnato") ?>
        <?php elseif ($errorKey === 'name_too_long'): ?>
          <?= __("Nome o cognome troppo lungo (massimo 100 caratteri)") ?>
        <?php elseif ($errorKey === 'email_too_long'): ?>
          <?= __("Email troppo lunga (massimo 255 caratteri)") ?>
        <?php elseif ($errorKey === 'phone_too_long'): ?>
          <?= __("Numero di telefono troppo lungo") ?>
        <?php elseif ($errorKey === 'invalid_email'): ?>
          <?= __("Indirizzo email non valido.") ?>
        <?php elseif ($errorKey === 'invalid_date'): ?>
          <?= __("Data non valida.") ?>
        <?php elseif ($errorKey === 'invalid_field'): ?>
          <?= __("Controlla i dati inseriti: un valore non è valido o è troppo lungo.") ?>
        <?php elseif ($errorKey === 'password_too_short'): ?>
          <?= __("La password deve essere lunga almeno 8 caratteri.") ?>
        <?php elseif ($errorKey === 'password_too_long'): ?>
          <?= __("La password non può superare i 72 byte: le lettere accentate e alcuni simboli ne occupano più di uno.") ?>
        <?php elseif ($errorKey === 'password_needs_upper_lower_number'): ?>
          <?= __("La password deve contenere almeno una lettera maiuscola, una minuscola e un numero.") ?>
        <?php elseif ($errorKey === 'db_error'): ?>
          <?= __("Impossibile salvare l'utente. Riprova più tardi.") ?>
        <?php elseif ($errorKey === 'csrf'): ?>
          <?= __("La sessione è scaduta. Aggiorna la pagina e riprova.") ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <form action="<?= htmlspecialchars(url('/admin/users/store'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-6" id="user-form">
      <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e($csrfToken); ?>">

      <section class="bg-white border border-gray-200 rounded-lg p-6 space-y-4">
        <h2 class="text-lg font-medium text-gray-900"><?= __("Tipologia account") ?></h2>
        <?php require __DIR__ . '/permessi.php'; ?>
        <div class="grid gap-4 md:grid-cols-2">
          <div>
            <label for="tipo_utente" class="block text-sm font-medium text-gray-700"><?= __("Tipo utente") ?></label>
            <select id="tipo_utente" name="tipo_utente" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900">
              <option value="standard" selected><?= __("Standard") ?></option>
              <option value="premium"><?= __("Premium") ?></option>
              <?php if (in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true)): ?>
              <option value="staff"><?= __("Staff") ?></option>
              <?php endif; ?>
              <?php if (($_SESSION['user']['tipo_utente'] ?? '') === 'admin'): ?>
              <option value="admin"><?= __("Amministratore") ?></option>
              <?php endif; ?>
            </select>
            <p class="text-xs text-gray-500 mt-1" id="role-hint"><?= __("Definisce i privilegi dell'utente.") ?></p>
          </div>
          <div>
            <label for="stato" class="block text-sm font-medium text-gray-700"><?= __("Stato") ?></label>
            <select id="stato" name="stato" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900">
              <option value="attivo" selected><?= __("Attivo") ?></option>
              <option value="sospeso"><?= __("Sospeso") ?></option>
              <option value="scaduto"><?= __("Scaduto") ?></option>
            </select>
          </div>
          <?php require __DIR__ . '/tipologia-lettore.php'; ?>
        </div>
      </section>

      <section class="bg-white border border-gray-200 rounded-lg p-6 space-y-4">
        <h2 class="text-lg font-medium text-gray-900"><?= __("Informazioni personali") ?></h2>
        <div class="grid gap-4 md:grid-cols-2">
          <div>
            <label for="nome" class="block text-sm font-medium text-gray-700"><?= __("Nome") ?> *</label>
            <input type="text" id="nome" name="nome" required aria-required="true" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("Nome"), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div>
            <label for="cognome" class="block text-sm font-medium text-gray-700"><?= __("Cognome") ?><?= \App\Support\RegistrationFields::isRequired('cognome') ? ' *' : '' ?></label>
            <input type="text" id="cognome" name="cognome" <?= \App\Support\RegistrationFields::isRequired('cognome') ? 'required aria-required="true"' : '' ?> class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("Cognome"), ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>
        <div class="grid gap-4 md:grid-cols-2" data-admin-hide>
          <div>
            <label for="data_nascita" class="block text-sm font-medium text-gray-700"><?= __("Data di nascita") ?></label>
            <input type="date" id="data_nascita" name="data_nascita" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900">
          </div>
          <?php if (\App\Support\RegistrationFields::isVisible('sesso')): ?>
          <div>
            <label for="sesso" class="block text-sm font-medium text-gray-700"><?= __("Sesso") ?></label>
            <select id="sesso" name="sesso" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900">
              <option value="" selected><?= __("-- Seleziona --") ?></option>
              <option value="M"><?= __("Maschio") ?></option>
              <option value="F"><?= __("Femmina") ?></option>
              <option value="Altro"><?= __("Altro") ?></option>
            </select>
          </div>
          <?php endif; ?>
        </div>
        <div data-admin-hide>
          <label for="indirizzo" class="block text-sm font-medium text-gray-700"><?= __("Indirizzo completo") ?></label>
          <textarea id="indirizzo" name="indirizzo" rows="3" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("Via, numero civico, città, CAP"), ENT_QUOTES, 'UTF-8') ?>"></textarea>
        </div>
        <?php if (\App\Support\RegistrationFields::isVisible('cod_fiscale')): ?>
        <div data-admin-hide>
          <label for="cod_fiscale" class="block text-sm font-medium text-gray-700"><?= __("Codice Fiscale") ?></label>
          <input type="text" id="cod_fiscale" name="cod_fiscale" maxlength="16" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("es. RSSMRA80A01H501U"), ENT_QUOTES, 'UTF-8') ?>" style="text-transform: uppercase;">
          <p class="text-xs text-gray-500 mt-1"><?= __("Codice fiscale italiano (opzionale)") ?></p>
        </div>
        <?php endif; ?>
      </section>

      <section class="bg-white border border-gray-200 rounded-lg p-6 space-y-4">
        <h2 class="text-lg font-medium text-gray-900"><?= __("Contatti e accesso") ?></h2>
        <div class="grid gap-4 md:grid-cols-2">
          <div>
            <label for="email" class="block text-sm font-medium text-gray-700"><?= __("Email") ?> *</label>
            <input type="email" id="email" name="email" autocomplete="username" required aria-required="true" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("utente@example.com"), ENT_QUOTES, 'UTF-8') ?>">
            <p class="text-xs text-gray-500 mt-1"><?= __("Usata per login e comunicazioni.") ?></p>
          </div>
          <div>
            <label for="telefono" class="block text-sm font-medium text-gray-700"><?= __("Telefono") ?></label>
            <input type="text" id="telefono" name="telefono" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__('+39 123 456 7890'), ENT_QUOTES, 'UTF-8') ?>">
            <p class="text-xs text-gray-500 mt-1"><?= __("Obbligatorio per utenti non amministratori.") ?></p>
          </div>
        </div>
        <div>
          <label for="password" class="block text-sm font-medium text-gray-700"><?= __("Password iniziale") ?></label>
          <input type="password" autocomplete="new-password" id="password" name="password" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("Lascia vuoto per inviare un link di impostazione"), ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div>
          <label for="locale" class="block text-sm font-medium text-gray-700"><?= __("Lingua dell'interfaccia") ?></label>
          <select id="locale" name="locale" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900">
            <?php foreach ($availableLocales as $code => $name): ?>
              <option value="<?= htmlspecialchars((string) $code, ENT_QUOTES, 'UTF-8') ?>" <?= $code === $selectedLocale ? 'selected' : '' ?>>
                <?= htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
          <p class="text-xs text-gray-500 mt-1"><?= __("L'utente potrà cambiarla in qualsiasi momento.") ?></p>
        </div>
      </section>

      <section class="bg-white border border-gray-200 rounded-lg p-6 space-y-4" data-admin-tessera>
        <h2 class="text-lg font-medium text-gray-900"><?= __("Tessera biblioteca") ?></h2>
        <div class="grid gap-4 md:grid-cols-2">
          <div>
            <label for="codice_tessera" class="block text-sm font-medium text-gray-700"><?= __("Codice tessera") ?></label>
            <input type="text" id="codice_tessera" name="codice_tessera" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("Lascia vuoto per generare automaticamente"), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div>
            <label for="data_scadenza_tessera" class="block text-sm font-medium text-gray-700"><?= __("Scadenza tessera") ?></label>
            <input type="date" id="data_scadenza_tessera" name="data_scadenza_tessera" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900">
          </div>
          <?php if (\App\Support\Features::enabled('automatic_card_expiry')): ?>
          <div class="md:col-span-2">
            <label class="flex items-center gap-2 text-sm text-gray-700">
              <input type="checkbox" id="card_auto" name="card_auto" value="1" class="rounded border-gray-300" checked>
              <?= __("Calcola la scadenza dalla durata tessera della tipologia lettore (se indicata e se la data qui sopra è lasciata vuota)") ?>
            </label>
          </div>
          <?php endif; ?>
        </div>
      </section>

      <section class="bg-white border border-gray-200 rounded-lg p-6">
        <label for="note_utente" class="block text-sm font-medium text-gray-700"><?= __("Note interne") ?></label>
        <textarea id="note_utente" name="note_utente" rows="3" class="mt-1 block w-full rounded-md border-gray-300 focus:border-gray-900 focus:ring-gray-900" placeholder="<?= htmlspecialchars(__("Informazioni utili per il personale"), ENT_QUOTES, 'UTF-8') ?>"></textarea>
      </section>

      <div class="pk-form-actions flex items-center justify-end gap-3">
        <a href="<?= htmlspecialchars(url('/admin/users'), ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary"><?= __("Annulla") ?></a>
        <button type="submit" class="btn-primary"><?= __("Salva utente") ?></button>
      </div>
    </form>
  </div>
</div>

<script<?= csp_nonce_attr() ?>>
(function() {
  const roleField = document.getElementById('tipo_utente');
  const phoneField = document.getElementById('telefono');
  const addressField = document.getElementById('indirizzo');
  // Requirement toggles (issue #255): the client mirrors the server checks in
  // UsersController, which apply only to non-admin users.
  const REQUIRE_TELEFONO = <?= \App\Support\RegistrationFields::isRequired('telefono') ? 'true' : 'false' ?>;
  const REQUIRE_INDIRIZZO = <?= \App\Support\RegistrationFields::isRequired('indirizzo') ? 'true' : 'false' ?>;
  const tesseraSection = document.querySelector('[data-admin-tessera]');
  const adminBlocks = document.querySelectorAll('[data-admin-hide]');
  const roleHint = document.getElementById('role-hint');
  const dataScadenzaTesseraField = document.getElementById('data_scadenza_tessera');

  // Precompila la scadenza tessera a 5 anni da oggi
  if (dataScadenzaTesseraField && !dataScadenzaTesseraField.value) {
    const today = new Date();
    const fiveYearsLater = new Date(today.getFullYear() + 5, today.getMonth(), today.getDate());
    const year = fiveYearsLater.getFullYear();
    const month = String(fiveYearsLater.getMonth() + 1).padStart(2, '0');
    const day = String(fiveYearsLater.getDate()).padStart(2, '0');
    dataScadenzaTesseraField.value = `${year}-${month}-${day}`;
    dataScadenzaTesseraField.dataset.originalValue = dataScadenzaTesseraField.value;
    // The 5-year date is a suggestion, not a date the librarian typed: tell
    // the server, so "Calcola la scadenza dalla durata tessera" still applies
    // the patron type's card duration. Any edit of the field clears the flag.
    const userForm = document.getElementById('user-form');
    if (userForm) {
      const prefilled = document.createElement('input');
      prefilled.type = 'hidden';
      prefilled.name = 'card_expiry_prefilled';
      prefilled.value = '1';
      userForm.appendChild(prefilled);
      const typed = () => { prefilled.value = '0'; };
      dataScadenzaTesseraField.addEventListener('input', typed);
      dataScadenzaTesseraField.addEventListener('change', typed);
    }
  }

  const storeOriginalState = (container) => {
    container.dataset.originalDisplay = container.dataset.originalDisplay || container.style.display || '';
    container.querySelectorAll('input, textarea, select').forEach((el) => {
      if (el.dataset.originalValue === undefined) {
        el.dataset.originalValue = el.value;
      }
      if (el.type === 'checkbox' || el.type === 'radio') {
        el.dataset.originalChecked = el.checked ? '1' : '0';
      }
    });
  };

  adminBlocks.forEach(storeOriginalState);
  if (tesseraSection) storeOriginalState(tesseraSection);

  function applyRoleState() {
    const isAdmin = roleField.value === 'admin';
    if (phoneField) {
      phoneField.required = !isAdmin && REQUIRE_TELEFONO;
      phoneField.placeholder = isAdmin ? __('Opzionale per amministratori') : __('+39 123 456 7890');
    }
    if (addressField) {
      addressField.required = !isAdmin && REQUIRE_INDIRIZZO;
    }

    adminBlocks.forEach((section) => {
      section.style.display = isAdmin ? 'none' : (section.dataset.originalDisplay || '');
      section.querySelectorAll('input, textarea, select').forEach((el) => {
        if (isAdmin) {
          if (el.type === 'checkbox' || el.type === 'radio') {
            el.checked = false;
          } else {
            el.value = '';
          }
          el.disabled = true;
        } else {
          el.disabled = false;
          if (el.dataset.originalValue !== undefined && el.value === '') {
            el.value = el.dataset.originalValue;
          }
          if (el.dataset.originalChecked !== undefined) {
            el.checked = el.dataset.originalChecked === '1';
          }
        }
      });
    });

    if (tesseraSection) {
      tesseraSection.style.display = isAdmin ? 'none' : (tesseraSection.dataset.originalDisplay || '');
      tesseraSection.querySelectorAll('input').forEach((el) => {
        if (isAdmin) {
          el.disabled = true;
          el.dataset.originalValue = el.value;
          el.value = '';
        } else {
          el.disabled = false;
          if (el.dataset.originalValue !== undefined && el.value === '') {
            el.value = el.dataset.originalValue;
          }
        }
      });
    }

    if (roleHint) {
      roleHint.textContent = isAdmin
        ? __('Gli amministratori non richiedono tessera e riceveranno un invito per impostare la password.')
        : __('Definisce i privilegi dell\'utente.');
    }
  }

  roleField.addEventListener('change', applyRoleState);
  applyRoleState();
})();
</script>
