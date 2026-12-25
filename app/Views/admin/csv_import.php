<?php
$pageTitle = $title ?? __('Import Libri da CSV');
ob_start();
?>

<!-- Uppy CSS is bundled in vendor.css - no CDN required -->

<div class="min-h-screen bg-gray-50 py-6">
    <div class="max-w-7xl mx-auto px-4 sm:px-6">

        <!-- Breadcrumb -->


        <!-- Header -->
        <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900 flex items-center"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>

                    <?= __("Import Massivo Libri") ?>
                <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>
                    <i class="fas fa-file-csv text-gray-600 mr-3"></i>
                    <?= __("Import Massivo Libri") ?>


        <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?><a href="<?= htmlspecialchars(url('/admin/books'), ENT_QUOTES, 'UTF-8') ?>" class="px-4 py-2 bg-gray-200 text-gray-700 hover:bg-gray-300 rounded-lg transition-colors inline-flex items-center">
                        <i class="fas fa-arrow-left mr-2"></i>
                        <?= __("Torna ai Libri") ?>
                    </a><?php
$workspaceHeader['back'] = (string) ob_get_clean();
ob_start();
?>

                <p class="text-sm text-gray-600"><?= __("Carica un file CSV per importare più libri contemporaneamente") ?></p>
                <div>

                </div>
            <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
