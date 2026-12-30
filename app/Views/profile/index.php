<style<?= csp_nonce_attr() ?>>
  .profile-container {
    max-width: 1000px;
    margin: 5rem auto;
    padding: 2rem 1rem;
  }

  .profile-header {
    display: flex;
    align-items: center;
    gap: 1rem;
    margin-bottom: 2rem;
  }

  .profile-header-icon {
    width: 56px;
    height: 56px;
    background: #1f2937;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 1.5rem;
  }

  .profile-header h1 {
    font-size: 1.875rem;
    font-weight: 700;
    color: #111827;
    margin: 0;
  }

  .alert {
    padding: 1rem 1.25rem;
    border-radius: 12px;
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    gap: 0.75rem;
  }

  .alert-success {
    background: #dcfce7;
    border: 1px solid #86efac;
    color: #15803d;
  }

  .alert-error {
    background: #fee2e2;
    border: 1px solid #fecaca;
    color: #991b1b;
  }

  .card {
    background: white;
    border-radius: 16px;
    border: 1px solid #e5e7eb;
    padding: 2rem;
    margin-bottom: 1.5rem;
  }

  @media (max-width: 480px) {
    .card { padding: 1.25rem; }
  }

  /* main.css gives this page 4rem of padding and top margin on phones, with
     !important: on a 390px screen that left about 200px for the fields. This
     block comes after main.css, so the same !important wins here. */
  @media (max-width: 768px) {
    .profile-container { padding: 24px 16px 48px !important; margin-top: 0 !important; }
  }

  .card-title {
    font-size: 1.25rem;
    font-weight: 700;
    color: #111827;
    margin: 0 0 1.5rem 0;
    display: flex;
    align-items: center;
    gap: 0.75rem;
  }

  .info-grid {
    margin: 0;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(250px, 100%), 1fr));
    gap: 1.5rem;
  }

  .info-item dt {
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #6b7280;
    font-weight: 600;
    margin-bottom: 0.5rem;
  }

  .info-item dd {
    font-size: 1rem;
    color: #111827;
    font-weight: 500;
    margin: 0;
  }

  .info-item dd.empty {
    color: #6b7280;
    font-style: italic;
  }

  .form-group {
    margin-bottom: 1.25rem;
  }

  .form-label {
    display: block;
    font-size: 0.875rem;
    font-weight: 600;
    color: #374151;
    margin-bottom: 0.5rem;
  }

  .form-input, .form-input {
    width: 100%;
    padding: 0.625rem 0.875rem;
    border: 1px solid #d1d5db;
    border-radius: 8px;
    font-size: 0.875rem;
    transition: all 0.2s ease;
  }

  .form-input:focus, .form-input:focus {
    outline: none;
    border-color: var(--primary-color);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary-color) 12%, transparent);
  }

  .form-input:disabled {
    background: #f3f4f6;
    color: #6b7280;
    cursor: not-allowed;
  }

  .form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(250px, 100%), 1fr));
    gap: 1.25rem;
  }

  .form-actions {
    display: flex;
    justify-content: flex-end;
    gap: 0.75rem;
    margin-top: 1.5rem;
  }

  .ui-button {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.625rem 1.5rem;
    border-radius: 8px;
    font-size: 0.875rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.2s ease;
  }

  .btn-primary {
    background: #1f2937;
    color: white;
  }

  .btn-primary:hover {
    background: #111827;
  }

  .status-badge {
    display: inline-flex;
    align-items: center;
    padding: 0.25rem 0.75rem;
    border-radius: 6px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
  }

  .badge-active {
    background: #dcfce7;
    color: #15803d;
  }

  .badge-suspended {
    background: #fee2e2;
    color: #991b1b;
  }

  .badge-expired {
    background: #fef3c7;
    color: #92400e;
  }

  /* Session management styles */
  .session-list {
    display: flex;
    flex-direction: column;
    gap: 1rem;
  }

  .session-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 1rem;
    background: #f9fafb;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
  }

  .session-item.current {
    background: color-mix(in srgb, var(--primary-color) 6%, #fff);
    border-color: var(--primary-color);
  }

  .session-info {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
  }

  .session-device {
    font-weight: 600;
    color: #111827;
  }

  .session-meta {
    font-size: 0.75rem;
    color: #4b5563;
  }

  .session-badge {
    display: inline-block;
    padding: 0.125rem 0.5rem;
    background: var(--primary-text, var(--primary-color));
    color: #fff;
    border-radius: 4px;
    font-size: 0.625rem;
    font-weight: 600;
    text-transform: uppercase;
    margin-left: 0.5rem;
  }

  .btn-danger {
    background: #dc2626;
    color: white;
    border: none;
    padding: 0.5rem 1rem;
    border-radius: 6px;
    font-size: 0.75rem;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.2s ease;
  }

  .btn-danger:hover {
    background: #b91c1c;
  }

  .btn-danger:disabled {
    background: #9ca3af;
    cursor: not-allowed;
  }

  .btn-secondary {
    background: #6b7280;
    color: white;
    border: none;
  }

  .btn-secondary:hover {
    background: #4b5563;
  }

  .sessions-loading {
    text-align: center;
    padding: 2rem;
    color: #6b7280;
  }

  .sessions-empty {
    text-align: center;
    padding: 2rem;
    color: #6b7280;
    font-style: italic;
  }

  .sessions-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1rem;
  }
