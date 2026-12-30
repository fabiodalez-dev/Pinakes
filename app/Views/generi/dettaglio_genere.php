<?php
/** @var array $genere */
/** @var array $children */
/** @var array $allGeneri */
use App\Support\Csrf;
use App\Support\HtmlHelper;
$csrf = Csrf::ensureToken();
$genereId = (int)($genere['id'] ?? 0);
$genereName = $genere['nome'] ?? 'Genere';
?>
<div class="min-h-screen bg-gray-50 py-6">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
    <!-- Breadcrumb -->

    <div class="mb-6">
        <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900 mb-2 break-words"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>
              <span id="genre-name-display"><?= HtmlHelper::e($genereName) ?></span>
            <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

            <p class="text-gray-600">
              <?php if (!empty($genere['parent_nome'])): ?>
                <?= __("Sottogenere di") ?> <strong><?= HtmlHelper::e($genere['parent_nome']) ?></strong>
              <?php else: ?>
                <?= __("Genere principale") ?>
              <?php endif; ?>
            </p>
          <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?>

          <div class="flex items-center gap-2 sm:flex-none">
            <button id="btn-edit-genre" class="btn-secondary text-sm" title="<?= htmlspecialchars(__('Modifica'), ENT_QUOTES, 'UTF-8') ?>">
              <i class="fas fa-edit mr-1"></i><?= __("Modifica") ?>
            </button>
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
          <a href="<?= htmlspecialchars(url('/admin/genres'), ENT_QUOTES, 'UTF-8') ?>">
            <?= __("Generi") ?>
          </a>
        </li>

        <li aria-current="page"><?= __("Dettagli") ?></li>
      </ol>
    </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>
        <!-- Inline edit form (hidden by default) -->
        <form id="edit-genre-form" method="post" action="<?= htmlspecialchars(url("/admin/genres/{$genereId}/edit"), ENT_QUOTES, 'UTF-8') ?>" class="card mt-4 hidden">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
          <div class="space-y-3">
            <div>
              <label for="edit_nome" class="form-label"><?= __("Nome genere") ?></label>
              <input id="edit_nome" name="nome" type="text" class="form-input" value="<?= htmlspecialchars($genereName, ENT_QUOTES, 'UTF-8') ?>" required aria-required="true">
            </div>
            <div>
              <label for="edit_parent_id" class="form-label"><?= __("Genere superiore") ?></label>
              <select id="edit_parent_id" name="parent_id" class="form-input">
                <option value=""><?= __("— Nessuno (genere principale) —") ?></option>
                <?php foreach ($allGeneri as $g): ?>
                  <?php if ((int)$g['id'] === $genereId) continue; ?>
                  <?php $label = $g['nome'] . (!empty($g['parent_nome']) ? " ({$g['parent_nome']})" : ''); ?>
                  <option value="<?= (int)$g['id'] ?>"<?= ((int)($genere['parent_id'] ?? 0) === (int)$g['id']) ? ' selected' : '' ?>><?= HtmlHelper::e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="pk-form-actions flex items-center gap-3">
              <button type="submit" class="btn-primary text-sm">
                <i class="fas fa-check mr-1"></i><?= __("Salva") ?>
              </button>
              <button type="button" id="btn-cancel-edit" class="btn-secondary text-sm">
                <i class="fas fa-times mr-1"></i><?= __("Annulla") ?>
              </button>
            </div>
          </div>
        </form>
    </div>

    <div class="grid grid-cols-1 gap-6">
      <!-- Children list -->
      <div class="card">
        <div class="card-header">
          <h2 class="form-section-title flex items-center gap-2">
            <i class="fas fa-sitemap text-gray-500"></i>
            <?= __("Sottogeneri") ?>
          </h2>
        </div>
        <div>
          <?php if (empty($children)): ?>
            <div class="text-center py-10 text-gray-500">
              <?= __("Nessun sottogenere.") ?>
            </div>
          <?php else: ?>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
              <?php foreach ($children as $c): ?>
                <a href="<?= htmlspecialchars(url('/admin/genres/' . (int)$c['id']), ENT_QUOTES, 'UTF-8') ?>" class="flex min-w-0 items-center justify-between rounded-lg border border-gray-200 p-3 hover:bg-gray-50">
                  <span class="text-sm font-medium text-gray-900 break-words"><?= HtmlHelper::e($c['nome']) ?></span>
                  <i class="fas fa-chevron-right text-gray-400"></i>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Quick add child -->
      <div class="card">
        <div class="card-header">
          <h2 class="form-section-title flex items-center gap-2">
            <i class="fas fa-plus text-gray-500"></i>
            <?= __("Aggiungi Sottogenere") ?>
          </h2>
        </div>
        <form method="post" action="<?= htmlspecialchars(url('/admin/genres/create'), ENT_QUOTES, 'UTF-8') ?>" class="space-y-4">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="parent_id" value="<?= $genereId ?>">
          <div>
            <label for="nome_sottogenere" class="form-label"><?= __("Nome sottogenere") ?></label>
            <input id="nome_sottogenere" name="nome" class="form-input" placeholder="<?= htmlspecialchars(__('es. Urban fantasy'), ENT_QUOTES, 'UTF-8') ?>" required aria-required="true">
          </div>
          <div class="pk-form-actions flex justify-end">
            <button type="submit" class="btn-primary"><i class="fas fa-save mr-2"></i><?= __("Salva") ?></button>
          </div>
        </form>
      </div>

      <!-- Merge genre -->
      <div class="card">
        <div>
          <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2 mb-3">
            <i class="fas fa-compress-arrows-alt"></i>
            <?= __("Unisci con altro genere") ?>
          </h2>
          <p class="text-sm text-gray-600 mb-4"><?= __("Sposta tutti i libri e sottogeneri di questo genere nel genere selezionato, poi elimina questo genere.") ?></p>
          <form id="merge-genre-form" method="post" action="<?= htmlspecialchars(url("/admin/genres/{$genereId}/merge"), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
              <div class="flex-1">
                <label for="merge_target_id" class="form-label"><?= __("Genere di destinazione") ?></label>
                <select id="merge_target_id" name="target_id" class="form-input" required>
                  <option value=""><?= __("— Seleziona —") ?></option>
                  <?php
                  // Build tree map: id → node with children array
                  $nodeMap = [];
                  $roots = [];
                  foreach ($allGeneri as $g) {
                      if ((int)$g['id'] === $genereId) continue;
                      $nodeMap[(int)$g['id']] = $g;
                      $nodeMap[(int)$g['id']]['_children'] = [];
                  }
                  foreach ($nodeMap as $nid => &$node) {
                      $pid = $node['parent_id'] !== null ? (int)$node['parent_id'] : null;
                      // Treat children of current genre (or orphans) as roots
                      if ($pid === null || $pid === $genereId || !isset($nodeMap[$pid])) {
                          $roots[] = $nid;
                      } else {
                          $nodeMap[$pid]['_children'][] = $nid;
                      }
                  }
                  unset($node);

                  // Flatten tree into indented option list
                  $flatOptions = [];
                  $stack = [];
                  foreach (array_reverse($roots) as $rid) {
                      $stack[] = [$rid, 0];
                  }
                  while ($stack) {
                      [$nid, $depth] = array_pop($stack);
                      $n = $nodeMap[$nid];
                      $indent = str_repeat('  ', $depth);
                      $prefix = $depth > 0 ? $indent . '└ ' : '';
                      $flatOptions[] = ['id' => $nid, 'label' => $prefix . $n['nome'], 'isRoot' => ($depth === 0)];
                      foreach (array_reverse($n['_children']) as $cid) {
                          $stack[] = [$cid, $depth + 1];
                      }
                  }

                  // Render: group consecutive root+children under optgroups
                  $inGroup = false;
                  foreach ($flatOptions as $i => $opt):
                      if ($opt['isRoot']):
                          if ($inGroup) { echo '</optgroup>'; }
                          // Check if this root has children (next item is not a root)
                          $hasChildren = isset($flatOptions[$i + 1]) && !$flatOptions[$i + 1]['isRoot'];
                          if ($hasChildren):
                              $inGroup = true;
                  ?>
                  <optgroup label="<?= HtmlHelper::e($nodeMap[$opt['id']]['nome']) ?>">
                    <option value="<?= (int)$opt['id'] ?>"><?= HtmlHelper::e($nodeMap[$opt['id']]['nome']) ?></option>
                  <?php       else:
                              $inGroup = false;
                  ?>
                    <option value="<?= (int)$opt['id'] ?>"><?= HtmlHelper::e($nodeMap[$opt['id']]['nome']) ?></option>
                  <?php       endif;
                      else: ?>
                    <option value="<?= (int)$opt['id'] ?>"><?= HtmlHelper::e($opt['label']) ?></option>
                  <?php   endif;
                  endforeach;
                  if ($inGroup) { echo '</optgroup>'; }
                  ?>
                </select>
              </div>
              <button type="submit" class="btn-secondary justify-center whitespace-nowrap">
                <i class="fas fa-compress-arrows-alt mr-1"></i><?= __("Unisci") ?>
              </button>
            </div>
          </form>
        </div>
      </div>

      <!-- Delete genre -->
      <div class="card">
        <div>
          <h2 class="text-lg font-semibold text-red-700 flex items-center gap-2 mb-3">
            <i class="fas fa-trash-alt"></i>
            <?= __("Elimina genere") ?>
          </h2>
          <?php if (!empty($children)): ?>
          <p class="text-sm text-gray-600 mb-4"><?= __("Questa azione elimina il genere e tutti i suoi sottogeneri in modo permanente. I libri associati verranno scollegati da questi generi.") ?></p>
          <form method="post" action="<?= htmlspecialchars(url("/admin/genres/{$genereId}/delete"), ENT_QUOTES, 'UTF-8') ?>"
                data-swal-confirm="<?= htmlspecialchars(__('Sei sicuro di voler eliminare questo genere e tutti i suoi sottogeneri? I libri associati verranno scollegati da questi generi.'), ENT_QUOTES, 'UTF-8') ?>"
                data-swal-confirm-button="<?= htmlspecialchars(__('Elimina tutto'), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="cascade_delete" value="1">
            <button type="submit" class="btn-danger">
              <i class="fas fa-trash-alt mr-1"></i><?= __("Elimina genere e sottogeneri") ?>
            </button>
          </form>
          <?php else: ?>
          <p class="text-sm text-gray-600 mb-4"><?= __("Questa azione elimina il genere in modo permanente. Possibile solo se non ha sottogeneri e non è usato da nessun libro.") ?></p>
          <form method="post" action="<?= htmlspecialchars(url("/admin/genres/{$genereId}/delete"), ENT_QUOTES, 'UTF-8') ?>"
                data-swal-confirm="<?= htmlspecialchars(__('Sei sicuro di voler eliminare questo genere?'), ENT_QUOTES, 'UTF-8') ?>"
                data-swal-confirm-button="<?= htmlspecialchars(__('Elimina'), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="btn-danger">
              <i class="fas fa-trash-alt mr-1"></i><?= __("Elimina") ?>
            </button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<script<?= csp_nonce_attr() ?>>
