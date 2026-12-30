<!-- Minimal White Users Management Interface -->
<div class="min-h-screen bg-gray-50 py-6">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
    <!-- Breadcrumb -->

    <!-- Minimal Header -->
    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900 mb-2 flex items-center gap-3"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>

            <?= __("Gestione Utenti") ?>
          <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

          <p class="text-gray-600"><?= __("Esplora e gestisci gli utenti registrati alla biblioteca") ?></p>


      <div class="flex md:hidden mb-4 gap-3">
        <a href="<?= htmlspecialchars(url('/admin/users/create'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-4 py-2 bg-gray-800 text-white hover:bg-gray-700 rounded-lg transition-colors duration-200 inline-flex items-center justify-center">
          <i class="fas fa-user-plus mr-2"></i>
          <?= __("Nuovo Utente") ?>
        </a>
        <?php if (\App\Support\Features::enabled('user_import')): ?>
        <a href="<?= htmlspecialchars(url('/admin/users/import'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-4 py-2 bg-gray-100 text-gray-900 hover:bg-gray-200 rounded-lg transition-colors duration-200 inline-flex items-center justify-center border border-gray-300">
          <i class="fas fa-file-import mr-2"></i>
          <?= __("Importa CSV") ?>
        </a>
        <?php endif; ?>
      </div>
    <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?>

        <div class="hidden md:flex items-center gap-3">
          <?php if (\App\Support\Features::enabled('user_import')): ?>
          <a href="<?= htmlspecialchars(url('/admin/users/import'), ENT_QUOTES, 'UTF-8') ?>" class="px-4 py-2 bg-gray-100 text-gray-900 hover:bg-gray-200 rounded-lg transition-colors duration-200 inline-flex items-center border border-gray-300">
            <i class="fas fa-file-import mr-2"></i>
            <?= __("Importa CSV") ?>
          </a>
          <?php endif; ?>
          <a href="<?= htmlspecialchars(url('/admin/users/create'), ENT_QUOTES, 'UTF-8') ?>" class="px-4 py-2 bg-gray-800 text-white hover:bg-gray-700 rounded-lg transition-colors duration-200 inline-flex items-center">
            <i class="fas fa-user-plus mr-2"></i>
            <?= __("Nuovo Utente") ?>
          </a>
        </div>
      <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