ob_start();
?><nav class="pk-workspace-breadcrumb" aria-label="<?= htmlspecialchars(__('Percorso di navigazione'), ENT_QUOTES, 'UTF-8') ?>">
            <ol>
                <li>
                    <a href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Home') ?></a>
                </li>

                <li>
                    <a href="<?= htmlspecialchars(url('/admin/books'), ENT_QUOTES, 'UTF-8') ?>">
                        <?= __("Libri") ?>
                    </a>
                </li>

                <li aria-current="page">
                    <?= __("Import CSV") ?>
                </li>
            </ol>
        </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

        <!-- Alerts -->
        <?php if (isset($_SESSION['success'])): ?>
            <div class="mb-4 p-4 bg-green-50 border border-green-200 rounded-lg flex items-start" role="alert">
                <i class="fas fa-check-circle text-green-600 mt-0.5 mr-3"></i>
                <div class="flex-1">
                    <p class="text-green-800 font-medium"><?= htmlspecialchars($_SESSION['success']) ?></p>
                </div>
                <button data-pk-action="dismiss" class="btn-icon btn-secondary text-green-600 hover:text-green-800" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>

        <?php if (isset($_SESSION['error'])): ?>
            <div class="mb-4 p-4 bg-red-50 border border-red-200 rounded-lg flex items-start" role="alert">
                <i class="fas fa-exclamation-circle text-red-600 mt-0.5 mr-3"></i>
                <div class="flex-1">
                    <p class="text-red-800 font-medium"><?= htmlspecialchars($_SESSION['error']) ?></p>
                </div>
                <button data-pk-action="dismiss" class="btn-icon btn-secondary text-red-600 hover:text-red-800" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <?php unset($_SESSION['error']); ?>
        <?php endif; ?>

        <?php if (isset($_SESSION['import_errors']) && !empty($_SESSION['import_errors'])): ?>
            <div class="mb-4 p-4 bg-yellow-50 border border-yellow-200 rounded-lg" role="alert">
                <div class="flex items-start mb-2">
                    <i class="fas fa-exclamation-triangle text-yellow-600 mt-0.5 mr-3"></i>
                    <h5 class="text-yellow-900 font-semibold"><?= __("Errori durante l'import") ?></h5>
                </div>
                <ul class="ml-8 space-y-1 text-sm text-yellow-800">
                    <?php foreach (array_slice($_SESSION['import_errors'], 0, 10) as $error): ?>
                        <li class="list-disc"><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                    <?php if (count($_SESSION['import_errors']) > 10): ?>
                        <li class="list-none text-yellow-600 italic"><?= __("... e altri %d errori", count($_SESSION['import_errors']) - 10) ?></li>
                    <?php endif; ?>
                </ul>
            </div>
            <?php unset($_SESSION['import_errors']); ?>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

            <!-- Main Upload Section -->
            <div class="lg:col-span-2 space-y-6">

                <!-- Uppy Upload Card -->
                <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                    <h2 class="text-xl font-semibold text-gray-900 mb-4 flex items-center">
                        <i class="fas fa-upload text-gray-600 mr-2"></i>
                        <?= __("Carica File CSV") ?>
                    </h2>

                    <?php $emerotecaAvailable = $emerotecaAvailable ?? false; ?>
                    <p class="mb-4"><?= __('Per gli articoli usa l’importazione Emeroteca. Se il plugin è inattivo, attivalo da Plugins.') ?> <?php if ($emerotecaAvailable): ?><a class="underline" href="<?= htmlspecialchars(url('/admin/periodicals/articles/import'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Importa articoli') ?></a><?php else: ?><a class="underline" href="<?= htmlspecialchars(url('/admin/plugins'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Attiva plugin') ?></a><?php endif; ?></p>
                    <form id="uploadForm" action="<?= htmlspecialchars(url('/admin/books/import/upload'), ENT_QUOTES, 'UTF-8') ?>" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(\App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <!-- Uppy Upload Area -->
                        <div id="uppy-csv-upload" class="mb-4"></div>
                        <div id="uppy-csv-progress" class="mb-4"></div>

                        <!-- File Upload Success Feedback -->
                        <div id="file-success-feedback" class="mb-4 hidden p-3 bg-green-50 border border-green-200 rounded-lg flex items-center">
                            <i class="fas fa-check-circle text-green-600 mr-3"></i>
                            <div class="flex-1">
                                <p class="text-green-800 font-medium"><?= __("File caricato con successo") ?></p>
                                <p class="text-green-700 text-sm" id="file-name-display"></p>
                            </div>
                        </div>

                        <!-- Fallback file input (hidden, used by Uppy) -->
                        <input type="file" name="csv_file" id="csv_file" accept=".csv,text/csv,application/csv" style="display: none;">

                        <!-- Opzione Scraping Automatico -->
                        <div class="mt-6 p-4 bg-gray-50 border border-gray-200 rounded-lg">
                            <label class="flex items-start cursor-pointer">
                                <div class="flex items-center h-5">
                                    <input type="checkbox" name="enable_scraping" id="enable_scraping" value="1" class="w-4 h-4 text-gray-800 bg-gray-100 border-gray-300 rounded focus:ring-gray-500 focus:ring-2">
                                </div>
                                <div class="ml-3 text-sm">
                                    <div class="font-medium text-gray-900">
                                        <i class="fas fa-robot mr-1 text-gray-600"></i>
                                        <?= __("Arricchimento automatico dati") ?>
                                    </div>
                                    <p class="text-gray-600 mt-1">
                                        <?= __("Per ogni libro con ISBN, prova a recuperare automaticamente i dati mancanti (copertina, autori, descrizione) dai servizi online.") ?>
                                        <strong><?= __("Rallenta l'importazione") ?></strong> <?= __("per evitare blocchi (delay di 3 secondi tra ogni richiesta).") ?>
                                    </p>
                                    <p class="text-gray-500 text-xs mt-2">
                                        <i class="fas fa-info-circle mr-1"></i>
                                        <?= __("Limiti: massimo 50 libri con scraping attivo, timeout 5 minuti") ?>
                                    </p>
                                </div>
                            </label>
                        </div>

                        <?php if (!empty($fornitori)): ?>
                        <div class="mt-6 p-4 bg-gray-50 border border-gray-200 rounded-lg">
                            <label for="fornitore_id" class="block text-sm font-medium text-gray-900 mb-2">
                                <i class="fas fa-truck mr-1 text-gray-600"></i>
                                <?= __("Fornitore") ?>
                            </label>
                            <select id="fornitore_id" name="fornitore_id" class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
                                <option value=""><?= __("Nessun fornitore") ?></option>
                                <?php foreach ($fornitori as $supplierId => $supplierName): ?>
                                <option value="<?= (int) $supplierId ?>"><?= htmlspecialchars((string) $supplierName, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="text-gray-600 mt-1 text-sm"><?= __("Assegnato ai libri nuovi creati da questa importazione. I libri già presenti non cambiano fornitore.") ?></p>
                        </div>
                        <?php endif; ?>

                        <!-- Libri già presenti: quali dati aggiornare (#380) -->
                        <div class="mt-6 p-4 bg-gray-50 border border-gray-200 rounded-lg">
                            <div class="text-sm">
                                <div class="font-medium text-gray-900">
                                    <i class="fas fa-clone mr-1 text-gray-600"></i>
                                    <?= __("Libri già presenti: quali dati aggiornare") ?>
                                </div>
                                <p class="text-gray-600 mt-1">
                                    <?= __("Per i libri già in catalogo (riconosciuti per ID, ISBN o EAN), solo i dati selezionati vengono sovrascritti con i valori del CSV. I dati non selezionati restano invariati. I libri nuovi importano sempre tutti i dati.") ?>
                                </p>
                                <p class="text-amber-700 mt-2 text-xs">
                                    <i class="fas fa-exclamation-triangle mr-1"></i>
                                    <?= __("Per conservare un campo, deselezionalo: in una famiglia selezionata, una cella CSV vuota può cancellare il valore esistente.") ?>
                                </p>
                            </div>
                            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <?php foreach ([
                                    'authors' => __("Autori"),
                                    'contributors' => __("Contributori (co-autori, traduttori, illustratori, curatori, coloristi)"),
                                    'publisher' => __("Editore"),
                                    'genre' => __("Genere"),
                                    'keywords' => __("Parole chiave"),
                                    'description' => __("Descrizione"),
                                ] as $familyKey => $familyLabel): ?>
                                <label class="flex items-start cursor-pointer">
                                    <div class="flex items-center h-5">
                                        <input type="checkbox" name="update_<?= htmlspecialchars($familyKey, ENT_QUOTES, 'UTF-8') ?>" id="update_<?= htmlspecialchars($familyKey, ENT_QUOTES, 'UTF-8') ?>" value="1" checked class="w-4 h-4 text-gray-800 bg-gray-100 border-gray-300 rounded focus:ring-gray-500 focus:ring-2">
                                    </div>
                                    <div class="ml-3 text-sm">
                                        <div class="font-medium text-gray-900">
                                            <?= htmlspecialchars($familyLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    </div>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="mt-4 text-sm">
                                <div class="font-medium text-gray-900">
                                    <?= __("Dati bibliografici") ?>
                                </div>
                            </div>
                            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <?php foreach ([
                                    'isbn' => __("ISBN"),
                                    'ean' => __("EAN"),
                                    'titolo' => __("Titolo"),
                                    'sottotitolo' => __("Sottotitolo"),
                                    'anno' => __("Anno"),
                                    'lingua' => __("Lingua"),
                                    'edizione' => __("Edizione"),
                                    'pagine' => __("Pagine"),
                                    'formato' => __("Formato"),
                                    'prezzo' => __("Prezzo"),
                                    'collana' => __("Collana e numero di serie"),
                                    'dewey' => __("Classificazione Dewey"),
                                ] as $familyKey => $familyLabel): ?>
                                <label class="flex items-start cursor-pointer">
                                    <div class="flex items-center h-5">
                                        <input type="checkbox" name="update_<?= htmlspecialchars($familyKey, ENT_QUOTES, 'UTF-8') ?>" id="update_<?= htmlspecialchars($familyKey, ENT_QUOTES, 'UTF-8') ?>" value="1" checked class="w-4 h-4 text-gray-800 bg-gray-100 border-gray-300 rounded focus:ring-gray-500 focus:ring-2">
                                    </div>
                                    <div class="ml-3 text-sm">
                                        <div class="font-medium text-gray-900">
                                            <?= htmlspecialchars($familyLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    </div>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Progress Monitor (hidden initially) -->
                        <div id="import-progress-container" class="mt-6 hidden">
                            <div class="bg-white border border-gray-200 rounded-lg p-4">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-gray-700"><?= __("Importazione in corso...") ?></span>
                                    <span id="progress-percent" class="text-sm font-bold text-gray-900">0%</span>
                                </div>
                                <div class="w-full bg-gray-200 rounded-full h-2.5 mb-2">
                                    <div id="progress-bar" class="bg-gray-800 h-2.5 rounded-full transition-all duration-300" style="width: 0%"></div>
                                </div>
                                <div class="text-xs text-gray-600">
                                    <span id="progress-status"><?= __("Inizializzazione...") ?></span>
                                    <span id="progress-details" class="ml-2"></span>
                                </div>
                            </div>
                        </div>

                        <div class="pk-form-actions mt-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2">
                            <div class="text-sm text-gray-600">
                                <div class="flex items-center">
                                    <i class="fas fa-info-circle mr-1"></i>
                                    <?= __("Formato: CSV con separatore %s • Max 10MB", '<code class="bg-gray-100 px-2 py-0.5 rounded">;</code>') ?>
                                </div>
                                <div class="text-xs text-gray-500 mt-1">
                                    <?= __("Max 10.000 righe • Max 100 copie per libro") ?>
                                </div>
                            </div>
                            <button type="submit" id="submitBtn" class="px-6 py-2 bg-gray-800 text-white hover:bg-gray-700 rounded-lg transition-colors inline-flex items-center disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap" disabled>
                                <i class="fas fa-cloud-upload-alt mr-2"></i>
                                <?= __("Importa") ?>
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Download Example -->
                <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                    <h2 class="text-xl font-semibold text-gray-900 mb-4 flex items-center">
                        <i class="fas fa-download text-gray-600 mr-2"></i>
                        <?= __("File di Esempio") ?>
                    </h2>
                    <p class="text-gray-600 mb-4">
                        <?= __("Scarica il CSV di esempio con 3 libri già compilati per capire il formato corretto e iniziare subito.") ?>
                    </p>
                    <a href="<?= htmlspecialchars(url('/admin/books/import/example'), ENT_QUOTES, 'UTF-8') ?>" class="px-6 py-2 bg-gray-100 text-gray-800 hover:bg-gray-200 rounded-lg transition-colors inline-flex items-center">
                        <i class="fas fa-file-download mr-2"></i>
                        <?= __("Scarica esempio_import_libri.csv") ?>
                    </a>
                </div>

                <!-- Format Details -->
                <div class="bg-white rounded-lg shadow-sm border border-gray-200">
                    <button data-pk-action="toggle" class="w-full px-6 py-4 flex items-center justify-between text-left hover:bg-gray-50 transition-colors">
                        <span class="font-semibold text-gray-900 flex items-center">
                            <i class="fas fa-table text-gray-600 mr-2"></i>
                            <?= __("Formato CSV Dettagliato") ?>
                        </span>
                        <i class="fas fa-chevron-down text-gray-400"></i>
                    </button>
                    <div class="hidden border-t border-gray-200">
                        <div class="p-6 overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 border-b border-gray-200">
                                    <tr>
                                        <th class="px-4 py-2 text-left font-semibold text-gray-700"><?= __("Campo") ?></th>
                                        <th class="px-4 py-2 text-left font-semibold text-gray-700"><?= __("Obbligatorio") ?></th>
                                        <th class="px-4 py-2 text-left font-semibold text-gray-700"><?= __("Descrizione") ?></th>
                                        <th class="px-4 py-2 text-left font-semibold text-gray-700"><?= __("Esempio") ?></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">titolo</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-red-100 text-red-800 text-xs rounded"><?= __("Sì") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("Titolo del libro") ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs"><?= __("Il nome della rosa") ?></td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">autori</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-yellow-100 text-yellow-800 text-xs rounded"><?= __("Consigliato") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("Autori multipli separati da %s o %s", '<code>;</code>', '<code>|</code>') ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs"><?= __("Umberto Eco") ?><br><small><?= __("o multipli: Engels;Marx") ?></small></td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">editore</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-gray-100 text-gray-600 text-xs rounded"><?= __("No") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("Nome dell'editore") ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs"><?= __("Mondadori") ?></td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">isbn13</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-gray-100 text-gray-600 text-xs rounded"><?= __("No") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("ISBN a 13 cifre (univoco)") ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs">9788804562627</td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">isbn_set</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-gray-100 text-gray-600 text-xs rounded"><?= __("No") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("ISBN dell'opera completa") ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs">9788804562627</td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">anno_pubblicazione</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-gray-100 text-gray-600 text-xs rounded"><?= __("No") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("Anno (YYYY)") ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs">1980</td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3"><code class="bg-gray-100 px-2 py-0.5 rounded text-xs">categoria</code></td>
                                        <td class="px-4 py-3"><span class="px-2 py-0.5 bg-gray-100 text-gray-600 text-xs rounded"><?= __("No") ?></span></td>
                                        <td class="px-4 py-3 text-gray-600"><?= __("Nome categoria esistente") ?></td>
                                        <td class="px-4 py-3 text-gray-500 text-xs"><?= __("Narrativa") ?></td>
                                    </tr>
                                    <tr>
                                        <td class="px-4 py-3 text-gray-500 text-xs italic" colspan="4">
                                            <?= __("+ 15 campi aggiuntivi disponibili (vedi CSV di esempio)") ?>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>

            <!-- Sidebar -->
            <div class="space-y-6">

                <!-- Instructions -->
                <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                    <h3 class="text-lg font-semibold text-gray-900 mb-4 flex items-center">
                        <i class="fas fa-info-circle text-gray-600 mr-2"></i>
                        <?= __("Come Funziona") ?>
                    </h3>
                    <ol class="space-y-3 text-sm text-gray-700">
                        <li class="flex items-start">
                            <span class="shrink-0 w-6 h-6 bg-gray-800 text-white rounded-full flex items-center justify-center text-xs mr-3">1</span>
                            <span><?= __("Scarica il file CSV di esempio") ?></span>
                        </li>
                        <li class="flex items-start">
                            <span class="shrink-0 w-6 h-6 bg-gray-800 text-white rounded-full flex items-center justify-center text-xs mr-3">2</span>
                            <span><?= __("Compila con i dati dei tuoi libri") ?></span>
                        </li>
                        <li class="flex items-start">
                            <span class="shrink-0 w-6 h-6 bg-gray-800 text-white rounded-full flex items-center justify-center text-xs mr-3">3</span>
                            <span><?= __("Carica il file usando l'uploader") ?></span>
                        </li>
                        <li class="flex items-start">
                            <span class="shrink-0 w-6 h-6 bg-gray-800 text-white rounded-full flex items-center justify-center text-xs mr-3">4</span>
                            <span><?= __("Il sistema creerà automaticamente libri, autori ed editori") ?></span>
                        </li>
                    </ol>
                </div>

                <!-- Tips -->
                <div class="bg-gray-800 text-white rounded-lg shadow-sm p-6">
                    <h3 class="text-lg font-semibold mb-4 flex items-center">
                        <i class="fas fa-lightbulb mr-2"></i>
                        <?= __("Suggerimenti") ?>
                    </h3>
                    <ul class="space-y-2 text-sm">
                        <li class="flex items-start">
                            <i class="fas fa-check text-gray-400 mr-2 mt-0.5"></i>
                            <span><?= __("Usa il separatore %s", '<code class="bg-gray-700 px-1.5 py-0.5 rounded">;</code>') ?></span>
                        </li>
                        <li class="flex items-start">
                            <i class="fas fa-check text-gray-400 mr-2 mt-0.5"></i>
                            <span><?= __("Campo %s obbligatorio", '<strong>titolo</strong>') ?></span>
                        </li>
                        <li class="flex items-start">
                            <i class="fas fa-check text-gray-400 mr-2 mt-0.5"></i>
                            <span><?= __("Autori multipli separati da %s", '<code class="bg-gray-700 px-1.5 py-0.5 rounded">|</code>') ?></span>
                        </li>
                        <li class="flex items-start">
                            <i class="fas fa-check text-gray-400 mr-2 mt-0.5"></i>
                            <span><?= __("Salva in UTF-8") ?></span>
                        </li>
                        <li class="flex items-start">
                            <i class="fas fa-check text-gray-400 mr-2 mt-0.5"></i>
                            <span><?= __("Autori ed editori vengono creati automaticamente") ?></span>
                        </li>
                        <li class="flex items-start">
                            <i class="fas fa-sync-alt text-gray-400 mr-2 mt-0.5"></i>
                            <span><?= __("I doppioni (per ID, ISBN13 o EAN) vengono aggiornati secondo la selezione «Libri già presenti»; le copie fisiche non vengono mai modificate") ?></span>
                        </li>
                    </ul>
                </div>

                <!-- Stats -->
                <div class="bg-gradient-to-br from-gray-700 to-gray-800 text-white rounded-lg shadow-sm p-6">
                    <h3 class="text-lg font-semibold mb-4 flex items-center">
                        <i class="fas fa-magic mr-2"></i>
                        <?= __("Automatismi") ?>
                    </h3>
                    <div class="space-y-3 text-sm">
                        <div class="flex items-center justify-between">
                            <span><?= __("✓ Crea autori mancanti") ?></span>
                            <i class="fas fa-user-plus text-gray-400"></i>
                        </div>
                        <div class="flex items-center justify-between">
                            <span><?= __("✓ Crea editori mancanti") ?></span>
                            <i class="fas fa-building text-gray-400"></i>
                        </div>
                        <div class="flex items-center justify-between">
                            <span><?= __("✓ Validazione dati") ?></span>
                            <i class="fas fa-shield-alt text-gray-400"></i>
                        </div>
                        <div class="flex items-center justify-between">
                            <span><?= __("✓ Report errori") ?></span>
                            <i class="fas fa-clipboard-list text-gray-400"></i>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<script<?= csp_nonce_attr() ?>>
document.addEventListener('DOMContentLoaded', function() {
    // Same keys as the summary CsvImportController::processChunk() leaves for
    // the page banner, so the popup and the banner agree in every language.
    const T = <?= json_encode([
        'summary' => __("%d libri importati, %d aggiornati"),
        'authors' => __(", %d autori creati"),
        'publishers' => __(", %d editori creati"),
        'scraped' => __(", %d libri arricchiti con scraping"),
        'errors' => __(", %d errori"),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const fmt = (format, ...args) => {
        let next = 0;
        return format.replace(/%%|%(?:([1-9]\d*)\$)?d/g, (placeholder, position) => {
            if (placeholder === '%%') return '%';
            const index = position === undefined ? next++ : Number(position) - 1;
            return String(args[index] ?? '');
        });
    };

    if (typeof Uppy === 'undefined') {
        console.error('Uppy is not loaded! Check vendor.bundle.js');
        // Fallback to regular file input
        document.getElementById('csv_file').style.display = 'block';
        return;
    }

    let uppyCsv; // Declare outside try-catch for access in submit handler

    try {
        uppyCsv = new Uppy({
            restrictions: {
                maxFileSize: 10 * 1024 * 1024, // 10MB
                maxNumberOfFiles: 1,
                allowedFileTypes: ['.csv', 'text/csv', 'application/csv']
            },
            autoProceed: false
        });

        uppyCsv.use(UppyDragDrop, {
            target: '#uppy-csv-upload',
            note: <?= json_encode(__("File CSV (max 10MB)"), JSON_HEX_TAG) ?>,
            locale: {
                strings: {
                    dropHereOr: <?= json_encode(__("Trascina qui il file CSV o %{browse}"), JSON_HEX_TAG) ?>,
                    dropPasteFiles: <?= json_encode(__("Trascina qui il file CSV o %{browse}"), JSON_HEX_TAG) ?>,
                    browse: <?= json_encode(__("seleziona file"), JSON_HEX_TAG) ?>
                }
            }
        });

        uppyCsv.use(UppyProgressBar, {
            target: '#uppy-csv-progress',
            hideAfterFinish: false
        });

        // Handle file added
        uppyCsv.on('file-added', (file) => {
            document.getElementById('submitBtn').disabled = false;

            // Show success feedback
            const feedbackEl = document.getElementById('file-success-feedback');
            const fileNameEl = document.getElementById('file-name-display');
            feedbackEl.classList.remove('hidden');
            fileNameEl.textContent = file.name + ' (' + (file.size / 1024).toFixed(2) + ' KB)';
        });

        // Handle file removed
        uppyCsv.on('file-removed', (file) => {
            if (uppyCsv.getFiles().length === 0) {
                document.getElementById('submitBtn').disabled = true;
                // Hide success feedback
                document.getElementById('file-success-feedback').classList.add('hidden');
            }
        });

        uppyCsv.on('restriction-failed', (file, error) => {
            console.error('Upload restriction failed:', error);
            window.SwalApp.error(
                <?= json_encode(__("Errore Upload"), JSON_HEX_TAG) ?>,
                error.message
            );
        });

    } catch (error) {
        console.error('Error initializing Uppy:', error);
        // Fallback to regular file input
        document.getElementById('csv_file').style.display = 'block';
    }

    // Handle form submission with progress monitoring
    document.getElementById('uploadForm').addEventListener('submit', function(e) {
        e.preventDefault();

        const submitBtn = document.getElementById('submitBtn');
        const progressContainer = document.getElementById('import-progress-container');
        const form = e.target;
        const formData = new FormData(form);

        // Add file from Uppy to FormData (if Uppy is available)
        if (typeof uppyCsv !== 'undefined' && uppyCsv) {
            const uppyFiles = uppyCsv.getFiles();
            if (uppyFiles.length > 0 && uppyFiles[0].data) {
                formData.set('csv_file', uppyFiles[0].data, uppyFiles[0].name);
            }
        }

        // Show progress container
        progressContainer.classList.remove('hidden');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>' + escapeHtml(<?= json_encode(__("Importazione in corso..."), JSON_HEX_TAG) ?>);

        // Use XMLHttpRequest for progress monitoring
        const xhr = new XMLHttpRequest();

        xhr.upload.addEventListener('progress', function(e) {
            if (e.lengthComputable) {
                const uploadPercent = Math.round((e.loaded / e.total) * 20); // Upload is first 20%
                updateProgress(uploadPercent, <?= json_encode(__("Caricamento file..."), JSON_HEX_TAG) ?>, `${Math.round(e.loaded / 1024)} KB / ${Math.round(e.total / 1024)} KB`);
            }
        });

        xhr.addEventListener('load', function() {
            if (xhr.status === 200) {
                try {
                    const response = JSON.parse(xhr.responseText);
                    if (response.success && response.total_rows !== undefined) {
                        // Chunked processing mode
                        updateProgress(20, <?= json_encode(__("File caricato, inizio processing..."), JSON_HEX_TAG) ?>, '');
                        processChunks(response.total_rows, response.chunk_size || 10, response.enable_scraping);
                    } else if (response.redirect) {
                        updateProgress(100, <?= json_encode(__("Completato!"), JSON_HEX_TAG) ?>, '');
                        window.location.href = response.redirect;
                    } else if (response.error) {
                        showError(response.error);
                    }
                } catch (e) {
                    // Non-JSON response, assume redirect via headers
                    window.location.reload();
                }
            } else {
                showError(<?= json_encode(__("Errore durante l'importazione (HTTP"), JSON_HEX_TAG) ?> + ' ' + xhr.status + ')');
            }
        });

        xhr.addEventListener('error', function() {
            showError(<?= json_encode(__("Errore di connessione durante l'importazione"), JSON_HEX_TAG) ?>);
        });

        xhr.open('POST', form.action, true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.send(formData);

    });

    // Defensive fallback for BASE_PATH
    const BASE_PATH = window.BASE_PATH || '';

    // Process CSV in chunks (10 rows at a time)
    function processChunks(totalRows, chunkSize, enableScraping) {
        let currentRow = 0;
        let stats = {
            imported: 0,
            updated: 0,
            scraped: 0,
            authors_created: 0,
            publishers_created: 0,
            errors: 0,
            error_details: []
        };

        function processNextChunk() {
            if (currentRow >= totalRows) {
                // Complete!
                updateProgress(100, <?= json_encode(__("Completato!"), JSON_HEX_TAG) ?>, '');
                setTimeout(() => {
                    let summary = fmt(T.summary, stats.imported, stats.updated);
                    if (stats.authors_created > 0) summary += fmt(T.authors, stats.authors_created);
                    if (stats.publishers_created > 0) summary += fmt(T.publishers, stats.publishers_created);
                    if (stats.scraped > 0) summary += fmt(T.scraped, stats.scraped);
                    if (stats.errors > 0) summary += fmt(T.errors, stats.errors);

                    // Append error details if available
                    const escapeHtml = (value) => String(value)
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#39;');
                    let message = escapeHtml(summary);

                    if (stats.error_details.length > 0) {
                        const maxShow = 10;
                        const shown = stats.error_details.slice(0, maxShow);
                        message += '<br><br><strong>' + escapeHtml(<?= json_encode(__("Errori durante l'import"), JSON_HEX_TAG) ?>) + ':</strong><ul style="text-align:left;margin-top:8px;font-size:0.9em">';
                        shown.forEach(e => { message += `<li>${escapeHtml(e)}</li>`; });
                        if (stats.error_details.length > maxShow) {
                            message += `<li><em>... ${escapeHtml(<?= json_encode(__("e altri"), JSON_HEX_TAG) ?>)} ${stats.error_details.length - maxShow} ${escapeHtml(<?= json_encode(__("errori"), JSON_HEX_TAG) ?>)}</em></li>`;
                        }
                        message += '</ul>';
                    }

                    if (window.Swal) {
                        Swal.fire({
                            icon: stats.errors > 0 ? 'warning' : 'success',
                            title: <?= json_encode(__("Import Completato"), JSON_HEX_TAG) ?>,
                            html: message,
                            confirmButtonText: <?= json_encode(__("OK"), JSON_HEX_TAG) ?>
                        }).then(() => window.location.reload());
                    } else {
                        // Swal absent — go through SwalApp.info which has
                        // its own window.alert fallback internally. Keeps
                        // the bus the single entry point.
                        window.SwalApp.info(
                            <?= json_encode(__("Import Completato"), JSON_HEX_TAG) ?>,
                            message.replace(/<[^>]*>/g, '')
                        ).then(() => window.location.reload());
                    }
                }, 500);
                return;
            }

            // Calculate actual size for this chunk (avoid overshoot on last chunk)
            const remaining = Math.max(0, totalRows - currentRow);
            const size = Math.min(chunkSize, remaining);
            const percent = 20 + Math.round((currentRow / totalRows) * 80);
            updateProgress(percent, `${<?= json_encode(__("Processing righe"), JSON_HEX_TAG) ?>} ${currentRow}-${Math.min(currentRow + size, totalRows)}...`, '');

            fetch(BASE_PATH + '/admin/books/import/chunk', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': document.querySelector('input[name="csrf_token"]').value
                },
                body: JSON.stringify({
                    start: currentRow,
                    size: size
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    // Backend returns cumulative stats, so assign directly (not +=)
                    stats.imported = data.imported || 0;
                    stats.updated = data.updated || 0;
                    stats.scraped = data.scraped || 0;
                    stats.authors_created = data.authors_created || 0;
                    stats.publishers_created = data.publishers_created || 0;
                    // Backend returns cumulative error count + details
                    stats.errors = data.errors || 0;
                    if (data.error_details && data.error_details.length > 0) {
                        stats.error_details = data.error_details;
                    }

                    currentRow += size;
                    processNextChunk();
                } else {
                    showError(data.error || <?= json_encode(__("Errore durante il processing"), JSON_HEX_TAG) ?>);
                }
            })
            .catch(err => {
                console.error('Chunk processing error:', err);
                showError(<?= json_encode(__("Errore di connessione durante il processing"), JSON_HEX_TAG) ?>);
            });
        }

        processNextChunk();
    }

    // Poll for import progress
    let pollInterval;
    function pollProgress() {
        fetch(BASE_PATH + '/admin/books/import/progress')
            .then(res => res.json())
            .then(data => {
                if (data.status === 'processing') {
                    const percent = Math.round((data.current / data.total) * 80) + 20; // 20-100%
                    updateProgress(
                        percent,
                        `${<?= json_encode(__("Importazione libro"), JSON_HEX_TAG) ?>} ${data.current}/${data.total}...`,
                        data.current_book || ''
                    );
                    pollInterval = setTimeout(() => pollProgress(), 500);
                } else if (data.status === 'completed') {
                    clearTimeout(pollInterval);
                    updateProgress(100, <?= json_encode(__("Completato!"), JSON_HEX_TAG) ?>, '');
                }
            })
            .catch(err => {
                console.error('Progress polling error:', err);
                clearTimeout(pollInterval);
            });
    }

    function updateProgress(percent, status, details) {
        document.getElementById('progress-bar').style.width = percent + '%';
        document.getElementById('progress-percent').textContent = percent + '%';
        document.getElementById('progress-status').textContent = status;
        document.getElementById('progress-details').textContent = details;
    }

    function showError(message) {
        const submitBtn = document.getElementById('submitBtn');
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-cloud-upload-alt mr-2"></i>' + escapeHtml(<?= json_encode(__("Importa"), JSON_HEX_TAG) ?>);

        window.SwalApp.error(<?= json_encode(__("Errore"), JSON_HEX_TAG) ?>, message);

        document.getElementById('import-progress-container').classList.add('hidden');
    }
});
</script>

<?php
$content = ob_get_clean();
include __DIR__ . '/../layout.php';
