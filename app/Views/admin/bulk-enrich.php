<?php
use App\Support\Csrf;

/** @var ?array{total_with_isbn: int, missing_cover: int, missing_description: int, pending: int} $stats */
/** @var ?bool $enabled */
/** @var ?string $pageTitle */
$pageTitle = $pageTitle ?? __('Arricchimento Massivo');
$stats = $stats ?? ['total_with_isbn' => 0, 'missing_cover' => 0, 'missing_description' => 0, 'pending' => 0];
$enabled = $enabled ?? false;
?>

<div class="container mx-auto px-4 sm:px-6 lg:px-8 py-8">
    <!-- Header -->
    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= __("Arricchimento Massivo") ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>

                <p class="mt-2 text-sm text-gray-600"><?= __("Completa i dati mancanti dei titoli con ISBN o EAN") ?></p>
            </div>
        </div>
    <?php
$workspaceHeader['context'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <!-- Stats Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-8">
        <!-- Books with ISBN -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-gradient-to-br from-blue-100 to-blue-200 rounded-xl flex items-center justify-center">
                    <i class="fas fa-barcode text-blue-600 text-xl"></i>
                </div>
                <div>
                    <p class="text-sm font-medium text-gray-500"><?= __("Libri con ISBN") ?></p>
                    <p class="text-2xl font-bold text-gray-900"><?= htmlspecialchars((string) $stats['total_with_isbn'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </div>

        <!-- Missing Cover -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-gradient-to-br from-amber-100 to-amber-200 rounded-xl flex items-center justify-center">
                    <i class="fas fa-image text-amber-600 text-xl"></i>
                </div>
                <div>
                    <p class="text-sm font-medium text-gray-500"><?= __("Senza copertina") ?></p>
                    <p data-pending="image" class="text-2xl font-bold text-gray-900"><?= htmlspecialchars((string) $stats['missing_cover'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </div>

        <!-- Missing Description -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-gradient-to-br from-purple-100 to-purple-200 rounded-xl flex items-center justify-center">
                    <i class="fas fa-align-left text-purple-600 text-xl"></i>
                </div>
                <div>
                    <p class="text-sm font-medium text-gray-500"><?= __("Senza descrizione") ?></p>
                    <p data-pending="description" class="text-2xl font-bold text-gray-900"><?= htmlspecialchars((string) $stats['missing_description'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </div>

        <!-- Pending -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-gradient-to-br from-red-100 to-red-200 rounded-xl flex items-center justify-center">
                    <i class="fas fa-clock text-red-600 text-xl"></i>
                </div>
                <div>
                    <p class="text-sm font-medium text-gray-500"><?= __("In attesa") ?></p>
                    <p data-pending="standard" class="text-2xl font-bold text-gray-900"><?= htmlspecialchars((string) $stats['pending'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Controls -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 mb-8">
        <!-- Automatic Enrichment Toggle -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <h2 class="text-lg font-semibold text-gray-900 mb-4"><?= __("Arricchimento Automatico") ?></h2>
            <p class="text-sm text-gray-600 mb-6"><?= __("Abilita l'arricchimento automatico tramite cron. I libri verranno arricchiti in background a intervalli regolari.") ?></p>
            <div class="flex items-center gap-4">
                <button type="button" id="toggle-enrichment"
                    class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-gray-900 focus:ring-offset-2 <?= $enabled ? 'bg-gray-900' : 'bg-gray-200' ?>"
                    role="switch" aria-checked="<?= $enabled ? 'true' : 'false' ?>"
                    aria-label="<?= htmlspecialchars(__('Arricchimento Automatico'), ENT_QUOTES, 'UTF-8') ?>"
                    aria-labelledby="toggle-label">
                    <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out <?= $enabled ? 'translate-x-5' : 'translate-x-0' ?>"></span>
                </button>
                <span id="toggle-label" class="text-sm font-medium <?= $enabled ? 'text-green-700' : 'text-gray-500' ?>">
                    <?= $enabled ? __("Attivo") : __("Disattivo") ?>
                </span>
            </div>
        </div>

        <!-- Manual Enrichment -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
            <h2 class="text-lg font-semibold text-gray-900 mb-4"><?= __("Arricchimento Manuale") ?></h2>
            <p class="text-sm text-gray-600 mb-6"><?= __("Completa solo i campi vuoti di un massimo di 20 titoli per volta.") ?></p>
            <label for="enrich-field" class="block text-sm font-medium mb-2"><?= __('Dati mancanti') ?></label>
            <select id="enrich-field" class="border rounded-lg p-2 mb-4 w-full">
                <?php foreach ([
                    'standard' => __('Copertine e descrizioni'), 'image' => __('Copertina'),
                    'description' => __('Descrizione'), 'pages' => __('Numero pagine'),
                    'publisher' => __('Editore'), 'year' => __('Anno di pubblicazione'),
                    'language' => __('Lingua'), 'keywords' => __('Parole chiave'), 'series' => __('Collana'),
                ] as $key => $label): ?>
                    <option value="<?= $key ?>" data-count="<?= (int) ($counts[$key] ?? 0) ?>" data-label="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?> (<?= (int) ($counts[$key] ?? 0) ?>)</option>
                <?php endforeach; ?>
            </select>
            <label class="block text-sm mb-4">
                <input type="checkbox" id="enrich-all">
                <?= __('Scorri tutto il catalogo in blocchi di 20') ?>
            </label>
            <button type="button" id="btn-enrich-now"
                class="inline-flex items-center px-6 py-3 bg-gray-800 text-white rounded-xl hover:bg-gray-700 transition-all duration-200 shadow-sm hover:shadow-md disabled:opacity-50 disabled:cursor-not-allowed">
                <i class="fas fa-magic mr-2" id="enrich-icon"></i>
                <span id="enrich-text"><?= __("Arricchisci Adesso") ?></span>
            </button>
            <button type="button" hidden id="enrich-pause" class="px-4 py-3"><?= __('Pausa dopo il blocco') ?></button>
            <p id="enrich-progress" role="status" class="text-sm mt-2"></p>
        </div>
    </div>

    <!-- Results Table -->
    <div id="results-section" class="hidden">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200">
            <div class="px-6 py-4 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-900"><?= __("Risultati Ultimo Batch") ?></h2>
                <button type="button" id="enrich-csv" class="text-sm underline"><?= __('Esporta tutti i risultati in CSV') ?></button>
                <p class="text-sm text-gray-500 mt-1" id="results-summary"></p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("ID Libro") ?></th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Stato") ?></th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Campi Aggiornati") ?></th>
                        </tr>
                    </thead>
                    <tbody id="results-tbody" class="bg-white divide-y divide-gray-200">
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script<?= csp_nonce_attr() ?>>
const csrfToken = <?= json_encode(Csrf::ensureToken(), JSON_HEX_TAG) ?>;
// Route URLs built server-side once — no per-fetch string concatenation of
// window.BASE_PATH + hardcoded path. If the route changes or the subfolder
// install prefix shifts, there's a single source of truth (url() helper).
const BULK_ENRICH_URLS = <?= json_encode([
    'toggle' => url('/admin/books/bulk-enrich/toggle'),
    'start'  => url('/admin/books/bulk-enrich/start'),
    'book' => url('/admin/books/'),
], JSON_HEX_TAG) ?>;

// Toggle automatic enrichment
document.getElementById('toggle-enrichment').addEventListener('click', async function () {
    const btn = this;
    const isCurrentlyEnabled = btn.getAttribute('aria-checked') === 'true';
    const newState = !isCurrentlyEnabled;

    try {
        const response = await fetch(BULK_ENRICH_URLS.toggle, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: 'csrf_token=' + encodeURIComponent(csrfToken) + '&enabled=' + (newState ? '1' : '0')
        });

        const data = await response.json();

        if (data.success) {
            const label = document.getElementById('toggle-label');
            const span = btn.querySelector('span');

            btn.setAttribute('aria-checked', newState ? 'true' : 'false');

            if (newState) {
                btn.classList.remove('bg-gray-200');
                btn.classList.add('bg-gray-900');
                span.classList.remove('translate-x-0');
                span.classList.add('translate-x-5');
                label.textContent = <?= json_encode(__("Attivo"), JSON_HEX_TAG) ?>;
                label.classList.remove('text-gray-500');
                label.classList.add('text-green-700');
            } else {
                btn.classList.remove('bg-gray-900');
                btn.classList.add('bg-gray-200');
                span.classList.remove('translate-x-5');
                span.classList.add('translate-x-0');
                label.textContent = <?= json_encode(__("Disattivo"), JSON_HEX_TAG) ?>;
                label.classList.remove('text-green-700');
                label.classList.add('text-gray-500');
            }
        } else {
            window.SwalApp.error(undefined, data.error || <?= json_encode(__("Errore durante il salvataggio"), JSON_HEX_TAG) ?>);
        }
    } catch (err) {
        window.SwalApp.error(undefined, <?= json_encode(__("Errore di rete"), JSON_HEX_TAG) ?>);
    }
});

// Manual enrichment — second alert pair below uses the same SwalApp.error pattern.
const allBooks = document.getElementById('enrich-all');
const field = document.getElementById('enrich-field');
const pause = document.getElementById('enrich-pause');
const statusLine = document.getElementById('enrich-progress');
const runText = document.getElementById('enrich-text');
const normalLabel = runText.textContent;
const checkpoints = <?= json_encode($checkpoints ?? [], JSON_HEX_TAG) ?>;
let paused = false;
let cursor = null;
let scanSize = 0;
let report = [];
function resetPass() {
    cursor = null;
    const done = allBooks.checked ? Number(checkpoints[field.value] || 0) : 0;
    runText.textContent = done ? <?= json_encode(__('Riprendi'), JSON_HEX_TAG) ?> : normalLabel;
    statusLine.textContent = done ? <?= json_encode(__('Elaborati'), JSON_HEX_TAG) ?> + ' ' + done : '';
}
field.addEventListener('change', resetPass);
allBooks.addEventListener('change', resetPass);
pause.addEventListener('click', () => { paused = true; pause.disabled = true; });
document.getElementById('enrich-csv').addEventListener('click', () => {
    const rows = ['book_id,status,fields_updated'];
    for (const row of report) {
        rows.push([Number(row.book_id), row.status, row.fields_updated.join('|')].join(','));
    }
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([rows.join('\r\n')], {type: 'text/csv;charset=utf-8'}));
    a.download = 'pinakes.csv';
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
});

document.getElementById('btn-enrich-now').addEventListener('click', async function () {
    const icon = document.getElementById('enrich-icon');
    if (cursor === null) report = [];
    if (allBooks.checked && cursor === null) cursor = 0;
    if (!report.length) scanSize = Number(field.selectedOptions[0].dataset.count) + Number(checkpoints[field.value] || 0);
    this.disabled = field.disabled = allBooks.disabled = true;
    pause.hidden = !allBooks.checked;
    pause.disabled = paused = false;
    icon.classList.remove('fa-magic');
    icon.classList.add('fa-spinner', 'fa-spin');
    runText.textContent = <?= json_encode(__("Elaborazione in corso..."), JSON_HEX_TAG) ?>;
    try {
        do {
            const body = new URLSearchParams({csrf_token: csrfToken, field: field.value});
            if (cursor !== null) body.set('after', String(cursor));
            const response = await fetch(BULK_ENRICH_URLS.start, {
                method: 'POST', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body
            });
            if (response.status === 429 && allBooks.checked) {
                // A fast pass can reach the request limit: wait and go on.
                const until = Date.now() + 1000 * Math.min(120, Number(response.headers.get('Retry-After')) || 60);
                while (!paused && Date.now() < until) await new Promise(done => setTimeout(done, 500));
                continue;
            }
            const data = await response.json();
            if (response.status === 409 && data.error) {
                window.SwalApp.info(undefined, data.error);
                break;
            }
            if (!data.success || !data.results) {
                window.SwalApp.error(undefined, data.error || <?= json_encode(__("Errore durante l'arricchimento"), JSON_HEX_TAG) ?>);
                break;
            }
            const batch = data.results;
            if (batch.details.length || !report.length) showResults(batch);
            report.push(...batch.details);
            for (const option of field.options) {
                option.dataset.count = batch.pending[option.value];
                option.textContent = option.dataset.label + ' (' + option.dataset.count + ')';
            }
            for (const key of ['image', 'description', 'standard']) {
                document.querySelector('[data-pending="' + key + '"]').textContent = batch.pending[key];
            }
            statusLine.textContent = <?= json_encode(__('Elaborati'), JSON_HEX_TAG) ?> + ' ' + report.length + (allBooks.checked ? ' / ' + scanSize : '');
            if (allBooks.checked) checkpoints[field.value] = report.length;
            if (!allBooks.checked || !(batch.more ?? (batch.processed === 20 && report.length < scanSize && batch.pending[field.value]))) {
                if (allBooks.checked) {
                    checkpoints[field.value] = 0;
                    statusLine.textContent = <?= json_encode(__('Elaborati'), JSON_HEX_TAG) ?> + ' ' + report.length + ' / ' + report.length;
                }
                cursor = null;
                break;
            }
            cursor = batch.details[batch.details.length - 1].book_id;
        } while (!paused);
    } catch (error) {
        window.SwalApp.error(undefined, <?= json_encode(__("Errore di rete"), JSON_HEX_TAG) ?>);
    } finally {
        this.disabled = field.disabled = allBooks.disabled = false;
        pause.hidden = true;
        icon.classList.remove('fa-spinner', 'fa-spin');
        icon.classList.add('fa-magic');
        runText.textContent = cursor === null ? normalLabel : <?= json_encode(__('Riprendi'), JSON_HEX_TAG) ?>;
    }
});

function showResults(results) {
    const section = document.getElementById('results-section');
    const summary = document.getElementById('results-summary');
    const tbody = document.getElementById('results-tbody');

    summary.textContent = <?= json_encode(__("Elaborati"), JSON_HEX_TAG) ?> + ': ' + results.processed +
        ' | ' + <?= json_encode(__("Arricchiti"), JSON_HEX_TAG) ?> + ': ' + results.enriched +
        ' | ' + <?= json_encode(__("Non trovati"), JSON_HEX_TAG) ?> + ': ' + results.not_found +
        ' | ' + <?= json_encode(__("Errori"), JSON_HEX_TAG) ?> + ': ' + results.errors;

    // Clear existing rows safely
    while (tbody.firstChild) {
        tbody.removeChild(tbody.firstChild);
    }

    if (results.details && results.details.length > 0) {
        for (const item of results.details) {
            const tr = document.createElement('tr');

            const tdId = document.createElement('td');
            tdId.className = 'px-6 py-4 whitespace-nowrap text-sm text-gray-900';
            const link = document.createElement('a');
            link.textContent = String(item.book_id);
            link.href = BULK_ENRICH_URLS.book.replace(/\/$/, '') + '/' + Number(item.book_id);
            link.className = 'underline';
            tdId.appendChild(link);

            const tdStatus = document.createElement('td');
            tdStatus.className = 'px-6 py-4 whitespace-nowrap text-sm';
            const badge = document.createElement('span');
            badge.className = 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium';
            if (item.status === 'enriched') {
                badge.classList.add('bg-green-100', 'text-green-800');
                badge.textContent = <?= json_encode(__("Arricchito"), JSON_HEX_TAG) ?>;
            } else if (item.status === 'not_found') {
                badge.classList.add('bg-yellow-100', 'text-yellow-800');
                badge.textContent = <?= json_encode(__("Non trovato"), JSON_HEX_TAG) ?>;
            } else if (item.status === 'skipped') {
                badge.classList.add('bg-gray-100', 'text-gray-800');
                badge.textContent = <?= json_encode(__("Saltato"), JSON_HEX_TAG) ?>;
            } else {
                badge.classList.add('bg-red-100', 'text-red-800');
                badge.textContent = <?= json_encode(__("Errore"), JSON_HEX_TAG) ?>;
            }
            tdStatus.appendChild(badge);

            const tdFields = document.createElement('td');
            tdFields.className = 'px-6 py-4 whitespace-nowrap text-sm text-gray-500';
            tdFields.textContent = item.fields_updated && item.fields_updated.length > 0
                ? item.fields_updated.join(', ')
                : '-';

            tr.appendChild(tdId);
            tr.appendChild(tdStatus);
            tr.appendChild(tdFields);
            tbody.appendChild(tr);
        }
    } else {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 3;
        td.className = 'px-6 py-8 text-center text-sm text-gray-500';
        td.textContent = <?= json_encode(__("Nessun libro da arricchire"), JSON_HEX_TAG) ?>;
        tr.appendChild(td);
        tbody.appendChild(tr);
    }

    section.classList.remove('hidden');
}
</script>
