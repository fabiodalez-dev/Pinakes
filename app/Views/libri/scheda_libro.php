<?php
use App\Support\ConfigStore;

// Badge canonico degli stati prestito (#333): usato nello storico prestiti admin.
require_once __DIR__ . '/../partials/loan-status-badge.php';

// Variables passed from controller
$libro = $libro ?? [];
// Security: borrower PII (loan history, active-loan/per-copy borrower) is gated
// on this flag. Default to false so a code path that includes this view without
// setting it can never leak PII to a non-admin/staff viewer (finding F2).
$isAdminOrStaff = $isAdminOrStaff ?? false;
// Days a renewal of the active loan adds (CirculationPolicy, set by the controller).
$renewalDays = isset($renewalDays) ? max(1, (int) $renewalDays) : 14;
$isCatalogueMode = ConfigStore::isCatalogueMode();
// i18n-2 (refactor): centralised label map; see App\Support\SeriesLabels.
$seriesTypeLabels = \App\Support\SeriesLabels::types();

// Resolve tipo_media once for badge display and dynamic labels
$resolvedTipoMedia = \App\Support\MediaLabels::resolveTipoMedia($libro['formato'] ?? null, $libro['tipo_media'] ?? null);
$isMusic = $resolvedTipoMedia === 'disco';
$isFilm = $resolvedTipoMedia === 'dvd';

$status = strtolower((string)($libro['stato'] ?? ''));
$statusClasses = [
    'disponibile' => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-green-500 text-white',
    'prestato'    => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-red-500 text-white',
    'prenotato'   => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-purple-500 text-white',
    'in_ritardo'  => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-amber-500 text-white',
    'danneggiato' => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-orange-500 text-white',
    'perso'       => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-gray-700 text-white',
    'non_disponibile' => 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-gray-600 text-white',
];
$statusBadgeClass = $statusClasses[$status] ?? 'inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold bg-slate-500 text-white';

$btnPrimary = 'btn-primary';
$btnGhost   = 'btn-secondary';
$btnDanger  = 'btn-danger-outline';

?>