</style>

<div class="profile-container">
  <div class="profile-header">
    <div class="profile-header-icon">
      <i class="fas fa-user"></i>
    </div>
    <h1><?= __("Il mio profilo") ?></h1>
  </div>

  <?php if (!empty($_GET['success'])): ?>
    <?php if ($_GET['success'] === 'password'): ?>
      <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <span><?= __("Password aggiornata con successo.") ?></span>
      </div>
    <?php elseif ($_GET['success'] === 'password_devices'): ?>
      <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <span><?= __("Password aggiornata. Gli altri dispositivi collegati sono stati disconnessi.") ?></span>
      </div>
    <?php else: ?>
      <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <span><?= __("Profilo aggiornato con successo.") ?></span>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if (!empty($_GET['error'])): ?>
    <div class="alert alert-error">
      <i class="fas fa-exclamation-circle"></i>
      <span>
        <?php
          $errors = [
            'csrf' => __('Errore di sicurezza. Riprova.'),
            'required' => __('Nome e cognome sono obbligatori.'),
            'required_fields' => __('Compila tutti i campi obbligatori.'),
            'name_too_long' => __('Nome o cognome troppo lungo (massimo 100 caratteri)'),
            'invalid_field' => __('Controlla i dati inseriti: un valore non è valido o è troppo lungo.'),
            'custom_field_invalid' => __('Controlla i campi personalizzati: un valore inserito non è valido.'),
            'password_mismatch' => __('Le password non coincidono.'),
            'password_too_short' => __('La password deve essere lunga almeno 8 caratteri.'),
            'password_too_long' => __('La password non può superare i 72 byte: le lettere accentate e alcuni simboli ne occupano più di uno.'),
            'wrong_current_password' => __('La password attuale non è corretta.'),
            'password_needs_upper_lower_number' => __('La password deve contenere maiuscole, minuscole e numeri.'),
            'server' => __('Errore del server. Riprova più tardi.'),
            'password_weak' => __('La password deve contenere maiuscole, minuscole e numeri.')
          ];
          // Defense-in-depth: map values are __() translations (app-
          // controlled) and unknown keys fall back to a static literal,
          // but escape on output so a future contributor adding a
          // free-form message — or a translation that includes markup
          // — can't break HTML context here. We're inside the
          // !empty($_GET['error']) branch; reject non-scalar input
          // (e.g. ?error[]=) before stringifying — direct (string) cast
          // on an array still raises "Array to string conversion" in
          // PHP 8.x.
          $errorRaw = $_GET['error'];
          $errorKey = is_scalar($errorRaw) ? (string) $errorRaw : '';
          echo htmlspecialchars(
              $errors[$errorKey] ?? __('Si è verificato un errore.'),
              ENT_QUOTES,
              'UTF-8'
          );
        ?>
      </span>
    </div>
  <?php endif; ?>

  <!-- Informazioni tessera -->
  <div class="card">
    <h2 class="card-title">
      <i class="fas fa-id-card"></i>
      <?= __("Informazioni tessera") ?>
    </h2>
    <dl class="info-grid">
      <div class="info-item">
        <dt><?= __("Numero tessera") ?></dt>
        <dd><?php echo App\Support\HtmlHelper::e($user['codice_tessera'] ?? ''); ?></dd>
      </div>
      <div class="info-item">
        <dt><?= __("Email") ?></dt>
        <dd><?php echo App\Support\HtmlHelper::e($user['email'] ?? ''); ?></dd>
      </div>
      <div class="info-item">
        <dt><?= __("Stato") ?></dt>
        <dd>
          <?php
            $stato = $user['stato'] ?? 'attivo';
            $badgeClass = 'badge-active';
            if ($stato === 'sospeso') $badgeClass = 'badge-suspended';
            if ($stato === 'scaduto') $badgeClass = 'badge-expired';
          ?>
          <span class="status-badge <?php echo $badgeClass; ?>"><?= App\Support\HtmlHelper::e(['attivo' => __('Attivo'), 'sospeso' => __('Sospeso'), 'scaduto' => __('Scaduto')][$stato] ?? ucfirst($stato)) ?></span>
        </dd>
      </div>
      <div class="info-item">
        <dt><?= __("Scadenza tessera") ?></dt>
        <dd class="<?php echo empty($user['data_scadenza_tessera']) ? 'empty' : ''; ?>">
          <?php echo !empty($user['data_scadenza_tessera']) ? format_date($user['data_scadenza_tessera'], false, '/') : __('Non specificata'); ?>
        </dd>
      </div>
    </dl>
  </div>

  <!-- Dati personali -->
  <div class="card">
    <h2 class="card-title">
      <i class="fas fa-user-edit"></i>
      <?= __("Dati personali") ?>
    </h2>
    <form method="post" action="<?= htmlspecialchars(route_path('profile_update'), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">

      <div class="form-grid">
        <div class="form-group">
          <label for="nome" class="form-label"><?= __("Nome") ?> *</label>
          <input type="text" id="nome" name="nome" class="form-input" required aria-required="true" aria-describedby="nome-error"
                 value="<?php echo App\Support\HtmlHelper::e($user['nome'] ?? ''); ?>">
          <span id="nome-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
        </div>
        <div class="form-group">
          <?php $cognomeRequired = \App\Support\RegistrationFields::isRequired('cognome'); ?>
          <label for="cognome" class="form-label"><?= __("Cognome") ?><?= $cognomeRequired ? ' *' : '' ?></label>
          <input type="text" id="cognome" name="cognome" class="form-input" <?= $cognomeRequired ? 'required aria-required="true"' : '' ?> aria-describedby="cognome-error"
                 value="<?php echo App\Support\HtmlHelper::e($user['cognome'] ?? ''); ?>">
          <span id="cognome-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <?php $telefonoRequired = \App\Support\RegistrationFields::isRequired('telefono'); ?>
          <label for="telefono" class="form-label"><?= __("Telefono") ?><?= $telefonoRequired ? ' *' : '' ?></label>
          <input type="tel" id="telefono" name="telefono" class="form-input" <?= $telefonoRequired ? 'required aria-required="true"' : '' ?>
                 value="<?php echo App\Support\HtmlHelper::e($user['telefono'] ?? ''); ?>">
        </div>
        <div class="form-group">
          <label for="data_nascita" class="form-label"><?= __("Data di nascita") ?></label>
          <input type="date" id="data_nascita" name="data_nascita" class="form-input"
                 value="<?php echo htmlspecialchars(substr($user['data_nascita'] ?? '', 0, 10)); ?>">
        </div>
      </div>

      <?php
        $profileShowCodFiscale = \App\Support\RegistrationFields::isVisible('cod_fiscale');
        $profileShowSesso = \App\Support\RegistrationFields::isVisible('sesso');
      ?>
      <?php if ($profileShowCodFiscale || $profileShowSesso): ?>
      <div class="form-grid">
        <?php if ($profileShowCodFiscale): ?>
        <div class="form-group">
          <label for="cod_fiscale" class="form-label"><?= __("Codice fiscale") ?></label>
          <input type="text" id="cod_fiscale" name="cod_fiscale" class="form-input" maxlength="16"
                 value="<?php echo App\Support\HtmlHelper::e($user['cod_fiscale'] ?? ''); ?>">
        </div>
        <?php endif; ?>
        <?php if ($profileShowSesso): ?>
        <div class="form-group">
          <label for="sesso" class="form-label"><?= __("Sesso") ?></label>
          <select id="sesso" name="sesso" class="form-input">
            <option value=""><?= __("Non specificato") ?></option>
            <option value="M" <?php echo ($user['sesso'] ?? '') === 'M' ? 'selected' : ''; ?>><?= __("Maschio") ?></option>
            <option value="F" <?php echo ($user['sesso'] ?? '') === 'F' ? 'selected' : ''; ?>><?= __("Femmina") ?></option>
            <option value="Altro" <?php echo ($user['sesso'] ?? '') === 'Altro' ? 'selected' : ''; ?>><?= __("Altro") ?></option>
          </select>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="form-group">
        <?php $indirizzoRequired = \App\Support\RegistrationFields::isRequired('indirizzo'); ?>
        <label for="indirizzo" class="form-label"><?= __("Indirizzo") ?><?= $indirizzoRequired ? ' *' : '' ?></label>
        <input type="text" id="indirizzo" name="indirizzo" class="form-input" <?= $indirizzoRequired ? 'required aria-required="true"' : '' ?>
               value="<?php echo App\Support\HtmlHelper::e($user['indirizzo'] ?? ''); ?>">
      </div>

      <?php if (!empty($customFields)): ?>
        <input type="hidden" name="custom_fields_present" value="1">
      <?php endif; ?>
      <?php foreach (($customFields ?? []) as $cf): ?>
        <?php
          $cfId = (int) $cf['id'];
          $cfName = 'custom_field[' . $cfId . ']';
          $cfValue = (string) (($customFieldValues ?? [])[$cfId] ?? '');
        ?>
        <div class="form-group">
          <?php if ($cf['tipo'] === 'checkbox'): ?>
            <label class="form-label" style="display:flex;align-items:center;gap:0.5rem;cursor:pointer;">
              <input type="checkbox" name="<?= htmlspecialchars($cfName, ENT_QUOTES, 'UTF-8') ?>" value="1" <?= $cfValue === '1' ? 'checked' : '' ?>>
              <?= htmlspecialchars($cf['etichetta'], ENT_QUOTES, 'UTF-8') ?>
            </label>
          <?php else: ?>
            <label for="custom_field_<?= $cfId ?>" class="form-label"><?= htmlspecialchars($cf['etichetta'], ENT_QUOTES, 'UTF-8') ?></label>
            <?php if ($cf['tipo'] === 'textarea'): ?>
              <textarea id="custom_field_<?= $cfId ?>" name="<?= htmlspecialchars($cfName, ENT_QUOTES, 'UTF-8') ?>" class="form-input" rows="3"><?= htmlspecialchars($cfValue, ENT_QUOTES, 'UTF-8') ?></textarea>
            <?php else: ?>
              <?php $cfType = in_array($cf['tipo'], ['email', 'url', 'number'], true) ? $cf['tipo'] : 'text'; ?>
              <input type="<?= $cfType ?>" id="custom_field_<?= $cfId ?>" name="<?= htmlspecialchars($cfName, ENT_QUOTES, 'UTF-8') ?>" class="form-input"
                     value="<?= htmlspecialchars($cfValue, ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

      <?php
        $availableLocales = \App\Support\I18n::getAvailableLocales();
        if (count($availableLocales) > 1):
            $userLocale = $user['locale'] ?? '';
            if ($userLocale !== '' && !isset($availableLocales[$userLocale])) {
                $userLocale = '';
            }
      ?>
      <div class="form-grid">
        <div class="form-group">
          <label for="locale" class="form-label"><?= __("Lingua") ?></label>
          <select id="locale" name="locale" class="form-input">
            <option value="" <?= $userLocale === '' ? 'selected' : '' ?>><?= __("Predefinita del sito") ?></option>
            <?php foreach ($availableLocales as $code => $name): ?>
              <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>"
                <?= $code === $userLocale ? 'selected' : '' ?>>
                <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <?php endif; ?>

      <div class="form-actions">
        <button type="submit" class="ui-button btn-primary">
          <i class="fas fa-save"></i>
          <?= __("Salva modifiche") ?>
        </button>
      </div>
    </form>
  </div>

  <!-- Cambio password -->
  <div class="card">
    <h2 class="card-title">
      <i class="fas fa-lock"></i>
      <?= __("Cambia password") ?>
    </h2>
    <form method="post" action="<?= htmlspecialchars(route_path('profile_password'), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
      <input type="email" name="username" value="<?= htmlspecialchars((string) ($user['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
             autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true">

      <div class="form-grid">
        <div class="form-group" style="grid-column: 1 / -1;">
          <label for="current_password" class="form-label"><?= __("Password attuale") ?></label>
          <input type="password" id="current_password" name="current_password" class="form-input" autocomplete="current-password" required aria-required="true"
                 placeholder="<?= htmlspecialchars(__("Inserisci la password attuale"), ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
          <label for="password" class="form-label"><?= __("Nuova password") ?></label>
          <input type="password" id="password" name="password" class="form-input" autocomplete="new-password" required aria-required="true" aria-describedby="password-error"
                 minlength="8" placeholder="<?= htmlspecialchars(__("Minimo 8 caratteri"), ENT_QUOTES, 'UTF-8') ?>">
          <small><?= __("Deve contenere maiuscole, minuscole e numeri") ?></small>
          <span id="password-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
        </div>
        <div class="form-group">
          <label for="password_confirm" class="form-label"><?= __("Conferma password") ?></label>
          <input type="password" id="password_confirm" name="password_confirm" class="form-input" autocomplete="new-password" required aria-required="true" aria-describedby="password_confirm-error"
                 minlength="8" placeholder="<?= htmlspecialchars(__("Ripeti la password"), ENT_QUOTES, 'UTF-8') ?>">
          <span id="password_confirm-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" class="ui-button btn-primary">
          <i class="fas fa-key"></i>
          <?= __("Aggiorna password") ?>
        </button>
      </div>
    </form>
  </div>

  <?php
  // Plugin hook: more cards about the security of the account
  \App\Support\Hooks::do('profile.security.sections', [(int) ($_SESSION['user']['id'] ?? 0)]);
  ?>

  <!-- Sessioni attive: ogni accesso registra una riga, non solo quelli con 'Ricordami' -->
  <div class="card">
    <h2 class="card-title">
      <i class="fas fa-desktop"></i>
      <?= __("Sessioni attive") ?>
    </h2>
    <p style="color: #6b7280; font-size: 0.875rem; margin-bottom: 1rem;">
      <?= __("Gestisci i dispositivi da cui hai effettuato l'accesso, compreso quello che stai usando ora. Puoi disconnetterti da singoli dispositivi o da tutti contemporaneamente.") ?>
    </p>

    <div id="sessions-container">
      <div class="sessions-loading">
        <i class="fas fa-spinner fa-spin"></i> <?= __("Caricamento sessioni...") ?>
      </div>
    </div>
  </div>
