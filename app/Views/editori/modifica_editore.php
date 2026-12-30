<?php
/**
 * @var array $data { editore: array }
 */
use App\Support\Csrf;
$csrf = Csrf::ensureToken();
$editore = $data['editore'];
$title = "Modifica " . __("Editore:") . " " . ($editore['nome'] ?? 'N/D');
?>
<div class="min-h-screen bg-gray-50 py-6">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
    <!-- Breadcrumb -->

    <!-- Header -->
    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900 mb-2"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>
        <?= __("Modifica Editore") ?>
      <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

      <p class="text-gray-600"><?= __("Aggiorna i dettagli dell'editore:") ?> <strong><?php echo App\Support\HtmlHelper::e($editore['nome'] ?? 'N/A'); ?></strong></p>
    <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?><nav class="pk-workspace-breadcrumb" aria-label="<?= htmlspecialchars(__('Percorso di navigazione'), ENT_QUOTES, 'UTF-8') ?>">
      <ol>
        <li>
          <a href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Home') ?></a>
        </li>

        <li>
          <a href="<?= htmlspecialchars(url('/admin/publishers'), ENT_QUOTES, 'UTF-8') ?>">
            <?= __("Editori") ?>
          </a>
        </li>

        <li aria-current="page"><?= __("Modifica") ?></li>
      </ol>
    </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

    <!-- Main Form -->
    <form method="post" enctype="multipart/form-data" action="<?= htmlspecialchars(url('/admin/publishers/update/' . (int)$editore['id']), ENT_QUOTES, 'UTF-8') ?>" class="space-y-6">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">

      <!-- Basic Information Section -->
      <div class="card">
        <div class="card-header">
          <h2 class="form-section-title flex items-center gap-2">
            <i class="fas fa-building text-gray-900"></i>
            <?= __("Informazioni Base") ?>
          </h2>
        </div>
        <div class="card-body form-section">
          <div class="form-grid-2">
            <div>
              <label for="nome" class="form-label">
                <?= __("Nome Editore") ?> <span class="text-red-500">*</span>
              </label>
              <input id="nome" name="nome" value="<?php echo App\Support\HtmlHelper::e($editore['nome'] ?? ''); ?>" required class="form-input" placeholder="<?= htmlspecialchars(__('Nome della casa editrice'), ENT_QUOTES, 'UTF-8') ?>" />
            </div>
            <div>
              <label for="sito_web" class="form-label"><?= __("Sito Web") ?></label>
              <input id="sito_web" name="sito_web" value="<?php echo App\Support\HtmlHelper::e($editore['sito_web'] ?? ''); ?>" type="url" class="form-input" placeholder="<?= htmlspecialchars(__('https://www.editore.com'), ENT_QUOTES, 'UTF-8') ?>" />
              <p class="text-xs text-gray-500 mt-1"><?= __("Sito web ufficiale dell'editore") ?></p>
            </div>
          </div>

          <?php if (isset($db) && \App\Support\SchemaInfo::hasTable($db, 'publisher_profiles')): ?>
              <?php require __DIR__ . '/public-profile.php'; ?>
          <?php endif; ?>

          <div class="form-grid-2">
            <div>
              <label for="email" class="form-label"><?= __("Email Contatto") ?></label>
              <input id="email" name="email" value="<?php echo App\Support\HtmlHelper::e($editore['email'] ?? ''); ?>" type="email" class="form-input" placeholder="<?= htmlspecialchars(__('info@editore.com'), ENT_QUOTES, 'UTF-8') ?>" />
            </div>
            <div>
              <label for="telefono" class="form-label"><?= __("Telefono") ?></label>
              <input id="telefono" name="telefono" value="<?php echo App\Support\HtmlHelper::e($editore['telefono'] ?? ''); ?>" type="tel" class="form-input" placeholder="<?= htmlspecialchars(__('+39 02 1234567'), ENT_QUOTES, 'UTF-8') ?>" />
            </div>
          </div>

          <div>
            <label for="indirizzo" class="form-label"><?= __("Indirizzo") ?></label>
            <textarea id="indirizzo" name="indirizzo" rows="3" class="form-input" placeholder="<?= htmlspecialchars(__('Via Roma 123, 00100 Roma RM, Italia'), ENT_QUOTES, 'UTF-8') ?>"><?php echo App\Support\HtmlHelper::e($editore['indirizzo'] ?? ''); ?></textarea>
          </div>
        </div>
      </div>

      <!-- Referente Section -->
      <div class="card">
        <div class="card-header">
          <h2 class="form-section-title flex items-center gap-2">
            <i class="fas fa-user-tie text-gray-900"></i>
            <?= __("Referente") ?>
          </h2>
        </div>
        <div class="card-body form-section">
          <div class="form-grid-3">
            <div>
              <label for="referente_nome" class="form-label"><?= __("Nome Referente") ?></label>
              <input id="referente_nome" name="referente_nome" value="<?php echo App\Support\HtmlHelper::e($editore['referente_nome'] ?? ''); ?>" class="form-input" placeholder="<?= htmlspecialchars(__('Nome e cognome del referente'), ENT_QUOTES, 'UTF-8') ?>" />
              <p class="text-xs text-gray-500 mt-1"><?= __("Persona di riferimento presso l'editore") ?></p>
            </div>
            <div>
              <label for="referente_telefono" class="form-label"><?= __("Telefono Referente") ?></label>
              <input id="referente_telefono" name="referente_telefono" value="<?php echo App\Support\HtmlHelper::e($editore['referente_telefono'] ?? ''); ?>" type="tel" class="form-input" placeholder="<?= htmlspecialchars(__('+39 02 1234567'), ENT_QUOTES, 'UTF-8') ?>" />
            </div>
            <div>
              <label for="referente_email" class="form-label"><?= __("Email Referente") ?></label>
              <input id="referente_email" name="referente_email" value="<?php echo App\Support\HtmlHelper::e($editore['referente_email'] ?? ''); ?>" type="email" class="form-input" placeholder="<?= htmlspecialchars(__('referente@editore.com'), ENT_QUOTES, 'UTF-8') ?>" />
            </div>
          </div>

          <div>
            <label for="codice_fiscale" class="form-label"><?= __("Codice Fiscale") ?></label>
            <input id="codice_fiscale" name="codice_fiscale" value="<?php echo App\Support\HtmlHelper::e($editore['codice_fiscale'] ?? ''); ?>" type="text" maxlength="16" class="form-input" placeholder="<?= htmlspecialchars(__('es. RSSMRA80A01H501U'), ENT_QUOTES, 'UTF-8') ?>" />
            <p class="text-xs text-gray-500 mt-1"><?= __("Codice fiscale dell'editore (opzionale)") ?></p>
          </div>
        </div>
      </div>

      <!-- Submit Section -->
      <div class="pk-form-actions flex flex-col sm:flex-row gap-4 justify-end">
        <a href="<?= htmlspecialchars(url('/admin/publishers'), ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary order-2 sm:order-1 text-center">
          <i class="fas fa-times mr-2"></i>
          <?= __("Annulla") ?>
        </a>
        <button type="submit" class="btn-primary order-1 sm:order-2">
          <i class="fas fa-save mr-2"></i>
          <?= __("Salva Modifiche") ?>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- JavaScript for Enhanced UX -->
