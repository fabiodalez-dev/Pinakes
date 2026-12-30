<?php
/**
 * Authorities — show (detail) view.
 *
 * @var array<string, mixed> $row
 * @var list<array<string, mixed>> $links             archival_units linked to this authority
 * @var list<array<string, mixed>> $linked_autori     autori rows linked via autori_authority_link
 * @var list<array<string, mixed>> $available_autori  all autori (capped @100) for the attach <select>
 */
declare(strict_types=1);

$e = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$v = static fn(string $k): string => $e((string) ($row[$k] ?? ''));

$typeBadge = [
    'person'    => 'bg-blue-100 text-blue-800',
    'corporate' => 'bg-amber-100 text-amber-800',
    'family'    => 'bg-pink-100 text-pink-800',
];
$typeLabel = [
    'person'    => __('Persona (biografica)'),
    'corporate' => __('Ente'),
    'family'    => __('Famiglia'),
];
$levelBadge = [
    'fonds'  => 'bg-blue-100 text-blue-800',
    'series' => 'bg-blue-100 text-blue-800',
    'file'   => 'bg-green-100 text-green-800',
    'item'   => 'bg-gray-100 text-gray-800',
];
$badgeClass = $typeBadge[(string) $row['type']] ?? 'bg-gray-100 text-gray-800';
$typeText   = $typeLabel[(string) $row['type']] ?? (string) ($row['type'] ?? '');
$id = (int) $row['id'];
?>
<link rel="stylesheet" href="<?= htmlspecialchars(url('/plugins/archives/assets/css/archives-admin.css?v=1.5.0'), ENT_QUOTES, 'UTF-8') ?>">
<div class="archive-admin-page p-6 max-w-4xl mx-auto">
    <div class="flex items-center gap-3 mb-2">
        <button type="button"
                data-fallback-url="<?= $e(url('/admin/archives/authorities')) ?>"
                data-pk-action="archives-authority-back"
                class="btn-secondary text-xs px-3 py-1.5">
            &larr; <?= __("Indietro") ?>
        </button>
        <nav class="text-sm text-gray-500">
            <a href="<?= $e(url('/admin/archives')) ?>" class="hover:underline"><?= __("Archivi") ?></a>
            &nbsp;&raquo;&nbsp;
            <a href="<?= $e(url('/admin/archives/authorities')) ?>" class="hover:underline"><?= __("Authority records") ?></a>
            &nbsp;&raquo;&nbsp;
            <?= $v('authorised_form') ?>
        </nav>
    </div>

    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-bold text-gray-900"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= $v('authorised_form') ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>
            <div class="flex items-center gap-3 mb-1">
                <span class="inline-block px-2 py-0.5 text-xs font-semibold rounded <?= $badgeClass ?>">
                    <?= $e($typeText) ?>
                </span>
            </div>

            <?php if (!empty($row['dates_of_existence'])): ?>
                <p class="text-sm text-gray-600 mt-1 italic"><?= $v('dates_of_existence') ?></p>
            <?php endif; ?>
        <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?>

        <div class="flex items-center gap-2">
            <a href="<?= $e(url('/admin/archives/authorities/' . $id . '/edit')) ?>"
               class="btn-secondary">
                <?= __("Modifica") ?>
            </a>
            <?php $archivesDeleteAuthId = 'archivesDeleteAuth_' . $id; ?>
            <form id="<?= $e($archivesDeleteAuthId) ?>"
                  method="POST" action="<?= $e(url('/admin/archives/authorities/' . $id . '/delete')) ?>"
                  class="inline">
                <input type="hidden" name="csrf_token" value="<?= $e(\App\Support\Csrf::ensureToken()) ?>">
                <button type="button"
                        class="btn-danger"
                        data-pk-action="archives-confirm" data-archives-form="<?= $e($archivesDeleteAuthId) ?>" data-archives-message="<?= $e(__("Eliminare questo authority record? L'operazione è reversibile (soft-delete).")) ?>" data-archives-label="<?= $e(__("Elimina")) ?>">
                    <?= __("Elimina") ?>
                </button>
            </form>
        </div>
    <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