ob_start();
?><nav class="pk-workspace-breadcrumb" aria-label="<?= htmlspecialchars(__('Percorso di navigazione'), ENT_QUOTES, 'UTF-8') ?>">
      <ol>
        <li>
          <a href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Home') ?></a>
        </li>

        <li aria-current="page">

            <?= __('Utenti') ?>

        </li>
      </ol>
    </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <!-- Success Messages -->
    <?php if(isset($_GET['created']) && $_GET['created'] == '1'): ?>
      <div class="mb-6 p-4 bg-green-50 text-green-800 rounded-lg border border-green-200 slide-in-up" role="alert">
        <div class="flex items-center gap-2">
          <i class="fas fa-check-circle"></i>
          <span><?= __("Utente creato con successo!") ?></span>
        </div>
      </div>
    <?php endif; ?>
    <?php if(isset($_GET['invite']) && $_GET['invite'] === 'failed'): ?>
      <div class="mb-6 p-4 bg-amber-50 text-amber-800 rounded-lg border border-amber-200 slide-in-up" role="alert">
        <div class="flex items-center gap-2">
          <i class="fas fa-triangle-exclamation"></i>
          <span><?= __("L'invito non è partito: l'email con il link per impostare la password non è stata inviata. Controlla le impostazioni email e l'indirizzo pubblico del sito, poi chiedi all'utente di impostarla da «Password dimenticata» nella pagina di accesso.") ?></span>
        </div>
      </div>
    <?php endif; ?>
    <?php if(isset($_GET['updated']) && $_GET['updated'] == '1'): ?>
      <div class="mb-6 p-4 bg-green-50 text-green-800 rounded-lg border border-green-200 slide-in-up" role="alert">
        <div class="flex items-center gap-2">
          <i class="fas fa-check-circle"></i>
          <span><?= __("Utente aggiornato con successo!") ?></span>
        </div>
      </div>
    <?php endif; ?>

    <!-- Pending Users Approval Widget -->
    <?php if (!empty($pendingUsers)): ?>
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm mb-6 slide-in-up">
      <div class="p-6 border-b border-gray-200 flex flex-col md:flex-row items-center justify-between gap-4">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center">
          <i class="fas fa-user-clock text-amber-600 mr-2"></i>
          <?= __("Utenti in Attesa di Approvazione") ?>
          <span class="ml-2 px-2 py-1 bg-amber-100 text-amber-800 text-xs rounded-full"><?= count($pendingUsers) ?></span>
        </h2>
      </div>
      <div class="p-6">
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
          <?php foreach ($pendingUsers as $user): ?>
            <div class="flex flex-col bg-gray-50 border border-gray-200 rounded-xl p-5 shadow-sm">
              <div class="flex flex-col gap-3">
                <div class="flex items-start justify-between">
                  <div>
                    <h3 class="font-semibold text-gray-900 mb-1">
                      <?= htmlspecialchars(full_name($user['nome'] ?? '', $user['cognome'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                    </h3>
                    <p class="text-xs text-gray-500 font-mono">
                      <i class="fas fa-id-card mr-1"></i><?= \App\Support\HtmlHelper::e($user['codice_tessera'] ?? 'N/A') ?>
                    </p>
                  </div>
                  <a href="<?= htmlspecialchars(url('/admin/users/details/' . (int)$user['id']), ENT_QUOTES, 'UTF-8') ?>"
                     class="btn-icon btn-secondary p-2 text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded-lg transition-colors"
                     title="<?= htmlspecialchars(__("Visualizza dettagli"), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__("Visualizza dettagli"), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fas fa-external-link-alt text-sm"></i>
                  </a>
                </div>

                <div class="space-y-1">
                  <?php if (!empty($user['email'])): ?>
                    <p class="text-sm text-gray-600 flex items-center">
                      <i class="fas fa-envelope mr-2 text-blue-500 w-4"></i>
                      <a href="mailto:<?= \App\Support\HtmlHelper::e($user['email']) ?>" class="hover:underline truncate">
                        <?= \App\Support\HtmlHelper::e($user['email']) ?>
                      </a>
                    </p>
                  <?php endif; ?>
                  <?php if (!empty($user['telefono'])): ?>
                    <p class="text-sm text-gray-600 flex items-center">
                      <i class="fas fa-phone mr-2 text-green-500 w-4"></i>
                      <a href="tel:<?= \App\Support\HtmlHelper::e($user['telefono']) ?>" class="hover:underline">
                        <?= \App\Support\HtmlHelper::e($user['telefono']) ?>
                      </a>
                    </p>
                  <?php endif; ?>
                </div>
              </div>

              <div class="mt-4 flex flex-col sm:flex-row gap-2">
                <form method="POST" action="<?= htmlspecialchars(url('/admin/users/' . (int)$user['id'] . '/approve-and-send-activation'), ENT_QUOTES, 'UTF-8') ?>" class="flex-1">
                  <input type="hidden" name="csrf_token" value="<?= \App\Support\Csrf::ensureToken() ?>">
                  <button type="submit" class="w-full bg-gray-800 hover:bg-gray-700 text-white font-medium py-2 px-3 rounded-lg transition-colors text-sm inline-flex items-center justify-center gap-2">
                    <i class="fas fa-envelope"></i>
                    <span><?= __("Invia Email") ?></span>
                  </button>
                </form>
                <form method="POST" action="<?= htmlspecialchars(url('/admin/users/' . (int)$user['id'] . '/activate-directly'), ENT_QUOTES, 'UTF-8') ?>" class="flex-1"
                      data-swal-confirm="<?= htmlspecialchars(__('Confermi di voler attivare direttamente questo utente?'), ENT_QUOTES, 'UTF-8') ?>"
                      data-swal-confirm-title="<?= htmlspecialchars(__('Conferma attivazione'), ENT_QUOTES, 'UTF-8') ?>"
                      data-swal-confirm-button="<?= htmlspecialchars(__('Attiva utente'), ENT_QUOTES, 'UTF-8') ?>"
                      data-swal-confirm-kind="action">
                  <input type="hidden" name="csrf_token" value="<?= \App\Support\Csrf::ensureToken() ?>">
                  <button type="submit" class="w-full bg-gray-800 hover:bg-gray-700 text-white font-medium py-2 px-3 rounded-lg transition-colors text-sm inline-flex items-center justify-center gap-2">
                    <i class="fas fa-user-check"></i>
                    <span><?= __("Attiva utente") ?></span>
                  </button>
                </form>
              </div>

              <div class="mt-3 text-xs text-gray-400 flex items-center">
                <i class="fas fa-clock mr-2"></i>
                <?= __("Registrato il") ?> <?= !empty($user['created_at']) ? format_date((string)$user['created_at'], true, '/') : 'N/D' ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- White Filters Card -->
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm mb-6 slide-in-up">
      <div class="p-6 border-b border-gray-200 flex items-center justify-between pk-stack-mobile">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-filter text-gray-600"></i>
          <?= __("Filtri di Ricerca") ?>
        </h2>
        <div class="flex items-center gap-2 pk-stack-mobile">
          <button id="btn-pending-approvals" class="inline-flex items-center px-3 py-1.5 text-sm bg-gray-100 text-gray-700 hover:bg-gray-200 rounded-lg transition-colors duration-200">
            <i class="fas fa-user-clock mr-2"></i> <?= __("Solo sospesi") ?>
          </button>
          <button id="toggle-filters" class="text-sm text-gray-600 hover:text-gray-800">
            <i class="fas fa-chevron-up"></i>
            <span><?= __("Nascondi filtri") ?></span>
          </button>
        </div>
      </div>
      <div class="p-6" id="filters-container">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
          <div>
            <label for="search_text" class="form-label">
              <i class="fas fa-search mr-1"></i>
              <?= __("Cerca testo") ?>
            </label>
            <input title="<?= htmlspecialchars(__('Usa le virgolette per la grafia esatta: "Häffner" trova solo Häffner, non Haffner.'), ENT_QUOTES, 'UTF-8') ?>" id="search_text" placeholder="<?= htmlspecialchars(__('Nome, cognome, email...'), ENT_QUOTES, 'UTF-8') ?>" class="form-input" />
          </div>

          <div>
            <label for="role_filter" class="form-label">
              <i class="fas fa-user-tag mr-1"></i>
              <?= __("Ruolo") ?>
            </label>
            <select id="role_filter" class="form-input">
              <option value=""><?= __("Tutti i ruoli") ?></option>
              <option value="admin"><?= __("Amministratore") ?></option>
              <option value="staff"><?= __("Staff") ?></option>
              <option value="premium"><?= __("Premium") ?></option>
              <option value="standard"><?= __("Standard") ?></option>
            </select>
          </div>

          <div>
            <label for="status_filter" class="form-label">
              <i class="fas fa-info-circle mr-1"></i>
              <?= __("Stato") ?>
            </label>
            <select id="status_filter" class="form-input">
              <option value=""><?= __("Tutti gli stati") ?></option>
              <option value="attivo"><?= __("Attivo") ?></option>
              <option value="sospeso"><?= __("Sospeso") ?></option>
              <option value="scaduto"><?= __("Scaduto") ?></option>
            </select>
          </div>

          <?php $patronTypeFilterOptions = isset($db) && $db instanceof \mysqli ? (new \App\Services\CirculationPolicy($db))->types() : []; ?>
          <?php if ($patronTypeFilterOptions !== []): ?>
          <div>
            <label for="patron_type_filter" class="form-label">
              <i class="fas fa-id-badge mr-1"></i>
              <?= __("Tipologia lettore") ?>
            </label>
            <select id="patron_type_filter" class="form-input">
              <option value=""><?= __("Tutte le tipologie") ?></option>
              <?php foreach ($patronTypeFilterOptions as $ptId => $pt): ?>
              <option value="<?= (int) $ptId ?>"><?= htmlspecialchars((string) ((string) $pt['nome']), ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>

          <div>
            <label for="created_from" class="form-label">
              <i class="fas fa-calendar mr-1"></i>
              <?= __("Registrato da") ?>
            </label>
            <input id="created_from" type="date" class="form-input" />
          </div>
        </div>

        <div class="flex justify-between items-center pt-4 border-t border-gray-200 pk-stack-mobile">
          <div class="flex items-center gap-2 text-sm text-gray-500">
            <i class="fas fa-info-circle"></i>
            <span><?= __("I filtri vengono applicati automaticamente mentre digiti") ?></span>
          </div>
          <button id="clear-filters" class="btn-secondary">
            <i class="fas fa-times mr-2"></i>
            <?= __("Cancella filtri") ?>
          </button>
        </div>
      </div>
    </div>

    <!-- Data Table Card -->
    <div class="card">
      <div class="card-header">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-table text-gray-900"></i>
          <?= __("Elenco Utenti") ?>
          <span id="total-count" class="ml-2 px-2 py-1 bg-blue-100 text-blue-800 text-xs rounded-full"></span>
        </h2>
        <div id="export-buttons" class="flex items-center space-x-2">
          <?php $canExportUsers = in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true); ?>
          <?php if ($canExportUsers): ?>
          <button id="export-excel" class="px-3 py-1.5 text-sm bg-gray-100 text-gray-700 hover:bg-gray-200 rounded-lg transition-colors duration-200 inline-flex items-center" title="<?= htmlspecialchars(__("Esporta CSV (formato compatibile per import)"), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-file-csv mr-1"></i>
            CSV
          </button>
          <button id="export-pdf" class="px-3 py-1.5 text-sm bg-gray-100 text-gray-700 hover:bg-gray-200 rounded-lg transition-colors duration-200 inline-flex items-center" title="<?= htmlspecialchars(__("Esporta PDF"), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-file-pdf mr-1"></i>
            PDF
          </button>
          <?php endif; ?>
          <button id="print-table" class="px-3 py-1.5 text-sm bg-gray-100 text-gray-700 hover:bg-gray-200 rounded-lg transition-colors duration-200 inline-flex items-center" title="<?= htmlspecialchars(__("Stampa"), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-print mr-1"></i>
            <?= __("Stampa") ?>
          </button>
        </div>
      </div>
      <div class="card-body">
        <!-- Mobile scroll hint -->
        <div class="md:hidden mb-3 p-3 bg-blue-50 border border-blue-200 rounded-lg text-sm text-blue-800 flex items-center gap-2">
          <i class="fas fa-hand-point-right"></i>
          <span><?= __("Scorri a destra per vedere tutte le colonne") ?></span>
        </div>
        <div class="overflow-x-auto">
          <table id="utenti-table" class="display nowrap" style="width:100%">
            <thead>
              <tr>
                <th class="text-center">
                  <input type="checkbox" id="select-all" aria-label="<?= htmlspecialchars(__('Seleziona tutti'), ENT_QUOTES, 'UTF-8') ?>" class="w-4 h-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500 cursor-pointer" />
                </th>
                <th><?= __("Nome") ?></th>
                <th><?= __("Email") ?></th>
                <th><?= __("Telefono") ?></th>
                <th><?= __("Tipo Utente") ?></th>
                <th><?= __("Stato") ?></th>
                <th><?= __("Azioni") ?></th>
              </tr>
            </thead>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Bulk Actions Bar (Fixed at bottom viewport, respects sidebar) -->
<div id="bulk-actions-bar" class="books-bulk-actions hidden fixed bottom-0 right-0 bg-white border-t border-gray-200 shadow-lg z-40">
  <div class="px-4 py-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
    <div class="flex items-center gap-3">
      <span class="text-sm font-medium text-gray-700">
        <span id="selected-count">0</span> <?= __("selezionati") ?>
      </span>
      <button id="deselect-all" class="text-sm text-gray-500 hover:text-gray-700 transition-colors">
        <?= __("Deseleziona tutti") ?>
      </button>
    </div>
    <div class="books-bulk-buttons">
      <?php if (\App\Support\Features::enabled('patron_cards')): ?>
      <button id="bulk-cards-sheet" class="btn-primary">
        <i class="fas fa-id-card mr-2"></i><?= __("Stampa tessere (A4)") ?>
      </button>
      <button id="bulk-cards-single" class="btn-secondary">
        <i class="fas fa-id-card mr-2"></i><?= __("Stampa tessere singole") ?>
      </button>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Modern DataTables with Advanced Features -->
<script<?= csp_nonce_attr() ?>>
// i18n translations for JavaScript
const i18nTranslations = <?= json_encode([
    'Mostra filtri' => __("Mostra filtri"),
    'Nascondi filtri' => __("Nascondi filtri"),
    'Filtri cancellati' => __("Filtri cancellati"),
    'Tutti i filtri sono stati rimossi' => __("Tutti i filtri sono stati rimossi"),
    'Esportazione di %d utenti filtrati su %d totali' => __("Exporting %d filtered users out of %d total"),
    'Esportazione di tutti i %d utenti' => __("Exporting all %d users"),
    'Totale utenti:' => __("Total users:"),
    'Scorri a destra per vedere tutte le colonne' => __("Scorri a destra per vedere tutte le colonne"),
    // Keys consumed by the deleteUser flow (#140 SwalApp refactor).
    'Sei sicuro?' => __("Sei sicuro?"),
    'Questa azione non può essere annullata!' => __("Questa azione non può essere annullata!"),
    'Sì, elimina!' => __("Sì, elimina!"),
    'Eliminato!' => __("Eliminato!"),
    "L'utente è stato eliminato." => __("L'utente è stato eliminato."),
    "Non è stato possibile eliminare l'utente. Controlla la console." => __("Non è stato possibile eliminare l'utente. Controlla la console."),
    'Si è verificato un errore: %s' => __("Si è verificato un errore: %s"),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

// Global translation function for JavaScript
window.__ = function(key) {
    return i18nTranslations[key] || key;
};

// Set current locale for DataTables language selection
window.i18nLocale = <?= json_encode(\App\Support\I18n::getLocale(), JSON_HEX_TAG) ?>;
// formatDateLocale and appLocale are defined globally in layout.php

document.addEventListener('DOMContentLoaded', function() {

  // Check if DataTables is available
  if (typeof DataTable === 'undefined') {
    console.error('DataTable is not loaded!');
    return;
  }

  // i18n constants for JS template literals (avoid raw PHP in template strings).
  // These three land in title="…"/aria-label="…" of HTML assigned via innerHTML,
  // so they are HTML-escaped here: json_encode() alone guards only the JS string,
  // and a quote in a translation would close the attribute.
  const i18nViewDetails = <?= json_encode(htmlspecialchars(__("Visualizza dettagli"), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const i18nEdit = <?= json_encode(htmlspecialchars(__("Modifica"), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const i18nDelete = <?= json_encode(htmlspecialchars(__("Elimina"), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  // Only administrators may delete accounts (UsersController::delete refuses everyone else).
  const roleLabels = <?= json_encode(['admin' => __('Amministratore'), 'staff' => __('Staff'), 'premium' => __('Premium'), 'standard' => __('Standard')], JSON_HEX_TAG) ?>;
  const statusLabels = <?= json_encode(['attivo' => __('Attivo'), 'sospeso' => __('Sospeso'), 'scaduto' => __('Scaduto')], JSON_HEX_TAG) ?>;
  const canDeleteUsers = <?= json_encode(($_SESSION['user']['tipo_utente'] ?? '') === 'admin') ?>;
  const i18nSelect = <?= json_encode(__("Seleziona"), JSON_HEX_TAG) ?>;
  // Selection for the bulk card print, kept across pages of the server-side table.
  const selectedUsers = new Set();

  // Initialize DataTable with modern features
  const table = new DataTable('#utenti-table', {
    processing: true,
    serverSide: true,
    responsive: false, // Disabilitiamo responsive mode - usiamo solo scroll orizzontale
    searching: false, // We use custom search
    dom: '<"pk-dt-top"lfp>rtip',
    scrollX: true,
    autoWidth: false,
    ajax: {
      url: (window.BASE_PATH || '') + '/api/utenti',
      type: 'GET',
      data: function(d) {
        return {
          ...d,
          search_text: $('#search_text').val(),
          role_filter: $('#role_filter').val(),
          status_filter: $('#status_filter').val(),
          patron_type_filter: $('#patron_type_filter').val() || '',
          created_from: $('#created_from').val()
        };
      },
      dataSrc: function(json) {
        // Update total count
        const totalCount = json.recordsTotal || 0;
        const forms = <?= json_encode(plural_forms('utente', 'utenti'), JSON_HEX_TAG) ?>;
        $('#total-count').text(totalCount.toLocaleString() + ' ' + forms[new Intl.PluralRules(<?= json_encode(str_replace('_', '-', \App\Support\I18n::getLocale()), JSON_HEX_TAG) ?>).select(totalCount)]);
        return json.data;
      }
    },
    columns: [
      {
        data: null,
        orderable: false,
        searchable: false,
        width: '40px',
        className: 'text-center align-middle',
        render: function(_, __, row) {
          if (!row || row.id == null) return '';
          const id = Number(row.id);
          const checked = selectedUsers.has(id) ? 'checked' : '';
          const label = escapeHtml(i18nSelect + ': ' + decodeHtml(row.nome || '') + ' ' + decodeHtml(row.cognome || ''));
          return `<input type="checkbox" class="row-select w-4 h-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500 cursor-pointer" data-id="${id}" aria-label="${label}" ${checked} />`;
        }
      },
      {
        data: 'nome',
        render: function(data, type, row) {
          const nome = escapeHtml(decodeHtml(data)) || 'N/A';
          const cognome = escapeHtml(decodeHtml(row.cognome)) || '';
          const nomeCompleto = cognome ? `${nome} ${cognome}` : nome;
          const tessera = escapeHtml(decodeHtml(row.codice_tessera)) || 'N/A';
          const userId = encodeURIComponent(String(row.id ?? ''));

          return `
            <a href="${window.BASE_PATH || ''}/admin/users/details/${userId}"
               class="block hover:bg-blue-50 -m-2 p-2 rounded transition-colors duration-200">
              <div class="font-semibold text-gray-900 text-base">
                ${nomeCompleto}
              </div>
              <div class="text-xs text-gray-500 mt-0.5 font-mono">
                <i class="fas fa-id-card mr-1"></i>${tessera}
              </div>
            </a>`;
        }
      },
      {
        data: 'email',
        render: function(data, type, row) {
          if (!data) return '<span class="text-gray-600 text-sm">N/A</span>';
          const emailText = escapeHtml(decodeHtml(String(data)));
          return `<a href="mailto:${emailText}" class="text-blue-600 hover:text-blue-800 text-sm hover:underline">${emailText}</a>`;
        }
      },
      {
        data: 'telefono',
        render: function(data, type, row) {
          if (!data) return '<span class="text-gray-600 text-sm">N/A</span>';
          const telText = escapeHtml(decodeHtml(String(data)));
          return `<a href="tel:${telText}" class="text-blue-600 hover:text-blue-800 text-sm hover:underline">${telText}</a>`;
        }
      },
      {
        data: 'tipo_utente',
        render: function(data, type, row) {
          const roleClass = {
            'admin': 'bg-red-100 text-red-800',
            'staff': 'bg-blue-100 text-blue-800',
            'premium': 'bg-purple-100 text-purple-800',
            'standard': 'bg-gray-100 text-gray-800'
          };
          const roleIcon = {
            'admin': 'fas fa-crown',
            'staff': 'fas fa-user-tie',
            'premium': 'fas fa-star',
            'standard': 'fas fa-user'
          };
          const colorClass = roleClass[data] || 'bg-gray-100 text-gray-800';
          const iconClass = roleIcon[data] || 'fas fa-user';
          return `<span class="px-2 py-1 rounded-full text-xs font-medium ${colorClass} inline-flex items-center gap-1">
            <i class="${iconClass}"></i>
            ${escapeHtml(row.ruolo_personalizzato || roleLabels[data] || data) || 'N/D'}
          </span>`;
        }
      },
      {
        data: 'stato',
        render: function(data, type, row) {
          const statusClass = {
            'attivo': 'bg-green-100 text-green-800',
            'sospeso': 'bg-yellow-100 text-yellow-800',
            'scaduto': 'bg-red-100 text-red-800'
          };
          const statusIcon = {
            'attivo': 'fas fa-check-circle',
            'sospeso': 'fas fa-pause-circle',
            'scaduto': 'fas fa-times-circle'
          };
          const colorClass = statusClass[data] || 'bg-gray-100 text-gray-800';
          const iconClass = statusIcon[data] || 'fas fa-question-circle';
          return `<span class="px-2 py-1 rounded-full text-xs font-medium ${colorClass} inline-flex items-center gap-1">
            <i class="${iconClass}"></i>
            ${escapeHtml(statusLabels[data] || data) || 'N/D'}
          </span>`;
        }
      },
      {
        data: 'id',
        orderable: false,
        searchable: false,
        render: function(data, type, row) {
          const id = encodeURIComponent(String(data ?? ''));
          // row.can_edit is UserRoleAssignment::canEdit(), computed by /api/utenti:
          // the link is offered exactly where the edit form does not answer 403.
          return `
            <div class="flex items-center gap-1">
              <a href="${window.BASE_PATH || ''}/admin/users/details/${id}"
                 class="btn-icon btn-secondary p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors duration-200"
                 title="${i18nViewDetails}" aria-label="${i18nViewDetails}">
                <i class="fas fa-eye text-sm"></i>
              </a>
              ${row.can_edit === true ? `<a href="${window.BASE_PATH || ''}/admin/users/edit/${id}"
                 class="btn-icon btn-secondary p-2 text-yellow-600 hover:bg-yellow-50 rounded-lg transition-colors duration-200"
                 title="${i18nEdit}" aria-label="${i18nEdit}">
                <i class="fas fa-edit text-sm"></i>
              </a>` : ''}
              ${canDeleteUsers ? `<button type="button" data-pk-action="users-delete" data-user-id="${Number(data)}"
                      class="btn-icon btn-danger-outline p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors duration-200"
                      title="${i18nDelete}" aria-label="${i18nDelete}">
                <i class="fas fa-trash text-sm"></i>
              </button>` : ''}
            </div>`;
        }
      }
    ],
    order: [[1, 'asc']], // Order by nome (utente column; column 0 is the selection checkbox)
    pageLength: 25,
    lengthMenu: [
      [10, 25, 50, 100, -1],
      [10, 25, 50, 100, <?= json_encode(__("Tutti"), JSON_HEX_TAG) ?>]
    ],
    language: typeof window.getDtLanguage === 'function' ? window.getDtLanguage() : {},
    initComplete: function() {

      // Initialize filter toggle
      initializeFilterToggle();

      // Initialize clear filters
      initializeClearFilters();

      // Initialize export buttons
      initializeExportButtons();

      // Initialize scroll shadow effect
      initializeScrollShadow();
    }
  });

  // Bulk selection → library cards PDF (same interaction as the books list).
  function updateBulkActionsBar() {
    document.getElementById('selected-count').textContent = selectedUsers.size;
    // The bar only carries the card printing actions (patron cards module).
    document.getElementById('bulk-actions-bar').classList.toggle('hidden', selectedUsers.size === 0 || !document.getElementById('bulk-cards-sheet'));
  }
  document.getElementById('utenti-table').addEventListener('change', function(e) {
    if (!e.target.classList || !e.target.classList.contains('row-select')) return;
    const id = parseInt(e.target.dataset.id, 10);
    if (e.target.checked) selectedUsers.add(id); else selectedUsers.delete(id);
    updateBulkActionsBar();
  });
  document.getElementById('select-all').addEventListener('change', function() {
    document.querySelectorAll('#utenti-table .row-select').forEach(cb => {
      cb.checked = this.checked;
      const id = parseInt(cb.dataset.id, 10);
      if (this.checked) selectedUsers.add(id); else selectedUsers.delete(id);
    });
    updateBulkActionsBar();
  });
  table.on('draw', function() {
    const boxes = document.querySelectorAll('#utenti-table .row-select');
    document.getElementById('select-all').checked = boxes.length > 0 && Array.from(boxes).every(cb => cb.checked);
  });
  document.getElementById('deselect-all').addEventListener('click', function() {
    selectedUsers.clear();
    document.querySelectorAll('#utenti-table .row-select').forEach(cb => cb.checked = false);
    document.getElementById('select-all').checked = false;
    updateBulkActionsBar();
  });
  function openCards(format) {
    if (selectedUsers.size === 0) return;
    const maxCards = <?= json_encode(\App\Controllers\PatronCardsController::MAX_BULK, JSON_HEX_TAG) ?>;
    if (selectedUsers.size > maxCards) {
      // The server refuses more than maxCards cards: say so before opening an empty tab.
      const title = <?= json_encode(__('Troppi utenti selezionati'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const text = <?= json_encode(__('Si possono stampare al massimo %d tessere alla volta: selezionane di meno.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>.replace('%d', maxCards);
      if (window.Swal) { Swal.fire({ icon: 'warning', title, text }); } else { alert(text); }
      return;
    }
    const ids = Array.from(selectedUsers).join(',');
    window.open((window.BASE_PATH || '') + '/admin/users/cards-pdf?format=' + format + '&ids=' + encodeURIComponent(ids), '_blank', 'noopener');
  }
  document.getElementById('bulk-cards-sheet')?.addEventListener('click', () => openCards('sheet'));
  document.getElementById('bulk-cards-single')?.addEventListener('click', () => openCards('single'));

  // Scroll shadow effect for mobile
  function initializeScrollShadow() {
    const scrollContainer = document.querySelector('.overflow-x-auto');
    if (!scrollContainer) return;

    scrollContainer.addEventListener('scroll', function() {
      const scrollLeft = this.scrollLeft;
      const scrollWidth = this.scrollWidth;
      const clientWidth = this.clientWidth;

      // Check if scrolled to the end
      if (scrollLeft + clientWidth >= scrollWidth - 10) {
        this.classList.add('scrolled-end');
      } else {
        this.classList.remove('scrolled-end');
      }
    });
  }

  // Filter event handlers
  // One request once the typing stops, not one per key: the server answers them
  // in turn, so the rows for the last key came after all the others (#606).
  let reloadTimer;
  $('#search_text, #role_filter, #status_filter, #patron_type_filter, #created_from').on('input change', function() {
    clearTimeout(reloadTimer);
    reloadTimer = setTimeout(() => table.ajax.reload(), 300);
  });

  function initializeFilterToggle() {
    const toggleBtn = document.getElementById('toggle-filters');
    const filtersContainer = document.getElementById('filters-container');
    let filtersVisible = true;

    if (toggleBtn && filtersContainer) {
      toggleBtn.addEventListener('click', function() {
        filtersVisible = !filtersVisible;
        filtersContainer.style.display = filtersVisible ? 'block' : 'none';

        const icon = this.querySelector('i');
        const text = this.querySelector('span');

        if (filtersVisible) {
          icon.className = 'fas fa-chevron-up';
          text.textContent = __('Nascondi filtri');
        } else {
          icon.className = 'fas fa-chevron-down';
          text.textContent = __('Mostra filtri');
        }
      });
    }
  }

  function initializeClearFilters() {
    const clearBtn = document.getElementById('clear-filters');
    if (clearBtn) {
      clearBtn.addEventListener('click', function() {
        // Clear all filter inputs
        $('#search_text, #role_filter, #status_filter, #patron_type_filter, #created_from').val('');

        // Reload table
        table.ajax.reload();

        // Show success message
        if (window.Swal) {
          Swal.fire({
            icon: 'success',
            title: __('Filtri cancellati'),
            text: __('Tutti i filtri sono stati rimossi'),
            timer: 2000,
            showConfirmButton: false
          });
        }
      });
    }
  }

  // Quick filter: pending approvals
  const btnPending = document.getElementById('btn-pending-approvals');
  if (btnPending) {
    btnPending.addEventListener('click', function() {
      const statusSel = document.getElementById('status_filter');
      if (statusSel) { statusSel.value = 'sospeso'; }
      table.ajax.reload();
    });
  }

  // Delete user function — SwalApp.confirmDelete has its own native
  // fallback, so this single branch covers both the Swal-loaded and
  // the Swal-missing cases.
  window.PinakesActions.register('users-delete', (el) => window.deleteUser(Number(el.dataset.userId)));
  window.deleteUser = function(userId) {
    window.SwalApp.confirmDelete({
      title: __('Sei sicuro?'),
      text: __('Questa azione non può essere annullata!'),
      confirmText: __('Sì, elimina!')
    }).then((result) => {
      if (!result.isConfirmed) return;
      const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      fetch(`${window.BASE_PATH || ''}/admin/users/delete/${userId}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'Accept': 'application/json',
        },
        body: `csrf_token=${encodeURIComponent(csrfToken)}`
      })
      .then(async (response) => {
        // Only the server's own JSON verdict counts. An answer that merely
        // loaded (a redirect followed to an HTML page, an expired session)
        // says nothing about the reader and must not read as "deleted".
        const text = await response.text();
        let data = null;
        try { data = JSON.parse(text); } catch (e) { data = null; }
        table.ajax.reload(null, false);
        if (response.ok && data && data.success === true) {
          if (data.outcome === 'suspended') {
            // Kept for the history and suspended: not the same as erased.
            window.SwalApp.warning(undefined, [data.message, data.warning].filter(Boolean).join(' '));
          } else {
            window.SwalApp.success(__('Eliminato!'), __('L\'utente è stato eliminato.'));
          }
          return;
        }
        console.error('Delete failed - Status:', response.status, 'Body:', text);
        const reason = data && typeof (data.error || data.message) === 'string' ? (data.error || data.message) : '';
        window.SwalApp.error(undefined, reason || __('Non è stato possibile eliminare l\'utente. Controlla la console.'));
      })
      .catch(error => {
        console.error('Delete error:', error);
        window.SwalApp.error(undefined, __('Si è verificato un errore: %s').replace('%s', error.message));
      });
    });
  };

  // Utility function
  function decodeHtml(html) {
    if (!html) return '';
    var txt = document.createElement("textarea");
    txt.innerHTML = html;
    return txt.value;
  }

  function escapeHtml(value) {
    var div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  // Initialize export buttons
  function initializeExportButtons() {
    // CSV export
    document.getElementById('export-excel')?.addEventListener('click', function() {
      // Get current filters
      const params = new URLSearchParams();

      // Search text
      const searchText = document.getElementById('search_text')?.value || '';
      if (searchText) {
        params.append('search_text', searchText);
      }

      // Role filter
      const roleFilter = document.getElementById('role_filter')?.value || '';
      if (roleFilter) {
        params.append('role_filter', roleFilter);
      }

      // Status filter
      const statusFilter = document.getElementById('status_filter')?.value || '';
      if (statusFilter) {
        params.append('status_filter', statusFilter);
      }

      // Patron type filter
      const patronTypeFilter = document.getElementById('patron_type_filter')?.value || '';
      if (patronTypeFilter) {
        params.append('patron_type_filter', patronTypeFilter);
      }

      // Created from filter
      const createdFrom = document.getElementById('created_from')?.value || '';
      if (createdFrom) {
        params.append('created_from', createdFrom);
      }

      // Check if any filters are applied
      const hasFilters = params.toString().length > 0;
      const filteredCount = table.rows({search: 'applied'}).count();
      const totalCount = table.rows().count();

      const message = hasFilters
        ? __('Esportazione di %d utenti filtrati su %d totali').replace('%d', filteredCount).replace('%d', totalCount)
        : __('Esportazione di tutti i %d utenti').replace('%d', totalCount);

      if (window.Swal) {
        Swal.fire({
          icon: 'info',
          title: __('Generazione CSV in corso...'),
          text: message,
          showConfirmButton: false,
          timer: 1500
        });
      }

      // Redirect to server-side export endpoint with filters
      const url = (window.BASE_PATH || '') + '/admin/users/export/csv' + (params.toString() ? '?' + params.toString() : '');
      window.location.href = url;
    });

    // Print
    document.getElementById('print-table').addEventListener('click', function() {
      window.print();
    });

    // PDF export
    document.getElementById('export-pdf')?.addEventListener('click', function() {
      // Server-side PDF export: navigate to /admin/users/export-pdf with the current filter
      // values so the PDF matches the on-screen list. The old client-side jsPDF path was
      // dead (the jsPDF asset was never shipped) and couldn't render non-Latin-1 names.
      const params = new URLSearchParams();
      const s = document.getElementById('search_text');
      const r = document.getElementById('role_filter');
      const st = document.getElementById('status_filter');
      const cf = document.getElementById('created_from');
      if (s && s.value.trim()) params.set('search_text', s.value.trim());
      if (r && r.value) params.set('role_filter', r.value);
      if (st && st.value) params.set('status_filter', st.value);
      if (cf && cf.value) params.set('created_from', cf.value);
      const pt = document.getElementById('patron_type_filter');
      if (pt && pt.value) params.set('patron_type_filter', pt.value);
      const base = (window.BASE_PATH || '') + '/admin/users/export-pdf';
      const qs = params.toString();
      window.location.href = qs ? `${base}?${qs}` : base;
    });
  }

});
</script>

<!-- Custom Styles for Enhanced UI -->
<style<?= csp_nonce_attr() ?>>
.fade-in {
  animation: fadeIn 0.5s ease-in-out;
}

.slide-in-up {
  animation: slideInUp 0.6s ease-out;
}

@keyframes fadeIn {
  from { opacity: 0; }
  to { opacity: 1; }
}

@keyframes slideInUp {
  from {
    opacity: 0;
    transform: translateY(20px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

/* DataTables responsive enhancements */
.dataTables_wrapper .dataTables_processing {
  @apply bg-white/90 backdrop-blur-sm border border-gray-200 rounded-lg shadow-lg;
}

/* Pagination buttons - hide disabled navigation buttons */
.dataTables_wrapper .dataTables_paginate .paginate_button {
  @apply px-3 py-2 text-sm border border-gray-300 bg-white hover:bg-gray-50 transition-colors duration-200;
}

.dataTables_wrapper .dataTables_paginate .paginate_button.current {
  @apply bg-gray-900 text-white border-blue-600 hover:bg-blue-700;
}

.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.first,
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.previous,
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.next,
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.last { display: none !important; }

.dataTables_wrapper .dataTables_length select {
  @apply form-input py-1 text-sm;
}

.dataTables_wrapper .dataTables_filter input {
  @apply form-input;
}

.dataTables_wrapper .dataTables_info {
  @apply text-sm text-gray-600;
}

#utenti-table thead th {
  @apply bg-gray-50 font-semibold text-gray-700 border-b-2 border-gray-200 px-4 py-3;
}

#utenti-table tbody td {
  @apply px-4 py-3 border-b border-gray-100;
}

#utenti-table tbody tr:hover {
  @apply bg-gray-50;
}

/* Responsive table improvements */
@media (max-width: 768px) {
  .card-header {
    @apply flex-col items-start gap-3;
  }

  .card-header .flex {
    @apply w-full justify-center;
  }

  /* Improve horizontal scroll on mobile */
  .overflow-x-auto {
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    scrollbar-color: #3b82f6 #e0e7ff;
    position: relative;
  }

  .overflow-x-auto::-webkit-scrollbar {
    height: 12px;
  }

  .overflow-x-auto::-webkit-scrollbar-track {
    background: #e0e7ff;
    border-radius: 8px;
    margin: 0 8px;
  }

  .overflow-x-auto::-webkit-scrollbar-thumb {
    background: #3b82f6;
    border-radius: 8px;
    border: 2px solid #e0e7ff;
  }

  .overflow-x-auto::-webkit-scrollbar-thumb:hover {
    background: #2563eb;
  }

  /* Make table scroll naturally without cutting anything */
  .dataTables_wrapper .dataTables_scroll {
    overflow-x: auto !important;
  }

  #utenti-table {
    width: max-content !important;
    min-width: 100%;
    table-layout: auto;
  }

  /* Ensure columns have enough space */
  #utenti-table th,
  #utenti-table td {
    white-space: normal;
    word-wrap: break-word;
    max-width: none;
  }

  /* Make Nome column much bigger on mobile */
  #utenti-table th:nth-child(2),
  #utenti-table td:nth-child(2) {
    min-width: 250px !important;
    width: 250px !important;
  }

  /* Add shadow gradient to indicate more content */
  .overflow-x-auto::after {
    content: '';
    position: absolute;
    top: 0;
    right: 0;
    bottom: 0;
    width: 30px;
    background: linear-gradient(to left, rgba(255, 255, 255, 0.9), transparent);
    pointer-events: none;
    opacity: 0.8;
  }

  .overflow-x-auto::-webkit-scrollbar-thumb:active ~ ::after,
  .overflow-x-auto.scrolled-end::after {
    opacity: 0;
  }
}

/* Improve table visibility on small screens */
@media (max-width: 640px) {
  #utenti-table {
    font-size: 0.875rem;
  }

  #utenti-table td,
  #utenti-table th {
    padding: 0.5rem !important;
  }

  /* Make action buttons more compact on mobile */
  #utenti-table .flex.items-center.gap-1 {
    gap: 0.25rem;
  }

  #utenti-table .p-2 {
    padding: 0.375rem;
  }

  #export-buttons {
    flex-wrap: wrap;
    gap: 0.5rem;
  }

  #export-buttons button {
    font-size: 0.75rem;
    padding: 0.375rem 0.75rem;
  }
}

/* Bulk actions bar - respects the sidebar (same rules as the books list) */
.books-bulk-actions { left: 0; }
@media (min-width: 1024px) {
  .books-bulk-actions { left: 16rem; }
}
@media (min-width: 1280px) {
  .books-bulk-actions { left: 18rem; }
}
.books-bulk-buttons { display: flex; flex-wrap: wrap; gap: 0.5rem; }
</style>