<script<?= csp_nonce_attr() ?>>
document.addEventListener('DOMContentLoaded', function() {

    // Initialize form validation
    initializeFormValidation();

    // Initialize SweetAlert confirmations
    initializeSweetAlert();
});

// Initialize Form Validation
function initializeFormValidation() {
    const form = document.querySelector('form[action*="/admin/publishers/update/"]');
    if (!form) return;

    form.addEventListener('submit', async function(e) {
        e.preventDefault();

        // Validate required fields
        const nome = form.querySelector('input[name="nome"]').value.trim();
        if (!nome) {
            window.SwalApp.error(
                <?= json_encode(__("Campo Obbligatorio"), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                <?= json_encode(__("Il nome dell'editore è obbligatorio."), JSON_HEX_TAG | JSON_HEX_AMP) ?>
            );
            return;
        }

        const sitoWeb = form.querySelector('input[name="sito_web"]').value.trim();
        if (sitoWeb && !isValidURL(sitoWeb)) {
            window.SwalApp.error(
                <?= json_encode(__("URL Non Valido"), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                <?= json_encode(__("Il sito web deve essere un URL valido (es. https://www.esempio.com)."), JSON_HEX_TAG | JSON_HEX_AMP) ?>
            );
            return;
        }

        const email = form.querySelector('input[name="email"]').value.trim();
        if (email && !isValidEmail(email)) {
            window.SwalApp.error(
                <?= json_encode(__("Email Non Valida"), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                <?= json_encode(__("L'indirizzo email deve essere valido."), JSON_HEX_TAG | JSON_HEX_AMP) ?>
            );
            return;
        }

        const result = await window.SwalApp.confirm({
            title: <?= json_encode(__("Conferma Aggiornamento"), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            text: <?= json_encode(__("Sei sicuro di voler aggiornare l'editore"), JSON_HEX_TAG | JSON_HEX_AMP) ?> + ' "' + nome + '"?',
            confirmText: <?= json_encode(__("Sì, Aggiorna"), JSON_HEX_TAG | JSON_HEX_AMP) ?>
        });

        if (result.isConfirmed) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: <?= json_encode(__("Aggiornamento in corso..."), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                    text: <?= json_encode(__("Attendere prego"), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                    allowOutsideClick: false,
                    showConfirmButton: false,
                    willOpen: () => { Swal.showLoading(); }
                });
            }
            form.submit();
        }
    });
}

// Initialize SweetAlert2 configurations
function initializeSweetAlert() {
    if (typeof Swal !== 'undefined') {

        // Set default configurations
        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true,
            didOpen: (toast) => {
                toast.addEventListener('mouseenter', Swal.stopTimer);
                toast.addEventListener('mouseleave', Swal.resumeTimer);
            }
        });

        // Make Toast available globally
        window.Toast = Toast;
    }
}

// Utility functions
function isValidURL(string) {
    try {
        new URL(string);
        return true;
    } catch (_) {
        return false;
    }
}

function isValidEmail(email) {
    const re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    return re.test(email);
}

</script>

<!-- Custom Styles -->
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
</style>
