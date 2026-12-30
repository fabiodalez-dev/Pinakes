<?php
use App\Support\Csrf;

$presetUserId = (int) ($presetUserId ?? 0);
$presetUserName = (string) ($presetUserName ?? '');
$presetUserLocked = (bool) ($presetUserLocked ?? false);

// Retained input (failed submit / "save and add another") + "Me" self-checkout.
$oldBookId = (int) ($oldBookId ?? 0);
$oldBookTitle = (string) ($oldBookTitle ?? '');
$oldDataPrestito = (string) ($oldDataPrestito ?? '');
$oldDataScadenza = (string) ($oldDataScadenza ?? '');
$oldNote = (string) ($oldNote ?? '');
$oldConsegna = (bool) ($oldConsegna ?? true);
$oldPdf = (bool) ($oldPdf ?? true);
$meUserId = (int) ($meUserId ?? 0);
$meUserName = (string) ($meUserName ?? '');
$defaultLoanDays = max(1, (int) ($defaultLoanDays ?? 30));
$allowMultipleLoansSameBook = (bool) ($allowMultipleLoansSameBook ?? false);
$loanSubmissionToken = (string) ($loanSubmissionToken ?? '');

$csrf = Csrf::ensureToken();
// Get locale from session (same as frontend/layout.php)
$currentLocale = $_SESSION['locale'] ?? 'it_IT';
$isItalian = str_starts_with($currentLocale, 'it');
$pdfIdForDownload = (int) filter_input(INPUT_GET, 'pdf', FILTER_VALIDATE_INT, [
    'options' => ['default' => 0, 'min_range' => 1],
]);
// F043: la route /api/libro|/api/book|... è registrata per-locale ATTIVO in
// web.php; un path italiano hardcoded andrebbe in 404 su installazioni dove
// it_IT è disattivato o rinominato. route_path risolve la route per il locale
// corrente e include GIÀ il base path — quindi non le antepongo window.BASE_PATH.
$apiBookRoute = route_path('api_book');
?>
<section class="py-8 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
  <!-- Breadcrumb -->

  <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-bold"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= __("Crea Nuovo Prestito") ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?><nav class="pk-workspace-breadcrumb" aria-label="<?= htmlspecialchars(__('Percorso di navigazione'), ENT_QUOTES, 'UTF-8') ?>">
    <ol>
      <li>
        <a href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Home') ?></a>
      </li>

      <li>
        <a href="<?= htmlspecialchars(url('/admin/loans'), ENT_QUOTES, 'UTF-8') ?>">
          <?= __("Prestiti") ?></a>
      </li>

      <li aria-current="page"><?= __("Nuovo") ?></li>
    </ol>
  </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

  <!-- Visualizzazione eventuale messaggio d'errore -->
  <?php if(isset($_GET['error'])): ?>
    <div class="mb-4 p-4 bg-red-100 text-red-800 rounded">
      <?php
      // Normalizza prima dello switch: ?error[]=x arriverebbe come array (warning PHP 8).
      $errorKey = is_scalar($_GET['error']) ? (string) $_GET['error'] : '';
      switch($errorKey) {
        case 'libro_in_prestito':
        case 'book_not_available':
          echo __('Il libro selezionato è già in prestito. Seleziona un altro libro.');
          break;
        case 'missing_fields':
          echo __('Errore: tutti i campi obbligatori devono essere compilati.');
          break;
        case 'invalid_dates':
          echo __('Errore: la data di scadenza non può essere precedente alla data di prestito.');
          break;
        case 'invalid_date_format':
          echo __('Errore: formato data non valido. Inserisci le date nel formato YYYY-MM-DD.');
          break;
        case 'expired_window':
          echo __('La finestra richiesta è già trascorsa: aggiorna le date del prestito prima di approvarlo');
          break;
        case 'no_copies_available':
          // A window that runs into a scheduled loan or a reservation: name
          // the longest loan still possible instead of "wait for a return".
          echo htmlspecialchars(
              \App\Support\LoanWindow::explainFromParams($_GET)
                  ?? __('Tutte le copie di questo libro hanno già un prestito attivo o prenotato. Attendi che una copia venga restituita.'),
              ENT_QUOTES,
              'UTF-8'
          );
          break;
        case 'duplicate_reservation':
          echo __('Questo utente ha già un prestito o una prenotazione attiva per questo libro.');
          break;
        case \App\Support\SelfDealingGuard::ERROR:
          echo htmlspecialchars(\App\Support\SelfDealingGuard::message(), ENT_QUOTES, 'UTF-8');
          break;
        case 'book_not_found':
          echo __('Libro non trovato o non più disponibile.');
          break;
        case 'max_loans_reached':
          echo __('L\'utente ha raggiunto il numero massimo di prestiti attivi consentiti. Restituisci un libro prima di crearne un altro.');
          break;
        case 'media_limit_reached':
          echo __('L\'utente ha raggiunto il numero massimo di prestiti consentiti per questo tipo di materiale dalla sua tipologia di lettore.');
          break;
        case 'not_loanable':
          echo __('Questo materiale (o la copia indicata) è solo in consultazione per la tipologia di questo lettore.');
          break;
        case 'copy_not_found':
          echo __('Nessuna copia trovata con questo codice inventario.');
          break;
        case 'copy_wrong_book':
          echo __('Il codice copia inserito appartiene a un altro libro.');
          break;
        case 'copy_not_available':
          echo __('La copia indicata non è disponibile per il periodo richiesto.');
          break;
        case 'user_not_found':
        case 'user_suspended':
        case 'card_expired':
        case 'debt_block':
          echo htmlspecialchars(\App\Support\LoanEligibility::errorMessage($errorKey), ENT_QUOTES, 'UTF-8');
          break;
        case 'duplicate_submission':
          echo __("La richiesta è già stata elaborata o non è più valida. Verifica l'elenco dei prestiti prima di riprovare.");
          break;
        default:
          echo __('Errore durante la creazione del prestito.');
      }
      ?>
    </div>
  <?php endif; ?>

  <?php if(isset($_GET['created']) && $_GET['created'] == '1'): ?>
    <div id="loan_created_alert" class="mb-4 flex items-center gap-3 p-4 bg-green-100 text-green-800 rounded" role="alert">
      <i class="fas fa-check-circle" aria-hidden="true"></i>
      <span><?= __("Prestito creato con successo.") ?></span>
      <?php if ($pdfIdForDownload > 0): ?>
      <a href="<?= htmlspecialchars(url('/admin/loans/' . $pdfIdForDownload . '/pdf'), ENT_QUOTES, 'UTF-8') ?>"
         class="ml-auto inline-flex items-center px-3 py-2 bg-red-600 hover:bg-red-700 text-white text-sm rounded-lg transition-colors">
        <i class="fas fa-file-pdf mr-2" aria-hidden="true"></i><?= __("Scarica PDF") ?>
      </a>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <form method="post" id="loan-create-form" action="<?= htmlspecialchars(url('/admin/loans/create'), ENT_QUOTES, 'UTF-8') ?>"
        data-multiple-copy-mode="<?= $allowMultipleLoansSameBook ? '1' : '0' ?>"
        class="space-y-6 bg-white p-6 rounded-2xl border border-gray-200 shadow">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="loan_submission_token" value="<?= htmlspecialchars($loanSubmissionToken, ENT_QUOTES, 'UTF-8') ?>">

    <!-- Ricerca Utente -->
    <div class="relative">
      <label for="utente_search" class="block text-gray-700 dark:text-gray-300 font-medium"><?= __("Utente") ?> *</label>
      <div class="pk-copy-code-group mt-1 flex gap-2">
        <div class="relative flex-1">
          <input title="<?= htmlspecialchars(__('Usa le virgolette per la grafia esatta: "Häffner" trova solo Häffner, non Haffner.'), ENT_QUOTES, 'UTF-8') ?>" type="text" id="utente_search" placeholder="<?= htmlspecialchars(__('Cerca per nome, cognome, telefono, email o tessera'), ENT_QUOTES, 'UTF-8') ?>" class="block w-full rounded-lg border border-gray-300 px-4 py-2 dark:border-gray-700 dark:bg-gray-900 dark:text-white <?= $presetUserLocked ? 'bg-gray-100 cursor-not-allowed' : '' ?>" autocomplete="off" value="<?= htmlspecialchars($presetUserName, ENT_QUOTES, 'UTF-8') ?>" <?= $presetUserLocked ? 'readonly' : '' ?>>
          <div id="utente_suggest" class="suggestions-box"></div>
        </div>
        <?php if ($meUserId > 0 && !$presetUserLocked): ?>
        <button type="button" id="utente_me_btn"
                data-me-id="<?= $meUserId ?>"
                data-me-name="<?= htmlspecialchars($meUserName, ENT_QUOTES, 'UTF-8') ?>"
                class="inline-flex items-center gap-2 whitespace-nowrap px-4 py-2.5 bg-gray-100 text-gray-900 border border-gray-300 rounded-lg hover:bg-gray-200 transition-colors font-medium focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-2"
                aria-label="<?= htmlspecialchars(__('Prestito a me stesso'), ENT_QUOTES, 'UTF-8') ?>"
                title="<?= htmlspecialchars(__('Prestito a me stesso'), ENT_QUOTES, 'UTF-8') ?>">
          <i class="fas fa-user"></i><span class="hidden sm:inline"><?= __("Io") ?></span>
        </button>
        <?php endif; ?>
      </div>
      <input type="hidden" name="utente_id" id="utente_id" value="<?= $presetUserId ?>" required />
      <?php if ($presetUserLocked): ?>
      <p class="mt-1 text-xs text-gray-500"><i class="fas fa-lock mr-1"></i><?= __("Utente preselezionato") ?></p>
      <?php endif; ?>
    </div>

    <!-- Ricerca Libro -->
    <div class="relative">
      <label for="libro_search" class="block text-gray-700 dark:text-gray-300 font-medium"><?= __("Libro") ?> *</label>
      <input title="<?= htmlspecialchars(__('Usa le virgolette per la grafia esatta: "Häffner" trova solo Häffner, non Haffner.'), ENT_QUOTES, 'UTF-8') ?>" type="text" id="libro_search" placeholder="<?= htmlspecialchars(__('Cerca per titolo, ISBN o EAN'), ENT_QUOTES, 'UTF-8') ?>" class="mt-1 block w-full rounded-lg border border-gray-300 px-4 py-2 dark:border-gray-700 dark:bg-gray-900 dark:text-white" autocomplete="off" value="<?= htmlspecialchars($oldBookTitle, ENT_QUOTES, 'UTF-8') ?>">
      <div id="libro_suggest" class="suggestions-box"></div>
      <input type="hidden" name="libro_id" id="libro_id" value="<?= $oldBookId ?>" required />
      <!-- Availability indicator -->
      <div id="libro_availability" class="mt-2 hidden">
        <div class="flex items-center gap-2 p-3 rounded-lg border" id="availability_card">
          <div id="availability_icon"></div>
          <div class="flex-1">
            <div id="availability_text" class="text-sm font-medium"></div>
            <div id="availability_detail" class="text-xs text-gray-500"></div>
          </div>
        </div>
      </div>
    </div>

    <!-- Codice copia (numero_inventario) — opzionale -->
    <div>
      <label for="copy_code" class="block text-gray-700 dark:text-gray-300 font-medium"><?= __("Codice copia (inventario)") ?></label>
      <div class="mt-1 flex gap-2">
        <input type="text" name="copy_code" id="copy_code" autocomplete="off"
               placeholder="<?= htmlspecialchars(__('Inserisci o scansiona il codice inventario di una copia specifica'), ENT_QUOTES, 'UTF-8') ?>"
               class="block w-full rounded-lg border border-gray-300 px-4 py-2 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
        <button type="button" data-copy-scan data-copy-scan-target="copy_code" aria-label="<?= htmlspecialchars(__('Scansiona'), ENT_QUOTES, 'UTF-8') ?>"
                class="inline-flex items-center gap-2 whitespace-nowrap px-4 py-2 bg-gray-100 text-gray-900 border border-gray-300 rounded-lg hover:bg-gray-200 transition-colors font-medium">
          <i class="fas fa-camera"></i><span class="hidden sm:inline"><?= __("Scansiona") ?></span>
        </button>
      </div>
      <p class="mt-1 text-xs text-gray-500"><?= __("Facoltativo. Se vuoto, una copia disponibile verrà assegnata automaticamente. Se inserisci o scansioni un codice, il libro viene identificato in automatico.") ?></p>
      <?php if ($allowMultipleLoansSameBook): ?>
      <p class="mt-1 text-xs text-gray-600">
        <i class="fas fa-layer-group mr-1" aria-hidden="true"></i><?= __("Modalità prestiti multipli attiva: il libro resta selezionato; scansiona la copia successiva per continuare.") ?>
      </p>
      <?php endif; ?>
      <p id="copy_code_status" class="mt-1 text-xs hidden" role="status" aria-live="polite"></p>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <!-- Data Prestito -->
      <div>
        <label for="data_prestito" class="block text-gray-700 dark:text-gray-300 font-medium"><?= __("Data Prestito") ?> *</label>
        <input type="text" name="data_prestito" id="data_prestito" value="<?php echo htmlspecialchars($oldDataPrestito !== '' ? $oldDataPrestito : ($defaultDataPrestito ?? \App\Support\DateHelper::today()), ENT_QUOTES, 'UTF-8'); ?>" class="mt-1 block w-full rounded-lg border border-gray-300 px-4 py-2 dark:border-gray-700 dark:bg-gray-900 dark:text-white" data-no-flatpickr required>
        <p id="data_prestito_hint" class="mt-1 text-xs text-gray-500 hidden"></p>
      </div>

      <!-- Data Scadenza -->
      <div>
        <label for="data_scadenza" class="block text-gray-700 dark:text-gray-300 font-medium"><?= __("Data Scadenza") ?> *</label>
        <input type="text" name="data_scadenza" id="data_scadenza" value="<?php echo htmlspecialchars($oldDataScadenza !== '' ? $oldDataScadenza : ($defaultDataScadenza ?? date('Y-m-d', strtotime(\App\Support\DateHelper::today() . ' +30 days'))), ENT_QUOTES, 'UTF-8'); ?>" class="mt-1 block w-full rounded-lg border border-gray-300 px-4 py-2 dark:border-gray-700 dark:bg-gray-900 dark:text-white" data-no-flatpickr required>
        <p id="data_scadenza_hint" class="mt-1 text-xs text-amber-600 hidden" role="status"></p>
      </div>
    </div>

    <!-- Calendar Legend -->
    <div id="calendar_legend" class="hidden flex flex-wrap gap-4 text-xs">
      <div class="flex items-center gap-1">
        <span class="inline-block w-4 h-4 rounded" style="background-color: #dcfce7;"></span>
        <span><?= __("Disponibile") ?></span>
      </div>
      <div class="flex items-center gap-1">
        <span class="inline-block w-4 h-4 rounded" style="background-color: #fef3c7;"></span>
        <span><?= __("Occupato (prestito attivo)") ?></span>
      </div>
      <div class="flex items-center gap-1">
        <span class="inline-block w-4 h-4 rounded" style="background-color: #fee2e2;"></span>
        <span><?= __("Occupato (in ritardo)") ?></span>
      </div>
    </div>

    <!-- Consegna immediata (solo per prestiti con data_prestito <= oggi) -->
    <div id="consegna_immediata_container" class="flex items-start gap-3 p-4 bg-gray-50 rounded-lg border border-gray-200">
      <input type="checkbox" name="consegna_immediata" id="consegna_immediata" value="1" <?= $oldConsegna ? 'checked' : '' ?>
             class="mt-0.5 h-4 w-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500">
      <div class="flex-1">
        <label for="consegna_immediata" class="block text-sm font-medium text-gray-900 cursor-pointer">
          <?= __("Consegna immediata") ?>
        </label>
        <p class="text-xs text-gray-500 mt-0.5">
          <?= __("Il libro viene consegnato subito all'utente. Se deselezionato, il prestito rimarrà in stato 'Da ritirare' fino alla conferma del ritiro.") ?>
        </p>
      </div>
    </div>

    <!-- Scarica ricevuta PDF (visibile solo con consegna immediata) -->
    <div id="scarica_pdf_container" class="flex items-start gap-3 p-4 bg-gray-50 rounded-lg border border-gray-200">
      <input type="checkbox" name="scarica_pdf" id="scarica_pdf" value="1" <?= $oldPdf ? 'checked' : '' ?>
             class="mt-0.5 h-4 w-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500">
      <div class="flex-1">
        <label for="scarica_pdf" class="block text-sm font-medium text-gray-900 cursor-pointer">
          <?= __("Scarica ricevuta PDF") ?>
        </label>
        <p class="text-xs text-gray-500 mt-0.5">
          <?= __("Scarica automaticamente la ricevuta PDF dopo la creazione del prestito.") ?>
        </p>
      </div>
    </div>

    <!-- Note sul prestito -->
    <div>
      <label for="note" class="block text-gray-700 dark:text-gray-300 font-medium"><?= __("Note (opzionali)") ?></label>
      <textarea id="note" name="note" rows="4" placeholder="<?= htmlspecialchars(__('Aggiungi eventuali note sul prestito'), ENT_QUOTES, 'UTF-8') ?>" class="mt-1 block w-full rounded-lg border border-gray-300 px-4 py-2 dark:border-gray-700 dark:bg-gray-900 dark:text-white"><?= htmlspecialchars($oldNote, ENT_QUOTES, 'UTF-8') ?></textarea>
    </div>

    <!-- Pulsanti -->
    <div class="pk-form-actions flex flex-wrap items-center gap-4">
      <button type="submit" class="inline-flex items-center px-4 py-2 bg-gray-800 text-white rounded-lg hover:bg-gray-900 transition-colors font-medium">
        <i class="fas fa-save mr-2"></i><?= __("Crea Prestito") ?></button>
      <!-- Registra più copie per lo stesso utente: salva e riapre il form con i
           dati condivisi mantenuti; il codice copia viene sempre azzerato. -->
      <button type="submit" name="save_and_new" value="1" class="inline-flex items-center px-4 py-2 bg-gray-100 text-gray-900 border border-gray-300 rounded-lg hover:bg-gray-200 transition-colors font-medium">
        <i class="fas fa-layer-group mr-2"></i><?= __("Salva e registra un'altra copia") ?></button>
      <a href="<?= htmlspecialchars(url('/admin/loans'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center px-4 py-2 bg-gray-100 text-gray-900 border border-gray-300 rounded-lg hover:bg-gray-200 transition-colors font-medium">
        <i class="fas fa-times mr-2"></i><?= __("Annulla") ?>
      </a>
    </div>
  </form>

  <style<?= csp_nonce_attr() ?>>
    .suggestions-box {
      position: absolute;
      background: white;
      border: 1px solid #e2e8f0;
      z-index: 50;
      width: 100%;
      max-height: 250px;
      overflow-y: auto;
      border-radius: 0.5rem;
      display: none;
      box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
    }
    .suggestion-item {
      padding: 0.75rem 1rem;
      cursor: pointer;
      border-bottom: 1px solid #f1f5f9;
    }
    .suggestion-item:last-child {
      border-bottom: none;
    }
    .suggestion-item:hover {
      background-color: #f8fafc;
    }
    .suggestion-item.selected {
      background-color: #f1f5f9;
    }
    /* Flatpickr calendar date coloring */
    .flatpickr-day.date-available {
      background-color: #dcfce7 !important;
      border-color: #86efac !important;
    }
    .flatpickr-day.date-available:hover {
      background-color: #bbf7d0 !important;
    }
    .flatpickr-day.date-occupied {
      background-color: #fef3c7 !important;
      border-color: #fcd34d !important;
      color: #92400e !important;
    }
    .flatpickr-day.date-occupied:hover {
      background-color: #fde68a !important;
    }
    .flatpickr-day.date-overdue {
      background-color: #fee2e2 !important;
      border-color: #fca5a5 !important;
      color: #991b1b !important;
    }
    .flatpickr-day.date-overdue:hover {
      background-color: #fecaca !important;
    }
    .flatpickr-day.date-occupied.selected,
    .flatpickr-day.date-overdue.selected {
      color: white !important;
    }
  </style>

  <script<?= csp_nonce_attr() ?>>
    document.addEventListener('DOMContentLoaded', function() {
      // The success notice describes the loan that was just saved, not the next
      // values now being entered. Remove it on the first form edit (including a
      // scanner-generated input/change event) and clean the stale URL flags so a
      // refresh cannot bring the old notice or PDF download back.
      // Id stabile invece del selettore sull'action: il markup non dipende
      // così dal percorso dell'URL.
      const loanForm = document.getElementById('loan-create-form');
      const loanCreatedAlert = document.getElementById('loan_created_alert');

      // Guard anti doppio-submit: con la modalità multi-copia attiva e il campo
      // codice vuoto, un replay identico del form auto-assegnerebbe un'ALTRA
      // copia (il dup-check stretto non blocca più). Disabilita i bottoni al
      // primo submit; il timeout lascia serializzare il valore del bottone
      // cliccato (save_and_new) prima del disable.
      if (loanForm) {
        let loanSubmitInFlight = false;
        loanForm.addEventListener('submit', function (event) {
          if (loanSubmitInFlight) {
            event.preventDefault();
            return;
          }
          loanSubmitInFlight = true;
          setTimeout(function () {
            loanForm.querySelectorAll('button[type="submit"]').forEach(function (btn) {
              btn.disabled = true;
              btn.classList.add('opacity-60', 'cursor-not-allowed');
            });
          }, 0);
        });
      }
      if (loanForm && loanCreatedAlert) {
        const clearCreatedAlert = function() {
          if (loanCreatedAlert.isConnected) loanCreatedAlert.remove();
          if (window.history && window.history.replaceState) {
            const currentUrl = new URL(window.location.href);
            currentUrl.searchParams.delete('created');
            currentUrl.searchParams.delete('pdf');
            window.history.replaceState({}, '', currentUrl.pathname + currentUrl.search + currentUrl.hash);
          }
          loanForm.removeEventListener('input', clearCreatedAlert);
          loanForm.removeEventListener('change', clearCreatedAlert);
        };
        loanForm.addEventListener('input', clearCreatedAlert);
        loanForm.addEventListener('change', clearCreatedAlert);
      }

      // Translations
      const i18n = {
        closedDay: <?= json_encode(__("Biblioteca chiusa"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        noResults: <?= json_encode(__("Nessun risultato"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        available: <?= json_encode(__("Disponibile"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        notAvailable: <?= json_encode(__("Non disponibile ora"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        reservable: <?= json_encode(__("Prenotabile per date future"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        copies: <?= json_encode(__("copie"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        firstAvailable: <?= json_encode(__("Prima data disponibile: %s"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        availableOnDate: <?= json_encode(__("Disponibile nella data selezionata"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        notAvailableOnDate: <?= json_encode(__("Non disponibile nella data selezionata"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        selectBook: <?= json_encode(__("Seleziona un libro per vedere la disponibilità"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        copyResolved: <?= json_encode(__("Copia identificata: %s"), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        copyNotFound: <?= json_encode(__("Nessuna copia trovata con questo codice inventario."), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        copyNotAvailable: <?= json_encode(__("Questa copia non è disponibile ora."), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        borrowerAlreadyReserved: <?= json_encode(__("L'utente selezionato ha già una prenotazione attiva per questo libro."), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        loanLimit: <?= json_encode(__('Durata massima del prestito: %1$d giorni (restituzione entro il %2$s). Dal %3$s il libro è già prenotato.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        loanLimitOne: <?= json_encode(__('Durata massima del prestito: 1 giorno (restituzione entro il %1$s). Dal %2$s il libro è già prenotato.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        noWindow: <?= json_encode(__('Da questa data di inizio non è possibile alcun prestito: dal %s il libro è già prenotato. Scegli un\'altra data.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
      };

      // F043: base della route di disponibilità risolta per il locale attivo,
      // base path incluso. Non anteporre window.BASE_PATH (raddoppierebbe il
      // base path sulle installazioni in sottocartella).
      const API_BOOK_BASE = <?= json_encode($apiBookRoute, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
      const appToday = <?= json_encode(\App\Support\DateHelper::today(), JSON_HEX_TAG) ?>;
      const defaultLoanDays = <?= (int) $defaultLoanDays ?>;
      // Staff use the configured duration; availability.loan_duration_days is
      // the reader default, which may be shortened by the reader's maximum.
      // Once a borrower and a book are chosen, the availability answer carries
      // the duration of THAT patron type and material (staff_loan_duration_days).
      let effectiveLoanDays = defaultLoanDays;
      // Closures calendar: days the library is closed. Disabled in both
      // pickers (today stays selectable: a desk may record a loan while
      // closed to the public); a proposed due date steps to an open day.
      const closedDates = <?= json_encode(array_values($closedDates ?? []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const closedSet = new Set(closedDates);
      const closedDisable = closedDates.filter(function(d) { return d !== appToday; });
      function toOpenDay(isoDate, step) {
        let day = isoDate;
        for (let i = 0; i < 400 && closedSet.has(day); i++) {
          day = addDaysToIso(day, step);
        }
        return day;
      }

      function addDaysToIso(isoDate, days) {
        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate || '');
        if (!match) return isoDate;
        const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
        date.setUTCDate(date.getUTCDate() + days);
        return date.toISOString().slice(0, 10);
      }

      function daysBetweenIso(fromIso, toIso) {
        const parse = (iso) => {
          const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
          return m ? Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : NaN;
        };
        const a = parse(fromIso);
        const b = parse(toIso);
        if (Number.isNaN(a) || Number.isNaN(b)) return NaN;
        return Math.round((b - a) / 86400000);
      }

      // Same rule as the public calendar (book-detail.php) and the server's
      // LoanWindow: when a scheduled loan or a reservation on every copy begins
      // before the default return date, the proposed deadline stops the day
      // before it. Staff keep the picker free to type a later date (they may
      // be about to cancel the other commitment), but the hint says why the
      // store would refuse the full default.
      function loanWindowFrom(startIso, defaultDays) {
        let firstBlocked = null;
        for (let i = 1; i <= defaultDays; i++) {
          const day = addDaysToIso(startIso, i);
          const info = availabilityByDate[day];
          if (info && info.state !== 'free') {
            firstBlocked = day;
            break;
          }
        }
        if (firstBlocked === null) {
          return { endDate: toOpenDay(addDaysToIso(startIso, defaultDays), 1), maxDays: defaultDays, firstBlocked: null, capped: false };
        }
        // Capped: stepping forward would run into the blocked day, so step back.
        const endDate = toOpenDay(addDaysToIso(firstBlocked, -1), -1);
        return { endDate, maxDays: daysBetweenIso(startIso, endDate), firstBlocked, capped: true };
      }

      function formatDisplayDate(iso) {
        const parts = (iso || '').split('-');
        if (parts.length !== 3) return iso;
        return isItalian ? parts.reverse().join('/') : `${parts[1]}/${parts[2]}/${parts[0]}`;
      }

      // The deadline this code last proposed on its own. A value the operator
      // typed is never replaced by a later availability fetch; one this code
      // proposed follows the new subject (another book or borrower may have no
      // conflict, or a different one).
      let autoProposedEnd = <?= json_encode($oldDataScadenza === '' ? ($defaultDataScadenza ?? null) : null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      function setLoanLimitHint(text) {
        const hint = document.getElementById('data_scadenza_hint');
        if (!hint) return;
        hint.textContent = text || '';
        hint.classList.toggle('hidden', !text);
      }
      function applyLoanWindow(startIso, onlyShorten) {
        const loanWindow = loanWindowFrom(startIso, effectiveLoanDays);
        if (fpScadenza) {
          fpScadenza.set('minDate', startIso);
          const current = dataScadenzaEl.value || '';
          const typedByOperator = current !== '' && current !== autoProposedEnd;
          if (!onlyShorten || !typedByOperator || (loanWindow.capped && current > loanWindow.endDate)) {
            fpScadenza.setDate(loanWindow.endDate);
            autoProposedEnd = loanWindow.endDate;
          }
        }
        let text = '';
        if (loanWindow.capped && loanWindow.maxDays < 1) {
          // The next day is blocked: no loan of at least one day from this start.
          text = i18n.noWindow.replace('%s', formatDisplayDate(loanWindow.firstBlocked));
        } else if (loanWindow.capped && loanWindow.maxDays === 1) {
          text = i18n.loanLimitOne
              .replace('%1$s', formatDisplayDate(loanWindow.endDate))
              .replace('%2$s', formatDisplayDate(loanWindow.firstBlocked));
        } else if (loanWindow.capped) {
          text = i18n.loanLimit
              .replace('%1$d', String(loanWindow.maxDays))
              .replace('%2$s', formatDisplayDate(loanWindow.endDate))
              .replace('%3$s', formatDisplayDate(loanWindow.firstBlocked));
        }
        setLoanLimitHint(text);
      }

      // Book availability data
      let bookAvailability = {
        occupiedRanges: [],
        firstAvailable: null,
        isAvailableNow: true,
        blockedByReservation: false
      };

      // Date picker elements
      const dataPrestitoEl = document.getElementById('data_prestito');
      const dataScadenzaEl = document.getElementById('data_scadenza');
      const dataPrestitoHint = document.getElementById('data_prestito_hint');
      const calendarLegend = document.getElementById('calendar_legend');

      // Flatpickr instances
      let fpPrestito = null;
      let fpScadenza = null;

      // Availability data by date (same structure as frontend)
      let availabilityByDate = {};
      let availabilityRequestId = 0;
      let availabilityAbortController = null;

      // Flatpickr onDayCreate callback to color dates (same logic as frontend)
      function colorCalendarDates(dObj, dStr, fp, dayElem) {
        if (!dayElem || !dayElem.dateObj) return;
        if (dayElem.classList.contains('prevMonthDay') || dayElem.classList.contains('nextMonthDay')) return;

        const isoDate = fp.formatDate(dayElem.dateObj, 'Y-m-d');
        const today = appToday;
        const info = availabilityByDate[isoDate];

        // Don't color past dates
        if (isoDate < today) {
          return;
        }

        if (closedSet.has(isoDate) && isoDate !== today) {
          dayElem.classList.add('closed-day');
          dayElem.setAttribute('title', i18n.closedDay);
          dayElem.style.textDecoration = 'line-through';
          return;
        }

        // The create gate forbids another loan while this borrower has an
        // active queue reservation for the same book, regardless of date.
        if (bookAvailability.blockedByReservation) {
          dayElem.style.backgroundColor = '#fffbeb';
          dayElem.style.borderColor = '#fef3c7';
          dayElem.style.color = '#b45309';
          return;
        }

        if (info) {
          // Apply inline styles to ensure colors show (same as frontend)
          // 'waitlist': a copy still out with an overdue reader — no loan
          // can start, only a reader's place in the queue.
          if (info.state === 'borrowed' || info.state === 'waitlist') {
            dayElem.style.backgroundColor = '#fef2f2';
            dayElem.style.borderColor = '#fecaca';
            dayElem.style.color = '#b91c1c';
          } else if (info.state === 'reserved') {
            dayElem.style.backgroundColor = '#fffbeb';
            dayElem.style.borderColor = '#fef3c7';
            dayElem.style.color = '#b45309';
          } else if (info.state === 'free') {
            dayElem.style.backgroundColor = '#f0fdf4';
            dayElem.style.borderColor = '#bbf7d0';
            dayElem.style.color = '#166534';
          }
        } else if (Object.keys(availabilityByDate).length > 0) {
          // Default to free if we have data but this date isn't in it
          dayElem.style.backgroundColor = '#f0fdf4';
          dayElem.style.borderColor = '#bbf7d0';
          dayElem.style.color = '#166534';
        }
      }

      // Check if a date is occupied (for hint text)
      function isDateOccupied(dateStr) {
        if (bookAvailability.blockedByReservation) {
          return 'in_corso';
        }
        const info = availabilityByDate[dateStr];
        if (info && info.state !== 'free') {
          return info.state === 'borrowed' || info.state === 'waitlist' ? 'in_ritardo' : 'in_corso';
        }
        return false;
      }

      // Show/hide "Consegna immediata" checkbox based on whether date is today or future
      const consegnaContainer = document.getElementById('consegna_immediata_container');
      const consegnaCheckbox = document.getElementById('consegna_immediata');
      const pdfContainer = document.getElementById('scarica_pdf_container');
      const pdfCheckbox = document.getElementById('scarica_pdf');

      function updatePdfVisibility() {
        if (!pdfContainer || !pdfCheckbox) return;
        if (consegnaCheckbox && consegnaCheckbox.checked && !consegnaContainer.classList.contains('hidden')) {
          pdfContainer.classList.remove('hidden');
        } else {
          pdfContainer.classList.add('hidden');
          pdfCheckbox.checked = false;
        }
      }

      if (consegnaCheckbox) {
        consegnaCheckbox.addEventListener('change', updatePdfVisibility);
      }

      function updateConsegnaImmediataVisibility(dateStr) {
        if (!consegnaContainer || !consegnaCheckbox) return;

        const today = appToday;
        const isImmediate = dateStr <= today;

        if (isImmediate) {
          consegnaContainer.classList.remove('hidden');
        } else {
          consegnaContainer.classList.add('hidden');
          consegnaCheckbox.checked = false;
        }
        updatePdfVisibility();
      }

      // Initialize visibility on page load
      updateConsegnaImmediataVisibility(dataPrestitoEl.value);

      // Get locale for flatpickr (all shipped UI languages, not just it/en — #281)
      const _lang = (document.documentElement.lang || '').slice(0, 2).toLowerCase();
      const appLocale = ['it', 'en', 'de', 'fr', 'da', 'ru'].indexOf(_lang) !== -1 ? _lang : 'en';
      const isItalian = appLocale !== 'en'; // day-first display for every European language
      const localeObj = window.flatpickrLocales ? window.flatpickrLocales[appLocale] : null;

      // Initialize flatpickr for data_prestito
      const fpConfig = {
        dateFormat: 'Y-m-d',
        altInput: true,
        altFormat: isItalian ? 'd/m/Y' : 'm/d/Y',
        allowInput: true,
        minDate: appToday,
        locale: localeObj || undefined,
        // Keep flatpickr's own month calendar on phones too: by default it
        // swaps in the native date picker on mobile, which shows neither the
        // availability colours nor the occupied days.
        disableMobile: true,
        disable: closedDisable,
        onDayCreate: colorCalendarDates,
        onChange: function(selectedDates, dateStr) {
          if (dateStr) {
            // Auto-update end date, stopping before a scheduled loan or
            // reservation that begins inside the default duration.
            applyLoanWindow(dateStr);

            // Update hint about availability
            updateDateHint(dateStr);

            // Show/hide "Consegna immediata" checkbox based on date
            updateConsegnaImmediataVisibility(dateStr);
          }
        }
      };

      fpPrestito = flatpickr(dataPrestitoEl, fpConfig);

      // Initialize flatpickr for data_scadenza (with same date coloring)
      fpScadenza = flatpickr(dataScadenzaEl, {
        dateFormat: 'Y-m-d',
        altInput: true,
        altFormat: isItalian ? 'd/m/Y' : 'm/d/Y',
        allowInput: true,
        minDate: dataPrestitoEl.value || appToday,
        locale: localeObj || undefined,
        disableMobile: true,
        disable: closedDisable,
        onDayCreate: colorCalendarDates
      });

      // Update hint text based on selected date
      function updateDateHint(dateStr) {
        if (!dataPrestitoHint) return;

        const occupiedStatus = isDateOccupied(dateStr);

        if (occupiedStatus) {
          dataPrestitoHint.textContent = i18n.notAvailableOnDate;
          dataPrestitoHint.className = 'mt-1 text-xs text-amber-600';
          dataPrestitoHint.classList.remove('hidden');
        } else {
          dataPrestitoHint.textContent = i18n.availableOnDate;
          dataPrestitoHint.className = 'mt-1 text-xs text-green-600';
          dataPrestitoHint.classList.remove('hidden');
        }
      }

      // F012: la disponibilità va calcolata dal punto di vista del PRESTATARIO
      // selezionato, non dell'operatore loggato. Le route di disponibilità
      // escludono di default le prenotazioni della sessione (l'operatore): con
      // ?for_user=<id> un admin/staff chiede l'esclusione delle prenotazioni del
      // vero prestatario, così il calendario combacia col gate di scrittura
      // (hasFreeCapacity) che non esclude nessuno.
      function getSelectedBorrowerId() {
        const el = document.getElementById('utente_id');
        const id = el ? parseInt(el.value, 10) : 0;
        return (id && id > 0) ? id : null;
      }

      // Ricalcola la disponibilità del libro già selezionato quando cambia il
      // prestatario (non solo quando cambia il libro).
      function refetchAvailabilityForBorrowerChange() {
        const libroIdEl = document.getElementById('libro_id');
        const bid = libroIdEl ? parseInt(libroIdEl.value, 10) : 0;
        if (bid && bid > 0) {
          fetchBookAvailability(String(bid));
        }
      }

      // Fetch and apply book availability (same API as frontend)
      function fetchBookAvailability(bookId) {
        const requestId = ++availabilityRequestId;
        if (availabilityAbortController) {
          availabilityAbortController.abort();
          availabilityAbortController = null;
        }

        if (!bookId || bookId === '0') {
          availabilityByDate = {};
          bookAvailability = { occupiedRanges: [], firstAvailable: null, isAvailableNow: true, blockedByReservation: false };
          if (calendarLegend) calendarLegend.classList.add('hidden');
          if (dataPrestitoHint) dataPrestitoHint.classList.add('hidden');
          setLoanLimitHint('');
          if (fpPrestito) fpPrestito.redraw();
          if (fpScadenza) fpScadenza.redraw();
          return;
        }

        // Clear the previous subject immediately. Otherwise its colours and
        // hint remain actionable while the new request is pending — and remain
        // indefinitely if that request fails.
        availabilityByDate = {};
        bookAvailability = { occupiedRanges: [], firstAvailable: null, isAvailableNow: true, blockedByReservation: false };
        if (calendarLegend) calendarLegend.classList.add('hidden');
        if (dataPrestitoHint) dataPrestitoHint.classList.add('hidden');
        // The previous subject's figures must not outlive it.
        setLoanLimitHint('');
        if (fpPrestito) fpPrestito.redraw();
        if (fpScadenza) fpScadenza.redraw();

        // Use same API as frontend
        const safeBookId = parseInt(bookId, 10);
        let availabilityUrl = API_BOOK_BASE + '/' + safeBookId + '/availability';
        const borrowerId = getSelectedBorrowerId();
        if (borrowerId) {
          availabilityUrl += '?for_user=' + borrowerId;
        }
        availabilityAbortController = new AbortController();
        const requestController = availabilityAbortController;
        fetch(availabilityUrl, { signal: requestController.signal })
          .then(function(response) {
            if (!response.ok) throw new Error('Failed to fetch availability');
            return response.json();
          })
          .then(function(data) {
            // A book or borrower change may have started a newer request while
            // this one was in flight. Never let the stale subject repaint the
            // calendars or overwrite the availability used by the form.
            if (requestId !== availabilityRequestId) return;

            if (data.success && data.availability) {
              const staffDays = parseInt(data.availability.staff_loan_duration_days, 10);
              effectiveLoanDays = Number.isFinite(staffDays) && staffDays > 0 ? staffDays : defaultLoanDays;
              const blockedByReservation = data.availability.has_active_reservation === true;
              // Build availabilityByDate map (same structure as frontend)
              availabilityByDate = {};
              if (Array.isArray(data.availability.days)) {
                data.availability.days.forEach(function(day) {
                  if (day && day.date) {
                    availabilityByDate[day.date] = day;
                  }
                });
              }

              // Also keep old structure for backward compatibility
              bookAvailability = {
                occupiedRanges: [],
                firstAvailable: blockedByReservation ? null : (data.availability.earliest_available || null),
                isAvailableNow: !blockedByReservation && (!data.availability.unavailable_dates || data.availability.unavailable_dates.length === 0),
                blockedByReservation: blockedByReservation
              };
            }

            // Show legend
            if (calendarLegend) calendarLegend.classList.remove('hidden');

            // Redraw calendars with new colors
            if (fpPrestito) fpPrestito.redraw();
            if (fpScadenza) fpScadenza.redraw();

            // The default deadline was proposed before the availability was
            // known: shorten it now if a commitment begins inside the window.
            if (dataPrestitoEl.value && !bookAvailability.blockedByReservation) {
              applyLoanWindow(dataPrestitoEl.value, true);
            } else {
              setLoanLimitHint('');
            }

            // Update hint if date is already selected
            if (bookAvailability.blockedByReservation && dataPrestitoHint) {
              dataPrestitoHint.textContent = i18n.borrowerAlreadyReserved;
              dataPrestitoHint.className = 'mt-1 text-xs text-amber-600';
              dataPrestitoHint.classList.remove('hidden');
            } else if (dataPrestitoEl.value) {
              updateDateHint(dataPrestitoEl.value);
            }

            // If not available now, show first available date hint
            if (!bookAvailability.isAvailableNow && bookAvailability.firstAvailable && dataPrestitoHint) {
              const firstAvailFormatted = isItalian
                ? bookAvailability.firstAvailable.split('-').reverse().join('/')
                : bookAvailability.firstAvailable;
              dataPrestitoHint.textContent = i18n.firstAvailable.replace('%s', firstAvailFormatted);
              dataPrestitoHint.className = 'mt-1 text-xs text-amber-600';
              dataPrestitoHint.classList.remove('hidden');
            }
          })
          .catch(function(error) {
            if (error && error.name === 'AbortError') return;
            console.error('Error fetching availability:', error);
          })
          .finally(function() {
            if (requestId === availabilityRequestId && availabilityAbortController === requestController) {
              availabilityAbortController = null;
            }
          });
      }

      // Simple autocomplete setup. onSelect (optional) fires whenever the hidden
      // id changes (selection made OR cleared) — used to re-fetch availability
      // when the borrower changes (F012).
      function setupAutocomplete(inputId, suggestId, hiddenId, endpoint, isBook, onSelect) {
        const inputEl = document.getElementById(inputId);
        const suggestEl = document.getElementById(suggestId);
        const hiddenEl = document.getElementById(hiddenId);
        let debounceTimer = null;

        if (!inputEl || !suggestEl || !hiddenEl) return;

        function hideSuggestions() {
          suggestEl.style.display = 'none';
          suggestEl.innerHTML = '';
        }

        function showSuggestions(items) {
          if (!items || items.length === 0) {
            suggestEl.innerHTML = '<div class="suggestion-item" style="color: #9ca3af; cursor: default;">' + i18n.noResults + '</div>';
            suggestEl.style.display = 'block';
            return;
          }

          suggestEl.innerHTML = items.map(function(item) {
            const itemId = parseInt(item.id, 10);
            if (isNaN(itemId)) return '';
            if (isBook) {
              const copieDisponibili = item.copie_disponibili || 0;
              const copieTotali = item.copie_totali || 0;
              const isAvailable = copieDisponibili > 0;
              // Green for available, Amber for reservable (not available now but can be scheduled)
              const iconColor = isAvailable ? '#22c55e' : '#f59e0b';
              const statusIcon = isAvailable ? 'fa-check-circle' : 'fa-clock';
              const countColor = isAvailable ? '#16a34a' : '#92400e';

              // Subtitle as a separate <div> (not a <span>) so the click
              // handler's querySelector('span') still returns the title label.
              const subtitleHtml = item.sottotitolo
                ? '<div style="font-size: 0.75rem; color: #6b7280; margin-left: 1.25rem; margin-top: 0.125rem;">' + escapeHtml(item.sottotitolo) + '</div>'
                : '';
              return '<div class="suggestion-item" data-id="' + itemId + '" data-copies="' + copieDisponibili + '" data-total="' + copieTotali + '">' +
                '<div style="display: flex; align-items: center; gap: 0.5rem;">' +
                '<i class="fas ' + statusIcon + '" style="color: ' + iconColor + ';"></i>' +
                '<span style="flex: 1;">' + escapeHtml(item.label) + '</span>' +
                '<span style="font-size: 0.75rem; font-weight: 600; color: ' + countColor + ';">' + copieDisponibili + '/' + copieTotali + '</span>' +
                '</div>' +
                subtitleHtml +
                '</div>';
            }
            return '<div class="suggestion-item" data-id="' + itemId + '">' + escapeHtml(item.label) + '</div>';
          }).join('');

          suggestEl.style.display = 'block';
        }

        function escapeHtml(str) {
          if (!str) return '';
          return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        }

        inputEl.addEventListener('input', function() {
          const prevHidden = hiddenEl.value;
          hiddenEl.value = '0';
          hideAvailability();

          // Reset calendar availability when book changes
          if (isBook) {
            fetchBookAvailability(null);
          } else if (onSelect && prevHidden && prevHidden !== '0') {
            // Borrower cleared: refetch so the operator's own reservations are
            // no longer excluded (the safe, more restrictive direction).
            onSelect();
          }

          const query = this.value.trim();
          clearTimeout(debounceTimer);

          if (query.length < 2) {
            hideSuggestions();
            return;
          }

          debounceTimer = setTimeout(function() {
            fetch(endpoint + '?q=' + encodeURIComponent(query))
              .then(function(response) {
                if (!response.ok) throw new Error('Request failed');
                return response.json();
              })
              .then(function(data) {
                showSuggestions(Array.isArray(data) ? data : []);
              })
              .catch(function(error) {
                console.error('Search error:', error);
                hideSuggestions();
              });
          }, 300);
        });

        suggestEl.addEventListener('click', function(event) {
          const item = event.target.closest('.suggestion-item');
          if (!item) return;

          const selectedId = item.getAttribute('data-id');
          if (!selectedId) return;

          hiddenEl.value = selectedId;

          // Get text content
          const textSpan = item.querySelector('span');
          inputEl.value = textSpan ? textSpan.textContent.trim() : item.textContent.trim();

          // Show availability for books and fetch calendar dates
          if (isBook) {
            const copies = parseInt(item.getAttribute('data-copies') || '0', 10);
            const total = parseInt(item.getAttribute('data-total') || '0', 10);
            showAvailability(copies, total);
            // Fetch availability dates for calendar coloring
            fetchBookAvailability(selectedId);
          } else if (onSelect) {
            // Borrower selected: refetch the current book's availability for them.
            onSelect();
          }

          hideSuggestions();
        });

        document.addEventListener('click', function(event) {
          if (!inputEl.contains(event.target) && !suggestEl.contains(event.target)) {
            hideSuggestions();
          }
        });

        // Keyboard navigation
        inputEl.addEventListener('keydown', function(event) {
          if (event.key === 'Escape') {
            hideSuggestions();
          }
        });
      }

      // Availability display
      const availabilityContainer = document.getElementById('libro_availability');
      const availabilityCard = document.getElementById('availability_card');
      const availabilityIcon = document.getElementById('availability_icon');
      const availabilityText = document.getElementById('availability_text');
      const availabilityDetail = document.getElementById('availability_detail');

      function hideAvailability() {
        if (availabilityContainer) {
          availabilityContainer.classList.add('hidden');
        }
      }

      function showAvailability(copies, total) {
        if (!availabilityContainer) return;

        availabilityContainer.classList.remove('hidden');

        if (copies > 0) {
          // Green - available now
          availabilityCard.style.backgroundColor = '#f0fdf4';
          availabilityCard.style.borderColor = '#86efac';
          availabilityIcon.innerHTML = '<i class="fas fa-check-circle" style="color: #22c55e; font-size: 1.25rem;"></i>';
          availabilityText.textContent = i18n.available;
          availabilityText.style.color = '#166534';
          availabilityDetail.textContent = copies + '/' + total + ' ' + i18n.copies;
        } else {
          // Amber/Yellow - not available now but can be reserved for future
          availabilityCard.style.backgroundColor = '#fffbeb';
          availabilityCard.style.borderColor = '#fcd34d';
          availabilityIcon.innerHTML = '<i class="fas fa-clock" style="color: #f59e0b; font-size: 1.25rem;"></i>';
          availabilityText.textContent = i18n.notAvailable;
          availabilityText.style.color = '#92400e';
          availabilityDetail.textContent = i18n.reservable;
        }
      }

      // Initialize autocompletes
      setupAutocomplete('utente_search', 'utente_suggest', 'utente_id', window.BASE_PATH + '/api/search/utenti', false, refetchAvailabilityForBorrowerChange);
      setupAutocomplete('libro_search', 'libro_suggest', 'libro_id', window.BASE_PATH + '/api/search/libri', true);

      // A retained book already has a valid hidden ID; refresh its calendar
      // immediately instead of waiting for the operator to search it again.
      const retainedBookId = document.getElementById('libro_id');
      if (retainedBookId && parseInt(retainedBookId.value, 10) > 0) {
        fetchBookAvailability(retainedBookId.value);
      }

      // "Me" button: fill the borrower with the logged-in staff/admin user
      // (teacher self-checkout) without searching.
      const meBtn = document.getElementById('utente_me_btn');
      if (meBtn) {
        meBtn.addEventListener('click', function () {
          const hidden = document.getElementById('utente_id');
          const search = document.getElementById('utente_search');
          if (hidden) hidden.value = meBtn.getAttribute('data-me-id') || '0';
          if (search) search.value = meBtn.getAttribute('data-me-name') || '';
          const sug = document.getElementById('utente_suggest');
          if (sug) { sug.style.display = 'none'; sug.innerHTML = ''; }
          // Borrower changed to the operator: refetch the current book's
          // availability from their point of view (F012).
          refetchAvailabilityForBorrowerChange();
        });
      }

      // Copy-code resolver (#238): entering or scanning an inventory code
      // identifies the book automatically, so the operator never has to also
      // search for the right title (and can't accidentally pick the wrong one).
      // The scanner dispatches 'input'/'change' on this field after decoding,
      // so this handler covers both manual entry and camera scan.
      function setupCopyCodeResolver() {
        const copyEl = document.getElementById('copy_code');
        const statusEl = document.getElementById('copy_code_status');
        const libroSearchEl = document.getElementById('libro_search');
        const libroIdEl = document.getElementById('libro_id');
        if (!copyEl || !libroSearchEl || !libroIdEl) return;

        let debounceTimer = null;
        let lastResolved = '';

        function setStatus(text, tone) {
          if (!statusEl) return;
          if (!text) {
            statusEl.classList.add('hidden');
            statusEl.textContent = '';
            return;
          }
          statusEl.textContent = text;
          statusEl.classList.remove('hidden', 'text-green-600', 'text-amber-600', 'text-red-600', 'text-gray-500');
          statusEl.classList.add(tone || 'text-gray-500');
        }

        function resolve() {
          const code = copyEl.value.trim();
          if (code === '') { lastResolved = ''; setStatus('', null); return; }
          if (code === lastResolved) return;

          fetch(window.BASE_PATH + '/admin/copies/by-code?code=' + encodeURIComponent(code), {
            headers: { 'Accept': 'application/json' }
          })
            .then(function(r) { if (!r.ok) throw new Error('by-code failed'); return r.json(); })
            .then(function(data) {
              if (!data || !data.found || !data.libro_id) {
                setStatus(i18n.copyNotFound, 'text-red-600');
                return;
              }
              lastResolved = code;
              // Fill the book field from the resolved copy.
              libroIdEl.value = String(data.libro_id);
              let title = data.titolo || '';
              if (data.sottotitolo) { title += ' — ' + data.sottotitolo; }
              libroSearchEl.value = title;
              // Refresh the calendar availability for the identified book.
              if (typeof fetchBookAvailability === 'function') {
                fetchBookAvailability(String(data.libro_id));
              }
              let msg = i18n.copyResolved.replace('%s', data.titolo || '');
              if (data.available === false) {
                setStatus(msg + ' — ' + i18n.copyNotAvailable, 'text-amber-600');
              } else {
                setStatus(msg, 'text-green-600');
              }
            })
            .catch(function() { /* silent: server re-validates the copy on submit */ });
        }

        copyEl.addEventListener('input', function() {
          clearTimeout(debounceTimer);
          debounceTimer = setTimeout(resolve, 350);
        });
        copyEl.addEventListener('change', function() {
          clearTimeout(debounceTimer);
          resolve();
        });
      }
      setupCopyCodeResolver();

      // In the batch workflow, return the operator directly to the scanner field
      // after a successful save. The selected title is retained server-side.
      if (loanForm && loanCreatedAlert && loanForm.dataset.multipleCopyMode === '1') {
        const nextCopyCode = document.getElementById('copy_code');
        if (nextCopyCode) nextCopyCode.focus();
      }
    });
  </script>

  <?php if ($pdfIdForDownload > 0): ?>
  <script<?= csp_nonce_attr() ?>>
    (function () {
      var pdfId = <?= json_encode($pdfIdForDownload, JSON_HEX_TAG) ?>;
      if (pdfId <= 0) return;
      var iframe = document.createElement('iframe');
      iframe.hidden = true;
      iframe.src = window.BASE_PATH + '/admin/loans/' + pdfId + '/pdf';
      document.body.appendChild(iframe);
      if (window.history && window.history.replaceState) {
        window.history.replaceState({}, '', window.BASE_PATH + '/admin/loans/create?created=1');
      }
    })();
  </script>
  <?php endif; ?>

  <!-- Camera barcode scanner (Phase 2) -->
  <?php include __DIR__ . '/../partials/copy-scanner-i18n.php'; ?>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('copy-scanner.bundle.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
</section>