<section class="admin-book-detail min-h-screen bg-gray-50 py-6">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
<?php if (!flash_deferred() && isset($_SESSION['success_message'])): ?>
  <div class="mb-6 p-4 rounded-xl border border-green-200 bg-green-50 text-green-700" role="alert">
    <i class="fas fa-check-circle mr-2"></i>
    <?php echo App\Support\HtmlHelper::e($_SESSION['success_message']); ?>
  </div>
  <?php unset($_SESSION['success_message']); ?>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] !== ''): ?>
  <div class="mb-6 p-4 rounded-xl border border-red-200 bg-red-50 text-red-700" role="alert">
    <i class="fas fa-exclamation-circle mr-2"></i>
    <?php
    // Errori del rinnovo prestito (redirect da /admin/prestiti/rinnova con ?error=...).
    // Normalizza prima del cast: ?error[]=x arriverebbe come array (warning PHP 8).
    $errorKey = is_scalar($_GET['error']) ? (string) $_GET['error'] : '';
    switch ($errorKey) {
        case 'book_not_found':
            echo __('Libro non trovato o non più disponibile.');
            break;
        case 'loan_not_active':
            echo __('Il prestito non è più attivo.');
            break;
        case 'loan_overdue':
            echo __('Impossibile rinnovare: il prestito è in ritardo.');
            break;
        case 'loan_not_picked_up':
            echo __('Impossibile rinnovare: il prestito non è ancora stato ritirato.');
            break;
        case 'max_renewals':
            echo __('Numero massimo di rinnovi raggiunto per questo prestito.');
            break;
        case 'invalid_date_format':
            echo __('Errore: formato data non valido. Inserisci le date nel formato YYYY-MM-DD.');
            break;
        case 'invalid_renewal_date':
            echo __('La data scelta non rientra nel periodo di rinnovo consentito. Aggiorna la pagina e riprova.');
            break;
        case 'renewal_conflict':
        case 'extension_conflicts':
            // #336: renew() emette 'extension_conflicts' — il vecchio switch conosceva
            // solo 'renewal_conflict' (mai emesso) e mostrava il messaggio generico.
            // Quando un impegno successivo limita il rinnovo, il redirect porta
            // fino a quando è ancora possibile (LoanWindow): lo diciamo e lo
            // proponiamo con un clic.
            $renewalExplained = \App\Support\LoanWindow::explainRenewalFromParams($_GET);
            echo htmlspecialchars(
                __('Impossibile rinnovare: un altro prestito o prenotazione occupa il periodo richiesto.')
                    . ($renewalExplained !== null ? ' ' . $renewalExplained : ''),
                ENT_QUOTES,
                'UTF-8'
            );
            $renewalLoanId = is_scalar($_GET['loan_id'] ?? null) ? (int) $_GET['loan_id'] : 0;
            if ($renewalExplained !== null && $renewalLoanId > 0 && (int) ($_GET['max_extension_days'] ?? 0) >= 1) {
                $renewalMaxDue = (string) $_GET['max_due_date'];
                ?>
                <form method="post" action="<?= htmlspecialchars(url('/admin/loans/renew/' . $renewalLoanId), ENT_QUOTES, 'UTF-8') ?>" class="inline-block ml-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="redirect_to" value="<?= htmlspecialchars(url('/admin/books/' . (int)($libro['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="new_due_date" value="<?= htmlspecialchars($renewalMaxDue, ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="underline font-semibold"><?= htmlspecialchars(__('Rinnova fino al %s', \App\Support\LoanWindow::displayDate($renewalMaxDue)), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <?php
            }
            break;
        case 'renewal_failed':
            echo __('Rinnovo non riuscito. Riprova.');
            break;
        case 'user_not_found':
        case 'user_suspended':
        case 'card_expired':
        case 'debt_block':
            // renew() re-checks the borrower (LoanEligibility::checkUser).
            echo htmlspecialchars(\App\Support\LoanEligibility::errorMessage($errorKey), ENT_QUOTES, 'UTF-8');
            break;
        case \App\Support\SelfDealingGuard::ERROR:
            echo htmlspecialchars(\App\Support\SelfDealingGuard::message(), ENT_QUOTES, 'UTF-8');
            break;
        default:
            echo __('Operazione non riuscita. Riprova.');
    }
    ?>
  </div>
<?php endif; ?>

<!-- Hero Section with Breadcrumb -->
<div class="mb-6">
  <!-- Breadcrumb - Higher within hero -->


  <!-- Header: title + actions -->
  <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-3xl font-bold text-gray-900 flex flex-wrap items-start gap-3"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>

          <?php echo App\Support\HtmlHelper::e($libro['titolo'] ?? ''); ?>

        <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

        <div class="pk-book-record__byline">
          <div class="pk-book-record__authors">
            <div class="pk-book-record__author-links">
              <?php
                $autori = $libro['autori'] ?? [];
                if (is_array($autori) && count($autori) > 0):
                  foreach ($autori as $a):
                    $label = \App\Support\AuthorName::display($a);
                    if ($label === '') continue;
              ?>
                <a href="<?= htmlspecialchars(url('/admin/authors/' . (int)($a['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>"
                   class="pk-book-record__author-link">
                  <?php echo htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8'); ?>
                </a>
             <?php endforeach; else: ?>
                <span class="text-gray-400"><?= __("Non specificato") ?></span>
              <?php endif; ?>
            </div>
          </div>
          <span class="pk-book-record__media">
            <i class="fas <?= \App\Support\MediaLabels::icon($resolvedTipoMedia) ?> mr-1"></i>
            <?= \App\Support\MediaLabels::tipoMediaDisplayName($resolvedTipoMedia) ?>
          </span>
        </div>
        <?php if (!empty($libro['sottotitolo'])): ?>
          <div class="text-gray-600 mt-1"><?php echo App\Support\HtmlHelper::e($libro['sottotitolo']); ?></div>
        <?php endif; ?>
      <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?>
      <!-- Title and subtitle: full width -->


      <!-- Action buttons: responsive layout below title -->
      <div class="flex flex-col lg:flex-row lg:flex-wrap items-stretch lg:items-center gap-3">
        <!-- Primo blocco: Stampa etichetta e Visualizza frontend: 50% each su mobile -->
        <div class="flex gap-3 w-full lg:w-auto">
          <!-- Stampa etichetta -->
          <a href="<?= htmlspecialchars(url('/api/libri/' . (int)$libro['id'] . '/etichetta-pdf'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="<?php echo $btnGhost; ?> flex-1 lg:flex-none justify-center">
            <i class="fas fa-barcode"></i>
            <?= __("Stampa etichetta") ?>
          </a>
          <!-- Scheda catalografica ISBD -->
          <?php if (\App\Support\Features::enabled('catalogue_cards')): ?>
          <a href="<?= htmlspecialchars(url('/admin/books/' . (int)$libro['id'] . '/catalogue-card'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" id="catalogue-card-link" class="<?php echo $btnGhost; ?> flex-1 lg:flex-none justify-center">
            <i class="fas fa-address-card"></i>
            <?= __("Scheda catalografica") ?>
          </a>
          <?php endif; ?>
          <!-- Visualizza nel frontend -->
          <a href="<?php echo htmlspecialchars(book_url($libro), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="<?php echo $btnGhost; ?> flex-1 lg:flex-none justify-center">
            <i class="fas fa-eye"></i>
            <?= __("Visualizza") ?>
          </a>
        </div>

        <!-- Secondo blocco: Modifica ed Elimina: 50% each su mobile, inline su desktop -->
        <div class="flex gap-3 w-full lg:w-auto">
          <a href="<?= htmlspecialchars(url('/admin/books/edit/' . (int)$libro['id']), ENT_QUOTES, 'UTF-8') ?>" class="<?php echo $btnGhost; ?> flex-1 lg:flex-none justify-center">
            <i class="fas fa-edit"></i>
            <?= __("Modifica") ?>
          </a>
          <?php if (!empty($activeLoan) && (int)($activeLoan['attivo'] ?? 0) === 1 && !$isCatalogueMode): ?>
          <button type="button" id="open-return-modal" class="<?php echo $btnPrimary; ?> flex-1 lg:flex-none justify-center">
            <i class="fas fa-undo"></i>
            <?= __("Restituzione") ?>
          </button>
          <?php endif; ?>
          <form id="delete-book" method="post" action="<?= htmlspecialchars(url('/admin/books/delete/' . (int)$libro['id']), ENT_QUOTES, 'UTF-8') ?>" class="flex-1 lg:flex-none">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" class="<?php echo $btnDanger; ?> w-full">
              <i class="fas fa-trash"></i>
              <?= __("Elimina") ?>
            </button>
          </form>
        </div>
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
        <span><?php echo App\Support\HtmlHelper::e(mb_substr($libro['titolo'] ?? '', 0, 30) . (mb_strlen($libro['titolo'] ?? '') > 30 ? '...' : '')); ?></span>
      </li>
    </ol>
  </nav><?php
$workspaceHeader['breadcrumb'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>
</div>

  <!-- Main content -->
  <div class="pk-book-record__grid grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Left: Cover + quick info -->
    <div class="pk-book-record__rail lg:col-span-1">
      <div class="pk-book-record__identity card overflow-hidden">
        <?php
          $cover = (string)($libro['copertina_url'] ?? '');
          if ($cover === '' && !empty($libro['copertina'])) { $cover = (string)$libro['copertina']; }
          if ($cover !== '' && strncmp($cover, 'uploads/', 8) === 0) { $cover = '/' . $cover; }
          $missingCover = $cover === '' || preg_match('~(?:^|/)placeholder\.(?:jpe?g|png|webp|svg)(?:\?.*)?$~i', $cover) === 1;
          if ($cover === '') { $cover = '/uploads/copertine/placeholder.jpg'; }
          $cover = url($cover);
          $coverAuthors = array_map(static fn($author) => \App\Support\AuthorName::display($author), is_array($libro['autori'] ?? null) ? $libro['autori'] : []);

        ?>
        <div class="pk-book-record__cover-stage">
          <div class="pk-book-record__cover<?= $isMusic ? ' pk-book-record__cover--square' : '' ?>" data-cover-missing="<?= $missingCover ? 'true' : 'false' ?>">
            <img src="<?php echo htmlspecialchars($cover, ENT_QUOTES, 'UTF-8'); ?>"
                 data-book-record-cover
                 alt="<?php echo htmlspecialchars(($libro['titolo'] ?? 'Libro') . ' - Copertina', ENT_QUOTES, 'UTF-8'); ?>" />
            <div class="pk-book-record__blank">
              <span class="pk-book-record__blank-authors"><?= App\Support\HtmlHelper::e(implode(', ', array_filter($coverAuthors))) ?></span>
              <span class="pk-book-record__blank-title"><?= App\Support\HtmlHelper::e($libro['titolo'] ?? '') ?></span>
              <span class="pk-book-record__blank-publisher"><?= App\Support\HtmlHelper::e($libro['editore_nome'] ?? '') ?></span>
            </div>
          </div>
          <span class="pk-book-record__cover-note"><?= __('Senza copertina') ?></span>
        </div>
        <div class="pk-book-record__quick-info p-4 space-y-3">
          <?php if (!empty($libro['stato'])): ?>
          <div>
            <span class="pk-book-record__status <?php echo $statusBadgeClass; ?>" data-book-status="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
              <i class="fas fa-circle text-[8px]"></i>
              <?php echo App\Support\HtmlHelper::e(translate_book_status($status)); ?>
            </span>
          </div>
          <?php endif; ?>
          <div class="text-base text-gray-600">
            <i class="fas fa-building text-gray-400 mr-2"></i>
            <span class="font-medium"><?= \App\Support\MediaLabels::label('editore', $libro['formato'] ?? null, $libro['tipo_media'] ?? null) ?>:</span>
            <?php
            // Multi-publisher (issue #143): list all publishers, fallback to the primary.
            $schedaPublishers = $libro['editori'] ?? [];
            if ($schedaPublishers !== []) {
                echo implode(', ', array_map(
                    static fn($p) => htmlspecialchars((string) ($p['nome'] ?? ''), ENT_QUOTES, 'UTF-8'),
                    $schedaPublishers
                ));
            } else {
                echo htmlspecialchars((string) ($libro['editore_nome'] ?? __('Non specificato')), ENT_QUOTES, 'UTF-8');
            }
            ?>
          </div>
          <div class="text-base text-gray-600" data-testid="genre-display">
            <i class="fas fa-layer-group text-gray-400 mr-2"></i>
            <span class="font-medium"><?= __("Genere:") ?></span>
            <?php
              $genreParts = [];
              $addGenrePart = static function (int $id, ?string $name) use (&$genreParts): void {
                  $name = trim((string)$name);
                  if ($id <= 0 || $name === '') {
                      return;
                  }
                  if (strpos($name, ' - ') !== false) {
                      $parts = explode(' - ', $name);
                      $name = trim((string)end($parts));
                  }
                  foreach ($genreParts as $part) {
                      if ((int)$part[0] === $id) {
                          return;
                      }
                  }
                  $genreParts[] = [$id, $name];
              };
              $addGenrePart((int)($libro['radice_id'] ?? 0), $libro['radice_nome'] ?? null);
              $addGenrePart((int)($libro['resolved_genere_id'] ?? $libro['genere_id'] ?? 0), $libro['genere_nome'] ?? null);
              $addGenrePart((int)($libro['resolved_sottogenere_id'] ?? $libro['sottogenere_id'] ?? 0), $libro['sottogenere_nome'] ?? null);
            ?>
            <?php if (!empty($genreParts)): ?>
              <?php foreach ($genreParts as $i => $gp): ?>
                <?php if ($i > 0): ?> <span class="text-gray-400">→</span> <?php endif; ?>
                <a href="<?= htmlspecialchars(url('/admin/books?genere=' . $gp[0]), ENT_QUOTES, 'UTF-8') ?>"
                   class="text-gray-900 hover:text-gray-600 hover:underline font-semibold"><?= htmlspecialchars((string) $gp[1], ENT_QUOTES, 'UTF-8') ?></a>
              <?php endforeach; ?>
            <?php else: ?>
              <span class="text-gray-500"><?= __('Non specificato') ?></span>
            <?php endif; ?>
          </div>
          <div class="text-base text-gray-600">
            <i class="fas fa-barcode text-gray-400 mr-2"></i>
            <?php if (empty($libro['isbn13']) && empty($libro['isbn10']) && !empty($libro['isbn_set'])): ?>
            <span class="font-medium"><?= __("ISBN dell'opera completa") ?>:</span>
            <?php echo App\Support\HtmlHelper::e($libro['isbn_set']); ?>
            <?php else: ?>
            <span class="font-medium"><?= __("ISBN") ?>:</span>
            <?php echo App\Support\HtmlHelper::e(($libro['isbn13'] ?? '') ?: ($libro['isbn10'] ?? __('Non specificato'))); ?>
            <?php endif; ?>
          </div>
          <?php if (!empty($libro['issn'])): ?>
          <div class="text-base text-gray-600">
            <i class="fas fa-newspaper text-gray-400 mr-2"></i>
            <span class="font-medium"><?= __("ISSN") ?>:</span>
            <?php echo App\Support\HtmlHelper::e($libro['issn']); ?>
          </div>
          <?php endif; ?>
          <?php
          // Hook: Allow plugins to add external search links (e.g., GoodLib badges)
          do_action('book.admin.external_links', $libro);
          ?>
      </div>
    </div>
      <?php if (!empty($activeLoan) && (int)$activeLoan['attivo'] === 1 && !$isCatalogueMode): ?>
      <div class="card mt-4">
        <div class="card-header">
          <h3 class="text-base font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-clock text-yellow-600"></i>
            <?= __("Prestito attivo") ?>
          </h3>
        </div>
        <div class="card-body space-y-3 text-sm text-gray-700">
          <?php if ($isAdminOrStaff): ?>
          <div class="flex items-center justify-between">
            <span class="font-medium"><?= __("Utente") ?></span>
            <span class="text-right">
              <?php echo App\Support\HtmlHelper::e($activeLoan['utente_nome'] ?? __('Sconosciuto')); ?><br>
              <span class="text-xs text-gray-500"><?php echo App\Support\HtmlHelper::e($activeLoan['utente_email'] ?? ''); ?></span>
            </span>
          </div>
          <?php endif; ?>
          <div class="flex items-center justify-between">
            <span class="font-medium"><?= __("Dal") ?></span>
            <span><?php echo App\Support\HtmlHelper::e(format_date($activeLoan['data_prestito'] ?? '', false, '/')); ?></span>
          </div>
          <div class="flex items-center justify-between">
            <span class="font-medium"><?= __("Scadenza") ?></span>
            <?php
              $isLate = !empty($activeLoan['is_overdue']);
              $activeEffectiveDue = $activeLoan['effective_due_at'] ?? $activeLoan['data_scadenza'] ?? '';
            ?>
            <span class="<?php echo $isLate ? 'text-red-600 font-semibold' : ''; ?>"><?php echo htmlspecialchars(format_date($activeEffectiveDue, false, '/'), ENT_QUOTES, 'UTF-8'); ?></span>
          </div>
          <div class="flex items-center justify-between">
            <span class="font-medium"><?= __("Rinnovi effettuati") ?></span>
            <span class="inline-flex items-center px-2 py-0.5 rounded bg-gray-100 text-gray-800">
              <i class="fas fa-redo-alt mr-1 text-xs"></i>
              <?php
                /** @var int $maxRenewals admin-configurable renewal cap (loans.max_renewals) */
                $maxRenewals = isset($maxRenewals) ? (int) $maxRenewals : 3;
                echo (int)($activeLoan['renewals'] ?? 0); ?> / <?= (int) $maxRenewals ?>
            </span>
          </div>
          <?php if (!empty($activeLoan['processed_by_name'])): ?>
          <div class="flex items-center justify-between">
            <span class="font-medium"><?= __("Gestito da") ?></span>
            <span><?php echo App\Support\HtmlHelper::e($activeLoan['processed_by_name']); ?></span>
          </div>
          <?php endif; ?>
          <?php if (!empty($activeLoan['note'])): ?>
          <div>
            <span class="font-medium"><?= __("Note") ?></span>
            <p class="mt-1 text-gray-600"><?php echo App\Support\HtmlHelper::e($activeLoan['note']); ?></p>
          </div>
          <?php endif; ?>

          <div class="pt-3 border-t border-gray-200 space-y-2">
            <?php
              // $maxRenewals (loans.max_renewals) was normalised just above.
              $currentRenewals = (int)($activeLoan['renewals'] ?? 0);
              $canRenew = !$isLate && $currentRenewals < $maxRenewals;
            ?>

            <?php if ($canRenew): ?>
            <form method="post" action="<?= htmlspecialchars(url('/admin/loans/renew/' . (int)$activeLoan['id']), ENT_QUOTES, 'UTF-8') ?>" data-book-renew-form>
              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
              <input type="hidden" name="redirect_to" value="<?php echo htmlspecialchars(url('/admin/books/' . (int)($libro['id'] ?? 0)), ENT_QUOTES, 'UTF-8'); ?>">
              <button type="submit" class="<?php echo $btnPrimary; ?> w-full justify-center">
                <i class="fas fa-redo-alt"></i> <?= htmlspecialchars(sprintf(__('Rinnova prestito (+%d giorni)'), $renewalDays), ENT_QUOTES, 'UTF-8') ?>
              </button>
            </form>
            <?php elseif ($isLate): ?>
            <div class="px-3 py-2 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs text-center" role="alert">
              <i class="fas fa-exclamation-triangle mr-1"></i>
              <?= __("Non rinnovabile: prestito in ritardo") ?>
            </div>
            <?php elseif ($currentRenewals >= $maxRenewals): ?>
            <div class="px-3 py-2 rounded-lg bg-yellow-50 border border-yellow-200 text-yellow-700 text-xs text-center" role="alert">
              <i class="fas fa-info-circle mr-1"></i>
              <?= __("Limite massimo rinnovi raggiunto") ?> (<?php echo $maxRenewals; ?>)
            </div>
            <?php endif; ?>

            <button type="button" id="open-return-modal-secondary" class="<?php echo $btnPrimary; ?> w-full justify-center">
              <i class="fas fa-undo mr-2"></i><?= __("Registra restituzione") ?>
            </button>
          </div>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Right: Details -->
    <div class="pk-book-record__details lg:col-span-2 space-y-6">
      <!-- Metadata grid -->
      <div class="pk-book-record__metadata card">
        <div class="card-header">
          <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-info-circle text-gray-900"></i>
            <?= $isFilm ? __("Dettagli film") : __("Dettagli Libro") ?>
          </h2>
        </div>
        <div class="card-body">
          <dl class="pk-book-record__fields grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php if (!empty($libro['isbn10'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("ISBN10") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['isbn10']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['isbn13'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("ISBN13") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['isbn13']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['ean'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("EAN") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['ean']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['isbn_set'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("ISBN dell'opera completa") ?></dt>
              <dd class="text-gray-900 font-medium" data-isbn-set><?php echo App\Support\HtmlHelper::e($libro['isbn_set']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($setVolumes)): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Altri volumi con lo stesso ISBN") ?></dt>
              <?php foreach ($setVolumes as $setVolume): ?>
              <dd class="text-gray-900 font-medium" data-set-volume="<?= (int) $setVolume['id'] ?>">
                <a href="<?= htmlspecialchars(url('/admin/books/' . (int) $setVolume['id']), ENT_QUOTES, 'UTF-8') ?>" class="text-gray-900 hover:text-gray-600 hover:underline font-semibold"><?php echo App\Support\HtmlHelper::e(trim(($setVolume['numero_serie'] ?? '') . ' ' . $setVolume['titolo'])); ?></a>
              </dd>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['edizione'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Edizione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['edizione']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['luogo_pubblicazione'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Luogo di pubblicazione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['luogo_pubblicazione']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['anno_pubblicazione'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= \App\Support\MediaLabels::label('anno_pubblicazione', $libro['formato'] ?? null, $libro['tipo_media'] ?? null) ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo (int)$libro['anno_pubblicazione']; ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['data_pubblicazione'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Data di pubblicazione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(format_date($libro['data_pubblicazione'])); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['gruppo_serie'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Gruppo serie") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['gruppo_serie']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['serie_padre'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Serie padre / universo") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['serie_padre']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['tipo_collana'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Tipo serie") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(\App\Support\SeriesLabels::label($libro['tipo_collana'] ?? null)); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['collana'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Serie principale") ?></dt>
              <dd class="text-gray-900 font-medium">
                <a href="<?= htmlspecialchars(url('/admin/books?collana=' . urlencode($libro['collana'])), ENT_QUOTES, 'UTF-8') ?>"
                   class="text-gray-700 hover:text-gray-900 hover:underline transition-colors">
                  <?php echo App\Support\HtmlHelper::e($libro['collana']); ?>
                </a>
              </dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['ciclo_serie'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Ciclo / stagione") ?></dt>
              <dd class="text-gray-900 font-medium">
                <?php echo App\Support\HtmlHelper::e($libro['ciclo_serie']); ?>
                <?php if (!empty($libro['ordine_ciclo'])): ?>
                  <span class="text-gray-500">#<?php echo (int)$libro['ordine_ciclo']; ?></span>
                <?php endif; ?>
              </dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['numero_serie'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Numero serie") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['numero_serie']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['serie_appartenenze']) && count($libro['serie_appartenenze']) > 1): ?>
            <div class="md:col-span-2">
              <dt class="text-xs uppercase text-gray-500"><?= __("Tutte le serie") ?></dt>
              <dd class="text-gray-900 font-medium">
                <?php foreach ($libro['serie_appartenenze'] as $membership): ?>
                  <span class="inline-flex items-center px-2 py-1 mr-1 mb-1 rounded-full bg-gray-100 text-gray-800 text-xs">
                    <?= App\Support\HtmlHelper::e($membership['nome'] ?? '') ?>
                    <?php if (!empty($membership['numero_serie'])): ?>
                      <span class="text-gray-500 ml-1">#<?= App\Support\HtmlHelper::e((string) $membership['numero_serie']) ?></span>
                    <?php endif; ?>
                  </span>
                <?php endforeach; ?>
              </dd>
            </div>
            <?php endif; ?>
            <?php if (!$isFilm && !empty($libro['numero_pagine'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= \App\Support\MediaLabels::label('numero_pagine', $libro['formato'] ?? null, $libro['tipo_media'] ?? null) ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo (int)$libro['numero_pagine']; ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['dimensioni'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Dimensioni") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['dimensioni']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['formato'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Formato") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(\App\Support\MediaLabels::formatDisplayName($libro['formato'])); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['lingua'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= $isFilm ? __("Lingue audio") : __("Lingua") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['lingua']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if ($isFilm): // Film and video (#539) ?>
              <?php if (($filmRuntime = \App\Support\FilmFields::runtimeLabel($libro['durata_minuti'] ?? null)) !== ''): ?>
              <div>
                <dt class="text-xs uppercase text-gray-500"><?= __("Durata") ?></dt>
                <dd class="text-gray-900 font-medium" data-film-field="durata_minuti"><?= htmlspecialchars((string) $filmRuntime, ENT_QUOTES, 'UTF-8') ?></dd>
              </div>
              <?php endif; ?>
              <?php foreach (['sottotitoli' => __('Sottotitoli'), 'classificazione_eta' => __('Classificazione per età'), 'codice_regione' => __('Codice regione')] as $filmKey => $filmLabel): ?>
                <?php if (trim((string) ($libro[$filmKey] ?? '')) !== ''): ?>
                <div>
                  <dt class="text-xs uppercase text-gray-500"><?= htmlspecialchars((string) $filmLabel, ENT_QUOTES, 'UTF-8') ?></dt>
                  <dd class="text-gray-900 font-medium" data-film-field="<?= $filmKey ?>"><?= htmlspecialchars((string) $libro[$filmKey], ENT_QUOTES, 'UTF-8') ?></dd>
                </div>
                <?php endif; ?>
              <?php endforeach; ?>
              <?php if (($filmCast = \App\Support\FilmFields::castLine($libro['interpreti'] ?? null)) !== ''): ?>
              <div class="md:col-span-2">
                <dt class="text-xs uppercase text-gray-500"><?= __("Interpreti") ?></dt>
                <dd class="text-gray-900 font-medium" data-film-field="interpreti"><?= htmlspecialchars((string) $filmCast, ENT_QUOTES, 'UTF-8') ?></dd>
              </div>
              <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($libro['peso'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Peso") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo htmlspecialchars((string)$libro['peso'], ENT_QUOTES, 'UTF-8'); ?> <?= __("kg") ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['data_acquisizione'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Data acquisizione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(format_date($libro['data_acquisizione'])); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['tipo_acquisizione'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Tipo acquisizione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(__($libro['tipo_acquisizione'])); ?></dd>
            </div>
            <?php endif; ?>
            <?php
            $bookSupplier = (!empty($libro['fornitore_id']) && isset($db) && $db instanceof \mysqli && \App\Support\Features::enabled('suppliers'))
                ? (new \App\Models\SupplierRepository($db))->getById((int) $libro['fornitore_id'])
                : null;
            ?>
            <?php if ($bookSupplier !== null): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Fornitore") ?></dt>
              <dd class="text-gray-900 font-medium" id="book-supplier"><a class="hover:underline" href="<?= htmlspecialchars(url('/admin/suppliers/edit/' . (int) $bookSupplier['id']), ENT_QUOTES, 'UTF-8') ?>"><?php echo htmlspecialchars((string) ((string) $bookSupplier['nome']), ENT_QUOTES, 'UTF-8'); ?></a></dd>
            </div>
            <?php endif; ?>
            <?php
            $rdaEffective = \App\Support\RdaTypes::effective($libro);
            $rdaParts = [];
            foreach ($rdaEffective as $rdaKind => $rdaCode) {
                $rdaParts[] = __(\App\Support\RdaTypes::label($rdaKind, $rdaCode));
            }
            ?>
            <?php if (\App\Support\Features::enabled('rda_types')): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Tipologia RDA") ?></dt>
              <dd class="text-gray-900 font-medium" id="book-rda-types" data-rda="<?= htmlspecialchars(implode('/', $rdaEffective), ENT_QUOTES, 'UTF-8') ?>"><?php echo htmlspecialchars(implode(' · ', $rdaParts), ENT_QUOTES, 'UTF-8'); ?></dd>
            </div>
            <?php endif; ?>
            <?php
            // Contributor roles as author entities (issue #237). Entities are the
            // single source of truth — no free-text fallback: the legacy columns
            // are never cleared, so falling back to them would resurrect a
            // contributor a librarian just removed (and the public book page has
            // no such fallback, so admin and public would disagree). The legacy
            // columns are retained only for CSV/LibraryThing export round-trip.
            $contributorGroups = [
                'traduttori'   => __('Traduttore'),
                'illustratori' => __('Illustratore'),
                'curatori'     => __('Curatore'),
                'coloristi'    => __('Colorista'),
            ];
            foreach ($contributorGroups as $roleKey => $label):
                $people = $libro[$roleKey] ?? [];
                if (empty($people)) { continue; }
            ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?php echo htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8'); ?></dt>
              <dd class="text-gray-900 font-medium">
                <?php foreach ($people as $idx => $p): ?><?php echo $idx ? ', ' : ''; ?><a href="<?= htmlspecialchars(url('/admin/authors/' . (int)($p['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>" class="hover:text-blue-600 transition"><?php echo htmlspecialchars(\App\Support\AuthorName::display($p), ENT_QUOTES, 'UTF-8'); ?></a><?php endforeach; ?>
              </dd>
            </div>
            <?php endforeach; ?>
            <div class="sm:col-span-2">
              <dt class="text-xs uppercase text-gray-500"><?= __("Classificazione Dewey") ?></dt>
              <dd class="text-gray-900 font-medium">
                <span id="dewey_code_display" class="font-mono"><?php echo App\Support\HtmlHelper::e($libro['classificazione_dewey'] ?? ''); ?></span>
                <span id="dewey_name_display" class="text-sm text-gray-600 italic ml-2"></span>
                <script<?= csp_nonce_attr() ?>>
                (async function() {
                  const codeEl = document.getElementById('dewey_code_display');
                  const nameEl = document.getElementById('dewey_name_display');
                  const code = <?php echo json_encode($libro['classificazione_dewey'] ?? '', JSON_HEX_TAG); ?>;
                  if (!codeEl || !nameEl || !code) return;

                  // Se è nel vecchio formato (300-340-347), prendi solo l'ultimo valore
                  const parts = code.split('-');
                  const finalCode = parts.length > 1 ? parts[parts.length - 1] : code;

                  try {
                    const response = await fetch(`${window.BASE_PATH}/api/dewey/path?code=${encodeURIComponent(finalCode)}`, {
                      credentials: 'same-origin'
                    });
                    if (response.ok) {
                      const pathItems = await response.json();
                      if (Array.isArray(pathItems) && pathItems.length > 0) {
                        codeEl.textContent = pathItems.map(item => item.code).join(' > ');
                        nameEl.textContent = '— ' + pathItems.map(item => item.name).join(' > ');
                        return;
                      }
                    }
                  } catch (e) {
                    console.error('Dewey path fetch error:', e);
                  }
                })();
                </script>
              </dd>
            </div>
            <?php
              $scCod = (string)($libro['scaffale_codice'] ?? '');
              $scNome = (string)($libro['scaffale_nome'] ?? '');
              $msLvl = (string)($libro['mensola_livello'] ?? '');
              $posProgressiva = (int)($libro['posizione_progressiva'] ?? 0);
              $posCollocation = (string)($libro['collocazione'] ?? '');
              $posLabel = '';
              if ($posCollocation !== '') {
                $posLabel = $posCollocation;
              } elseif ($scCod !== '') {
                $parts = ['['.$scCod.']'];
                if ($scNome !== '') { $parts[] = $scNome; }
                if ($msLvl !== '') { $parts[] = __('Mensola').' '.$msLvl; }
                if ($posProgressiva > 0) { $parts[] = __('Pos').' '.str_pad((string)$posProgressiva, 2, '0', STR_PAD_LEFT); }
                $posLabel = implode(' — ', $parts);
              }
            ?>
            <div class="sm:col-span-2">
              <dt class="text-xs uppercase text-gray-500"><?= __("Collocazione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo $posLabel !== '' ? App\Support\HtmlHelper::e($posLabel) : __('Non specificato'); ?></dd>
            </div>
            <?php if (!empty($libro['numero_inventario'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Numero inventario") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e($libro['numero_inventario']); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['parole_chiave'])): ?>
            <div class="sm:col-span-2">
              <dt class="text-xs uppercase text-gray-500"><?= __("Parole chiave") ?></dt>
              <dd class="text-gray-900 font-medium">
                <?php
                  $keywords = array_map('trim', explode(',', $libro['parole_chiave']));
                  foreach ($keywords as $keyword):
                    if (empty($keyword)) continue;
                ?>
                  <a href="<?= htmlspecialchars(url('/admin/books?keywords=' . urlencode($keyword)), ENT_QUOTES, 'UTF-8') ?>"
                     class="inline-flex items-center px-2 py-1 mr-2 mb-2 text-xs bg-gray-100 text-gray-700 hover:bg-gray-200 rounded-full transition-colors">
                    <i class="fas fa-tag mr-1"></i><?php echo App\Support\HtmlHelper::e($keyword); ?>
                  </a>
                <?php endforeach; ?>
              </dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['stato'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Stato") ?></dt>
              <dd>
                <?php $st = strtolower((string)($libro['stato'])); $cls = 'bg-gray-100 text-gray-800';
                  if ($st === 'disponibile') $cls = 'bg-green-500 text-white';
                  elseif (in_array($st, ['prestato','in_ritardo'])) $cls = 'bg-red-100 text-red-800';
                  elseif (in_array($st, ['danneggiato','perso'])) $cls = 'bg-yellow-100 text-yellow-800'; ?>
                <span class="px-2 py-1 text-xs font-medium rounded-full <?php echo $cls; ?>"><?php echo App\Support\HtmlHelper::e(translate_book_status((string)($libro['stato'] ?? ''))); ?></span>
              </dd>
            </div>
            <?php endif; ?>
            <?php
              $isSafeUrl = static function (?string $u): bool {
                  $u = trim((string) $u);
                  return $u !== '' && preg_match('#^(https?://|/(?!/))#i', $u) === 1;
              };
              $normalizeHref = static function (string $u): string {
                  $u = trim($u);
                  return preg_match('#^https?://#i', $u) === 1 ? $u : url($u);
              };
            ?>
            <?php if ($isSafeUrl($libro['file_url'] ?? null)): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("File") ?></dt>
              <dd><a class="inline-flex items-center gap-1 px-3 py-2 text-xs font-medium rounded-lg bg-gray-800 text-white hover:bg-gray-700 transition-colors" href="<?php echo htmlspecialchars($normalizeHref((string) $libro['file_url']), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener"><i class="fas fa-file-alt"></i> <?= __("Apri") ?></a></dd>
            </div>
            <?php endif; ?>
            <?php if ($isSafeUrl($libro['audio_url'] ?? null)): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Audio") ?></dt>
              <dd>
                <button type="button" id="btn-admin-audio-toggle"
                  aria-controls="admin-audio-player"
                  aria-expanded="false"
                  class="inline-flex items-center gap-1 px-3 py-2 text-xs font-medium rounded-lg bg-gray-800 text-white hover:bg-gray-700 transition-colors">
                  <i class="fas fa-headphones"></i> <span><?= __("Ascolta") ?></span>
                </button>
                <div id="admin-audio-player" class="hidden mt-2">
                  <audio controls preload="metadata" style="height:32px; max-width:280px;">
                    <source src="<?php echo htmlspecialchars($normalizeHref((string) $libro['audio_url']), ENT_QUOTES, 'UTF-8'); ?>">
                  </audio>
                </div>
                <script<?= csp_nonce_attr() ?>>
                (function() {
                  var btn = document.getElementById('btn-admin-audio-toggle');
                  var player = document.getElementById('admin-audio-player');
                  if (!btn || !player) return;
                  var closeLabel = <?= json_encode(__("Chiudi"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                  var openLabel = <?= json_encode(__("Ascolta"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                  btn.addEventListener('click', function() {
                    var hidden = player.classList.contains('hidden');
                    if (hidden) {
                      player.classList.remove('hidden');
                      btn.querySelector('span').textContent = closeLabel;
                      btn.setAttribute('aria-expanded', 'true');
                    } else {
                      player.classList.add('hidden');
                      player.querySelector('audio').pause();
                      btn.querySelector('span').textContent = openLabel;
                      btn.setAttribute('aria-expanded', 'false');
                    }
                  });
                })();
                </script>
              </dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['created_at'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Data creazione") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(format_date($libro['created_at'], true, '/')); ?></dd>
            </div>
            <?php endif; ?>
            <?php if (!empty($libro['updated_at'])): ?>
            <div>
              <dt class="text-xs uppercase text-gray-500"><?= __("Ultima modifica") ?></dt>
              <dd class="text-gray-900 font-medium"><?php echo App\Support\HtmlHelper::e(format_date($libro['updated_at'], true, '/')); ?></dd>
            </div>
            <?php endif; ?>
          </dl>
        </div>
      </div>

      <!-- Description -->
      <?php if (!empty($libro['descrizione'])): ?>
      <div class="pk-book-record__description card">
        <div class="card-header">
          <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas <?= $isMusic ? 'fa-music' : 'fa-align-left' ?> text-gray-900"></i>
            <?= \App\Support\MediaLabels::label('descrizione', $libro['formato'] ?? null, $libro['tipo_media'] ?? null) ?>
          </h2>
        </div>
        <div class="card-body">
          <div class="prose prose-sm max-w-none text-gray-700">
            <?php if ($isMusic): ?>
              <?php
              $descText = preg_replace('/<br\s*\/?>/i', "\n", $libro['descrizione']);
              $descText = preg_replace('/<\/(?:p|div|li|h[1-6])>/i', "\n", (string) $descText);
              $descText = strip_tags((string) $descText);
              ?>
              <?= \App\Support\MediaLabels::formatTracklist($descText) ?>
            <?php else: ?>
              <?php echo App\Support\HtmlHelper::bookDescription($libro['descrizione']); ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <?php if (!empty($libro['note_varie'])): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-sticky-note text-gray-900"></i>
            <?= __("Note") ?>
          </h2>
        </div>
        <div class="card-body text-gray-700">
          <?php echo App\Support\HtmlHelper::e($libro['note_varie']); ?>
        </div>
      </div>
      <?php endif; ?>

      <?php
      // LibraryThing fields section - Only if plugin is installed and fields are visible
      if (!empty($libraryThingInstalled)) {
          $ltVisibility = [];
          if (!empty($libro['lt_fields_visibility'])) {
              $ltVisibility = json_decode($libro['lt_fields_visibility'], true) ?: [];
          }

          // Get visible fields that have values
          $ltFields = \App\Support\LibraryThingInstaller::getLibraryThingFields();
          $visibleFields = [];
          foreach ($ltVisibility as $fieldName => $isVisible) {
              // Skip if not visible, not a valid field, or private_comment
              if (!$isVisible || !isset($ltFields[$fieldName]) || $fieldName === 'private_comment') {
                  continue;
              }

              // Check if field exists and has a non-null, non-empty-string value
              if (!array_key_exists($fieldName, $libro)) {
                  continue;
              }

              $value = $libro[$fieldName];

              // Skip null values
              if ($value === null) {
                  continue;
              }

              // Skip empty strings, but allow numeric 0
              if (is_string($value) && trim($value) === '') {
                  continue;
              }

              $visibleFields[$fieldName] = [
                  'label' => $ltFields[$fieldName],
                  'value' => $value
              ];
          }

          if (!empty($visibleFields)):
      ?>
      <div class="card">
        <div class="card-header">
          <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-cloud text-gray-900"></i>
            <?= __("Informazioni LibraryThing") ?>
          </h2>
        </div>
        <div class="card-body">
          <dl class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-4">
            <?php foreach ($visibleFields as $fieldName => $field): ?>
              <div>
                <dt class="text-xs uppercase text-gray-500 mb-1"><?= App\Support\HtmlHelper::e($field['label']) ?></dt>
                <dd class="text-gray-900">
                  <?php
                  // Special formatting for different field types
                  if ($fieldName === 'rating') {
                      // Show star rating (clamp to 1-5 range)
                      $rating = max(1, min(5, (int)$field['value']));
                      echo '<span class="text-yellow-500">';
                      echo str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
                      echo '</span>';
                      echo ' <span class="text-gray-600">(' . $rating . '/5)</span>';
                  } elseif ($fieldName === 'review' || $fieldName === 'comment') {
                      // Multi-line text
                      echo '<div class="prose prose-sm max-w-none">' . App\Support\HtmlHelper::sanitizeHtml(nl2br($field['value'], false)) . '</div>';
                  } elseif (in_array($fieldName, ['entry_date', 'date_started', 'date_read', 'lending_start', 'lending_end'])) {
                      // Date formatting
                      echo App\Support\HtmlHelper::e(format_date($field['value'], false, '/'));
                  } elseif ($fieldName === 'value') {
                      // Currency
                      echo '<span class="font-medium">€ ' . number_format((float)$field['value'], 2, ',', '.') . '</span>';
                  } elseif ($fieldName === 'lending_status') {
                      // Status badge
                      $statusColors = [
                          'on loan' => 'bg-red-100 text-red-800',
                          'returned' => 'bg-green-100 text-green-800',
                          'overdue' => 'bg-orange-100 text-orange-800'
                      ];
                      $colorClass = $statusColors[$field['value']] ?? 'bg-gray-100 text-gray-800';
                      echo '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ' . $colorClass . '">';
                      echo App\Support\HtmlHelper::e($field['value']);
                      echo '</span>';
                  } else {
                      // Default: simple text
                      echo App\Support\HtmlHelper::e($field['value']);
                  }
                  ?>
                </dd>
              </div>
            <?php endforeach; ?>
          </dl>
        </div>
      </div>
      <?php
          endif;
      }
      ?>
    </div>
  </div>

  <?php if (!empty($activeReservations) && !$isCatalogueMode): ?>
  <div class="mt-6">
    <div class="card">
      <div class="card-header flex items-center justify-between">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-calendar-check text-gray-900"></i>
          <?= __("Prenotazioni attive (slot libro)") ?>
        </h2>
        <span class="text-sm text-gray-600"><?= count($activeReservations); ?> <?= __n('prenotazione', 'prenotazioni', count($activeReservations)) ?></span>
      </div>
      <div class="card-body p-0">
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-gray-200 pk-stack-table">
            <thead class="bg-gray-50">
              <tr>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Utente") ?></th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Inizio") ?></th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Fine") ?></th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Scadenza prenotazione") ?></th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Coda") ?></th>
              </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
              <?php foreach ($activeReservations as $res): ?>
              <tr class="hover:bg-gray-50 transition-colors">
                <td class="px-6 py-4 whitespace-nowrap text-sm">
                  <div class="text-gray-900 font-medium">
                    <?php echo App\Support\HtmlHelper::e(trim(($res['nome'] ?? '').' '.($res['cognome'] ?? ''))); ?>
                  </div>
                  <?php if (!empty($res['email'])): ?>
                    <div class="text-gray-500 text-xs"><?php echo App\Support\HtmlHelper::e($res['email']); ?></div>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php echo $res['data_inizio_richiesta'] ? App\Support\HtmlHelper::e(format_date($res['data_inizio_richiesta'], false, '/')) : '—'; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php
                    $endDate = $res['data_fine_richiesta'] ?: ($res['data_scadenza_prenotazione'] ? substr($res['data_scadenza_prenotazione'], 0, 10) : null);
                    echo $endDate ? App\Support\HtmlHelper::e(format_date($endDate, false, '/')) : '—';
                  ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php echo !empty($res['data_scadenza_prenotazione']) ? App\Support\HtmlHelper::e(format_date($res['data_scadenza_prenotazione'], false, '/')) : '—'; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php echo (int)($res['queue_position'] ?? 1); ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Copies Section (always shown so copies can be added even to a book with none) -->
  <?php $copie = $copie ?? []; ?>
  <div class="mt-6" id="physical-copies">
    <div class="card">
      <div class="card-header flex items-center justify-between gap-4 flex-wrap">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-clone text-gray-900"></i>
          <?= __("Copie Fisiche") ?>
          <span class="ml-2 text-sm font-normal text-gray-500">
            (<?php echo count($copie); ?> <?= __n('copia', 'copie', count($copie)) ?>)
            <?php if (isset($libro['copie_totali']) || isset($libro['copie_disponibili'])): ?>
              <?php if (isset($libro['copie_totali'])): ?>
                <span class="mx-2">•</span>
                <?= __("Copie in circolazione") ?>: <strong><?php echo (int)$libro['copie_totali']; ?></strong>
              <?php endif; ?>
              <?php if (isset($libro['copie_disponibili'])): ?>
                <span class="mx-2">•</span>
                <?= __("Copie disponibili") ?>: <strong class="<?php echo (int)$libro['copie_disponibili'] > 0 ? 'text-green-600' : 'text-red-600'; ?>"><?php echo (int)$libro['copie_disponibili']; ?></strong>
              <?php endif; ?>
            <?php endif; ?>
          </span>
        </h2>
        <div class="flex items-center gap-2 flex-wrap">
          <button type="button" data-pk-action="book-copy-add"
                  class="inline-flex min-h-11 items-center gap-2 px-4 py-2.5 bg-gray-800 text-white text-sm rounded hover:bg-gray-900 transition-colors font-medium">
            <i class="fas fa-plus"></i><?= __("Aggiungi copie") ?>
          </button>
          <?php if (!empty($copie)): ?>
          <a href="<?= htmlspecialchars(url('/admin/books/' . (int)$libro['id'] . '/copy-labels-pdf'), ENT_QUOTES, 'UTF-8') ?>"
             target="_blank" rel="noopener"
             class="inline-flex items-center gap-2 px-3 py-1.5 bg-gray-800 text-white text-sm rounded-lg hover:bg-gray-900 transition-colors font-medium">
            <i class="fas fa-tags"></i><?= __("Stampa etichette copie") ?>
          </a>
          <?php endif; ?>
        </div>
      </div>
      <div class="card-body p-0">
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-gray-200 pk-stack-table">
            <thead class="bg-gray-50">
              <tr>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Inventario") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Stato") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("ID Prestito") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Utente") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Scadenza") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Note") ?></th>
                <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Azioni") ?></th>
              </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
              <?php if (empty($copie)): ?>
              <tr>
                <td colspan="7" class="px-6 py-8 text-center text-sm text-gray-500">
                  <i class="fas fa-clone text-gray-300 text-2xl mb-2 block"></i>
                  <?= __("Nessuna copia fisica registrata.") ?>
                  <?= __("Usa \"Aggiungi copie\" per crearne una o più e impostarne lo stato.") ?>
                </td>
              </tr>
              <?php endif; ?>
              <?php foreach ($copie as $copia): ?>
              <tr class="hover:bg-gray-50 transition-colors">
                <td class="px-6 py-4 whitespace-nowrap">
                  <div class="text-sm font-medium text-gray-900">
                    <i class="fas fa-barcode mr-2 text-gray-400"></i>
                    <?php echo App\Support\HtmlHelper::e($copia['numero_inventario']); ?>
                  </div>
                </td>
                <td class="px-6 py-4 whitespace-nowrap">
                  <?php
                  // Determine effective status based on loan state and dates
                  // This handles display even if copy.stato wasn't properly updated
                  $rawCopiaStatus = strtolower($copia['stato'] ?? '');
                  $loanStatus = $copia['prestito_stato'] ?? null;
                  $loanStartDate = $copia['data_prestito'] ?? null;
                  $todayDate = date('Y-m-d');

                  // Priority: show loan-based status if there's an active loan
                  if ($loanStatus) {
                      // Determine effective status based on loan state
                      if ($loanStatus === 'da_ritirare') {
                          $effectiveStatus = 'da_ritirare';
                          $effectiveLabel = __('Da Ritirare');
                          $effectiveClass = 'bg-amber-100 text-amber-800';
                      } elseif ($loanStatus === 'prenotato') {
                          // Scheduled loan (future or today waiting activation)
                          $effectiveStatus = 'prenotato';
                          $effectiveLabel = __('Prenotato');
                          $effectiveClass = 'bg-purple-100 text-purple-800';
                      } elseif (!empty($copia['is_overdue'])) {
                          $effectiveStatus = 'in_ritardo';
                          $effectiveLabel = __('In ritardo');
                          $effectiveClass = 'bg-red-100 text-red-800';
                      } else {
                          // in_corso - actively borrowed
                          $effectiveStatus = 'prestato';
                          $effectiveLabel = __('Prestato');
                          $effectiveClass = 'bg-red-100 text-red-800';
                      }
                  } else {
                      // No active loan - use copy's stored status
                      $effectiveStatus = $rawCopiaStatus;
                      $copiaStatusLabels = [
                          'disponibile' => __('Disponibile'),
                          'prestato'    => __('Prestato'),
                          'prenotato'   => __('Prenotato'),
                          'manutenzione' => __('In manutenzione'),
                          'in_restauro' => __('In restauro'),
                          'perso'       => __('Perso'),
                          'danneggiato' => __('Danneggiato'),
                          'in_trasferimento' => __('In trasferimento'),
                      ];
                      $copiaStatusClasses = [
                          'disponibile' => 'bg-green-100 text-green-800',
                          'prestato'    => 'bg-red-100 text-red-800',
                          'prenotato'   => 'bg-purple-100 text-purple-800',
                          'manutenzione' => 'bg-yellow-100 text-yellow-800',
                          'in_restauro' => 'bg-indigo-100 text-indigo-800',
                          'perso'       => 'bg-gray-100 text-gray-800',
                          'danneggiato' => 'bg-orange-100 text-orange-800',
                          'in_trasferimento' => 'bg-blue-100 text-blue-800',
                      ];
                      $effectiveLabel = $copiaStatusLabels[$effectiveStatus] ?? ucfirst($effectiveStatus);
                      $effectiveClass = $copiaStatusClasses[$effectiveStatus] ?? 'bg-gray-100 text-gray-800';
                  }
                  ?>
                  <span class="px-2 py-1 text-xs font-medium rounded-full <?php echo $effectiveClass; ?>">
                    <?php echo App\Support\HtmlHelper::e($effectiveLabel); ?>
                  </span>
                  <?php if ($effectiveStatus === 'prenotato' && $loanStartDate): ?>
                  <div class="text-xs text-purple-600 mt-1">
                    <i class="fas fa-calendar-alt mr-1"></i>
                    <?= __('Dal') ?> <?php echo App\Support\HtmlHelper::e(format_date($loanStartDate, false, '/')); ?>
                  </div>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php if (!empty($copia['prestito_id'])): ?>
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                      <i class="fas fa-book-reader mr-1"></i>
                      #<?php echo (int)$copia['prestito_id']; ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-400">-</span>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm">
                  <?php if ($isAdminOrStaff && !empty($copia['utente_nome'])): ?>
                    <div class="text-gray-900">
                      <?php echo App\Support\HtmlHelper::e($copia['utente_nome'] . ' ' . $copia['utente_cognome']); ?>
                    </div>
                    <div class="text-gray-500 text-xs">
                      <?php echo App\Support\HtmlHelper::e($copia['utente_email']); ?>
                    </div>
                  <?php else: ?>
                    <span class="text-gray-400">-</span>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php if (!empty($copia['data_scadenza'])): ?>
                    <?php
                    $isScaduto = !empty($copia['is_overdue']);
                    ?>
                    <span class="<?php echo $isScaduto ? 'text-red-600 font-semibold' : ''; ?>">
                      <?= htmlspecialchars(format_date($copia['effective_due_at'] ?? $copia['data_scadenza'], false, '/'), ENT_QUOTES, 'UTF-8') ?>
                      <?php if ($isScaduto): ?>
                        <i class="fas fa-exclamation-triangle ml-1"></i>
                      <?php endif; ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-400">-</span>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 text-sm text-gray-500">
                  <?php if ((int) ($copia['solo_consultazione'] ?? 0) === 1 && \App\Support\Features::enabled('consultation_only')): ?>
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 mr-1" data-testid="copy-consultation-badge"><i class="fas fa-eye mr-1"></i><?= __("Solo consultazione") ?></span>
                  <?php endif; ?>
                  <?php echo App\Support\HtmlHelper::e($copia['note'] ?? '-'); ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                  <div class="flex flex-wrap items-center justify-start md:justify-end gap-2">
                    <a href="<?= htmlspecialchars(url('/admin/books/' . (int) $libro['id'] . '/copy-labels-pdf?copy_id=' . (int) $copia['id']), ENT_QUOTES, 'UTF-8') ?>"
                       target="_blank" rel="noopener" class="btn-icon btn-secondary text-gray-700 hover:text-gray-900 transition-colors"
                       title="<?= htmlspecialchars(__('Stampa etichetta'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Stampa etichetta'), ENT_QUOTES, 'UTF-8') ?>">
                      <i class="fas fa-print"></i>
                    </a>
                    <?php
                    // Allow editing if no active loan OR if loan is da_ritirare/prenotato (book still at library)
                    // Only block editing when book is physically with the user (in_corso, in_ritardo)
                    $loanStatusVal = $copia['prestito_stato'] ?? null;
                    $bookAtLibrary = in_array($loanStatusVal, ['da_ritirare', 'prenotato'], true);
                    $canEdit = empty($copia['prestito_id']) || $bookAtLibrary;
                    $canDelete = $canEdit && in_array($rawCopiaStatus, ['perso', 'danneggiato', 'manutenzione', 'in_restauro', 'in_trasferimento'], true);
                    ?>
                    <?php if (array_key_exists('solo_consultazione', $copia) && \App\Support\Features::enabled('consultation_only')): $copyConsultation = (int) $copia['solo_consultazione'] === 1; ?>
                    <form method="post" action="<?= htmlspecialchars(url('/admin/books/copies/' . (int) $copia['id'] . '/consultation'), ENT_QUOTES, 'UTF-8') ?>" class="inline">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="solo_consultazione" value="<?= $copyConsultation ? '0' : '1' ?>">
                      <button type="submit" class="btn-icon btn-secondary text-gray-700 hover:text-gray-900 transition-colors" data-testid="copy-consultation-toggle"
                              title="<?= htmlspecialchars($copyConsultation ? __('Rendi prestabile') : __('Riserva alla consultazione'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($copyConsultation ? __('Rendi prestabile') : __('Riserva alla consultazione'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fas <?= $copyConsultation ? 'fa-hand-holding' : 'fa-eye' ?>"></i>
                      </button>
                    </form>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                    <button type="button"
                            data-pk-action="book-copy-edit"
                            data-copy-id="<?php echo (int)$copia['id']; ?>"
                            data-copy-stato="<?php echo htmlspecialchars((string) ($copia['stato'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                            data-copy-note="<?php echo htmlspecialchars((string) ($copia['note'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                            class="btn-icon btn-secondary text-blue-600 hover:text-blue-900 transition-colors"
                            title="<?= htmlspecialchars(__("Modifica stato"), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__("Modifica stato"), ENT_QUOTES, 'UTF-8') ?>">
                      <i class="fas fa-edit"></i>
                    </button>
                    <?php endif; ?>
                    <?php if ($canDelete): ?>
                    <button type="button"
                            data-pk-action="book-copy-delete"
                            data-copy-id="<?php echo (int)$copia['id']; ?>"
                            data-copy-inventario="<?php echo htmlspecialchars((string) ($copia['numero_inventario'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                            class="btn-icon btn-danger-outline text-red-600 hover:text-red-900 transition-colors"
                            title="<?= htmlspecialchars(__("Elimina copia"), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__("Elimina copia"), ENT_QUOTES, 'UTF-8') ?>">
                      <i class="fas fa-trash"></i>
                    </button>
                    <?php endif; ?>
                    <?php if (!$canEdit): ?>
                    <?php
                    // Show actual status instead of generic "In prestito"
                    // Use explicit fallback to surface unexpected values during testing.
                    // Divergenza voluta da translate_loan_status(): qui si descrive la
                    // COPIA fisica ("In prestito" = è fuori), non lo stato del prestito.
                    $statusText = match($loanStatusVal) {
                        'in_corso' => __('In prestito'),
                        'in_ritardo' => __('In ritardo'),
                        default => __('Stato sconosciuto')
                    };
                    ?>
                    <span class="text-gray-400 text-xs"><?= $statusText ?></span>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <!-- Loan History Section -->
  <?php if (!empty($parentWork)): ?>
  <div class="mt-6">
    <div class="card border-gray-200">
      <div class="card-body">
        <p class="text-sm text-gray-600">
          <i class="fas fa-layer-group text-gray-500 mr-1"></i>
          <?= sprintf(__("Questo libro è il volume %s dell'opera"), '<strong>' . (int) $parentWork['numero_volume'] . '</strong>') ?>
          <a href="<?= htmlspecialchars(url('/admin/books/' . (int)$parentWork['id']), ENT_QUOTES, 'UTF-8') ?>" class="text-gray-900 hover:underline font-semibold">
            <?= App\Support\HtmlHelper::e($parentWork['titolo']) ?>
          </a>
        </p>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!empty($volumes)): ?>
  <div class="mt-6">
    <div class="card">
      <div class="card-header">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-layer-group text-gray-500"></i>
          <?= __("Volumi di quest'opera") ?>
          <span class="ml-2 text-sm font-normal text-gray-500">(<?= count($volumes) ?> <?= __n('volume', 'volumi', count($volumes)) ?>)</span>
        </h2>
      </div>
      <div class="card-body p-0">
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-gray-200 pk-stack-table">
            <thead class="bg-gray-50">
              <tr>
                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">#</th>
                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase"><?= __("Titolo") ?></th>
                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase"><?= __("Autore") ?></th>
                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">ISBN</th>
                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase"></th>
              </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
              <?php foreach ($volumes as $vol): ?>
              <tr class="hover:bg-gray-50">
                <td class="px-4 py-2 text-sm font-semibold text-gray-900"><?= (int) $vol['numero_volume'] ?></td>
                <td class="px-4 py-2 text-sm">
                  <a href="<?= htmlspecialchars(url('/admin/books/' . (int)$vol['id']), ENT_QUOTES, 'UTF-8') ?>" class="text-gray-900 hover:underline">
                    <?= App\Support\HtmlHelper::e($vol['titolo_volume'] ?: $vol['titolo']) ?>
                  </a>
                </td>
                <td class="px-4 py-2 text-sm text-gray-600"><?= App\Support\HtmlHelper::e($vol['autore'] ?? '') ?></td>
                <td class="px-4 py-2 text-sm text-gray-500"><?= App\Support\HtmlHelper::e(($vol['isbn13'] ?? '') ?: ($vol['isbn10'] ?? '')) ?></td>
                <td class="px-4 py-2 text-sm text-right">
                  <button type="button" data-pk-action="book-volume-remove" data-opera-id="<?= (int)$libro['id'] ?>" data-volume-id="<?= (int)$vol['id'] ?>" class="btn-icon btn-secondary text-red-500 hover:text-red-700 text-xs" title="<?= htmlspecialchars(__('Rimuovi'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Rimuovi'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fas fa-times"></i>
                  </button>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <div class="pt-4 border-t border-gray-200 p-3 text-center">
        <button type="button" data-pk-action="book-volume-add" data-opera-id="<?= (int)$libro['id'] ?>" class="text-sm text-gray-900 hover:text-gray-700 font-medium">
          <i class="fas fa-plus mr-1"></i> <?= __("Aggiungi volume") ?>
        </button>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if (empty($volumes) && empty($parentWork)): ?>
  <div class="mt-6 border-t border-gray-200 pt-4">
    <p class="text-sm text-gray-600 mb-2 max-w-3xl">
      <?= __("Un'opera multi-volume raggruppa più libri già in catalogo come volumi di un'unica opera (es. una trilogia o un'enciclopedia in più tomi).") ?>
    </p>
    <button type="button" data-pk-action="book-volume-add" data-opera-id="<?= (int)$libro['id'] ?>" class="inline-flex items-center py-3 text-sm text-gray-900 hover:text-gray-700 font-medium">
      <i class="fas fa-layer-group mr-1"></i> <?= __("Configura come opera multi-volume") ?>
    </button>
  </div>
  <?php endif; ?>

  <?php if ($isAdminOrStaff && !empty($loanHistory) && count($loanHistory) > 0 && !$isCatalogueMode): ?>
  <div class="mt-6">
    <div class="card">
      <div class="card-header">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-history text-gray-900"></i>
          <?= __("Storico Prestiti") ?>
          <span class="ml-2 text-sm font-normal text-gray-500">(<?php echo count($loanHistory); ?> <?= __("prestiti totali") ?>)</span>
        </h2>
      </div>
      <div class="card-body p-0">
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-gray-200 pk-stack-table">
            <thead class="bg-gray-50">
              <tr>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Utente") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Data Prestito") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Scadenza") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Restituzione") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Stato") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Rinnovi") ?></th>
                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"><?= __("Operatore") ?></th>
              </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
              <?php foreach ($loanHistory as $loan): ?>
              <tr class="hover:bg-gray-50 transition-colors">
                <td class="px-6 py-4 whitespace-nowrap">
                  <div class="flex items-center">
                    <div>
                      <div class="text-sm font-medium text-gray-900">
                        <a href="<?= htmlspecialchars(url('/admin/users/details/' . (int)$loan['utente_id']), ENT_QUOTES, 'UTF-8') ?>" class="hover:text-blue-600 transition-colors">
                          <?php echo App\Support\HtmlHelper::e($loan['utente_nome'] . ' ' . $loan['utente_cognome']); ?>
                        </a>
                      </div>
                      <?php if (!empty($loan['utente_email'])): ?>
                      <div class="text-xs text-gray-500"><?php echo App\Support\HtmlHelper::e($loan['utente_email']); ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <i class="fas fa-calendar-alt text-gray-400 mr-1"></i>
                  <?php echo App\Support\HtmlHelper::e(format_date($loan['data_prestito'], false, '/')); ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm">
                  <?php
                    $isOverdue = !empty($loan['is_overdue']);
                  ?>
                  <span class="<?php echo $isOverdue ? 'text-red-600 font-semibold' : 'text-gray-900'; ?>">
                    <i class="fas fa-calendar-times text-gray-400 mr-1"></i>
                    <?php echo htmlspecialchars(format_date($loan['effective_due_at'] ?? $loan['data_scadenza'], false, '/'), ENT_QUOTES, 'UTF-8'); ?>
                  </span>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php if (!empty($loan['data_restituzione'])): ?>
                    <i class="fas fa-check-circle text-green-500 mr-1"></i>
                    <?php echo App\Support\HtmlHelper::e(format_date($loan['data_restituzione'], false, '/')); ?>
                  <?php else: ?>
                    <span class="text-gray-400 italic"><?= __("In corso") ?></span>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap">
                  <?php // Badge canonico degli stati prestito (#333): partial condiviso. ?>
                  <?= loan_status_badge((string) ($loan['stato'] ?? '')); ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                  <?php if ((int)$loan['renewals'] > 0): ?>
                    <span class="inline-flex items-center px-2 py-0.5 rounded bg-gray-100 text-gray-800">
                      <i class="fas fa-redo-alt mr-1"></i>
                      <?php echo (int)$loan['renewals']; ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-400">-</span>
                  <?php endif; ?>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                  <?php if (!empty($loan['staff_nome'])): ?>
                    <i class="fas fa-user text-gray-400 mr-1"></i>
                    <?php echo App\Support\HtmlHelper::e($loan['staff_nome'] . ' ' . $loan['staff_cognome']); ?>
                  <?php else: ?>
                    <span class="text-gray-400">-</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php if (!empty($loan['note'])): ?>
              <tr class="bg-gray-50">
                <td colspan="7" class="px-6 py-3">
                  <div class="text-xs text-gray-600">
                    <i class="fas fa-comment text-gray-400 mr-1"></i>
                    <span class="font-medium"><?= __("Note") ?>:</span> <?php echo App\Support\HtmlHelper::e($loan['note']); ?>
                  </div>
                </td>
              </tr>
              <?php endif; ?>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Copy Availability Calendar (hidden in catalogue mode - no loans) -->
  <?php if (!empty($copie) && count($copie) > 0 && !$isCatalogueMode): ?>
  <div class="mt-6">
    <div class="card">
      <div class="card-header">
        <h2 class="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-calendar-alt text-gray-900"></i>
          <?= __("Calendario Disponibilità") ?>
          <span class="ml-2 text-sm font-normal text-gray-500">
            (<?= __("visualizzazione per copia") ?>)
          </span>
        </h2>
      </div>
      <div class="card-body">
        <!-- Status Legend -->
        <div style="display: flex; flex-wrap: wrap; gap: 1.5rem; margin-bottom: 1rem; font-size: 0.875rem;">
          <div style="display: flex; align-items: center; gap: 0.5rem;">
            <span style="width: 16px; height: 16px; border-radius: 4px; background-color: #FFFFFF; border: 1px solid #D1D5DB;"></span>
            <span style="color: #4B5563;"><?= __("Disponibile") ?></span>
          </div>
          <div style="display: flex; align-items: center; gap: 0.5rem;">
            <span style="width: 16px; height: 16px; border-radius: 4px; background-color: #E9D5FF; border: 1px solid #A855F7;"></span>
            <span style="color: #4B5563;"><?= __("Prenotato") ?></span>
          </div>
          <div style="display: flex; align-items: center; gap: 0.5rem;">
            <span style="width: 16px; height: 16px; border-radius: 4px; background-color: #FECACA; border: 1px solid #EF4444;"></span>
            <span style="color: #4B5563;"><?= __("In prestito") ?></span>
          </div>
          <div style="display: flex; align-items: center; gap: 0.5rem;">
            <span style="width: 16px; height: 16px; border-radius: 4px; background-color: #FEF08A; border: 1px solid #EAB308;"></span>
            <span style="color: #4B5563;"><?= __("In ritardo") ?></span>
          </div>
        </div>

        <!-- Copy Legend -->
        <div style="display: flex; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.5rem; padding: 1rem; background-color: #F9FAFB; border-radius: 0.5rem;">
          <?php foreach ($copie as $idx => $cal_copia): ?>
          <div style="display: flex; align-items: center; gap: 0.5rem;">
            <span style="width: 12px; height: 12px; border-radius: 50%; background-color: <?php echo ['#3B82F6', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#06B6D4', '#84CC16'][$idx % 8]; ?>;"></span>
            <span style="font-size: 0.875rem; font-weight: 500; color: #374151;"><?php echo App\Support\HtmlHelper::e($cal_copia['numero_inventario']); ?></span>
            <?php
            $calCopiaStatus = $cal_copia['prestito_stato'] ?? null;
            $calLoanStart = $cal_copia['data_prestito'] ?? null;
            $calLoanEnd = $cal_copia['data_scadenza'] ?? null;
            $calToday = date('Y-m-d');
            if ($calCopiaStatus === 'prenotato' && $calLoanStart > $calToday):
            ?>
            <span style="font-size: 0.75rem; color: #7C3AED;">
              (<?= __("Prenotato") ?> <?php echo format_date_short($calLoanStart); ?> - <?php echo format_date_short($calLoanEnd); ?>)
            </span>
            <?php elseif (in_array($calCopiaStatus, ['in_corso', 'in_ritardo'])): ?>
            <span style="font-size: 0.75rem; color: #DC2626;">
              (<?= __("In prestito fino al") ?> <?php echo format_date_short($calLoanEnd); ?>)
            </span>
            <?php else: ?>
            <span style="font-size: 0.75rem; color: #16A34A;">(<?= __("Disponibile") ?>)</span>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Calendar Container (FullCalendar like dashboard) -->
        <div id="copy-availability-calendar" class="min-h-[400px]"></div>
      </div>
    </div>
  </div>

  <!-- FullCalendar (same as dashboard) -->
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('fullcalendar.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
  <?php
  // Prepare calendar events for each copy's loan
  $copyColors = ['#3B82F6', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#06B6D4', '#84CC16'];
  $calendarEventsJson = [];

  $copyColorIndexes = [];
  foreach ($copie as $idx => $physicalCopy) {
      $copyColorIndexes[(int) $physicalCopy['id']] = $idx;
  }
  foreach (($copySchedule ?? []) as $cal_copia) {
      $idx = $copyColorIndexes[(int) $cal_copia['id']] ?? 0;
      $copyColor = $copyColors[$idx % 8];
      $inventario = $cal_copia['numero_inventario'] ?? '';

      // If this copy has an active loan, create an event
      if (!empty($cal_copia['prestito_stato']) && !empty($cal_copia['data_prestito'])) {
          $stato = $cal_copia['prestito_stato'];
          $startDate = substr((string)$cal_copia['data_prestito'], 0, 10);
          $endDate = !empty($cal_copia['data_scadenza'])
              ? substr((string)$cal_copia['data_scadenza'], 0, 10)
              : $startDate;
          // An overdue loan still occupies the physical copy until it is
          // returned. Do not draw it as if it ended on the missed due date.
          if ($stato === 'in_ritardo') {
              $endDate = max($endDate, \App\Support\DateHelper::today());
          }

          // Determine event color based on status
          $eventColor = match($stato) {
              'in_corso' => '#EF4444',       // Red - on loan
              'prenotato' => '#8B5CF6',      // Purple - reserved
              'in_ritardo' => '#F59E0B',     // Amber - overdue
              'pendente' => '#3B82F6',       // Blue - pending
              'da_ritirare' => '#F97316',    // Orange - ready for pickup
              default => $copyColor
          };

          // Etichetta canonica dello stato (translate_loan_status, #333): stessa
          // dicitura dei badge nella tabella prestiti di questa stessa pagina.
          $statusLabel = translate_loan_status((string) $stato);

          // FullCalendar expects end date to be exclusive, so add 1 day
          $endDateObj = new DateTime($endDate);
          $endDateObj->modify('+1 day');
          $endDateExclusive = $endDateObj->format('Y-m-d');

          $calendarEventsJson[] = [
              'id' => 'copy_' . $cal_copia['id'] . '_loan_' . $cal_copia['prestito_id'],
              'title' => $inventario . ' - ' . $statusLabel,
              'start' => $startDate,
              'end' => $endDateExclusive,
              'color' => $eventColor,
              'extendedProps' => [
                  'inventario' => $inventario,
                  'stato' => $stato,
                  'statusLabel' => $statusLabel,
                  'copyColor' => $copyColor
              ]
          ];
      }
  }
  ?>
  <script<?= csp_nonce_attr() ?>>
  // XSS protection helper
  function escapeHtml(str) {
      return String(str ?? '')
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;')
          .replace(/'/g, '&#039;');
  }

  // formatDateLocale and appLocale are defined globally in layout.php

  document.addEventListener('DOMContentLoaded', function() {
      const calendarEl = document.getElementById('copy-availability-calendar');
      if (calendarEl && typeof FullCalendar !== 'undefined') {
          // Detect mobile for responsive toolbar
          const isMobile = window.innerWidth < 768;

          const calendar = new FullCalendar.Calendar(calendarEl, {
              initialView: isMobile ? 'listWeek' : 'dayGridMonth',
              locale: '<?= strtolower(substr(\App\Support\I18n::getLocale(), 0, 2)) ?>',
              firstDay: <?= str_starts_with(\App\Support\I18n::getLocale(), 'en') ? 0 : 1 ?>,
              // Responsive toolbar: simpler on mobile
              headerToolbar: isMobile ? {
                  left: 'prev,next',
                  center: 'title',
                  right: 'listWeek,dayGridMonth'
              } : {
                  left: 'prev,next today',
                  center: 'title',
                  right: 'dayGridMonth,dayGridWeek,listWeek'
              },
              // The standard bundle ships no locale files, so these strings would
              // otherwise stay in English whatever `locale` says.
              noEventsText: <?= json_encode(__("Nessun evento da mostrare"), JSON_HEX_TAG) ?>,
              allDayText: <?= json_encode(__("Tutto il giorno"), JSON_HEX_TAG) ?>,
              moreLinkText: function (n) { return '+' + n + ' ' + <?= json_encode(__("altri"), JSON_HEX_TAG) ?>; },
              buttonText: {
                  today: <?= json_encode(__("Oggi"), JSON_HEX_TAG) ?>,
                  month: <?= json_encode(__("Mese"), JSON_HEX_TAG) ?>,
                  week: <?= json_encode(__("Settimana"), JSON_HEX_TAG) ?>,
                  list: <?= json_encode(__("Lista"), JSON_HEX_TAG) ?>
              },
              // Responsive settings
              handleWindowResize: true,
              contentHeight: 'auto',
              expandRows: true,
              // Better mobile experience
              dayMaxEvents: isMobile ? 2 : true, // Limit events per day on mobile
              moreLinkClick: 'popover', // Show popover instead of navigating
              events: <?= json_encode(
                  $calendarEventsJson,
                  JSON_UNESCAPED_UNICODE
                  | JSON_HEX_TAG
                  | JSON_HEX_AMP
                  | JSON_HEX_APOS
                  | JSON_HEX_QUOT
              ) ?>,
              eventClick: function(info) {
                  const props = info.event.extendedProps;
                  const start = info.event.start;
                  const end = info.event.end ? new Date(info.event.end.getTime() - 86400000) : start; // Subtract 1 day (exclusive end)

                  if (window.Swal) {
                      Swal.fire({
                          title: escapeHtml(info.event.title),
                          html: `
                              <div class="text-left">
                                  <p><strong>${escapeHtml(<?= json_encode(__("Copia"), JSON_HEX_TAG) ?>)}:</strong> ${escapeHtml(props.inventario)}</p>
                                  <p><strong>${escapeHtml(<?= json_encode(__("Stato"), JSON_HEX_TAG) ?>)}:</strong> ${escapeHtml(props.statusLabel)}</p>
                                  <p><strong>${escapeHtml(<?= json_encode(__("Dal"), JSON_HEX_TAG) ?>)}:</strong> ${escapeHtml(formatDateLocale(start))}</p>
                                  <p><strong>${escapeHtml(<?= json_encode(__("Al"), JSON_HEX_TAG) ?>)}:</strong> ${escapeHtml(formatDateLocale(end))}</p>
                              </div>
                          `,
                          icon: 'info',
                          confirmButtonText: <?= json_encode(__("Chiudi"), JSON_HEX_TAG) ?>
                      });
                  } else {
                      alert(`${escapeHtml(info.event.title)}\n${escapeHtml(props.statusLabel)}`);
                  }
              },
              eventDidMount: function(info) {
                  // Add tooltip with XSS protection
                  info.el.title = escapeHtml(info.event.title);
              }
          });
          calendar.render();
      }
  });
  </script>

  <style<?= csp_nonce_attr() ?>>
    /* FullCalendar custom styles for copy availability */
    #copy-availability-calendar .fc-event {
      cursor: pointer;
      padding: 2px 4px;
      border-radius: 4px;
      font-size: 0.75rem;
    }
    #copy-availability-calendar .fc-event-title {
      font-weight: 500;
    }
    #copy-availability-calendar .fc-daygrid-event {
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    /* Responsive styles for mobile */
    @media (max-width: 767px) {
      #copy-availability-calendar {
        min-height: 300px;
      }
      #copy-availability-calendar .fc-toolbar {
        flex-direction: column;
        gap: 0.5rem;
      }
      #copy-availability-calendar .fc-toolbar-chunk {
        display: flex;
        justify-content: center;
      }
      #copy-availability-calendar .fc-toolbar-title {
        font-size: 1rem;
      }
      #copy-availability-calendar .fc-button {
        padding: 0.25rem 0.5rem;
        font-size: 0.75rem;
      }
      #copy-availability-calendar .fc-daygrid-day-number {
        font-size: 0.75rem;
        padding: 2px 4px;
      }
      #copy-availability-calendar .fc-event {
        font-size: 0.65rem;
        padding: 1px 2px;
      }
      #copy-availability-calendar .fc-list-event-title {
        font-size: 0.8rem;
      }
    }
  </style>
  <?php endif; ?>

  <script<?= csp_nonce_attr() ?>>
    function confirmDeleteBook(e){
      if (window.Swal){
        e.preventDefault();
        Swal.fire({title: __('Sei sicuro?'), text: __('Questa azione non può essere annullata'), icon:'warning', showCancelButton:true, confirmButtonText: __('Elimina'), cancelButtonText: __('Annulla'), confirmButtonColor:'#d33'}).then(r=>{ if(r.isConfirmed) e.target.submit(); });
        return false;
      }
      return confirm(__('Eliminare il libro?'));
    }

    // Multi-volume management
    async function addVolumeModal(operaId) {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const { value: formData } = await Swal.fire({
        title: escapeHtml(__('Aggiungi volume')),
        html: '<div class="text-left">'
          + '<label class="block text-sm font-medium text-gray-700 mb-1">' + escapeHtml(__('Cerca libro')) + '</label>'
          + '<p class="text-sm text-gray-600 mb-2" style="margin-top:0">' + escapeHtml(__('Cerca un libro già in catalogo da collegare come volume.')) + '</p>'
          + '<input id="swal-volume-search" class="swal2-input" placeholder="' + escapeHtml(__('Titolo o ISBN...')) + '" style="margin:0;width:100%">'
          + '<div id="swal-volume-results" class="mt-2 max-h-40 overflow-y-auto text-sm"></div>'
          + '<input type="hidden" id="swal-volume-id" value="">'
          + '<label class="block text-sm font-medium text-gray-700 mt-3 mb-1">' + escapeHtml(__('Numero volume')) + '</label>'
          + '<input id="swal-volume-num" type="number" class="swal2-input" min="1" value="1" style="margin:0;width:100%">'
          + '</div>',
        showCancelButton: true,
        confirmButtonText: __('Aggiungi'),
        cancelButtonText: __('Annulla'),
        didOpen: () => {
          const input = document.getElementById('swal-volume-search');
          const resultsDiv = document.getElementById('swal-volume-results');
          let debounce;
          input.addEventListener('input', () => {
            document.getElementById('swal-volume-id').value = '';
            clearTimeout(debounce);
            debounce = setTimeout(async () => {
              const q = input.value.trim();
              if (q.length < 2) { resultsDiv.textContent = ''; return; }
              try {
                const resp = await fetch((window.BASE_PATH || '') + '/api/search/unified?q=' + encodeURIComponent(q) + '&limit=8');
                const data = await resp.json();
                const books = (Array.isArray(data) ? data : [])
                  .filter(item => item.type === 'book' && Number(item.id) !== Number(operaId));
                resultsDiv.textContent = '';
                if (books.length === 0) {
                  const p = document.createElement('p');
                  p.className = 'text-gray-400 py-2';
                  p.textContent = __('Nessun risultato');
                  resultsDiv.appendChild(p);
                  return;
                }
                for (const b of books) {
                  const row = document.createElement('div');
                  row.className = 'p-2 hover:bg-gray-50 cursor-pointer rounded flex justify-between items-center';
                  row.addEventListener('click', () => window.selectVolume(Number(b.id), row));
                  const title = document.createElement('span');
                  title.className = 'font-medium';
                  title.textContent = b.label || b.titolo || '';
                  const idBadge = document.createElement('span');
                  idBadge.className = 'text-xs text-gray-400';
                  idBadge.textContent = '#' + b.id;
                  row.appendChild(title);
                  row.appendChild(idBadge);
                  resultsDiv.appendChild(row);
                }
              } catch { resultsDiv.textContent = ''; }
            }, 300);
          });
        },
        preConfirm: () => {
          const volumeId = parseInt(document.getElementById('swal-volume-id').value);
          const numero = parseInt(document.getElementById('swal-volume-num').value) || 1;
          if (!volumeId) {
            Swal.showValidationMessage(__('Seleziona un libro'));
            return false;
          }
          return { volume_id: volumeId, numero_volume: numero };
        }
      });

      if (!formData) return;

      try {
        const resp = await fetch((window.BASE_PATH || '') + '/admin/books/volumes/add', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
          body: JSON.stringify({ opera_id: operaId, volume_id: formData.volume_id, numero_volume: formData.numero_volume })
        });
        const data = await resp.json();
        if (data.error) {
          await Swal.fire({ icon: 'error', title: __('Errore'), text: data.message });
        } else {
          await Swal.fire({ icon: 'success', title: __('Volume aggiunto'), timer: 1500, showConfirmButton: false });
          window.location.reload();
        }
      } catch (err) {
        await Swal.fire({ icon: 'error', title: __('Errore'), text: err.message });
      }
    }

    window.selectVolume = function(id, el) {
      document.getElementById('swal-volume-id').value = id;
      document.querySelectorAll('#swal-volume-results > div').forEach(function(d) { d.classList.remove('bg-gray-100'); });
      el.classList.add('bg-gray-100');
    };

    async function removeVolume(operaId, volumeId) {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const result = await Swal.fire({
        title: __('Rimuovi volume?'),
        text: __('Il libro non sarà eliminato, solo la relazione.'),
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: __('Rimuovi'),
        cancelButtonText: __('Annulla'),
        confirmButtonColor: '#d33'
      });
      if (!result.isConfirmed) return;

      try {
        const resp = await fetch((window.BASE_PATH || '') + '/admin/books/volumes/remove', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
          body: JSON.stringify({ opera_id: operaId, volume_id: volumeId })
        });
        const data = await resp.json();
        if (data.error) {
          await Swal.fire({ icon: 'error', title: __('Errore'), text: data.message });
        } else {
          await Swal.fire({ icon: 'success', title: __('Volume rimosso'), timer: 1500, showConfirmButton: false });
          window.location.reload();
        }
      } catch (err) {
        await Swal.fire({ icon: 'error', title: __('Errore'), text: err.message });
      }
    }

    function confirmRenewal(e){
      if (window.Swal){
        e.preventDefault();
        Swal.fire({
          title: __('Rinnova prestito?'),
          text: <?= json_encode(sprintf(__('La scadenza verrà estesa di %d giorni'), $renewalDays), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
          icon:'question',
          showCancelButton:true,
          confirmButtonText: __('Rinnova'),
          cancelButtonText: __('Annulla'),
          confirmButtonColor:'#1f2937'
        }).then(r=>{ if(r.isConfirmed) e.target.submit(); });
        return false;
      }
      return confirm(<?= json_encode(sprintf(__('Rinnovare il prestito? La scadenza verrà estesa di %d giorni.'), $renewalDays), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
    }

    // Submit guards and actions wired here: the CSP forbids inline on* attributes.
    document.getElementById('delete-book')?.addEventListener('submit', (e) => {
      if (!confirmDeleteBook(e)) e.preventDefault();
    });
    document.querySelectorAll('form[data-book-renew-form]').forEach((form) => {
      form.addEventListener('submit', (e) => {
        if (!confirmRenewal(e)) e.preventDefault();
      });
    });
    window.PinakesActions.register('book-volume-add', (el) => addVolumeModal(parseInt(el.dataset.operaId, 10)));
    window.PinakesActions.register('book-volume-remove', (el) => removeVolume(parseInt(el.dataset.operaId, 10), parseInt(el.dataset.volumeId, 10)));

    // Cover that fails to load: flag the frame so the CSS shows the blank cover.
    (function () {
      const img = document.querySelector('img[data-book-record-cover]');
      if (!img) return;
      let flagged = false;
      const flag = () => {
        if (flagged) return;
        flagged = true;
        if (img.parentElement) img.parentElement.dataset.coverMissing = 'true';
      };
      img.addEventListener('error', flag);
      if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) flag();
    })();
  </script>

  <?php if (!empty($activeLoan) && (int)$activeLoan['attivo'] === 1): ?>
    <div id="return-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black bg-opacity-50">
      <div class="bg-white rounded-2xl shadow-2xl w-full max-w-xl mx-4">
        <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
          <h3 class="text-lg font-semibold text-gray-900">
            <i class="fas fa-undo text-gray-600 mr-2"></i>
            <?= __("Registra restituzione prestito") ?> #<?php echo (int)$activeLoan['id']; ?>
          </h3>
          <button type="button" id="close-return-modal" class="btn-icon btn-secondary text-gray-500 hover:text-gray-700" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-times"></i>
          </button>
        </div>
        <form method="post" action="<?= htmlspecialchars(url('/admin/loans/returned/' . (int)$activeLoan['id']), ENT_QUOTES, 'UTF-8') ?>" class="px-6 py-5 space-y-4">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="redirect_to" value="<?php echo htmlspecialchars($bookPath ?? url('/admin/books/' . (int)($libro['id'] ?? 0)), ENT_QUOTES, 'UTF-8'); ?>">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm text-gray-700">
            <?php if ($isAdminOrStaff): ?>
            <div>
              <div class="text-xs text-gray-500 uppercase"><?= __("Utente") ?></div>
              <div class="font-medium"><?php echo App\Support\HtmlHelper::e($activeLoan['utente_nome'] ?? __('Sconosciuto')); ?></div>
              <div class="text-xs text-gray-500"><?php echo App\Support\HtmlHelper::e($activeLoan['utente_email'] ?? ''); ?></div>
            </div>
            <?php endif; ?>
            <div>
              <div class="text-xs text-gray-500 uppercase"><?= __("Prestito") ?></div>
              <div class="font-medium"><?= __("Dal") ?> <?php echo App\Support\HtmlHelper::e(format_date($activeLoan['data_prestito'] ?? '', false, '/')); ?></div>
              <?php
                $modalLate = !empty($activeLoan['is_overdue']);
                $modalEffectiveDue = $activeLoan['effective_due_at'] ?? $activeLoan['data_scadenza'] ?? '';
              ?>
              <div class="text-xs <?php echo $modalLate ? 'text-red-600 font-semibold' : 'text-gray-500'; ?>">
                <?= __("Scadenza") ?> <?php echo htmlspecialchars(format_date($modalEffectiveDue, false, '/'), ENT_QUOTES, 'UTF-8'); ?>
              </div>
            </div>
          </div>
          <div>
            <label for="modal-stato" class="form-label"><?= __("Esito restituzione") ?></label>
            <select id="modal-stato" name="stato" class="form-input" required aria-required="true">
              <option value="restituito" selected><?= __("Restituito") ?></option>
              <option value="manutenzione"><?= __("Restituito — copia in manutenzione") ?></option>
              <option value="in_restauro"><?= __("Restituito — copia in restauro") ?></option>
              <option value="danneggiato"><?= __("Danneggiato") ?></option>
              <option value="perso"><?= __("Perso") ?></option>
            </select>
          </div>
          <div>
            <label for="modal-note" class="form-label"><?= __("Note") ?> (<?= __("opzionali") ?>)</label>
            <textarea id="modal-note" name="note" rows="3" class="form-input" placeholder="<?= htmlspecialchars(__('Aggiungi eventuali note...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
          </div>
          <div class="flex items-center justify-end gap-3 pt-2">
            <button type="button" id="close-return-modal-secondary" class="btn-secondary"><?= __("Annulla") ?></button>
            <button type="submit" class="<?php echo $btnPrimary; ?> justify-center">
              <i class="fas fa-check mr-2"></i><?= __("Conferma restituzione") ?>
            </button>
          </div>
        </form>
      </div>
    </div>

    <script<?= csp_nonce_attr() ?>>
      document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('return-modal');
        if (!modal) return;
        const openButtons = [
          document.getElementById('open-return-modal'),
          document.getElementById('open-return-modal-secondary')
        ].filter(Boolean);
        const closeButtons = [
          document.getElementById('close-return-modal'),
          document.getElementById('close-return-modal-secondary')
        ].filter(Boolean);

        const openModal = () => {
          modal.classList.remove('hidden');
          modal.classList.add('flex');
        };
        const closeModal = () => {
          modal.classList.add('hidden');
          modal.classList.remove('flex');
        };

        openButtons.forEach(btn => btn.addEventListener('click', openModal));
        closeButtons.forEach(btn => btn.addEventListener('click', closeModal));
        modal.addEventListener('click', (event) => {
          if (event.target === modal) closeModal();
        });
      });
    </script>
  <?php endif; ?>

  <?php if ($isAdminOrStaff): ?>
    <?php
    $activityContext = 'book';
    $activityBaseUrl = '/admin/books/' . (int) $libro['id'];
    $activityPageParam = 'book_activity_page';
    $activityFilters = [
        'activity_type' => (string) ($activityType ?? ''),
        'activity_operator' => 0,
        'activity_q' => (string) ($activityQ ?? ''),
    ];
    $activityOperators = [];
    require __DIR__ . '/../partials/activity-feed.php';
    ?>
  <?php endif; ?>

  <!-- Modal Modifica Stato Copia -->
  <div id="edit-copy-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black bg-opacity-50">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4">
      <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
        <h3 class="text-lg font-semibold text-gray-900">
          <i class="fas fa-edit text-gray-600 mr-2"></i>
          <?= __("Modifica Stato Copia") ?>
        </h3>
        <button type="button" id="close-edit-copy-modal" class="btn-icon btn-secondary text-gray-500 hover:text-gray-700" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>">
          <i class="fas fa-times"></i>
        </button>
      </div>
      <form method="post" id="edit-copy-form" class="px-6 py-5 space-y-4">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="copy_id" id="edit-copy-id" value="">

        <div>
          <label for="edit-copy-stato" class="form-label"><?= __("Stato della copia") ?></label>
          <select id="edit-copy-stato" name="stato" class="form-input" required aria-required="true">
            <option value="disponibile"><?= __("Disponibile") ?></option>
            <option value="prestato" disabled><?= __("Prestato (usa il sistema Prestiti)") ?></option>
            <option value="prenotato" disabled><?= __("Prenotato (prestito in attesa)") ?></option>
            <option value="manutenzione"><?= __("In manutenzione") ?></option>
            <option value="danneggiato"><?= __("Danneggiato") ?></option>
            <option value="perso"><?= __("Perso") ?></option>
            <option value="in_restauro"><?= __("In restauro") ?></option>
            <option value="in_trasferimento"><?= __("In trasferimento") ?></option>
          </select>
          <p class="text-xs text-gray-600 mt-1">
            <i class="fas fa-info-circle text-blue-500 mr-1"></i>
            <strong><?= __("Nota:") ?></strong> <?= __("Per prestare una copia, usa la sezione Prestiti. Imposta \"Disponibile\" per chiudere un prestito attivo.") ?>
          </p>
        </div>

        <div>
          <label for="edit-copy-note" class="form-label"><?= __("Note") ?> (<?= __("opzionale") ?>)</label>
          <textarea id="edit-copy-note" name="note" rows="3" class="form-input" placeholder="<?= htmlspecialchars(__('Aggiungi eventuali note...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
        </div>

        <div class="flex items-center justify-end gap-3 pt-2">
          <button type="button" id="close-edit-copy-modal-secondary" class="btn-secondary"><?= __("Annulla") ?></button>
          <button type="submit" class="<?php echo $btnPrimary; ?> justify-center">
            <i class="fas fa-save mr-2"></i><?= __("Salva Modifiche") ?>
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal Aggiungi Copie -->
  <div id="add-copy-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black bg-opacity-50"
       role="dialog" aria-modal="true" aria-labelledby="add-copy-modal-title">
    <div class="bg-white rounded shadow-2xl w-full max-w-lg mx-4">
      <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
        <h3 id="add-copy-modal-title" class="text-lg font-semibold text-gray-900">
          <i class="fas fa-plus text-gray-600 mr-2"></i>
          <?= __("Aggiungi copie fisiche") ?>
        </h3>
        <button type="button" id="close-add-copy-modal" class="btn-icon btn-secondary min-h-11 min-w-11 text-gray-500 hover:text-gray-700" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>">
          <i class="fas fa-times"></i>
        </button>
      </div>
      <form method="post" id="add-copy-form"
            action="<?= htmlspecialchars(url('/admin/books/' . (int)$libro['id'] . '/copies/create'), ENT_QUOTES, 'UTF-8') ?>"
            class="px-6 py-5 space-y-4">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">

        <div>
          <label for="add-copy-quantita" class="form-label"><?= __("Quantità") ?></label>
          <input type="number" id="add-copy-quantita" name="quantita" class="form-input" value="1"
                 min="1" max="100" step="1" inputmode="numeric" required aria-required="true"
                 aria-describedby="add-copy-quantita-help">
          <p id="add-copy-quantita-help" class="text-sm text-gray-700 mt-1">
            <?= __("Puoi aggiungere fino a 100 copie in un'unica operazione atomica.") ?>
          </p>
        </div>

        <div id="add-copy-inventario-group">
          <label for="add-copy-inventario" class="form-label"><?= __("Numero di inventario") ?> (<?= __("opzionale") ?>)</label>
          <input type="text" id="add-copy-inventario" name="numero_inventario" class="form-input" maxlength="100"
                 placeholder="<?= htmlspecialchars(__('Lascia vuoto per assegnarlo automaticamente'), ENT_QUOTES, 'UTF-8') ?>"
                 aria-describedby="add-copy-inventario-help">
          <p id="add-copy-inventario-help" class="text-sm text-gray-700 mt-1">
            <?= __("Disponibile solo per una copia. Se lo lasci vuoto, il numero viene assegnato automaticamente.") ?>
          </p>
        </div>

        <p id="add-copy-batch-inventario-help" class="hidden rounded bg-gray-100 px-4 py-3 text-sm text-gray-700" role="status">
          <i class="fas fa-info-circle mr-2" aria-hidden="true"></i><?= __("I numeri di inventario saranno generati automaticamente dal prefisso del libro, uno diverso per ogni copia.") ?>
        </p>

        <div>
          <label for="add-copy-stato" class="form-label"><?= __("Stato della copia") ?></label>
          <select id="add-copy-stato" name="stato" class="form-input" required aria-required="true">
            <option value="disponibile"><?= __("Disponibile") ?></option>
            <option value="manutenzione"><?= __("In manutenzione") ?></option>
            <option value="danneggiato"><?= __("Danneggiato") ?></option>
            <option value="perso"><?= __("Perso") ?></option>
            <option value="in_restauro"><?= __("In restauro") ?></option>
            <option value="in_trasferimento"><?= __("In trasferimento") ?></option>
          </select>
          <p class="text-xs text-gray-600 mt-1">
            <i class="fas fa-info-circle text-blue-500 mr-1"></i>
            <strong><?= __("Nota:") ?></strong> <?= __("Le copie perse, danneggiate, in manutenzione, restauro o trasferimento non sono conteggiate tra le copie in circolazione. Per i prestiti usa la sezione Prestiti.") ?>
          </p>
        </div>

        <div>
          <label for="add-copy-note" class="form-label"><?= __("Note") ?> (<?= __("opzionale") ?>)</label>
          <textarea id="add-copy-note" name="note" rows="3" class="form-input"
                    placeholder="<?= htmlspecialchars(__('Aggiungi eventuali note...'), ENT_QUOTES, 'UTF-8') ?>"
                    aria-describedby="add-copy-note-help"></textarea>
          <p id="add-copy-note-help" class="hidden text-sm text-gray-700 mt-1">
            <?= __("La nota verrà applicata a tutte le copie del gruppo.") ?>
          </p>
        </div>

        <div class="flex items-center justify-end gap-3 pt-2">
          <button type="button" id="close-add-copy-modal-secondary" class="btn-secondary"><?= __("Annulla") ?></button>
          <button type="submit" class="<?php echo $btnPrimary; ?> justify-center">
            <i class="fas fa-plus mr-2"></i><span id="add-copy-submit-label"><?= __("Aggiungi copia") ?></span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <script<?= csp_nonce_attr() ?>>
    // Modal aggiungi copia
    const addCopyModal = document.getElementById('add-copy-modal');
    const addCopyQuantity = document.getElementById('add-copy-quantita');
    const addCopyInventory = document.getElementById('add-copy-inventario');
    const addCopyInventoryGroup = document.getElementById('add-copy-inventario-group');
    const addCopyBatchInventoryHelp = document.getElementById('add-copy-batch-inventario-help');
    const addCopyNoteHelp = document.getElementById('add-copy-note-help');
    const addCopySubmitLabel = document.getElementById('add-copy-submit-label');

    function syncAddCopyBatchFields() {
      const quantity = Math.min(100, Math.max(1, Number.parseInt(addCopyQuantity?.value || '1', 10) || 1));
      const isBatch = quantity > 1;
      if (addCopyInventory) {
        addCopyInventory.disabled = isBatch;
        addCopyInventory.setAttribute('aria-disabled', isBatch ? 'true' : 'false');
        if (isBatch) addCopyInventory.value = '';
      }
      addCopyInventoryGroup?.classList.toggle('hidden', isBatch);
      addCopyBatchInventoryHelp?.classList.toggle('hidden', !isBatch);
      addCopyNoteHelp?.classList.toggle('hidden', !isBatch);
      if (addCopySubmitLabel) {
        addCopySubmitLabel.textContent = isBatch
          ? __('Aggiungi %s copie').replace('%s', String(quantity))
          : __('Aggiungi copia');
      }
    }

    function openAddCopyModal() {
      const f = document.getElementById('add-copy-form');
      if (f) f.reset();
      syncAddCopyBatchFields();
      addCopyModal.classList.remove('hidden');
      addCopyModal.classList.add('flex');
      addCopyQuantity?.focus();
    }
    function closeAddCopyModal() {
      addCopyModal.classList.add('hidden');
      addCopyModal.classList.remove('flex');
    }
    document.getElementById('close-add-copy-modal')?.addEventListener('click', closeAddCopyModal);
    document.getElementById('close-add-copy-modal-secondary')?.addEventListener('click', closeAddCopyModal);
    addCopyQuantity?.addEventListener('input', syncAddCopyBatchFields);
    addCopyModal?.addEventListener('click', (e) => { if (e.target === addCopyModal) closeAddCopyModal(); });
    window.PinakesActions.register('book-copy-add', () => openAddCopyModal());
  </script>

  <script<?= csp_nonce_attr() ?>>
    // Modal gestione copia
    const editCopyModal = document.getElementById('edit-copy-modal');
    const editCopyForm = document.getElementById('edit-copy-form');

    function openEditCopyModal(copyId, currentStato, currentNote) {
      document.getElementById('edit-copy-id').value = copyId;
      document.getElementById('edit-copy-note').value = currentNote || '';

      const statoSelect = document.getElementById('edit-copy-stato');
      const prestatoOption = statoSelect.querySelector('option[value="prestato"]');
      const prenotatoOption = statoSelect.querySelector('option[value="prenotato"]');

      // Normalize stato to lowercase for comparison
      const stato = (currentStato || '').toLowerCase();

      // Helper function to toggle loan-related options
      function toggleLoanOption(option, isCurrentState, enabledText, disabledText) {
        option.disabled = !isCurrentState;
        option.textContent = isCurrentState ? enabledText : disabledText;
      }

      // Toggle prestato option based on current state
      toggleLoanOption(
        prestatoOption,
        stato === 'prestato',
        __('Prestato (imposta "Disponibile" per chiudere il prestito)'),
        __('Prestato (usa il sistema Prestiti)')
      );

      // Toggle prenotato option based on current state
      toggleLoanOption(
        prenotatoOption,
        stato === 'prenotato',
        __('Prenotato (gestisci dal sistema Prestiti)'),
        __('Prenotato (prestito in attesa)')
      );

      statoSelect.value = stato;

      editCopyForm.action = `${window.BASE_PATH}/admin/books/copies/${copyId}/update`;

      editCopyModal.classList.remove('hidden');
      editCopyModal.classList.add('flex');
    }

    function closeEditCopyModal() {
      editCopyModal.classList.add('hidden');
      editCopyModal.classList.remove('flex');
    }

    document.getElementById('close-edit-copy-modal')?.addEventListener('click', closeEditCopyModal);
    document.getElementById('close-edit-copy-modal-secondary')?.addEventListener('click', closeEditCopyModal);
    editCopyModal?.addEventListener('click', (e) => {
      if (e.target === editCopyModal) closeEditCopyModal();
    });

    editCopyForm?.addEventListener('submit', function(e) {
      e.preventDefault();

      if (window.Swal) {
        Swal.fire({
          title: escapeHtml(__('Conferma modifica')),
          text: __('Vuoi aggiornare lo stato di questa copia?'),
          icon: 'question',
          showCancelButton: true,
          confirmButtonText: escapeHtml(__('Sì, aggiorna')),
          cancelButtonText: escapeHtml(__('Annulla')),
          confirmButtonColor: '#1f2937'
        }).then(result => {
          if (result.isConfirmed) {
            e.target.submit();
          }
        });
      } else {
        if (confirm(__('Vuoi aggiornare lo stato di questa copia?'))) {
          e.target.submit();
        }
      }
    });

    function confirmDeleteCopy(copyId, numeroInventario) {
      if (window.Swal) {
        Swal.fire({
          title: escapeHtml(__('Elimina copia')),
          html: `${escapeHtml(__('Sei sicuro di voler eliminare la copia'))} <strong>${escapeHtml(numeroInventario)}</strong>?<br><span class="text-sm text-gray-600">${escapeHtml(__('Questa azione non può essere annullata.'))}</span>`,
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: escapeHtml(__('Sì, elimina')),
          cancelButtonText: escapeHtml(__('Annulla')),
          confirmButtonColor: '#dc2626'
        }).then(result => {
          if (result.isConfirmed) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `${window.BASE_PATH}/admin/books/copies/${copyId}/delete`;

            const csrfInput = document.createElement('input');
            csrfInput.type = 'hidden';
            csrfInput.name = 'csrf_token';
            csrfInput.value = '<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>';
            form.appendChild(csrfInput);

            document.body.appendChild(form);
            form.submit();
          }
        });
      } else {
        if (confirm(`${__('Sei sicuro di voler eliminare la copia')} ${numeroInventario}? ${__('Questa azione non può essere annullata.')}`)) {
          const form = document.createElement('form');
          form.method = 'POST';
          form.action = `${window.BASE_PATH}/admin/books/copies/${copyId}/delete`;

          const csrfInput = document.createElement('input');
          csrfInput.type = 'hidden';
          csrfInput.name = 'csrf_token';
          csrfInput.value = '<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>';
          form.appendChild(csrfInput);

          document.body.appendChild(form);
          form.submit();
        }
      }
    }
    window.PinakesActions.register('book-copy-edit', (el) => openEditCopyModal(parseInt(el.dataset.copyId, 10), el.dataset.copyStato || '', el.dataset.copyNote || ''));
    window.PinakesActions.register('book-copy-delete', (el) => confirmDeleteCopy(parseInt(el.dataset.copyId, 10), el.dataset.copyInventario || ''));
  </script>
  </div>
</section>
