<?php
/**
 * @var array $data { libri: array }
 */
$title = "Libri";
$libri = $data['libri'];
$fornitoriFilter = $data['fornitori'] ?? [];
// #558: wanted titles get a badge and a filter where the desiderata plugin made the column.
$hasDesiderata = !empty($data['hasDesiderata']);
// A positive integer or 0: (int) on an array or "3abc" would pick a supplier by accident.
$fornitoreUrl = (int) (filter_var($_GET['fornitore'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
?>
<!-- Enhanced Books Management Interface -->
<div class="min-h-screen bg-gray-50 py-6">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
    <!-- Breadcrumb -->


    <!-- Header with Actions -->
    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= __("Libri") ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

          <p class="text-sm text-gray-600 mt-1"><?= __("Esplora e gestisci la collezione della biblioteca") ?></p>
          <span id="total-count" class="status-badge bg-gray-100 text-gray-700 mt-3"></span>


    <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?>
      <!-- Mobile Actions -->
      <div class="grid grid-cols-[auto_1fr_1fr] md:hidden gap-2 mt-4 pk-books-mobile-actions">
        <div class="books-view-toggle" role="group" aria-label="<?= htmlspecialchars(__('Tipo di visualizzazione'), ENT_QUOTES, 'UTF-8') ?>">
          <button id="view-table-mobile" class="books-view-button is-active" title="<?= htmlspecialchars(__('Vista tabella'), ENT_QUOTES, 'UTF-8') ?>" aria-pressed="true">
            <i class="fas fa-list" aria-hidden="true"></i><span class="sr-only"><?= __('Vista tabella') ?></span>
          </button>
          <button id="view-grid-mobile" class="books-view-button" title="<?= htmlspecialchars(__('Vista griglia'), ENT_QUOTES, 'UTF-8') ?>" aria-pressed="false">
            <i class="fas fa-th-large" aria-hidden="true"></i><span class="sr-only"><?= __('Vista griglia') ?></span>
          </button>
        </div>
        <!-- Mobile Export Dropdown -->
        <div class="relative export-dropdown-mobile">
          <button class="btn-secondary export-btn-mobile" type="button" title="<?= htmlspecialchars(__("Esporta"), ENT_QUOTES, 'UTF-8') ?>" aria-haspopup="true" aria-expanded="false">
            <i class="fas fa-download" aria-hidden="true"></i><span class="sr-only"><?= __("Export") ?></span>
          </button>
          <div class="export-menu-mobile hidden absolute left-0 mt-2 w-56 bg-white rounded-lg shadow-lg border border-gray-200 z-10">
            <a href="<?= htmlspecialchars(url('/admin/books/export/csv'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-t-lg">
              <i class="fas fa-file-csv mr-2"></i><?= __("CSV") ?>
            </a>
            <a href="<?= htmlspecialchars(url('/admin/books/export/librarything'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
              <i class="fas fa-cloud-download-alt mr-2"></i><?= __("LibraryThing") ?>
            </a>
            <?php if (\App\Support\Features::enabled('marc')): ?>
            <a href="<?= htmlspecialchars(url('/admin/books/export/marc?format=marc21'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
              <i class="fas fa-file-code mr-2"></i><?= __("MARC 21 (.mrc)") ?>
            </a>
            <a href="<?= htmlspecialchars(url('/admin/books/export/marc?format=marcxml'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
              <i class="fas fa-file-code mr-2"></i><?= __("MARCXML") ?>
            </a>
            <a href="<?= htmlspecialchars(url('/admin/books/export/marc?format=unimarc'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-b-lg">
              <i class="fas fa-file-code mr-2"></i><?= __("UNIMARC (.mrc)") ?>
            </a>
            <?php endif; ?>
          </div>
        </div>
        <a href="<?= htmlspecialchars(url('/admin/books/create'), ENT_QUOTES, 'UTF-8') ?>" class="btn-primary w-full">
          <i class="fas fa-plus mr-1"></i><?= __("Nuovo") ?>
        </a>
        <?php if (($articleHintState ?? '') === \App\Support\PeriodicalArticlesHint::ACTIVE): ?>
        <a href="<?= htmlspecialchars(url('/admin/periodicals/articles/create'), ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary col-span-3"><?= __('Aggiungi articolo') ?></a>
        <?php endif; ?>
      </div>


        <div class="hidden md:flex items-center gap-2 books-page-actions">
          <!-- View Toggle -->
          <div class="books-view-toggle" role="group" aria-label="<?= htmlspecialchars(__('Tipo di visualizzazione'), ENT_QUOTES, 'UTF-8') ?>">
            <button id="view-table" class="books-view-button is-active" title="<?= htmlspecialchars(__('Vista tabella'), ENT_QUOTES, 'UTF-8') ?>" aria-pressed="true">
              <i class="fas fa-list" aria-hidden="true"></i><span class="sr-only"><?= __('Vista tabella') ?></span>
            </button>
            <button id="view-grid" class="books-view-button" title="<?= htmlspecialchars(__('Vista griglia'), ENT_QUOTES, 'UTF-8') ?>" aria-pressed="false">
              <i class="fas fa-th-large" aria-hidden="true"></i><span class="sr-only"><?= __('Vista griglia') ?></span>
            </button>
          </div>
          <!-- Export Dropdown -->
          <div class="relative export-dropdown">
            <button class="btn-secondary export-btn" title="<?= htmlspecialchars(__("Esporta"), ENT_QUOTES, 'UTF-8') ?>" type="button" aria-haspopup="true" aria-expanded="false">
              <i class="fas fa-download mr-2"></i><?= __("Export") ?><i class="fas fa-chevron-down ml-2 text-xs"></i>
            </button>
            <div class="export-menu hidden absolute right-0 mt-2 w-56 bg-white rounded-lg shadow-lg border border-gray-200 z-10">
              <a href="<?= htmlspecialchars(url('/admin/books/export/csv'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-t-lg">
                <i class="fas fa-file-csv mr-2"></i><?= __("CSV Standard") ?>
              </a>
              <a href="<?= htmlspecialchars(url('/admin/books/export/librarything'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                <i class="fas fa-cloud-download-alt mr-2"></i><?= __("LibraryThing TSV") ?>
              </a>
              <?php if (\App\Support\Features::enabled('marc')): ?>
              <a href="<?= htmlspecialchars(url('/admin/books/export/marc?format=marc21'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50" data-marc-export="marc21">
                <i class="fas fa-file-code mr-2"></i><?= __("MARC 21 (.mrc)") ?>
              </a>
              <a href="<?= htmlspecialchars(url('/admin/books/export/marc?format=marcxml'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50" data-marc-export="marcxml">
                <i class="fas fa-file-code mr-2"></i><?= __("MARCXML") ?>
              </a>
              <a href="<?= htmlspecialchars(url('/admin/books/export/marc?format=unimarc'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-b-lg" data-marc-export="unimarc">
                <i class="fas fa-file-code mr-2"></i><?= __("UNIMARC (.mrc)") ?>
              </a>
              <?php endif; ?>
            </div>
          </div>

          <!-- Column chooser (#558): which columns the table shows, kept in this browser -->
          <div class="relative columns-dropdown">
            <button class="btn-secondary columns-btn" title="<?= htmlspecialchars(__("Colonne"), ENT_QUOTES, 'UTF-8') ?>" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="columns-menu">
              <i class="fas fa-columns mr-2" aria-hidden="true"></i><?= __("Colonne") ?><i class="fas fa-chevron-down ml-2 text-xs" aria-hidden="true"></i>
            </button>
            <div id="columns-menu" class="columns-menu dropdown-menu hidden absolute right-0 mt-2 w-56 bg-white rounded-lg shadow-lg border border-gray-200 z-10">
              <?php
              $columnChoices = [
                  'status' => __('Stato'),
                  'media' => __('Tipo Media'),
                  'cover' => __('Cover'),
                  'genre' => __('Genere'),
                  'position' => __('Posizione'),
                  'year' => __('Anno'),
                  'copies' => __('Copie'),
                  'series' => __('Collana'),
              ];
              foreach ($columnChoices as $columnName => $columnLabel): ?>
              <label class="flex items-center gap-2 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 cursor-pointer<?= $columnName === 'status' ? ' rounded-t-lg' : '' ?>">
                <input type="checkbox" data-column-toggle="<?= htmlspecialchars($columnName, ENT_QUOTES, 'UTF-8') ?>" class="w-4 h-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500 cursor-pointer" />
                <span><?= htmlspecialchars($columnLabel, ENT_QUOTES, 'UTF-8') ?></span>
              </label>
              <?php endforeach; ?>
              <hr class="border-gray-200">
              <button type="button" id="columns-reset" class="flex items-center gap-2 w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-b-lg">
                <i class="fas fa-undo w-4 text-center" aria-hidden="true"></i><span><?= __("Colonne predefinite") ?></span>
              </button>
            </div>
          </div>

          <!-- Import Dropdown -->
          <div class="relative import-dropdown">
            <button class="btn-secondary import-btn" title="<?= htmlspecialchars(__("Importa"), ENT_QUOTES, 'UTF-8') ?>" type="button" aria-haspopup="true" aria-expanded="false">
              <i class="fas fa-upload mr-2"></i><?= __("Import") ?><i class="fas fa-chevron-down ml-2 text-xs"></i>
            </button>
            <div class="import-menu hidden absolute right-0 mt-2 w-56 bg-white rounded-lg shadow-lg border border-gray-200 z-10">
              <a href="<?= htmlspecialchars(url('/admin/books/import'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-t-lg">
                <i class="fas fa-file-csv mr-2"></i><?= __("CSV Standard") ?>
              </a>
              <a href="<?= htmlspecialchars(url('/admin/books/import/librarything'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                <i class="fas fa-cloud-upload-alt mr-2"></i><?= __("LibraryThing TSV") ?>
              </a>
              <?php if (\App\Support\Features::enabled('marc')): ?>
              <a href="<?= htmlspecialchars(url('/admin/books/import/marc'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                <i class="fas fa-file-import mr-2"></i><?= __("MARC (ISO 2709 / MARCXML)") ?>
              </a>
              <?php endif; ?>
              <?php if (!empty($copyCatalogingAvailable)): ?>
              <a href="<?= htmlspecialchars(url('/admin/books/copy-cataloging'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                <i class="fas fa-search-plus mr-2"></i><?= __("Copy cataloging (SRU)") ?>
              </a>
              <?php endif; ?>
              <hr class="border-gray-200">
              <a href="<?= htmlspecialchars(url('/admin/imports-history'), ENT_QUOTES, 'UTF-8') ?>" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 rounded-b-lg">
                <i class="fas fa-history mr-2"></i><?= __("Storico Import") ?>
              </a>
            </div>
          </div>
          <?php if (($articleHintState ?? '') === \App\Support\PeriodicalArticlesHint::ACTIVE): ?>
          <a href="<?= htmlspecialchars(url('/admin/periodicals/articles/create'), ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary"><?= __('Aggiungi articolo') ?></a>
          <?php endif; ?>
          <a href="<?= htmlspecialchars(url('/admin/books/create'), ENT_QUOTES, 'UTF-8') ?>" class="btn-primary">
            <i class="fas fa-plus mr-2"></i><?= __("Nuovo Libro") ?>
          </a>
        </div>
      <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
ob_start();
?><nav class="pk-workspace-breadcrumb" aria-label="<?= htmlspecialchars(__('Percorso di navigazione'), ENT_QUOTES, 'UTF-8') ?>"><ol>
      <li><a href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Home'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Home') ?></a></li>

      <li aria-current="page"><span><?= __("Libri") ?></span></li>
    </ol></nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <!-- Main Card with Integrated Filters -->
    <div class="card books-list-card">
      <!-- Primary Filters Bar - Always Visible -->
      <div class="p-4 border-b border-gray-100">
        <div class="books-filter-grid">
          <!-- Search Text -->
          <div class="books-filter-search">
            <label for="search_text" class="form-label books-filter-label">
              <i class="fas fa-search mr-1"></i><?= __("Cerca") ?>
            </label>
            <input id="search_text" type="text" aria-describedby="search_text_hint" placeholder="<?= htmlspecialchars(__('Titolo, sottotitolo, descrizione...'), ENT_QUOTES, 'UTF-8') ?>"
                   class="form-input" />
            <p id="search_text_hint" class="text-xs text-gray-500 mt-1"><?= htmlspecialchars(__('Usa le virgolette per la grafia esatta: "Häffner" trova solo Häffner, non Haffner.'), ENT_QUOTES, 'UTF-8') ?></p>
          </div>

          <!-- ISBN/EAN -->
          <div class="books-filter-isbn">
            <label for="search_isbn" class="form-label books-filter-label">
              <i class="fas fa-barcode mr-1"></i>ISBN/EAN
            </label>
            <input id="search_isbn" type="text" placeholder="<?= htmlspecialchars(__('ISBN o EAN...'), ENT_QUOTES, 'UTF-8') ?>"
                   class="form-input" />
          </div>

          <!-- Author Autocomplete -->
          <div class="relative">
            <label for="filter_autore" class="form-label books-filter-label">
              <i class="fas fa-user-edit mr-1"></i><?= __("Autore") ?>
            </label>
            <input id="filter_autore" type="text" placeholder="<?= htmlspecialchars(__('Cerca...'), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off"
                   class="form-input" />
            <ul id="filter_autore_suggest" class="autocomplete-suggestions hidden"></ul>
            <input type="hidden" id="autore_id" />
          </div>

          <!-- Publisher Autocomplete -->
          <div class="relative">
            <label for="filter_editore" class="form-label books-filter-label">
              <i class="fas fa-building mr-1"></i><?= __("Editore") ?>
            </label>
            <input id="filter_editore" type="text" placeholder="<?= htmlspecialchars(__('Cerca...'), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off"
                   class="form-input" />
            <ul id="filter_editore_suggest" class="autocomplete-suggestions hidden"></ul>
            <input type="hidden" id="editore_filter" />
          </div>

          <!-- Genre Autocomplete -->
          <div class="relative">
            <label for="filter_genere" class="form-label books-filter-label">
              <i class="fas fa-tags mr-1"></i><?= __("Genere") ?>
            </label>
            <input id="filter_genere" type="text" placeholder="<?= htmlspecialchars(__('Cerca...'), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off"
                   class="form-input" />
            <ul id="filter_genere_suggest" class="autocomplete-suggestions hidden"></ul>
            <input type="hidden" id="genere_id" />
          </div>

          <!-- Status -->
          <div>
            <label for="stato_filter" class="form-label books-filter-label">
              <i class="fas fa-info-circle mr-1"></i><?= __("Stato") ?>
            </label>
            <select id="stato_filter" class="form-input">
              <option value=""><?= __("Tutti") ?></option>
              <option value="disponibile"><?= __("Disponibile") ?></option>
              <option value="prestato"><?= __("Prestato") ?></option>
              <option value="prenotato"><?= __("Riservato") ?></option>
              <option value="non_disponibile"><?= __("Non disponibile") ?></option>
              <option value="danneggiato"><?= __("Danneggiato") ?></option>
              <option value="perso"><?= __("Perso") ?></option>
            </select>
          </div>

          <?php if ($hasDesiderata): ?>
          <!-- Wanted titles (#558) -->
          <div>
            <label for="desiderata_filter" class="form-label books-filter-label">
              <i class="fas fa-hand-holding-heart mr-1"></i><?= __("Desiderata") ?>
            </label>
            <select id="desiderata_filter" class="form-input">
              <option value=""><?= __("Tutti") ?></option>
              <option value="catalogue"><?= __("Solo in catalogo") ?></option>
              <option value="wanted"><?= __("Solo desiderati") ?></option>
            </select>
          </div>
          <?php endif; ?>

          <!-- Media Type -->
          <div>
            <label for="tipo_media_filter" class="form-label books-filter-label">
              <i class="fas fa-compact-disc mr-1"></i><?= __("Tipo Media") ?>
            </label>
            <select id="tipo_media_filter" class="form-input">
              <option value=""><?= __("Tutti i media") ?></option>
              <?php foreach (\App\Support\MediaLabels::allTypes() as $value => $meta): ?>
                <option value="<?= $value ?>">
                  <?= __($meta['label']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- More Filters Toggle -->
          <button id="toggle-advanced" class="btn-secondary books-filter-action" type="button" aria-expanded="false" aria-controls="advanced-filters">
            <i class="fas fa-sliders-h"></i>
            <span><?= __("Altri filtri") ?></span>
            <i id="toggle-advanced-icon" class="fas fa-chevron-down text-xs ml-1 transition-transform"></i>
          </button>

          <!-- Clear All -->
          <button id="clear-filters" class="btn-secondary books-filter-action" type="button" title="<?= htmlspecialchars(__('Cancella tutti i filtri'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-times"></i><span><?= __('Azzera') ?></span>
          </button>

          <!-- Recent Searches -->
          <div class="relative books-recent-searches">
            <button id="recent-searches-btn" class="btn-secondary books-filter-action" type="button" title="<?= htmlspecialchars(__('Ricerche recenti'), ENT_QUOTES, 'UTF-8') ?>" aria-haspopup="true" aria-expanded="false">
              <i class="fas fa-history"></i><span class="lg:sr-only"><?= __('Recenti') ?></span>
            </button>
            <div id="recent-searches-dropdown" class="hidden absolute top-full right-0 mt-1 w-64 bg-white border border-gray-200 rounded-lg shadow-lg z-30 max-h-64 overflow-y-auto">
              <div class="p-2 border-b border-gray-100 flex items-center justify-between">
                <span class="text-xs font-medium text-gray-500"><?= __("Ricerche recenti") ?></span>
                <button id="clear-recent-searches" class="text-xs text-gray-400 hover:text-red-500 transition-colors">
                  <i class="fas fa-trash-alt mr-1"></i><?= __("Cancella") ?>
                </button>
              </div>
              <ul id="recent-searches-list" class="py-1"></ul>
              <div id="no-recent-searches" class="hidden p-3 text-center text-sm text-gray-400">
                <?= __("Nessuna ricerca recente") ?>
              </div>
            </div>
          </div>
        </div>

        <!-- Active Filters Chips -->
        <div id="active-filters" class="hidden mt-3 flex flex-wrap gap-2"></div>
      </div>

      <!-- Advanced Filters - Collapsible -->
      <div id="advanced-filters" class="hidden border-b border-gray-100 bg-gray-50/50 p-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
          <!-- Position -->
          <div class="relative">
            <label for="filter_posizione" class="form-label books-filter-label">
              <i class="fas fa-map-marker-alt mr-1"></i><?= __("Posizione") ?>
            </label>
            <input id="filter_posizione" type="text" placeholder="<?= htmlspecialchars(__('Cerca...'), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off"
                   class="form-input" />
            <ul id="filter_posizione_suggest" class="autocomplete-suggestions hidden"></ul>
            <input type="hidden" id="posizione_id" />
          </div>

          <!-- Year From -->
          <div>
            <label for="anno_from" class="form-label books-filter-label">
              <i class="fas fa-calendar mr-1"></i><?= __("Anno da") ?>
            </label>
            <input id="anno_from" type="number" placeholder="<?= htmlspecialchars(__('es. 2020'), ENT_QUOTES, 'UTF-8') ?>" min="1800" max="2030"
                   class="form-input" />
          </div>

          <!-- Year To -->
          <div>
            <label for="anno_to" class="form-label books-filter-label">
              <i class="fas fa-calendar mr-1"></i><?= __("Anno a") ?>
            </label>
            <input id="anno_to" type="number" placeholder="<?= htmlspecialchars(__('es. 2024'), ENT_QUOTES, 'UTF-8') ?>" min="1800" max="2030"
                   class="form-input" />
          </div>

          <!-- Acquisition Date From -->
          <div>
            <label for="acq_from" class="form-label books-filter-label">
              <i class="fas fa-calendar-plus mr-1"></i><?= __("Acquisito da") ?>
            </label>
            <input id="acq_from" type="date"
                   class="form-input" />
          </div>

          <!-- Acquisition Date To -->
          <div>
            <label for="acq_to" class="form-label books-filter-label">
              <i class="fas fa-calendar-plus mr-1"></i><?= __("Acquisito a") ?>
            </label>
            <input id="acq_to" type="date"
                   class="form-input" />
          </div>

          <!-- Supplier -->
          <?php if (\App\Support\Features::enabled('suppliers')): ?>
          <div>
            <label for="fornitore_filter" class="form-label books-filter-label">
              <i class="fas fa-truck mr-1"></i><?= __("Fornitore") ?>
            </label>
            <select id="fornitore_filter" class="form-input">
              <option value=""><?= __("Tutti i fornitori") ?></option>
              <?php foreach ($fornitoriFilter as $fid => $fname): ?>
                <option value="<?= (int) $fid ?>" <?= $fornitoreUrl === (int) $fid ? 'selected' : '' ?>><?= htmlspecialchars((string) ($fname), ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Hidden date fields for compatibility -->
      <input type="hidden" id="pub_from" value="" />

      <!-- Table View -->
      <div id="table-view" class="p-4">
        <!-- Mobile scroll hint -->
        <div class="books-scroll-hint mb-3 p-2 bg-gray-50 border border-gray-200 text-xs text-gray-600 items-center gap-2">
          <i class="fas fa-hand-point-right"></i>
          <span><?= __("Scorri a destra per vedere tutte le colonne") ?></span>
        </div>

        <div class="books-table-wrap overflow-x-auto">
          <table id="libri-table" class="display">
            <thead>
              <tr>
                <th class="text-center">
                  <input type="checkbox" id="select-all" aria-label="<?= htmlspecialchars(__('Seleziona tutti'), ENT_QUOTES, 'UTF-8') ?>" class="w-4 h-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500 cursor-pointer" />
                </th>
                <th><?= __("Stato") ?></th>
                <th aria-label="<?= htmlspecialchars(__("Tipo Media"), ENT_QUOTES, 'UTF-8') ?>"><i class="fas fa-compact-disc text-gray-400" title="<?= htmlspecialchars(__("Tipo Media"), ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i></th>
                <th><?= __("Cover") ?></th>
                <th><?= __("Informazioni") ?></th>
                <th><?= __("Genere") ?></th>
                <th><?= __("Posizione") ?></th>
                <th><?= __("Anno") ?></th>
                <th><?= __("Copie") ?></th>
                <th><?= __("Collana") ?></th>
                <th><?= __("Azioni") ?></th>
              </tr>
            </thead>
          </table>
        </div>
      </div>

      <!-- Grid View -->
      <div id="grid-view" class="hidden p-4">
        <div id="grid-container" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-4">
          <!-- Grid items will be populated by JavaScript -->
        </div>
        <div id="grid-pagination" class="mt-6 flex justify-center items-center gap-2">
          <!-- Pagination will be added by JavaScript -->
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
          <button id="bulk-export" class="btn-secondary">
            <i class="fas fa-download mr-2"></i><?= __("Esporta selezionati") ?>
          </button>
          <?php if (\App\Support\Features::enabled('marc')): ?>
          <button id="bulk-export-marc" class="btn-secondary">
            <i class="fas fa-file-code mr-2"></i><?= __("Esporta in MARC") ?>
          </button>
          <?php endif; ?>
          <?php if (\App\Support\Features::enabled('catalogue_cards')): ?>
          <button id="bulk-catalogue-cards" class="btn-secondary">
            <i class="fas fa-address-card mr-2"></i><?= __("Schede catalografiche") ?>
          </button>
          <?php endif; ?>
          <button id="bulk-assign-collana" class="btn-secondary">
            <i class="fas fa-layer-group mr-2"></i><?= __("Assegna collana") ?>
          </button>
          <button id="bulk-edit-field" class="btn-secondary">
            <i class="fas fa-edit mr-2"></i><?= __("Modifica campo") ?>
          </button>
          <button id="bulk-fetch-covers" class="btn-primary">
            <i class="fas fa-image mr-2"></i><?= __("Scarica copertine") ?>
          </button>
          <button id="bulk-delete" class="btn-danger">
            <i class="fas fa-trash mr-2"></i><?= __("Elimina") ?>
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<script<?= csp_nonce_attr() ?>>
window.i18nLocale = <?= json_encode(\App\Support\I18n::getLocale(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

// Placeholder cover, already HTML-escaped for use inside an attribute of the
// markup built below (fallbacks are data-* attributes: the CSP forbids onerror).
const BOOKS_COVER_PLACEHOLDER_ATTR = <?= json_encode(htmlspecialchars(url('/uploads/copertine/placeholder.jpg'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

// Table thumbnails: on a broken cover show the placeholder, padded and fitted
// ('error' does not bubble, hence the capture phase).
document.addEventListener('error', function(e) {
  const img = e.target;
  if (!(img instanceof HTMLImageElement) || !img.hasAttribute('data-books-thumb') || img.dataset.booksThumbFailed === '1') return;
  img.dataset.booksThumbFailed = '1';
  img.src = (window.BASE_PATH || '') + '/uploads/copertine/placeholder.jpg';
  img.classList.add('p-2', 'object-contain');
}, true);

document.addEventListener('DOMContentLoaded', function() {
  // Dropdown menus for import/export
  const allDropdownMenus = [];

  const setupDropdown = (btnClass, menuClass) => {
    const btn = document.querySelector(btnClass);
    const menu = document.querySelector(menuClass);
    if (btn && menu) {
      allDropdownMenus.push({ btn, menu });
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        // Close all other dropdowns (and sync their buttons' aria-expanded)
        allDropdownMenus.forEach(({ btn: otherBtn, menu: otherMenu }) => {
          if (otherMenu !== menu) {
            otherMenu.classList.add('hidden');
            otherBtn.setAttribute('aria-expanded', 'false');
          }
        });
        menu.classList.toggle('hidden');
        btn.setAttribute('aria-expanded', menu.classList.contains('hidden') ? 'false' : 'true');
      });
      document.addEventListener('click', () => {
        menu.classList.add('hidden');
        btn.setAttribute('aria-expanded', 'false');
      });
      // Escape closes an open menu and stops there: the page-wide Escape
      // shortcut clears every filter, and dismissing a menu must not (#558).
      const closeOnEscape = (e) => {
        if (e.key !== 'Escape' || menu.classList.contains('hidden')) return;
        e.preventDefault();
        e.stopPropagation();
        menu.classList.add('hidden');
        btn.setAttribute('aria-expanded', 'false');
        btn.focus();
      };
      btn.addEventListener('keydown', closeOnEscape);
      menu.addEventListener('keydown', closeOnEscape);
    }
  };

  setupDropdown('.export-btn', '.export-menu');
  setupDropdown('.import-btn', '.import-menu');
  setupDropdown('.export-btn-mobile', '.export-menu-mobile');
  setupDropdown('.columns-btn', '.columns-menu');

  const urlParams = new URLSearchParams(window.location.search);
  const initialGenere = parseInt(urlParams.get('genere') || urlParams.get('genere_filter') || '0', 10) || 0;
  const initialSottogenere = parseInt(urlParams.get('sottogenere') || urlParams.get('sottogenere_filter') || '0', 10) || 0;
  let genereUrlFilter = initialGenere;
  let sottogenereUrlFilter = initialSottogenere;
  const initialKeywords = urlParams.get('keywords') || '';
  // "Libri di questo fornitore" opens the list with ?fornitore=N preselected.
  const initialFornitore = <?= (int) $fornitoreUrl ?>;
  const initialCollana = urlParams.get('collana') || '';
  let collanaFilter = initialCollana;

  // Pre-fill search from ?keywords= URL parameter (keyword links from book detail)
  if (initialKeywords) {
    document.getElementById('search_text').value = initialKeywords;
  }

  // Show flash message for active URL filters
  (function() {
    const activeUrlFilters = [];
    if (initialKeywords) {
      activeUrlFilters.push(<?= json_encode(__("Parola chiave"), JSON_HEX_TAG) ?> + ': \u00AB' + initialKeywords + '\u00BB');
    }
    if (initialCollana) {
      activeUrlFilters.push(<?= json_encode(__("Collana"), JSON_HEX_TAG) ?> + ': \u00AB' + initialCollana + '\u00BB');
    }
    if (initialGenere) {
      const genereName = <?= json_encode($genreFilterName ?? '', JSON_HEX_TAG) ?>;
      activeUrlFilters.push(<?= json_encode(__("Genere"), JSON_HEX_TAG) ?> + ': \u00AB' + (genereName || '#' + initialGenere) + '\u00BB');
    }
    if (initialSottogenere) {
      const sottogenereName = <?= json_encode($subgenreFilterName ?? '', JSON_HEX_TAG) ?>;
      activeUrlFilters.push(<?= json_encode(__("Sottogenere"), JSON_HEX_TAG) ?> + ': \u00AB' + (sottogenereName || '#' + initialSottogenere) + '\u00BB');
    }
    if (activeUrlFilters.length > 0) {
      const banner = document.createElement('div');
      banner.id = 'url-filter-flash';
      banner.className = 'mb-4 px-4 py-3 bg-blue-50 border border-blue-200 rounded-lg flex items-center justify-between text-sm text-blue-800';
      const msg = document.createElement('span');
      const icon = document.createElement('i');
      icon.className = 'fas fa-filter mr-2';
      msg.appendChild(icon);
      msg.appendChild(document.createTextNode(<?= json_encode(__("Filtro attivo"), JSON_HEX_TAG) ?> + ': ' + activeUrlFilters.join(', ')));
      const closeBtn = document.createElement('button');
      closeBtn.className = 'ml-4 text-blue-400 hover:text-blue-700 transition-colors';
      closeBtn.title = <?= json_encode(__("Chiudi"), JSON_HEX_TAG) ?>;
      const closeIcon = document.createElement('i');
      closeIcon.className = 'fas fa-times';
      closeBtn.appendChild(closeIcon);
      closeBtn.addEventListener('click', function() {
        collanaFilter = '';
        genereUrlFilter = 0;
        sottogenereUrlFilter = 0;
        if (initialKeywords) {
          const searchInput = document.getElementById('search_text');
          if (searchInput && searchInput.value === initialKeywords) {
            searchInput.value = '';
          }
        }
        banner.remove();
        table.ajax.reload();
        updateActiveFilters();
      });
      banner.appendChild(msg);
      banner.appendChild(closeBtn);
      const target = document.querySelector('.books-list-card');
      if (target && target.parentNode) {
        target.parentNode.insertBefore(banner, target);
      }
    }
  })();

  if (typeof DataTable === 'undefined') {
    console.error('DataTable is not loaded!');
    return;
  }

  // State
  let selectedBooks = new Set();
  let currentView = 'table';
  let gridData = [];
  let gridPage = 1;
  const gridPageSize = 24;

  // Debounce helper
  const debounce = (fn, ms=300) => { let t; return (...args)=>{ clearTimeout(t); t=setTimeout(()=>fn(...args),ms); }; };

  const escapeHtml = (value) =>
    String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');

  const STATUS_LABELS = <?= json_encode(array_map('__', ['disponibile' => 'Disponibile', 'prestato' => 'Prestato', 'prenotato' => 'Riservato', 'perso' => 'Perso', 'danneggiato' => 'Danneggiato', 'non_disponibile' => 'Non disponibile']), JSON_HEX_TAG) ?>;
  const getStatusMeta = (statoRaw) => {
    const stato = String(statoRaw || '').trim().toLowerCase();
    if (stato === 'disponibile') return { cls: 'bg-green-500', icon: 'fa-check-circle' };
    if (stato === 'prestato' || stato === 'non_disponibile' || stato === 'non disponibile' || stato === 'in_ritardo') {
      return { cls: 'bg-red-500', icon: 'fa-times-circle' };
    }
    if (stato === 'riservato' || stato === 'prenotato') return { cls: 'bg-blue-500', icon: 'fa-bookmark' };
    if (stato === 'danneggiato' || stato === 'perso') return { cls: 'bg-orange-500', icon: 'fa-exclamation-circle' };
    if (stato === 'manutenzione') return { cls: 'bg-yellow-500', icon: 'fa-wrench' };
    return { cls: 'bg-gray-400', icon: 'fa-question-circle' };
  };

  // #558: wanted titles carry a badge, so they can be told from the books the library holds.
  const HAS_DESIDERATA = <?= $hasDesiderata ? 'true' : 'false' ?>;
  const WANTED_LABEL = <?= json_encode(__('Desiderata'), JSON_HEX_TAG) ?>;
  const wantedBadge = (row) => (HAS_DESIDERATA && row && String(row.is_desiderata) === '1')
    ? `<div class="mt-1"><span class="pk-wanted-badge inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-700"><i class="fas fa-hand-holding-heart text-[10px]" aria-hidden="true"></i>${escapeHtml(WANTED_LABEL)}</span></div>`
    : '';

  // #558: the columns the table shows. The choice is the user's and stays in
  // this browser; a column never chosen follows the default below. Storage
  // that is full or blocked leaves the defaults and the menu still works.
  const COLUMN_PREFS_KEY = 'pinakes_books_columns';
  const COLUMN_DEFAULTS = { status: true, media: true, cover: true, genre: true, position: true, year: true, copies: true, series: false };
  const readColumnPrefs = () => {
    try {
      const v = JSON.parse(localStorage.getItem(COLUMN_PREFS_KEY) || '{}');
      return v && typeof v === 'object' && !Array.isArray(v) ? v : {};
    } catch { return {}; }
  };
  let columnPrefs = readColumnPrefs();
  const columnVisible = (name) => (typeof columnPrefs[name] === 'boolean' ? columnPrefs[name] : COLUMN_DEFAULTS[name] !== false);
  const saveColumnPrefs = () => {
    try {
      if (Object.keys(columnPrefs).length === 0) localStorage.removeItem(COLUMN_PREFS_KEY);
      else localStorage.setItem(COLUMN_PREFS_KEY, JSON.stringify(columnPrefs));
    } catch { /* not kept: the choice lasts until the page is left */ }
  };

  // Recent searches management
  const RECENT_SEARCHES_KEY = 'pinakes_recent_searches';
  const MAX_RECENT_SEARCHES = 10;

  function getRecentSearches() {
    try {
      return JSON.parse(localStorage.getItem(RECENT_SEARCHES_KEY) || '[]');
    } catch { return []; }
  }

  function saveRecentSearch(query) {
    if (!query || query.trim().length < 2) return;
    let searches = getRecentSearches();
    searches = searches.filter(s => s !== query);
    searches.unshift(query);
    searches = searches.slice(0, MAX_RECENT_SEARCHES);
    localStorage.setItem(RECENT_SEARCHES_KEY, JSON.stringify(searches));
  }

  function renderRecentSearches() {
    const list = document.getElementById('recent-searches-list');
    const noResults = document.getElementById('no-recent-searches');
    const searches = getRecentSearches();

    list.innerHTML = '';
    if (searches.length === 0) {
      noResults.classList.remove('hidden');
      return;
    }
    noResults.classList.add('hidden');

    searches.forEach(search => {
      const li = document.createElement('li');
      li.className = 'px-3 py-2 hover:bg-gray-50 cursor-pointer text-sm flex items-center gap-2 text-gray-700';
      // DOM-safe: avoid innerHTML with user content
      const icon = document.createElement('i');
      icon.className = 'fas fa-history text-gray-400 text-xs';
      const span = document.createElement('span');
      span.textContent = search;
      li.appendChild(icon);
      li.appendChild(span);
      li.addEventListener('click', () => {
        document.getElementById('search_text').value = search;
        document.getElementById('recent-searches-dropdown').classList.add('hidden');
        table.ajax.reload();
      });
      list.appendChild(li);
    });
  }

  // Recent searches toggle
  document.getElementById('recent-searches-btn').addEventListener('click', function(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('recent-searches-dropdown');
    dropdown.classList.toggle('hidden');
    this.setAttribute('aria-expanded', dropdown.classList.contains('hidden') ? 'false' : 'true');
    if (!dropdown.classList.contains('hidden')) {
      renderRecentSearches();
    }
  });

  document.getElementById('clear-recent-searches').addEventListener('click', function() {
    localStorage.removeItem(RECENT_SEARCHES_KEY);
    renderRecentSearches();
  });

  // Close dropdown when clicking outside
  document.addEventListener('click', function(e) {
    const dropdown = document.getElementById('recent-searches-dropdown');
    if (!dropdown.contains(e.target) && e.target.id !== 'recent-searches-btn') {
      dropdown.classList.add('hidden');
      document.getElementById('recent-searches-btn').setAttribute('aria-expanded', 'false');
    }
  });

  // Advanced filters toggle
  document.getElementById('toggle-advanced').addEventListener('click', function() {
    const panel = document.getElementById('advanced-filters');
    const icon = document.getElementById('toggle-advanced-icon');
    panel.classList.toggle('hidden');
    icon.classList.toggle('rotate-180');
    this.setAttribute('aria-expanded', panel.classList.contains('hidden') ? 'false' : 'true');
  });

  // Initialize DataTable
  const table = new DataTable('#libri-table', {
    processing: true,
    serverSide: true,
    responsive: false,
    scrollX: false,
    autoWidth: false,
    searching: false,
    stateSave: true,
    stateDuration: 60 * 60 * 24,
    // Column visibility is the user's lasting choice (#558), kept apart from
    // this one-day state: the saved state must not bring back a column the
    // menu hid, nor hide one it shows.
    stateSaveParams: function(settings, data) {
      (data.columns || []).forEach(c => { delete c.visible; });
    },
    stateLoadCallback: function(settings) {
      // When URL filters are active, reset saved pagination to page 1
      // to avoid "Showing 2501 to 44 of 44" when saved state had a high page offset
      const hasUrlFilter = initialKeywords || initialCollana || initialGenere || initialSottogenere || initialFornitore > 0;
      let raw = null;
      try {
        raw = localStorage.getItem('DataTables_libri-table_' + window.location.pathname);
      } catch {
        return null;
      }
      if (!raw) return null;
      let state = null;
      try {
        state = JSON.parse(raw);
      } catch {
        return null;
      }
      if (hasUrlFilter && state) {
        state.start = 0;
      }
      if (state && Array.isArray(state.columns)) {
        state.columns.forEach(c => { if (c) delete c.visible; });
      }
      return state;
    },
    dom: '<"top pk-dt-top"lp>rt<"bottom"ip><"clear">',
    deferRender: true,
    ajax: {
      url: window.BASE_PATH + '/api/libri',
      type: 'GET',
      data: function(d) {
        return {
          ...d,
          search_text: document.getElementById('search_text').value,
          search_isbn: document.getElementById('search_isbn').value,
          stato_filter: document.getElementById('stato_filter').value,
          acq_from: document.getElementById('acq_from').value,
          acq_to: document.getElementById('acq_to').value,
          pub_from: document.getElementById('pub_from').value,
          autore_id: document.getElementById('autore_id').value || 0,
          editore_filter: document.getElementById('editore_filter').value || 0,
          genere_filter: document.getElementById('genere_id').value || genereUrlFilter || 0,
          sottogenere_filter: sottogenereUrlFilter || 0,
          posizione_id: document.getElementById('posizione_id').value || 0,
          anno_from: document.getElementById('anno_from').value,
          anno_to: document.getElementById('anno_to').value,
          collana: collanaFilter,
          tipo_media: document.getElementById('tipo_media_filter').value,
          fornitore_filter: document.getElementById('fornitore_filter')?.value || 0,
          desiderata_filter: document.getElementById('desiderata_filter')?.value || ''
        };
      },
      dataSrc: function(json) {
        const total = json.recordsTotal || 0;
        const forms = <?= json_encode(plural_forms('libro', 'libri'), JSON_HEX_TAG) ?>;
        document.getElementById('total-count').textContent = total.toLocaleString() + ' ' + forms[new Intl.PluralRules(<?= json_encode(str_replace('_', '-', \App\Support\I18n::getLocale()), JSON_HEX_TAG) ?>).select(total)];
        // Filter out any null/undefined rows to prevent render errors
        const rows = Array.isArray(json?.data) ? json.data : [];
        const safeData = rows.filter(row => row != null);
        gridData = safeData;
        if (currentView === 'grid') renderGrid();
        return safeData;
      }
    },
    columns: [
      { // Checkbox
        data: null,
        name: 'select',
        orderable: false,
        searchable: false,
        width: '40px',
        className: 'pk-col-select text-center align-middle',
        render: function(_, __, row) {
          if (!row || row.id == null) return '';
          const checked = selectedBooks.has(row.id) ? 'checked' : '';
          const label = escapeHtml(window.__('Seleziona') + ': ' + (row.titolo || window.__('Senza titolo')));
          return `<input type="checkbox" class="row-select w-4 h-4 rounded border-gray-300 text-gray-800 focus:ring-gray-500 cursor-pointer" data-id="${row.id}" aria-label="${label}" ${checked} />`;
        }
      },
      { // Status with tooltip
        data: null,
        name: 'status',
        visible: columnVisible('status'),
        orderable: false,
        searchable: false,
        width: '50px',
        className: 'pk-col-status text-center align-middle',
        render: function(_, __, row) {
          if (!row) return '<span class="text-gray-400">-</span>';
          const statusMeta = getStatusMeta(row.stato);

          let tooltip = escapeHtml(STATUS_LABELS[row.stato] || row.stato || <?= json_encode(__("Sconosciuto"), JSON_HEX_TAG) ?>);
          if (row.prestito_info) {
            const utente = escapeHtml(row.prestito_info.utente);
            const scadenza = escapeHtml(row.prestito_info.scadenza);
            tooltip += `\n${escapeHtml(<?= json_encode(__("Utente"), JSON_HEX_TAG) ?>)}: ${utente}\n${escapeHtml(<?= json_encode(__("Scadenza"), JSON_HEX_TAG) ?>)}: ${scadenza}`;
            if (row.prestito_info.in_ritardo) {
              tooltip += `\n${escapeHtml(<?= json_encode(__("IN RITARDO"), JSON_HEX_TAG) ?>)}`;
            }
          }

          return `<span class="inline-flex items-center justify-center w-6 h-6 rounded-full ${statusMeta.cls} text-white text-xs cursor-help" title="${tooltip}">
            <i class="fas ${statusMeta.icon} text-xs"></i>
          </span>`;
        }
      },
      { // Media type icon
        data: 'tipo_media',
        name: 'media',
        visible: columnVisible('media'),
        orderable: false,
        searchable: false,
        width: '30px',
        className: 'pk-col-media text-center align-middle',
        render: function(data) {
          const icons = { libro: 'fa-book', disco: 'fa-compact-disc', audiolibro: 'fa-headphones', dvd: 'fa-film', altro: 'fa-box' };
          const labels = { libro: <?= json_encode(__('Libro'), JSON_HEX_TAG) ?>, disco: <?= json_encode(__('Disco'), JSON_HEX_TAG) ?>, audiolibro: <?= json_encode(__('Audiolibro'), JSON_HEX_TAG) ?>, dvd: <?= json_encode(__('Film e video'), JSON_HEX_TAG) ?>, altro: <?= json_encode(__('Altro'), JSON_HEX_TAG) ?> };
          const label = labels[data] || labels.libro;
          return '<i class="fas ' + (icons[data] || 'fa-book') + ' text-gray-400" title="' + escapeHtml(label) + '" aria-label="' + escapeHtml(label) + '" role="img"></i>';
        }
      },
      { // Cover
        data: 'copertina_url',
        name: 'cover',
        visible: columnVisible('cover'),
        orderable: false,
        searchable: false,
        width: '60px',
        className: 'pk-col-cover text-center align-middle',
        render: function(data, type, row) {
          if (!row) return '<div class="w-12 h-16 mx-auto bg-gray-100 rounded"></div>';
          const rawUrl = data || '/uploads/copertine/placeholder.jpg';
          const imageUrl = escapeHtml(/^(https?:)?\/\//.test(rawUrl) ? rawUrl : window.BASE_PATH + rawUrl);
          const payload = encodeURIComponent(JSON.stringify(row));
          return `<div class="w-12 h-16 mx-auto bg-gray-100 rounded shadow-sm overflow-hidden cursor-pointer hover:opacity-80 transition-opacity js-cover-modal" data-book="${payload}">
            <img src="${imageUrl}" alt="" class="w-full h-full object-cover" data-books-thumb>
          </div>`;
        }
      },
      { // Info
        data: null,
        name: 'title',
        width: '250px',
        className: 'pk-col-info align-top',
        render: function(_, type, row) {
          if (!row) return '<span class="text-gray-400">-</span>';
          const titolo = escapeHtml(row.titolo || window.__('Senza titolo'));
          const sottotitolo = row.sottotitolo ? `<div class="text-xs text-gray-500 italic mt-0.5 line-clamp-1">${escapeHtml(row.sottotitolo)}</div>` : '';

          let autoriHtml = '';
          const autoriStr = String(row.autori || '');
          if (autoriStr) {
            const autoriArray = autoriStr.split(', ').slice(0, 2);
            const idsArray = row.autori_order_key ? String(row.autori_order_key).split(',') : [];
            const linkedAutori = autoriArray.map((nome, i) => {
              const safeName = escapeHtml(nome);
              const safeAuthorId = parseInt(idsArray[i], 10);
              if (Number.isFinite(safeAuthorId)) return `<a href="${window.BASE_PATH}/admin/authors/${safeAuthorId}" class="text-gray-600 hover:text-gray-900 hover:underline">${safeName}</a>`;
              return safeName;
            });
            autoriHtml = `<div class="text-xs text-gray-600 mt-1"><i class="fas fa-user text-gray-400 mr-1"></i>${linkedAutori.join(', ')}${autoriStr.split(', ').length > 2 ? ' ...' : ''}</div>`;
          }

          let editoreHtml = '';
          if (row.editore_nome) {
            editoreHtml = `<div class="text-xs text-gray-500 mt-0.5"><i class="fas fa-building text-gray-400 mr-1"></i>${escapeHtml(row.editore_nome)}</div>`;
          }

          let isbnHtml = '';
          if (row.isbn13 || row.isbn10) {
            isbnHtml = `<div class="text-xs text-gray-500 mt-0.5 font-mono">${escapeHtml(row.isbn13 || row.isbn10)}</div>`;
          } else if (row.isbn_set) {
            isbnHtml = `<div class="text-xs text-gray-500 mt-0.5 font-mono" title="${escapeHtml(window.__('ISBN dell\'opera completa'))}">${escapeHtml(row.isbn_set)}</div>`;
          }

          const safeId = parseInt(row.id, 10);
          const titleLink = Number.isFinite(safeId)
            ? `<a href="${window.BASE_PATH}/admin/books/${safeId}" class="font-medium text-gray-900 hover:text-gray-700 hover:underline line-clamp-2 leading-tight">${titolo}</a>`
            : `<span class="font-medium text-gray-900 line-clamp-2 leading-tight">${titolo}</span>`;
          return `<div class="min-w-0">
            ${titleLink}
            ${sottotitolo}${wantedBadge(row)}${autoriHtml}${editoreHtml}${isbnHtml}
          </div>`;
        }
      },
      { // Genre
        data: 'genere_display',
        name: 'genre',
        visible: columnVisible('genre'),
        width: '120px',
        className: 'pk-col-genre text-sm align-middle',
        render: function(data) {
          const str = (data || '').toString().trim();
          if (!str) return '<span class="text-gray-400 text-xs">-</span>';
          const genres = str.split(' / ');
          return genres.map((g, i) =>
            `<span class="inline-block px-2 py-0.5 rounded text-xs ${i === 0 ? 'bg-gray-200 text-gray-800' : 'bg-gray-100 text-gray-600'} mb-0.5">${escapeHtml(g)}</span>`
          ).join('<br>');
        }
      },
      { // Position
        data: 'posizione_display',
        name: 'position',
        visible: columnVisible('position'),
        width: '120px',
        className: 'pk-col-position text-xs align-middle',
        render: function(data) {
          const str = String(data || '').trim();
          if (!str || str === 'N/D') return '<span class="text-gray-400 text-xs">-</span>';
          const parts = str.split(' - ').slice(0, 2);
          return `<div class="text-xs leading-tight">${parts.map((p, i) => `<div class="${i === 0 ? 'font-medium text-gray-700' : 'text-gray-500'}">${escapeHtml(p)}</div>`).join('')}</div>`;
        }
      },
      { // Year
        data: 'anno_pubblicazione_formatted',
        name: 'year',
        visible: columnVisible('year'),
        width: '60px',
        className: 'pk-col-year text-center align-middle',
        render: function(data, type, row) {
          if (!row || !data) return '<span class="text-gray-400">-</span>';
          return `<span class="text-xs font-mono text-gray-600">${escapeHtml(data)}</span>`;
        }
      },
      { // Copies (#558): available out of total, as on the book page
        data: null,
        name: 'copies',
        visible: columnVisible('copies'),
        width: '70px',
        className: 'pk-col-copies text-center align-middle',
        render: function(_, type, row) {
          if (!row) return '<span class="text-gray-400">-</span>';
          const total = parseInt(row.copie_totali, 10) || 0;
          const available = parseInt(row.copie_disponibili, 10) || 0;
          const label = escapeHtml(<?= json_encode(__('%1$d copie disponibili su %2$d'), JSON_HEX_TAG) ?>.replace('%1$d', String(available)).replace('%2$d', String(total)));
          return `<span class="text-xs font-mono ${total === 0 ? 'text-gray-400' : 'text-gray-600'}" title="${label}" aria-label="${label}">${available} / ${total}</span>`;
        }
      },
      { // Series (#558), with its number
        data: 'collana',
        name: 'series',
        visible: columnVisible('series'),
        width: '120px',
        className: 'pk-col-series text-xs align-middle',
        render: function(data, type, row) {
          const series = String(data || '').trim();
          if (!row || !series) return '<span class="text-gray-400 text-xs">-</span>';
          const number = String(row.numero_serie || '').trim();
          return `<div class="text-xs leading-tight"><div class="font-medium text-gray-700">${escapeHtml(series)}</div>${number ? `<div class="text-gray-500">${escapeHtml(<?= json_encode(__('n. %s'), JSON_HEX_TAG) ?>.replace('%s', () => number))}</div>` : ''}</div>`;
        }
      },
      { // Actions
        data: 'id',
        name: 'actions',
        orderable: false,
        searchable: false,
        width: '100px',
        className: 'pk-col-actions text-center align-middle',
        render: function(data, type, row) {
          if (!row || data == null) return '<span class="text-gray-400">-</span>';
          const safeActionId = parseInt(data, 10);
          if (!Number.isFinite(safeActionId)) return '<span class="text-gray-400">-</span>';
          return `<div class="flex items-center justify-center gap-0.5">
            <a href="${window.BASE_PATH}/admin/books/${safeActionId}" class="btn-icon btn-secondary w-7 h-7 inline-flex items-center justify-center text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded transition-all" title="${<?= json_encode(htmlspecialchars(__('Visualizza'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}" aria-label="${<?= json_encode(htmlspecialchars(__('Visualizza'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}">
              <i class="fas fa-eye text-xs"></i>
            </a>
            <a href="${window.BASE_PATH}/admin/books/edit/${safeActionId}" class="btn-icon btn-secondary w-7 h-7 inline-flex items-center justify-center text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded transition-all" title="${<?= json_encode(htmlspecialchars(__('Modifica'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}" aria-label="${<?= json_encode(htmlspecialchars(__('Modifica'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}">
              <i class="fas fa-edit text-xs"></i>
            </a>
            <button type="button" data-pk-action="books-delete" data-book-id="${safeActionId}" class="btn-icon btn-danger-outline w-7 h-7 inline-flex items-center justify-center text-gray-500 hover:text-red-500 hover:bg-red-50 rounded transition-all" title="${<?= json_encode(htmlspecialchars(__('Elimina'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}" aria-label="${<?= json_encode(htmlspecialchars(__('Elimina'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}">
              <i class="fas fa-trash text-xs"></i>
            </button>
          </div>`;
        }
      }
    ],
    order: [[4, 'asc']],
    pageLength: 25,
    lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
    language: typeof window.getDtLanguage === 'function' ? window.getDtLanguage() : {},
    drawCallback: function() {
      // Reattach checkbox handlers
      document.querySelectorAll('.row-select').forEach(cb => {
        cb.addEventListener('change', handleRowSelect);
      });
      syncSelectAll();
      updateBulkActionsBar();
    }
  });

  document.getElementById('libri-table').addEventListener('click', (e) => {
    const el = e.target.closest('.js-cover-modal');
    if (!el) return;
    const payload = el.dataset.book;
    if (!payload) return;
    let bookData;
    try {
      bookData = JSON.parse(decodeURIComponent(payload));
    } catch {
      return;
    }
    window.showImageModal(bookData);
  });

  // Column menu (#558)
  const columnsMenu = document.getElementById('columns-menu');
  if (columnsMenu) {
    // A click inside the menu (a box, its label) must not close it.
    columnsMenu.addEventListener('click', (e) => e.stopPropagation());
    const syncColumnMenu = () => {
      columnsMenu.querySelectorAll('[data-column-toggle]').forEach(cb => {
        cb.checked = table.column(cb.dataset.columnToggle + ':name').visible();
      });
    };
    columnsMenu.addEventListener('change', (e) => {
      const cb = e.target.closest('[data-column-toggle]');
      if (!cb) return;
      const name = cb.dataset.columnToggle;
      table.column(name + ':name').visible(cb.checked);
      columnPrefs[name] = cb.checked;
      saveColumnPrefs();
    });
    document.getElementById('columns-reset').addEventListener('click', () => {
      columnPrefs = {};
      saveColumnPrefs();
      Object.keys(COLUMN_DEFAULTS).forEach(name => table.column(name + ':name').visible(COLUMN_DEFAULTS[name]));
      syncColumnMenu();
    });
    syncColumnMenu();
  }

  // Filter event handlers
  const reloadDebounced = debounce(() => {
    const searchText = document.getElementById('search_text').value;
    if (searchText && searchText.trim().length >= 2) {
      saveRecentSearch(searchText.trim());
    }
    table.ajax.reload();
    updateActiveFilters();
  });

  ['search_text', 'search_isbn', 'stato_filter', 'tipo_media_filter', 'fornitore_filter', 'desiderata_filter', 'acq_from', 'acq_to', 'anno_from', 'anno_to'].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
      el.addEventListener('input', reloadDebounced);
      el.addEventListener('change', reloadDebounced);
    }
  });

  // A supplier preselected from the URL sits in the closed "more filters"
  // panel: show it as an active filter chip from the start.
  if (initialFornitore > 0) {
    updateActiveFilters();
  }

  // Active filters display
  function updateActiveFilters() {
    const container = document.getElementById('active-filters');
    container.innerHTML = '';
    const filters = [];

    const searchText = document.getElementById('search_text').value;
    if (searchText) filters.push({ key: 'search_text', label: `"${searchText}"`, icon: 'fa-search' });

    const isbn = document.getElementById('search_isbn').value;
    if (isbn) filters.push({ key: 'search_isbn', label: `ISBN/EAN: ${isbn}`, icon: 'fa-barcode' });

    const autore = document.getElementById('filter_autore').value;
    if (autore && document.getElementById('autore_id').value) {
      filters.push({ key: 'autore', label: `${<?= json_encode(__("Autore"), JSON_HEX_TAG) ?>}: ${autore}`, icon: 'fa-user' });
    }

    const editore = document.getElementById('filter_editore').value;
    if (editore && document.getElementById('editore_filter').value) {
      filters.push({ key: 'editore', label: `${<?= json_encode(__("Editore"), JSON_HEX_TAG) ?>}: ${editore}`, icon: 'fa-building' });
    }

    // The chip names the status as the menu does, not by its stored value.
    const statoSel = document.getElementById('stato_filter');
    if (statoSel.value) filters.push({ key: 'stato_filter', label: `${<?= json_encode(__("Stato"), JSON_HEX_TAG) ?>}: ${statoSel.options[statoSel.selectedIndex].text}`, icon: 'fa-info-circle' });

    const desiderataSel = document.getElementById('desiderata_filter');
    if (desiderataSel && desiderataSel.value) {
      filters.push({ key: 'desiderata_filter', label: desiderataSel.options[desiderataSel.selectedIndex].text, icon: 'fa-hand-holding-heart' });
    }

    const tipoMediaSel = document.getElementById('tipo_media_filter');
    if (tipoMediaSel.value) filters.push({ key: 'tipo_media_filter', label: `${<?= json_encode(__("Tipo Media"), JSON_HEX_TAG) ?>}: ${tipoMediaSel.options[tipoMediaSel.selectedIndex].text}`, icon: 'fa-compact-disc' });

    const fornitoreSel = document.getElementById('fornitore_filter');
    if (fornitoreSel && fornitoreSel.value) {
      filters.push({ key: 'fornitore_filter', label: `${<?= json_encode(__("Fornitore"), JSON_HEX_TAG) ?>}: ${fornitoreSel.options[fornitoreSel.selectedIndex].text}`, icon: 'fa-truck' });
    }

    const genere = document.getElementById('filter_genere').value;
    if (genere && document.getElementById('genere_id').value) {
      filters.push({ key: 'genere', label: `${<?= json_encode(__("Genere"), JSON_HEX_TAG) ?>}: ${genere}`, icon: 'fa-tags' });
    }

    if (filters.length === 0) {
      container.classList.add('hidden');
      return;
    }

    container.classList.remove('hidden');
    filters.forEach(f => {
      const chip = document.createElement('span');
      chip.className = 'status-badge inline-flex items-center gap-1.5 bg-gray-100 text-gray-700 text-xs';
      const safeLabel = escapeHtml(f.label);
      chip.innerHTML = `<i class="fas ${f.icon} text-gray-400"></i>${safeLabel}<button class="ml-1 text-gray-400 hover:text-red-500 transition-colors" data-clear="${f.key}"><i class="fas fa-times"></i></button>`;
      chip.querySelector('button').addEventListener('click', () => clearFilter(f.key));
      container.appendChild(chip);
    });
  }

  function clearFilter(key) {
    if (key === 'search_text') document.getElementById('search_text').value = '';
    else if (key === 'search_isbn') document.getElementById('search_isbn').value = '';
    else if (key === 'autore') { document.getElementById('filter_autore').value = ''; document.getElementById('autore_id').value = ''; }
    else if (key === 'editore') { document.getElementById('filter_editore').value = ''; document.getElementById('editore_filter').value = ''; }
    else if (key === 'stato_filter') document.getElementById('stato_filter').value = '';
    else if (key === 'tipo_media_filter') document.getElementById('tipo_media_filter').value = '';
    else if (key === 'fornitore_filter') document.getElementById('fornitore_filter').value = '';
    else if (key === 'desiderata_filter') document.getElementById('desiderata_filter').value = '';
    else if (key === 'genere') { document.getElementById('filter_genere').value = ''; document.getElementById('genere_id').value = ''; genereUrlFilter = 0; sottogenereUrlFilter = 0; }
    table.ajax.reload();
    updateActiveFilters();
  }

  // Clear all filters
  document.getElementById('clear-filters').addEventListener('click', function() {
    ['search_text', 'search_isbn', 'stato_filter', 'tipo_media_filter', 'fornitore_filter', 'desiderata_filter', 'acq_from', 'acq_to', 'anno_from', 'anno_to', 'filter_autore', 'filter_editore', 'filter_genere', 'filter_posizione'].forEach(id => {
      const el = document.getElementById(id);
      if (el) el.value = '';
    });
    ['autore_id', 'editore_filter', 'genere_id', 'posizione_id'].forEach(id => {
      const el = document.getElementById(id);
      if (el) el.value = '';
    });
    collanaFilter = '';
    genereUrlFilter = 0;
    sottogenereUrlFilter = 0;
    const urlBanner = document.getElementById('url-filter-flash');
    if (urlBanner) urlBanner.remove();
    selectedBooks.clear();
    table.ajax.reload();
    updateActiveFilters();
    updateBulkActionsBar();
  });

  // Autocomplete
  async function fetchJSON(url) {
    try { return await (await fetch(url)).json(); } catch { return []; }
  }

  function setupAutocomplete(inputId, suggestId, hiddenId, url, onSelect) {
    const input = document.getElementById(inputId);
    const suggest = document.getElementById(suggestId);
    const hidden = document.getElementById(hiddenId);
    if (!input || !suggest) return;

    input.addEventListener('input', debounce(async () => {
      const q = (input.value || '').trim();
      if (!q) {
        suggest.classList.add('hidden');
        // Clear hidden ID and reload table when input is cleared
        if (hidden && hidden.value) {
          hidden.value = '';
          // Also reset URL genre filters when genre autocomplete is cleared
          if (hiddenId === 'genere_id') {
            genereUrlFilter = 0;
            sottogenereUrlFilter = 0;
          }
          table.ajax.reload();
          updateActiveFilters();
        }
        return;
      }

      const data = await fetchJSON(url + encodeURIComponent(q));
      suggest.innerHTML = '';

      if (data.length === 0) {
        suggest.innerHTML = `<li class="px-3 py-2 text-gray-400 text-sm">${escapeHtml(<?= json_encode(__("Nessun risultato"), JSON_HEX_TAG) ?>)}</li>`;
      } else {
        data.slice(0, 6).forEach(item => {
          const li = document.createElement('li');
          li.className = 'px-3 py-2 hover:bg-gray-50 cursor-pointer text-sm';
          li.textContent = item.label;
          li.onclick = () => { onSelect(item); suggest.classList.add('hidden'); table.ajax.reload(); updateActiveFilters(); };
          suggest.appendChild(li);
        });
      }
      suggest.classList.remove('hidden');
    }, 250));

    input.addEventListener('blur', () => setTimeout(() => suggest.classList.add('hidden'), 200));
  }

  setupAutocomplete('filter_autore', 'filter_autore_suggest', 'autore_id', window.BASE_PATH + '/api/search/autori?q=', item => {
    document.getElementById('autore_id').value = item.id;
    document.getElementById('filter_autore').value = item.label;
  });
  setupAutocomplete('filter_editore', 'filter_editore_suggest', 'editore_filter', window.BASE_PATH + '/api/search/editori?q=', item => {
    document.getElementById('editore_filter').value = item.id;
    document.getElementById('filter_editore').value = item.label;
  });
  setupAutocomplete('filter_genere', 'filter_genere_suggest', 'genere_id', window.BASE_PATH + '/api/search/generi?q=', item => {
    document.getElementById('genere_id').value = item.id;
    document.getElementById('filter_genere').value = item.label;
    genereUrlFilter = 0;
    sottogenereUrlFilter = 0;
  });
  setupAutocomplete('filter_posizione', 'filter_posizione_suggest', 'posizione_id', window.BASE_PATH + '/api/search/collocazione?q=', item => {
    document.getElementById('posizione_id').value = item.id;
    document.getElementById('filter_posizione').value = item.label;
  });

  // Bulk selection
  function handleRowSelect(e) {
    const id = parseInt(e.target.dataset.id);
    if (e.target.checked) selectedBooks.add(id);
    else selectedBooks.delete(id);
    updateBulkActionsBar();
    syncSelectAll();
  }

  // "Select all" reflects the rows on screen: the selection survives paging,
  // so on a new page the box starts unticked unless every row there is selected.
  function syncSelectAll() {
    const boxes = Array.from(document.querySelectorAll('.row-select'));
    document.getElementById('select-all').checked = boxes.length > 0 && boxes.every(cb => cb.checked);
  }

  document.getElementById('select-all').addEventListener('change', function() {
    document.querySelectorAll('.row-select').forEach(cb => {
      cb.checked = this.checked;
      const id = parseInt(cb.dataset.id);
      if (this.checked) selectedBooks.add(id);
      else selectedBooks.delete(id);
    });
    updateBulkActionsBar();
  });

  function updateBulkActionsBar() {
    const bar = document.getElementById('bulk-actions-bar');
    const count = document.getElementById('selected-count');
    count.textContent = selectedBooks.size;

    if (selectedBooks.size > 0) {
      bar.classList.remove('hidden');
    } else {
      bar.classList.add('hidden');
    }
  }

  document.getElementById('deselect-all').addEventListener('click', function() {
    selectedBooks.clear();
    document.querySelectorAll('.row-select').forEach(cb => cb.checked = false);
    document.getElementById('select-all').checked = false;
    updateBulkActionsBar();
  });

  // Bulk fetch covers
  document.getElementById('bulk-fetch-covers').addEventListener('click', async function() {
    if (selectedBooks.size === 0) return;

    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const ids = Array.from(selectedBooks);

    // Show progress dialog
    if (window.Swal) {
      Swal.fire({
        title: <?= json_encode(__("Scaricamento copertine..."), JSON_HEX_TAG) ?>,
        html: `<div class="text-sm text-gray-600"><span id="cover-progress">0</span> / ${ids.length}</div>`,
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false,
        didOpen: () => { Swal.showLoading(); }
      });
    }

    let fetched = 0;
    let noIsbn = 0;
    let alreadyHasCover = 0;
    let notFound = 0;
    let errors = 0;

    for (const id of ids) {
      try {
        const response = await fetch(`${window.BASE_PATH}/api/libri/${id}/fetch-cover`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }
        });
        const data = await response.json();

        if (data.success) {
          if (data.fetched) {
            fetched++;
          } else {
            // Check reason for skip
            if (data.reason === 'no_isbn' || data.reason === 'invalid_isbn') {
              noIsbn++;
            } else if (data.reason === 'already_has_cover') {
              alreadyHasCover++;
            } else if (data.reason === 'no_cover_found') {
              notFound++;
            } else {
              // Unknown reason - count as error
              errors++;
            }
          }
        } else {
          errors++;
        }
      } catch (err) {
        errors++;
      }

      // Update progress
      const progressEl = document.getElementById('cover-progress');
      if (progressEl) {
        progressEl.textContent = fetched + noIsbn + alreadyHasCover + notFound + errors;
      }
    }

    // Show result
    if (window.Swal) {
      let message = '';
      if (fetched > 0) message += `${<?= json_encode(__("Copertine scaricate:"), JSON_HEX_TAG) ?>} ${fetched}\n`;
      if (alreadyHasCover > 0) message += `${<?= json_encode(__("Già presenti:"), JSON_HEX_TAG) ?>} ${alreadyHasCover}\n`;
      if (noIsbn > 0) message += `${<?= json_encode(__("Impossibile scaricare (senza ISBN/barcode):"), JSON_HEX_TAG) ?>} ${noIsbn}\n`;
      if (notFound > 0) message += `${<?= json_encode(__("Copertina non trovata online:"), JSON_HEX_TAG) ?>} ${notFound}\n`;
      if (errors > 0) message += `${<?= json_encode(__("Errori:"), JSON_HEX_TAG) ?>} ${errors}`;

      Swal.fire({
        icon: fetched > 0 ? 'success' : 'info',
        title: <?= json_encode(__("Completato"), JSON_HEX_TAG) ?>,
        text: message.trim() || <?= json_encode(__("Nessuna copertina da scaricare"), JSON_HEX_TAG) ?>,
        timer: 4000,
        showConfirmButton: false
      });
    }

    selectedBooks.clear();
    table.ajax.reload();
    updateBulkActionsBar();
  });

  // Bulk delete
  document.getElementById('bulk-delete').addEventListener('click', function() {
    if (selectedBooks.size === 0) return;

    if (window.Swal) {
      Swal.fire({
        title: <?= json_encode(__("Eliminare i libri selezionati?"), JSON_HEX_TAG) ?>,
        text: <?= json_encode(__("Stai per eliminare %d libri. Questa azione non può essere annullata."), JSON_HEX_TAG) ?>.replace('%d', selectedBooks.size),
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#6b7280',
        confirmButtonText: <?= json_encode(__("Sì, elimina"), JSON_HEX_TAG) ?>,
        cancelButtonText: <?= json_encode(__("Annulla"), JSON_HEX_TAG) ?>
      }).then(async (result) => {
        if (result.isConfirmed) {
          const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
          const ids = Array.from(selectedBooks);

          try {
            const response = await fetch(window.BASE_PATH + '/api/libri/bulk-delete', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
              body: JSON.stringify({ ids })
            });
            const data = await response.json().catch(() => ({
              success: false,
              error: <?= json_encode(__("Errore nel parsing della risposta"), JSON_HEX_TAG) ?>
            }));

            if (response.ok && data.success) {
              Swal.fire({ icon: 'success', title: <?= json_encode(__("Eliminati"), JSON_HEX_TAG) ?>, text: data.message || `${ids.length} ${<?= json_encode(__("libri eliminati"), JSON_HEX_TAG) ?>}`, timer: 2000, showConfirmButton: false });
              selectedBooks.clear();
              table.ajax.reload();
              updateBulkActionsBar();
            } else {
              Swal.fire({ icon: 'error', title: <?= json_encode(__("Errore"), JSON_HEX_TAG) ?>, text: data.error || data.message });
            }
          } catch (err) {
            console.error(err);
            Swal.fire({ icon: 'error', title: <?= json_encode(__("Errore"), JSON_HEX_TAG) ?>, text: <?= json_encode(__("Errore di connessione"), JSON_HEX_TAG) ?> });
          }
        }
      });
    }
  });

  // Bulk assign collana
  document.getElementById('bulk-assign-collana').addEventListener('click', async function() {
    if (selectedBooks.size === 0) return;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const { value: collanaName } = await Swal.fire({
      title: escapeHtml(__('Assegna collana')),
      html: '<div class="text-left">'
        + '<label class="block text-sm font-medium text-gray-700 mb-1">' + escapeHtml(__('Nome della collana')) + '</label>'
        + '<input id="swal-collana-input" class="swal2-input swal-collana-input" placeholder="' + escapeHtml(__('es. Harry Potter')) + '">'
        + '<div id="swal-collana-results" class="mt-1 max-h-32 overflow-y-auto text-sm"></div>'
        + '</div>',
      showCancelButton: true,
      confirmButtonText: __('Assegna'),
      cancelButtonText: __('Annulla'),
      didOpen: () => {
        const inp = document.getElementById('swal-collana-input');
        const res = document.getElementById('swal-collana-results');
        let deb;
        inp.addEventListener('input', () => {
          clearTimeout(deb);
          deb = setTimeout(async () => {
            const q = inp.value.trim();
            if (q.length < 1) { res.textContent = ''; return; }
            try {
              const r = await fetch((window.BASE_PATH || '') + '/api/collane/search?q=' + encodeURIComponent(q));
              const names = await r.json();
              res.textContent = '';
              for (const n of names) {
                const d = document.createElement('div');
                d.className = 'p-2 hover:bg-gray-100 cursor-pointer rounded text-gray-900';
                d.textContent = n;
                d.addEventListener('click', () => { inp.value = n; res.textContent = ''; });
                res.appendChild(d);
              }
            } catch { res.textContent = ''; }
          }, 200);
        });
      },
      preConfirm: () => {
        const v = document.getElementById('swal-collana-input').value.trim();
        if (!v) { Swal.showValidationMessage(__('Inserisci un nome')); return false; }
        return v;
      }
    });
    if (!collanaName) return;
    try {
      const ids = Array.from(selectedBooks);
      const resp = await fetch((window.BASE_PATH || '') + '/admin/series/bulk-assign', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ book_ids: ids, collana: collanaName.trim() })
      });
      const data = await resp.json().catch(() => ({}));
      if (!resp.ok || data.error) {
        await Swal.fire({ icon: 'error', title: __('Errore'), text: data.message });
      } else {
        await Swal.fire({ icon: 'success', title: __('Collana assegnata'), text: data.message, timer: 2000, showConfirmButton: false });
        window.location.reload();
      }
    } catch (err) {
      await Swal.fire({ icon: 'error', title: __('Errore'), text: err.message });
    }
  });

  // Bulk manual edit of one field (issue #380).
  //
  // Every field is a list except the genre, and the two modes mean different
  // things for the two shapes, so the modal restates what will happen each time
  // the field changes instead of leaving "add" and "replace" to be guessed.
  const bulkEditFields = [
    { key: 'autori', label: __('Autori'), source: 'autori', list: true },
    { key: 'illustratori', label: __('Illustratori'), source: 'autori', list: true },
    { key: 'traduttori', label: __('Traduttori'), source: 'autori', list: true },
    { key: 'curatori', label: __('Curatori'), source: 'autori', list: true },
    { key: 'coloristi', label: __('Coloristi'), source: 'autori', list: true },
    { key: 'editore', label: __('Editore'), source: 'editori', list: true },
    { key: 'genere', label: __('Genere'), source: 'generi', list: false }
  ];

  document.getElementById('bulk-edit-field').addEventListener('click', async function() {
    if (selectedBooks.size === 0) return;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const count = selectedBooks.size;
    // Only the genre travels as an id: its label carries the parent in
    // brackets and would never match a name. Authors and publishers travel as
    // names — that is what find-or-create expects, and sending a number there
    // would create an entity literally called "42".
    let pickedId = null;

    const options = bulkEditFields
      .map(f => '<option value="' + f.key + '">' + escapeHtml(f.label) + '</option>')
      .join('');

    const result = await Swal.fire({
      title: escapeHtml(__('Modifica campo')),
      html: '<div class="text-left">'
        + '<p class="text-sm text-gray-500 mb-3">' + escapeHtml(__('La modifica sarà applicata a %d libri selezionati.', count)) + '</p>'
        + '<label class="block text-sm font-medium text-gray-700 mb-1" for="swal-bulk-field">' + escapeHtml(__('Campo')) + '</label>'
        + '<select id="swal-bulk-field" class="swal2-select swal-bulk-field">' + options + '</select>'
        + '<div class="mt-2 flex items-center gap-4">'
        + '<label class="text-sm text-gray-700"><input type="radio" name="swal-bulk-mode" value="add" checked> ' + escapeHtml(__('Aggiungi')) + '</label>'
        + '<label class="text-sm text-gray-700"><input type="radio" name="swal-bulk-mode" value="replace"> ' + escapeHtml(__('Sostituisci')) + '</label>'
        + '</div>'
        + '<p id="swal-bulk-mode-help" class="text-xs text-gray-500 mt-1"></p>'
        + '<label class="block text-sm font-medium text-gray-700 mb-1 mt-2" for="swal-bulk-value">' + escapeHtml(__('Valore')) + '</label>'
        + '<input id="swal-bulk-value" class="swal2-input swal-collana-input" autocomplete="off">'
        + '<div id="swal-bulk-results" class="mt-1 max-h-32 overflow-y-auto text-sm"></div>'
        + '<p id="swal-bulk-value-help" class="text-xs text-gray-500 mt-1"></p>'
        + '</div>',
      showCancelButton: true,
      confirmButtonText: __('Applica'),
      cancelButtonText: __('Annulla'),
      didOpen: () => {
        const fieldSel = document.getElementById('swal-bulk-field');
        const input = document.getElementById('swal-bulk-value');
        const res = document.getElementById('swal-bulk-results');
        const modeHelp = document.getElementById('swal-bulk-mode-help');
        const valueHelp = document.getElementById('swal-bulk-value-help');

        const currentField = () => bulkEditFields.find(f => f.key === fieldSel.value) || bulkEditFields[0];
        const currentMode = () => document.querySelector('input[name="swal-bulk-mode"]:checked')?.value || 'add';

        const refreshHelp = () => {
          const field = currentField();
          const mode = currentMode();
          if (field.list) {
            modeHelp.textContent = mode === 'add'
              ? __('Aggiungi: il valore si somma a quelli già presenti.')
              : __('Sostituisci: il valore prende il posto di quelli già presenti.');
          } else {
            modeHelp.textContent = mode === 'add'
              ? __('Aggiungi: solo i libri senza genere vengono compilati.')
              : __('Sostituisci: il genere viene riscritto su tutti i libri selezionati.');
          }
          valueHelp.textContent = field.source === 'autori'
            ? __('Più nomi vanno separati da punto e virgola.')
            : (field.source === 'generi' ? __('Scegli un genere esistente dall’elenco.') : '');
        };

        fieldSel.addEventListener('change', () => {
          pickedId = null;
          input.value = '';
          res.textContent = '';
          refreshHelp();
          input.focus();
        });
        document.querySelectorAll('input[name="swal-bulk-mode"]').forEach(r => r.addEventListener('change', refreshHelp));
        refreshHelp();

        let deb;
        input.addEventListener('input', () => {
          // Typing after choosing a suggestion invalidates that choice.
          pickedId = null;
          clearTimeout(deb);
          deb = setTimeout(async () => {
            const field = currentField();
            // With several names typed, only the one being written is searched.
            const q = (field.source === 'autori' ? input.value.split(';').pop() : input.value).trim();
            if (q.length < 1) { res.textContent = ''; return; }
            try {
              const r = await fetch((window.BASE_PATH || '') + '/api/search/' + field.source + '?q=' + encodeURIComponent(q));
              const rows = await r.json();
              res.textContent = '';
              for (const row of (Array.isArray(rows) ? rows.slice(0, 10) : [])) {
                const d = document.createElement('div');
                d.className = 'p-2 hover:bg-gray-100 cursor-pointer rounded text-gray-900';
                d.textContent = row.label || row.nome || '';
                d.addEventListener('click', () => {
                  const name = row.nome || row.label || '';
                  if (field.source === 'autori') {
                    const parts = input.value.split(';');
                    parts[parts.length - 1] = ' ' + name;
                    input.value = parts.join(';').replace(/^\s+/, '');
                  } else if (field.source === 'generi') {
                    input.value = row.label || name;
                    pickedId = row.id || null;
                  } else {
                    input.value = name;
                  }
                  res.textContent = '';
                  input.focus();
                });
                res.appendChild(d);
              }
            } catch { res.textContent = ''; }
          }, 200);
        });
      },
      preConfirm: () => {
        const field = document.getElementById('swal-bulk-field').value;
        const mode = document.querySelector('input[name="swal-bulk-mode"]:checked')?.value || 'add';
        const typed = document.getElementById('swal-bulk-value').value.trim();
        if (!typed) { Swal.showValidationMessage(__('Inserisci un valore')); return false; }
        return { field, mode, value: pickedId ? String(pickedId) : typed };
      }
    });

    if (!result.isConfirmed || !result.value) return;
    const choice = result.value;

    // Replacing across a selection overwrites data that is not coming back;
    // the confirmation names the field and the number of books it will hit.
    if (choice.mode === 'replace') {
      const field = bulkEditFields.find(f => f.key === choice.field);
      const confirm = await Swal.fire({
        icon: 'warning',
        title: __('Confermi la sostituzione?'),
        text: __('Il valore attuale di questo campo sarà sostituito nei libri selezionati.') + ' ' + (field ? field.label : '') + ' · ' + count,
        showCancelButton: true,
        confirmButtonText: __('Sostituisci'),
        cancelButtonText: __('Annulla')
      });
      if (!confirm.isConfirmed) return;
    }

    try {
      const resp = await fetch((window.BASE_PATH || '') + '/api/libri/bulk-edit', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ ids: Array.from(selectedBooks), field: choice.field, mode: choice.mode, value: choice.value })
      });
      const data = await resp.json().catch(() => ({}));
      if (!resp.ok || !data.success) {
        await Swal.fire({ icon: 'error', title: __('Errore'), text: data.error || __('Errore durante la modifica') });
        return;
      }
      await Swal.fire({ icon: 'success', title: __('Modifica applicata'), text: data.message, timer: 2500, showConfirmButton: false });
      window.location.reload();
    } catch (err) {
      await Swal.fire({ icon: 'error', title: __('Errore'), text: err.message });
    }
  });

  // Bulk ISBD catalogue cards (PDF, one card per page)
  document.getElementById('bulk-catalogue-cards')?.addEventListener('click', function() {
    if (selectedBooks.size === 0) return;
    const maxCards = <?= json_encode(\App\Controllers\CatalogueCardController::MAX_BULK, JSON_HEX_TAG) ?>;
    if (selectedBooks.size > maxCards) {
      // The server prints at most maxCards cards: say so instead of silently dropping the rest.
      Swal.fire({
        icon: 'warning',
        title: <?= json_encode(__('Troppi libri selezionati'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        text: <?= json_encode(__('Si possono stampare al massimo %d schede alla volta: selezionane di meno.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>.replace('%d', maxCards)
      });
      return;
    }
    const ids = Array.from(selectedBooks).join(',');
    window.open(`${window.BASE_PATH}/admin/books/catalogue-cards?ids=${encodeURIComponent(ids)}`, '_blank', 'noopener');
  });

  // Bulk export
  document.getElementById('bulk-export').addEventListener('click', function() {
    if (selectedBooks.size === 0) return;
    const ids = Array.from(selectedBooks).join(',');
    window.location.href = `${window.BASE_PATH}/admin/books/export/csv?ids=${ids}`;
  });

  // Bulk MARC export of the selection: MARC 21, MARCXML or UNIMARC
  document.getElementById('bulk-export-marc')?.addEventListener('click', async function() {
    if (selectedBooks.size === 0) return;
    const choice = await Swal.fire({
      title: __('Esporta in MARC'),
      input: 'select',
      inputOptions: { marc21: __('MARC 21 (.mrc)'), marcxml: __('MARCXML'), unimarc: __('UNIMARC (.mrc)') },
      inputValue: 'marc21',
      showCancelButton: true,
      confirmButtonText: __('Esporta'),
      cancelButtonText: __('Annulla')
    });
    if (!choice.isConfirmed || !choice.value) return;
    const ids = Array.from(selectedBooks).join(',');
    window.location.href = `${window.BASE_PATH}/admin/books/export/marc?format=${encodeURIComponent(choice.value)}&ids=${ids}`;
  });

  // View toggle
  function setView(view) {
    currentView = view;
    const tableView = document.getElementById('table-view');
    const gridView = document.getElementById('grid-view');
    const btnTable = document.getElementById('view-table');
    const btnGrid = document.getElementById('view-grid');
    const btnTableMobile = document.getElementById('view-table-mobile');
    const btnGridMobile = document.getElementById('view-grid-mobile');

    if (view === 'table') {
      tableView.classList.remove('hidden');
      gridView.classList.add('hidden');
      btnTable.classList.add('bg-white', 'shadow-sm', 'text-gray-900');
      btnTable.classList.remove('text-gray-500');
      btnGrid.classList.remove('bg-white', 'shadow-sm', 'text-gray-900');
      btnGrid.classList.add('text-gray-500');
      btnTableMobile?.classList.add('bg-white', 'shadow-sm', 'text-gray-900');
      btnTableMobile?.classList.remove('text-gray-500');
      btnGridMobile?.classList.remove('bg-white', 'shadow-sm', 'text-gray-900');
      btnGridMobile?.classList.add('text-gray-500');
      [btnTable, btnTableMobile].forEach((button) => {
        button?.classList.add('is-active');
        button?.setAttribute('aria-pressed', 'true');
      });
      [btnGrid, btnGridMobile].forEach((button) => {
        button?.classList.remove('is-active');
        button?.setAttribute('aria-pressed', 'false');
      });
    } else {
      tableView.classList.add('hidden');
      gridView.classList.remove('hidden');
      btnGrid.classList.add('bg-white', 'shadow-sm', 'text-gray-900');
      btnGrid.classList.remove('text-gray-500');
      btnTable.classList.remove('bg-white', 'shadow-sm', 'text-gray-900');
      btnTable.classList.add('text-gray-500');
      btnGridMobile?.classList.add('bg-white', 'shadow-sm', 'text-gray-900');
      btnGridMobile?.classList.remove('text-gray-500');
      btnTableMobile?.classList.remove('bg-white', 'shadow-sm', 'text-gray-900');
      btnTableMobile?.classList.add('text-gray-500');
      [btnGrid, btnGridMobile].forEach((button) => {
        button?.classList.add('is-active');
        button?.setAttribute('aria-pressed', 'true');
      });
      [btnTable, btnTableMobile].forEach((button) => {
        button?.classList.remove('is-active');
        button?.setAttribute('aria-pressed', 'false');
      });
      renderGrid();
    }
  }

  document.getElementById('view-table').addEventListener('click', () => setView('table'));
  document.getElementById('view-grid').addEventListener('click', () => setView('grid'));
  document.getElementById('view-table-mobile')?.addEventListener('click', () => setView('table'));
  document.getElementById('view-grid-mobile')?.addEventListener('click', () => setView('grid'));

  function renderGrid() {
    const container = document.getElementById('grid-container');
    const start = (gridPage - 1) * gridPageSize;
    const items = gridData.slice(start, start + gridPageSize);

    container.innerHTML = items.map(book => {
      if (!book || book.id == null) return '';
      const rawImg = book.copertina_url || '/uploads/copertine/placeholder.jpg';
      const img = escapeHtml(/^(https?:)?\/\//.test(rawImg) ? rawImg : window.BASE_PATH + rawImg);
      const statusClass = getStatusMeta(book.stato).cls;
      const autori = escapeHtml(book.autori || '');
      const titolo = escapeHtml(book.titolo || <?= json_encode(__("Senza titolo"), JSON_HEX_TAG) ?>);
      const anno = escapeHtml(book.anno_pubblicazione_formatted || '');
      const safeBookId = parseInt(book.id, 10);
      const bookHref = Number.isFinite(safeBookId) ? `${window.BASE_PATH}/admin/books/${safeBookId}` : '#';
      return `
        <div class="group relative bg-white rounded-lg border border-gray-200 overflow-hidden hover:shadow-md transition-shadow h-full flex flex-col">
          <a href="${bookHref}" class="flex flex-col h-full">
            <div class="aspect-[2/3] bg-gray-100 relative shrink-0">
              <img src="${img}" alt="" class="w-full h-full object-cover" data-pk-fallback-src="${BOOKS_COVER_PLACEHOLDER_ATTR}">
              <span class="absolute top-2 right-2 w-3 h-3 rounded-full ${statusClass} ring-2 ring-white"></span>
            </div>
            <div class="p-3 mt-auto">
              <h3 class="font-medium text-sm text-gray-900 line-clamp-2 leading-tight">${titolo}</h3>
              ${wantedBadge(book)}
              <p class="text-xs text-gray-500 mt-1 line-clamp-1">${autori}</p>
              ${anno ? `<p class="text-xs text-gray-400 mt-0.5">${anno}</p>` : ''}
            </div>
          </a>
        </div>
      `;
    }).join('');
  }

  // Keyboard shortcuts
  document.addEventListener('keydown', function(e) {
    // Ignore if typing in input
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA' || e.target.tagName === 'SELECT') {
      if (e.key === 'Escape') {
        e.target.blur();
        document.getElementById('clear-filters').click();
      }
      return;
    }

    if (e.key === '/') {
      e.preventDefault();
      document.getElementById('search_text').focus();
    } else if (e.key === 'Escape') {
      document.getElementById('clear-filters').click();
    } else if ((e.ctrlKey || e.metaKey) && e.key === 'n') {
      e.preventDefault();
      window.location.href = window.BASE_PATH + '/admin/books/create';
    } else if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
      e.preventDefault();
      document.getElementById('select-all').click();
    } else if ((e.ctrlKey || e.metaKey) && e.key === 'g') {
      e.preventDefault();
      setView(currentView === 'table' ? 'grid' : 'table');
    }
  });

  // Delete book (button markup carries data-pk-action="books-delete")
  window.PinakesActions.register('books-delete', (el) => window.deleteBook(parseInt(el.dataset.bookId, 10)));
  window.deleteBook = function(bookId) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    if (window.Swal) {
      Swal.fire({
        title: <?= json_encode(__("Sei sicuro?"), JSON_HEX_TAG) ?>,
        text: <?= json_encode(__("Questa azione non può essere annullata!"), JSON_HEX_TAG) ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#6b7280',
        confirmButtonText: <?= json_encode(__("Sì, elimina"), JSON_HEX_TAG) ?>,
        cancelButtonText: <?= json_encode(__("Annulla"), JSON_HEX_TAG) ?>
      }).then((result) => {
        if (result.isConfirmed) {
          const form = document.createElement('form');
          form.method = 'POST';
          form.action = `${window.BASE_PATH}/admin/books/delete/${bookId}`;
          form.innerHTML = `<input type="hidden" name="csrf_token" value="${csrf}">`;
          document.body.appendChild(form);
          form.submit();
        }
      });
    }
  };

  // Image modal
  window.showImageModal = function(bookData) {
    const rawImg = bookData.copertina_url || '/uploads/copertine/placeholder.jpg';
    const img = escapeHtml(/^(https?:)?\/\//.test(rawImg) ? rawImg : window.BASE_PATH + rawImg);
    const titolo = escapeHtml(bookData.titolo || '');
    const autori = escapeHtml(bookData.autori || '');
    const editore = escapeHtml(bookData.editore_nome || '');
    const bookId = parseInt(bookData.id, 10) || 0;
    if (window.Swal) {
      Swal.fire({
        html: `
          <div class="text-left">
            <img src="${img}" class="w-full max-h-96 object-contain rounded-lg mb-4" data-pk-fallback-src="${BOOKS_COVER_PLACEHOLDER_ATTR}">
            <h3 class="font-semibold text-lg">${titolo}</h3>
            ${autori ? `<p class="text-sm text-gray-600 mt-1">${autori}</p>` : ''}
            ${editore ? `<p class="text-sm text-gray-500">${editore}</p>` : ''}
            <div class="flex gap-2 mt-4">
              <a href="${window.BASE_PATH}/admin/books/${bookId}" class="flex-1 px-4 py-2 bg-gray-800 text-white text-center rounded-lg text-sm hover:bg-gray-700">${escapeHtml(<?= json_encode(__("Dettagli"), JSON_HEX_TAG) ?>)}</a>
              <a href="${window.BASE_PATH}/admin/books/edit/${bookId}" class="flex-1 px-4 py-2 bg-gray-100 text-gray-800 text-center rounded-lg text-sm hover:bg-gray-200">${escapeHtml(<?= json_encode(__("Modifica"), JSON_HEX_TAG) ?>)}</a>
            </div>
          </div>
        `,
        showConfirmButton: false,
        showCloseButton: true,
        width: '400px'
      });
    }
  };
});
</script>

<style<?= csp_nonce_attr() ?>>
.books-list-card {
  padding: 0;
  overflow: visible;
}

.books-view-toggle {
  display: grid;
  grid-template-columns: repeat(2, 44px);
  gap: 2px;
  padding: 3px;
  border: 1px solid #d1d5db;
  border-radius: var(--radius);
  background: #f3f4f6;
}

.books-view-button {
  display: inline-flex;
  min-width: 42px;
  min-height: 36px;
  align-items: center;
  justify-content: center;
  border: 1px solid transparent;
  border-radius: var(--radius);
  color: #6b7280;
  transition: color .18s ease, background-color .18s ease, border-color .18s ease;
}

.books-view-button:hover { color: #111827; }
.books-view-button.is-active {
  border-color: #d1d5db;
  background: #fdfcfd;
  color: #111827;
  box-shadow: 0 1px 2px rgb(17 24 39 / .08);
}

.books-filter-grid {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: .75rem;
}

.books-filter-grid > div:not(.books-filter-search):not(.books-filter-isbn):not(.books-recent-searches) {
  flex: 1 1 calc(50% - .375rem);
  min-width: 0;
}

.books-filter-search,
.books-filter-isbn {
  flex: 1 0 100%;
  min-width: 0;
}

.books-filter-label {
  margin-bottom: .375rem;
  color: #4b5563;
  font-size: .75rem;
  line-height: 1rem;
}

.books-filter-action {
  min-height: 44px;
  gap: .4rem;
  padding: .65rem .85rem;
  white-space: nowrap;
}

.books-filter-grid > #toggle-advanced { flex: 1 0 100%; }
.books-filter-grid > #clear-filters,
.books-recent-searches { flex: 1 1 calc(50% - .375rem); }
.books-recent-searches > button { width: 100%; }

.autocomplete-suggestions {
  position: absolute;
  top: 100%;
  left: 0;
  z-index: 50;
  background-color: white;
  border: 1px solid #e5e7eb;
  border-radius: var(--radius);
  margin-top: 0.25rem;
  width: 100%;
  box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1), 0 4px 6px -2px rgba(0,0,0,0.05);
  max-height: 12rem;
  overflow-y: auto;
}

.line-clamp-1 { display: -webkit-box; -webkit-line-clamp: 1; -webkit-box-orient: vertical; overflow: hidden; }
.line-clamp-2 { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

.fade-in { animation: fadeIn 0.2s ease-out; }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }

@media (prefers-reduced-motion: reduce) {
  .fade-in { animation: none; }
}

/* Bulk actions bar - rispetta la sidebar */
.books-bulk-actions { left: 0; }
@media (min-width: 1024px) {
  .books-bulk-actions { left: 16rem; }
}
@media (min-width: 1280px) {
  .books-bulk-actions { left: 18rem; }
}

.books-bulk-buttons {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: .5rem;
}

.books-bulk-buttons :is(.btn-primary, .btn-secondary, .btn-danger) {
  min-width: 0;
  padding: .65rem .75rem;
}

/* SweetAlert centres and narrows its own input/select; inside these dialogs the
   fields sit under left-aligned labels, so they take the full width instead. */
.swal-collana-input,
.swal-bulk-field { width: 100% !important; margin: 0 !important; }

/* DataTables styling */
table#libri-table { border: 1px solid #e5e7eb; width: 100% !important; }
#libri-table thead th {
  border-bottom: 1px solid #e5e7eb;
  background: #f9fafb;
  color: #4b5563;
  font-size: .75rem;
  font-weight: 600;
  letter-spacing: .025em;
  padding: .75rem;
  text-transform: uppercase;
}
#libri-table tbody td {
  border-bottom: 1px solid #f3f4f6;
  font-size: .875rem;
  padding: .75rem;
}
#libri-table tbody tr:hover { background: #f9fafb; }