require dirname(__DIR__, 5) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <div class="bg-white shadow rounded-lg overflow-hidden mb-6">
        <dl class="divide-y divide-gray-200">
            <?php if (!empty($row['history'])): ?>
                <div class="px-6 py-3 grid grid-cols-3 gap-4">
                    <dt class="text-sm font-medium text-gray-500"><?= __("Storia") ?></dt>
                    <dd class="col-span-2 text-sm text-gray-900 whitespace-pre-wrap"><?= $v('history') ?></dd>
                </div>
            <?php endif; ?>
            <?php if (!empty($row['functions'])): ?>
                <div class="px-6 py-3 grid grid-cols-3 gap-4">
                    <dt class="text-sm font-medium text-gray-500"><?= __("Funzioni") ?></dt>
                    <dd class="col-span-2 text-sm text-gray-900 whitespace-pre-wrap"><?= $v('functions') ?></dd>
                </div>
            <?php endif; ?>
            <div class="px-6 py-3 grid grid-cols-3 gap-4">
                <dt class="text-sm font-medium text-gray-500"><?= __("Creato") ?></dt>
                <dd class="col-span-2 text-xs text-gray-600 font-mono"><?= $v('created_at') ?></dd>
            </div>
        </dl>
    </div>

    <div class="bg-white shadow rounded-lg overflow-hidden">
        <div class="px-6 py-3 bg-gray-50 border-b">
            <h2 class="text-sm font-semibold text-gray-700"><?= __("Archivi collegati") ?></h2>
        </div>
        <?php if (empty($links)): ?>
            <p class="px-6 py-4 text-sm text-gray-500 italic">
                <?= __("Questo authority record non è ancora collegato a nessun archivio.") ?>
            </p>
        <?php else: ?>
            <ul class="divide-y divide-gray-200">
                <?php foreach ($links as $link): ?>
                    <?php
                    $linkLevel = (string) ($link['level'] ?? '');
                    $linkBadge = $levelBadge[$linkLevel] ?? 'bg-gray-100 text-gray-800';
                    $linkId = (int) ($link['id'] ?? 0);
                    ?>
                    <li class="px-6 py-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 min-w-0">
                            <span class="inline-block px-2 py-0.5 text-xs font-semibold rounded <?= $linkBadge ?>"><?= $e($linkLevel) ?></span>
                            <a href="<?= $e(url('/admin/archives/' . $linkId)) ?>" class="min-w-0 break-words text-blue-600 hover:underline">
                                <?= $e((string) ($link['constructed_title'] ?? '')) ?>
                            </a>
                            <span class="break-all text-xs text-gray-400 font-mono">(<?= $e((string) ($link['reference_code'] ?? '')) ?>)</span>
                        </div>
                        <span class="text-xs text-gray-500"><?= __("ruolo:") ?> <?= $e((string) $link['role']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <!-- Phase 2b — linked `autori` rows (library-side authors) -->
    <div class="bg-white shadow rounded-lg overflow-hidden mt-6">
        <div class="px-6 py-3 bg-gray-50 border-b flex items-center justify-between">
            <h2 class="text-sm font-semibold text-gray-700"><?= __("Autori di libreria collegati") ?></h2>
            <a href="<?= $e(url('/admin/authors')) ?>" class="text-xs text-blue-600 hover:underline">
                <?= __("Vai ad Autori") ?>
            </a>
        </div>

        <?php if (empty($linked_autori)): ?>
            <p class="px-6 py-4 text-sm text-gray-500 italic">
                <?= __("Nessun autore di libreria collegato. Associa un autore qui sotto per unificare libri e archivi nella ricerca.") ?>
            </p>
        <?php else: ?>
            <ul class="divide-y divide-gray-200">
                <?php foreach ($linked_autori as $a): ?>
                    <?php $aid = (int) ($a['id'] ?? 0); ?>
                    <li class="px-6 py-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 min-w-0">
                            <a href="<?= $e(url('/admin/authors/' . $aid)) ?>" class="min-w-0 break-words text-blue-600 hover:underline">
                                <?= $e((string) ($a['nome'] ?? '')) ?>
                            </a>
                            <?php if (!empty($a['data_nascita']) || !empty($a['data_morte'])): ?>
                                <span class="text-xs text-gray-400 italic">
                                    (<?= $e((string) ($a['data_nascita'] ?? '')) ?>–<?= $e((string) ($a['data_morte'] ?? '')) ?>)
                                </span>
                            <?php endif; ?>
                            <span class="text-xs text-gray-500">
                                <?= (int) ($a['book_count'] ?? 0) ?> <?= __n('libro', 'libri', (int) ($a['book_count'] ?? 0)) ?>
                            </span>
                        </div>
                        <?php $unlinkAutoreId = 'archivesUnlinkAutore_' . $id . '_' . $aid; ?>
                        <form id="<?= $e($unlinkAutoreId) ?>" method="POST"
                              action="<?= $e(url('/admin/archives/authorities/' . $id . '/autori/' . $aid . '/unlink')) ?>"
                              class="inline">
                            <input type="hidden" name="csrf_token" value="<?= $e(\App\Support\Csrf::ensureToken()) ?>">
                            <button type="button" class="text-xs text-red-600 hover:underline"
                                    data-pk-action="archives-confirm" data-archives-form="<?= $e($unlinkAutoreId) ?>" data-archives-message="<?= $e(__('Rimuovere questo collegamento?')) ?>" data-archives-label="<?= $e(__('scollega')) ?>"><?= __("scollega") ?></button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if (!empty($available_autori)): ?>
            <form method="POST" action="<?= $e(url('/admin/archives/authorities/' . $id . '/autori/link')) ?>"
                  class="px-6 py-4 border-t bg-gray-50 flex items-center gap-2">
                <input type="hidden" name="csrf_token" value="<?= $e(\App\Support\Csrf::ensureToken()) ?>">
                <select name="autori_id" required
                        class="flex-1 rounded-md border-gray-300 shadow-sm text-sm focus:border-blue-500 focus:ring-blue-500">
                    <option value="">— <?= __("Seleziona un autore di libreria") ?> —</option>
                    <?php foreach ($available_autori as $a): ?>
                        <option value="<?= (int) $a['id'] ?>"><?= $e((string) $a['nome']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit"
                        class="btn-primary">
                    <?= __("Collega") ?>
                </button>
            </form>
            <p class="px-6 pb-3 text-xs text-gray-500 italic">
                <?= __("Mostrati primi 100 autori. Usa la ricerca type-ahead per liste più lunghe.") ?>
            </p>
        <?php endif; ?>
    </div>
</div>

<?php /* SweetAlert2 confirm helper (idempotent guard). See views/show.php for
          details — defined twice because each Slim response is a fresh page. */ ?>
<script<?= csp_nonce_attr() ?>>
if (typeof window.archivesSwalConfirm !== 'function') {
    window.archivesSwalConfirm = function (formId, message, confirmLabel) {
        var form = document.getElementById(formId);
        if (!form) return;
        if (typeof Swal === 'undefined' || !Swal.fire) {
            if (window.confirm(message)) form.submit();
            return;
        }
        Swal.fire({
            title: message,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: confirmLabel || <?= json_encode(__('Conferma'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            cancelButtonText: <?= json_encode(__('Annulla'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            focusCancel: true,
            reverseButtons: true
        }).then(function (r) {
            if (r && r.isConfirmed) form.submit();
        });
    };
}
// Buttons carry data-pk-action="archives-confirm" with the form id, the
// message and the button label in data-archives-* (no inline handlers: the
// CSP sends script-src-attr 'none').
// "Indietro": back in history when we came from this site, else the list URL
// the index page remembered, else the static fallback.
if (window.PinakesActions && !window.PinakesActions.has('archives-authority-back')) {
    window.PinakesActions.register('archives-authority-back', function (el) {
        if (document.referrer && document.referrer.indexOf(window.location.origin) === 0) {
            history.back();
            return;
        }
        var stored = null;
        try { stored = sessionStorage.getItem('archives_authorities_return_url'); } catch (e) { /* storage disabled */ }
        window.location.href = stored || el.getAttribute('data-fallback-url');
    });
}
if (window.PinakesActions && !window.PinakesActions.has('archives-confirm')) {
    window.PinakesActions.register('archives-confirm', function (el) {
        window.archivesSwalConfirm(el.dataset.archivesForm, el.dataset.archivesMessage, el.dataset.archivesLabel);
    });
}
</script>