</div>

<script<?= csp_nonce_attr() ?>>
(function() {
  const csrfToken = <?= json_encode(App\Support\Csrf::ensureToken(), JSON_HEX_TAG) ?>;
  const translations = {
    loading: <?= json_encode(__("Caricamento sessioni..."), JSON_HEX_TAG) ?>,
    noSessions: <?= json_encode(__("Nessuna sessione attiva."), JSON_HEX_TAG) ?>,
    currentSession: <?= json_encode(__("Sessione corrente"), JSON_HEX_TAG) ?>,
    lastUsed: <?= json_encode(__("Ultimo utilizzo"), JSON_HEX_TAG) ?>,
    created: <?= json_encode(__("Creata"), JSON_HEX_TAG) ?>,
    expires: <?= json_encode(__("Scade"), JSON_HEX_TAG) ?>,
    revoke: <?= json_encode(__("Disconnetti"), JSON_HEX_TAG) ?>,
    revokeAll: <?= json_encode(__("Disconnetti tutti"), JSON_HEX_TAG) ?>,
    confirmRevoke: <?= json_encode(__("Vuoi disconnettere questo dispositivo?"), JSON_HEX_TAG) ?>,
    confirmRevokeAll: <?= json_encode(__("Vuoi disconnettere tutti i dispositivi? Dovrai effettuare nuovamente l'accesso su ogni dispositivo."), JSON_HEX_TAG) ?>,
    error: <?= json_encode(__("Si è verificato un errore. Riprova."), JSON_HEX_TAG) ?>,
    unknown: <?= json_encode(__("Dispositivo sconosciuto"), JSON_HEX_TAG) ?>,
    activeSessions: <?= json_encode(plural_forms('sessione attiva', 'sessioni attive'), JSON_HEX_TAG) ?>,
    timeout: <?= json_encode(__("La richiesta ha impiegato troppo tempo. Riprova."), JSON_HEX_TAG) ?>
  };

  function formatDate(dateStr) {
    if (!dateStr) return '-';
    const date = new Date(dateStr + 'Z'); // Assume UTC
    return date.toLocaleString();
  }

  function loadSessions() {
    const container = document.getElementById('sessions-container');
    container.innerHTML = '<div class="sessions-loading"><i class="fas fa-spinner fa-spin"></i> ' + translations.loading + '</div>';

    // Add timeout support for network issues
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), 10000);

    fetch((window.BASE_PATH || '') + '/api/profile/sessions', { credentials: 'same-origin', signal: controller.signal })
      .then(response => response.json())
      .then(data => {
        clearTimeout(timeoutId);
        if (!data.sessions || data.sessions.length === 0) {
          container.innerHTML = '<div class="sessions-empty">' + translations.noSessions + '</div>';
          return;
        }

        let html = '<div class="sessions-header">';
        html += '<span style="font-size: 0.875rem; color: #6b7280;">' + data.sessions.length + ' ' + translations.activeSessions[new Intl.PluralRules(<?= json_encode(str_replace('_', '-', \App\Support\I18n::getLocale()), JSON_HEX_TAG) ?>).select(data.sessions.length)] + '</span>';
        if (data.sessions.length > 1) {
          html += '<button type="button" class="ui-button btn-danger btn-secondary" data-pk-action="profile-revoke-all-sessions">';
          html += '<i class="fas fa-sign-out-alt"></i> ' + translations.revokeAll + '</button>';
        }
        html += '</div>';

        html += '<div class="session-list">';
        data.sessions.forEach(function(session) {
          const isCurrent = session.is_current;
          // Escape HTML to prevent XSS from user-controlled data (User-Agent, IP via proxy)
          const escapeHtml = function(str) {
            const div = document.createElement('div');
            div.textContent = str || '';
            return div.innerHTML;
          };
          html += '<div class="session-item' + (isCurrent ? ' current' : '') + '">';
          html += '<div class="session-info">';
          html += '<span class="session-device">';
          // Check for mobile OS (Android/iOS) since parseDeviceInfo returns "Browser / OS" format
          const deviceInfo = session.device_info || '';
          const isMobile = deviceInfo.includes('Android') || deviceInfo.includes('iOS');
          html += '<i class="fas fa-' + (isMobile ? 'mobile-alt' : 'desktop') + '"></i> ';
          html += escapeHtml(session.device_info || translations.unknown);
          if (isCurrent) {
            html += '<span class="session-badge">' + translations.currentSession + '</span>';
          }
          html += '</span>';
          html += '<span class="session-meta">';
          html += '<i class="fas fa-map-marker-alt"></i> ' + escapeHtml(session.ip_address || '-');
          html += ' &bull; ' + translations.lastUsed + ': ' + formatDate(session.last_used_at || session.created_at);
          html += '</span>';
          html += '</div>';
          if (!isCurrent) {
            // Validate session.id is a positive integer before using it in markup
            const sessionId = parseInt(session.id, 10);
            if (!isNaN(sessionId) && sessionId > 0) {
              html += '<button type="button" class="btn-danger" data-pk-action="profile-revoke-session" data-session-id="' + sessionId + '">';
              html += '<i class="fas fa-times"></i> ' + translations.revoke + '</button>';
            }
          }
          html += '</div>';
        });
        html += '</div>';

        container.innerHTML = html;
      })
      .catch(function(error) {
        clearTimeout(timeoutId);
        console.error('Error loading sessions:', error);
        // Check if it was a timeout (AbortError)
        const message = error.name === 'AbortError' ? translations.timeout : translations.error;
        container.innerHTML = '<div class="sessions-empty" style="color: #dc2626;">' +
          '<i class="fas fa-exclamation-triangle"></i> ' + message + '</div>';
      });
  }

  window.PinakesActions.register('profile-revoke-session', (el) => window.revokeSession(parseInt(el.dataset.sessionId, 10)));
  window.PinakesActions.register('profile-revoke-all-sessions', () => window.revokeAllSessions());
  window.revokeSession = async function(sessionId) {
    const r = await window.SwalApp.confirmDelete({
      text: translations.confirmRevoke,
      // Pass the button label only when it's a non-empty string;
      // `|| undefined` silently discarded an explicit empty translation
      // and fell back to the helper's default. Treat empty same as
      // missing so the default kicks in cleanly.
      confirmText: (typeof translations.confirmRevokeButton === 'string' && translations.confirmRevokeButton.length > 0)
        ? translations.confirmRevokeButton
        : undefined
    });
    if (!r.isConfirmed) return;

    fetch((window.BASE_PATH || '') + '/api/profile/sessions/revoke', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
      },
      body: 'csrf_token=' + encodeURIComponent(csrfToken) + '&session_id=' + sessionId
    })
    .then(response => response.json())
    .then(data => {
      if (data.success) {
        loadSessions();
      } else {
        window.SwalApp.error(undefined, data.error || translations.error);
      }
    })
    .catch(function() {
      window.SwalApp.error(undefined, translations.error);
    });
  };

  window.revokeAllSessions = async function() {
    const r = await window.SwalApp.confirmDelete({
      text: translations.confirmRevokeAll
    });
    if (!r.isConfirmed) return;

    fetch((window.BASE_PATH || '') + '/api/profile/sessions/revoke-all', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
      },
      body: 'csrf_token=' + encodeURIComponent(csrfToken)
    })
    .then(response => response.json())
    .then(data => {
      if (data.success) {
        loadSessions();
      } else {
        window.SwalApp.error(undefined, data.error || translations.error);
      }
    })
    .catch(function() {
      window.SwalApp.error(undefined, translations.error);
    });
  };

  // Load sessions on page load
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', loadSessions);
  } else {
    loadSessions();
  }
})();
</script>