/* Info column text wrapping */
#libri-table tbody td.pk-col-info { overflow-wrap: anywhere; white-space: normal !important; }

.dataTables_wrapper .dataTables_length select,
.dt-container .dt-length select { background:#fff; border:1px solid #d1d5db; border-radius:var(--radius); font-size:.875rem; padding:.375rem 2rem .375rem .5rem; }
.dataTables_wrapper .dataTables_info,
.dt-container .dt-info { color:#4b5563; font-size:.875rem; padding:.75rem 0; }
/* Pagination buttons - hide disabled navigation buttons */
.dataTables_wrapper .dataTables_paginate .paginate_button,
.dt-container .dt-paging .dt-paging-button { background:#fff; border:1px solid #d1d5db; border-radius:var(--radius); font-size:.875rem; margin:0 .125rem; min-height:38px; padding:.375rem .625rem; }
.dataTables_wrapper .dataTables_paginate .paginate_button.current,
.dt-container .dt-paging .dt-paging-button.current { background:#111827; border-color:#111827; color:#fdfcfd !important; }
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.first,
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.previous,
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.next,
.dataTables_wrapper .dataTables_paginate .paginate_button.disabled.last { display: none !important; }

@media (min-width: 640px) {
  .books-filter-search { flex: 1 1 18rem; }
  .books-filter-isbn { flex: 0 1 10rem; }
  .books-filter-grid > div:not(.books-filter-search):not(.books-filter-isbn):not(.books-recent-searches) { flex: 1 1 9rem; }
  .books-filter-grid > #toggle-advanced,
  .books-filter-grid > #clear-filters,
  .books-recent-searches { flex: 0 0 auto; }
  .books-recent-searches > button { width: auto; }
  .books-bulk-buttons { grid-template-columns: repeat(3, auto); }
}

.books-scroll-hint { display: none; }

@media (min-width: 640px) and (max-width: 767px) {
  .books-scroll-hint { display: flex; }
}

@media (max-width: 639px) {
  #libri-table { table-layout: fixed; min-width: 0 !important; max-width: 100%; }
  /* Each column is named by its class (cells) and by data-dt-column (the
     <col>, which DataTables numbers by definition order, hidden columns
     included): 2 media, 3 cover, 5 genre, 6 position, 7 year, 8 copies,
     9 series. A position count would shift as soon as the column menu hides
     a column. */
  #libri-table :is(col[data-dt-column="2"], col[data-dt-column="3"], col[data-dt-column="5"], col[data-dt-column="6"], col[data-dt-column="7"], col[data-dt-column="8"], col[data-dt-column="9"]),
  #libri-table :is(th, td):is(.pk-col-media, .pk-col-cover, .pk-col-genre, .pk-col-position, .pk-col-year, .pk-col-copies, .pk-col-series) { display: none; }
  #libri-table col[data-dt-column="0"], #libri-table :is(th, td).pk-col-select { width:2.5rem !important; padding:.55rem .2rem !important; }
  #libri-table col[data-dt-column="1"], #libri-table :is(th, td).pk-col-status { width:2.75rem !important; padding:.55rem .2rem !important; }
  #libri-table col[data-dt-column="4"], #libri-table :is(th, td).pk-col-info { width:auto !important; min-width:0; padding:.55rem .35rem !important; }
  #libri-table col[data-dt-column="10"], #libri-table :is(th, td).pk-col-actions { width:3.25rem !important; padding:.55rem .2rem !important; }
  /* The three row actions keep the size of every admin list (admin-ui.css),
     one under the other: side by side they took a third of the row and stuck
     out of the table. */
  #libri-table td.pk-col-actions > div { flex-direction:column; gap:.3rem; }
  /* With the room the actions gave back, a title and subtitle read in full. */
  #libri-table td.pk-col-info :is(.line-clamp-1, .line-clamp-2) { display:block; -webkit-line-clamp:unset; overflow:visible; overflow-wrap:anywhere; }

  .dataTables_wrapper .dataTables_length,
  .dataTables_wrapper .dataTables_info,
  .dt-container .dt-length,
  .dt-container .dt-info { font-size:.75rem; }
  .dataTables_wrapper .top, .dataTables_wrapper .bottom,
  .dt-container .dt-layout-row { align-items:stretch; display:flex; flex-direction:column; gap:.5rem; }
  .dt-container .dt-layout-cell { width:100%; }
  .dataTables_wrapper .dataTables_paginate,
  .dt-container .dt-paging { display:flex; flex-wrap:wrap; gap:.25rem; text-align:left !important; }
  .books-table-wrap { overflow-x: visible; }
}
</style>