document.addEventListener('DOMContentLoaded', function() {
  const editBtn = document.getElementById('btn-edit-genre');
  const cancelBtn = document.getElementById('btn-cancel-edit');
  const editForm = document.getElementById('edit-genre-form');
  const nameDisplay = document.getElementById('genre-name-display');

  if (editBtn && editForm && cancelBtn) {
    editBtn.addEventListener('click', function() {
      editForm.classList.remove('hidden');
      editBtn.classList.add('hidden');
      document.getElementById('edit_nome').focus();
    });
    cancelBtn.addEventListener('click', function() {
      editForm.classList.add('hidden');
      editBtn.classList.remove('hidden');
    });
  }

  var mergeForm = document.getElementById('merge-genre-form');
  if (mergeForm) {
    mergeForm.addEventListener('submit', function(e) {
      if (mergeForm.dataset.swalConfirmed === '1') return; // re-submit dopo conferma
      e.preventDefault();
      var target = document.getElementById('merge_target_id');
      var targetName = target.options[target.selectedIndex].textContent.trim();
      var msgPrefix = <?= json_encode(__("Sei sicuro di voler unire questo genere con"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      var msgSuffix = <?= json_encode(__("Questa azione è irreversibile."), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      window.SwalApp.confirm({
        title: msgPrefix + ' "' + targetName + '"?',
        text:  msgSuffix,
        icon:  'warning',
        confirmText: <?= json_encode(__('Unisci'), JSON_HEX_TAG) ?>
      }).then((r) => {
        if (r.isConfirmed) {
          mergeForm.dataset.swalConfirmed = '1';
          mergeForm.submit();
        }
      });
    });
  }
});
</script>
