<?php
/** @var array $p */
?>
<div class="min-h-screen bg-gray-50 py-6">
  <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
    <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-bold text-gray-900 mb-4"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?><?= sprintf(__("Modifica Prenotazione #%s"), (int)$p['id']) ?><?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?><nav class="pk-workspace-breadcrumb" aria-label="<?= htmlspecialchars(__('Percorso di navigazione'), ENT_QUOTES, 'UTF-8') ?>">
      <ol>
        <li><a href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Home') ?></a></li>

        <li><a href="<?= htmlspecialchars(url('/admin/reservations'), ENT_QUOTES, 'UTF-8') ?>"><?= __("Prenotazioni") ?></a></li>

        <li aria-current="page"><?= __("Modifica") ?></li>
      </ol>
    </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>
    <div class="bg-white border border-gray-200 rounded-2xl shadow p-6">

      <?php if (!empty($_GET['error'])): ?>
        <div class="mb-4 p-4 bg-red-50 border border-red-200 text-red-700 rounded-xl" role="alert">
          <?php
          $errorKey = is_scalar($_GET['error']) ? (string) $_GET['error'] : '';
          echo match ($errorKey) {
              'duplicate' => __('Questo utente ha già un prestito o una prenotazione attiva per questo libro.'),
              'capacity_full' => \App\Support\LoanWindow::explainFromParams($_GET) ?? __('Tutte le copie sono già impegnate (prestiti o prenotazioni) per il periodo richiesto. Scegli un altro periodo.'),
              'invalid_status' => __('Stato prenotazione non valido: modifica non salvata.'),
              'past_dates' => __('Il periodo scelto è già trascorso: una prenotazione attiva deve finire oggi o in un giorno successivo.'),
              'invalid_date' => __('Data non valida: modifica non salvata.'),
              'promoted_loan_active' => __('Questa prenotazione è già stata convertita in un prestito ancora aperto: gestisci il prestito dalla pagina Prestiti invece di modificare la prenotazione.'),
              'user_not_found', 'user_suspended', 'card_expired', 'debt_block',
              'not_loanable', 'reservations_disabled', 'reservation_limit_reached' => \App\Support\LoanEligibility::errorMessage($errorKey),
              \App\Support\SelfDealingGuard::ERROR => \App\Support\SelfDealingGuard::message(),
              default => __('Impossibile completare l\'operazione. Riprova più tardi.')
          };
          ?>
        </div>
      <?php endif; ?>
      <div class="text-sm text-gray-600 mb-4">
        <i class="fas fa-book mr-1"></i><?= __("Libro:") ?><strong><?php echo App\Support\HtmlHelper::e($p['libro_titolo'] ?? ''); ?></strong><br>
        <i class="fas fa-user mr-1"></i><?= __("Utente:") ?><strong><?php echo App\Support\HtmlHelper::e($p['utente_nome'] ?? ''); ?></strong>
      </div>
      <form method="post" action="<?= htmlspecialchars(url('/admin/reservations/update/' . (int)$p['id']), ENT_QUOTES, 'UTF-8') ?>" class="space-y-4">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="form-label"><?= __("Data inizio") ?></label>
            <input type="date" name="data_prenotazione" class="form-input" value="<?php echo htmlspecialchars(substr((string)$p['data_prenotazione'],0,10), ENT_QUOTES, 'UTF-8'); ?>">
          </div>
          <div>
            <label class="form-label"><?= __("Data fine") ?></label>
            <input type="date" name="data_scadenza_prenotazione" class="form-input" value="<?php echo htmlspecialchars(substr((string)$p['data_scadenza_prenotazione'],0,10), ENT_QUOTES, 'UTF-8'); ?>">
            <p class="text-xs text-gray-500 mt-1"><?= __("Default: un mese dopo la data inizio") ?></p>
          </div>
        </div>
        <div>
          <label class="form-label"><?= __("Stato") ?></label>
          <select name="stato" class="form-input">
            <?php $st = (string)($p['stato'] ?? 'attiva'); ?>
            <option value="attiva" <?php echo $st==='attiva'?'selected':''; ?>><?= __("Attiva") ?></option>
            <option value="completata" <?php echo $st==='completata'?'selected':''; ?>><?= __("Completata") ?></option>
            <option value="annullata" <?php echo $st==='annullata'?'selected':''; ?>><?= __("Annullata") ?></option>
          </select>
        </div>
        <?php if ($st !== 'attiva' && \App\Support\Features::enabled('circulation_rules')): // reactivating queues a new reservation: same override as the creation form ?>
        <label class="flex items-center gap-3 text-sm text-gray-700">
          <input type="checkbox" name="force_limits" value="1" id="force_limits" class="rounded border-gray-300">
          <?= __("Ignora i limiti di prenotazione della tipologia del lettore") ?>
        </label>
        <?php endif; ?>
        <div class="flex justify-end gap-2">
          <a href="<?= htmlspecialchars(url('/admin/reservations'), ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary"><i class="fas fa-arrow-left mr-1"></i><?= __("Indietro") ?></a>
          <button class="btn-primary"><i class="fas fa-save mr-2"></i><?= __("Salva") ?></button>
        </div>
      </form>
    </div>
  </div>
</div>

