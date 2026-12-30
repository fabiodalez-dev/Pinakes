<?php
use App\Support\Csrf;

$csrf = Csrf::ensureToken();
?>
<section class="py-8 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
    <!-- Breadcrumb -->


    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-bold text-gray-900"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= sprintf(__("Modifica prestito #%s"), (int)($prestito['id'] ?? 0)) ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>
            <p class="text-xs uppercase tracking-[0.3em] text-gray-500"><?= __("Gestione prestiti") ?></p>

        <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?><a href="<?= htmlspecialchars(url('/admin/loans'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 transition-colors shadow-sm">
            <i class="fas fa-arrow-left"></i><?= __("Torna all'elenco") ?></a><?php
$workspaceHeader['back'] = (string) ob_get_clean();
ob_start();
?>


    <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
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

            <li aria-current="page"><?= __("Modifica prestito") ?></li>
        </ol>
    </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <form method="post" action="<?= htmlspecialchars(url('/admin/loans/update/' . (int)($prestito['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="utente_id" value="<?= (int)($prestito['utente_id'] ?? 0); ?>">
        <?php /* libro_id è display-only: NON inviato — cambiarlo scollegherebbe la copia dal libro (I7). */ ?>

        <div class="grid gap-5 md:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-gray-50 p-5">
                <span class="text-xs uppercase tracking-widest text-gray-500"><?= __("Utente") ?></span>
                <div class="mt-3 flex items-start gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-full bg-gray-900 text-white">
                        <i class="fas fa-user"></i>
                    </div>
                    <div>
                        <p class="text-lg font-semibold text-gray-900 leading-tight">
                            <?= htmlspecialchars((string) ($prestito['utente'] ?? 'Utente sconosciuto'), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                        <p class="text-sm text-gray-600 mt-1"><?= __("ID utente:") ?> #<?= (int)($prestito['utente_id'] ?? 0); ?></p>
                    </div>
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-gray-50 p-5">
                <span class="text-xs uppercase tracking-widest text-gray-500"><?= __("Libro") ?></span>
                <div class="mt-3 flex items-start gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-full bg-gray-900 text-white">
                        <i class="fas fa-book"></i>
                    </div>
                    <div>
                        <p class="text-lg font-semibold leading-tight">
                            <a href="<?= htmlspecialchars(url('/admin/books/edit/' . (int)($prestito['libro_id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>" class="text-blue-600 underline hover:text-blue-800 transition-colors">
                                <?= htmlspecialchars((string) ($prestito['libro'] ?? 'Libro non disponibile'), ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </p>
                        <p class="text-sm text-gray-600 mt-1"><?= __("ID libro:") ?> #<?= (int)($prestito['libro_id'] ?? 0); ?></p>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-8 grid gap-5 lg:grid-cols-2">
            <label class="flex flex-col gap-2">
                <span class="text-sm font-medium text-gray-700"><?= __("Data prestito") ?></span>
                <input
                    type="date"
                    name="data_prestito"
                    value="<?= htmlspecialchars((string) ($prestito['data_prestito'] ?? \App\Support\DateHelper::today()), ENT_QUOTES, 'UTF-8'); ?>"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-gray-900 focus:border-gray-900 focus:outline-none focus:ring-2 focus:ring-gray-900/10"
                >
            </label>

            <label class="flex flex-col gap-2">
                <span class="text-sm font-medium text-gray-700"><?= __("Data scadenza prevista") ?></span>
                <input
                    type="date"
                    name="data_scadenza"
                    value="<?= htmlspecialchars((string) ($prestito['data_scadenza'] ?? date('Y-m-d', strtotime(\App\Support\DateHelper::today() . ' +30 days'))), ENT_QUOTES, 'UTF-8'); ?>"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-gray-900 focus:border-gray-900 focus:outline-none focus:ring-2 focus:ring-gray-900/10"
                >
            </label>
        </div>

        <?php if (!empty($extensionFine['enabled']) && (int) ($extensionFine['cents'] ?? 0) > 0): ?>
        <!-- Overdue loan: moving the due date forward waives the fine accrued so far -->
        <div id="extension-fine" class="mt-8 rounded-lg border border-yellow-300 bg-yellow-50 p-6 shadow-sm" data-fine-cents="<?= (int) $extensionFine['cents'] ?>">
            <h3 class="text-lg font-bold text-gray-900 mb-2 flex items-center gap-2">
                <i class="fas fa-coins text-gray-600"></i><?= __("Multa per ritardo") ?></h3>
            <p class="text-sm text-yellow-900">
                <?= htmlspecialchars(sprintf(
                    __('Il prestito è in ritardo di %1$d giorni, con una multa maturata di %2$s. Spostando in avanti la scadenza, la multa viene registrata e condonata: indica la motivazione.'),
                    (int) $extensionFine['days'],
                    \App\Services\FineParameters::format((int) $extensionFine['cents'])
                ), ENT_QUOTES, 'UTF-8'); ?>
            </p>
            <label class="mt-3 flex flex-col gap-2">
                <span class="text-sm font-bold text-gray-900"><?= __("Motivazione del condono") ?></span>
                <input id="waive_reason" name="waive_reason" type="text" maxlength="255"
                       class="w-full rounded-lg border-2 border-gray-300 bg-white px-4 py-3 text-gray-900 focus:border-gray-900 focus:outline-none">
                <span class="text-xs text-gray-500"><?= __("Obbligatoria solo se sposti in avanti la scadenza.") ?></span>
            </label>
        </div>
        <?php endif; ?>

        <div class="pk-form-actions mt-8 flex flex-wrap gap-3">
            <button type="submit" class="inline-flex items-center gap-2 rounded-lg bg-gray-900 px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-gray-800">
                <i class="fas fa-save"></i><?= __("Salva modifiche") ?></button>

            <?php // Return only for a copy that is physically out (in_corso / in_ritardo):
                  // returnForm() 404s on prenotato/da_ritirare, so gate the link on stato too. ?>
            <?php if ((int)($prestito['attivo'] ?? 0) === 1 && empty($prestito['data_restituzione'])
                     && in_array($prestito['stato'] ?? '', ['in_corso', 'in_ritardo'], true)): ?>
            <a href="<?= htmlspecialchars(url('/admin/loans/returned/' . (int)($prestito['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 rounded-lg bg-green-600 px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-green-700">
                <i class="fas fa-check-circle"></i><?= __("Registra Restituzione") ?></a>
            <?php endif; ?>

                <a href="<?= htmlspecialchars(url('/admin/loans'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-6 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 transition-colors shadow-sm">
                <i class="fas fa-times"></i>
                <?= __("Annulla") ?>
            </a>
        </div>
    </form>
</section>
