<?php
/** @var array $activePrestiti */
/** @var array $items */
/** @var array $pastPrestiti */
/** @var array $myReviews */
use App\Support\Csrf;
use App\Support\HtmlHelper;

$csrfToken = Csrf::ensureToken();
$catalogRoute = route_path('catalog');

function reservationBookUrl(array $item): string {
    return book_url([
        'libro_id' => $item['libro_id'] ?? null,
        'libro_titolo' => $item['titolo'] ?? ($item['libro_titolo'] ?? ''),
        'autore' => $item['autore'] ?? ($item['libro_autore'] ?? ''),
    ]);
}

function resolveCoverUrl(array $item, string $key = 'copertina_url'): string {
    $cover = (string)($item[$key] ?? '');
    if ($cover !== '' && strncmp($cover, 'uploads/', 8) === 0) {
        $cover = '/' . $cover;
    }
    if ($cover === '') {
        $cover = '/uploads/copertine/placeholder.jpg';
    }
    // Don't apply base path to absolute URLs (e.g. covers from OpenLibrary)
    if (preg_match('#^(https?:)?//#', $cover)) {
        return $cover;
    }
    return url($cover);
}

?>

<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('star-rating/dist/star-rating.css'), ENT_QUOTES, 'UTF-8') ?>">

<style<?= csp_nonce_attr() ?>>
  .loans-container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 2rem 1rem;
  }

  .section-header {
    display: flex;
    align-items: center;
    gap: 1rem;
    margin-bottom: 1.5rem;
  }

  .section-icon {
    width: 48px;
    height: 48px;
    background: #1f2937;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
  }

  .section-icon i,
  .section-icon svg {
    color: #ffffff;
    width: 1.25rem;
    height: 1.25rem;
  }

  .section-title h2 {
    font-size: 1.5rem;
    font-weight: 700;
    color: #111827;
    margin: 0 0 0.25rem 0;
  }

  .section-title p {
    font-size: 0.875rem;
    color: #6b7280;
    margin: 0;
  }

  .section-divider {
    margin: 3rem 0;
    border-top: 2px solid #e5e7eb;
  }

  .items-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(480px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
  }

  @media (max-width: 768px) {
    .items-grid {
      grid-template-columns: 1fr;
    }
  }

  .item-card {
    background: #ffffff;
    border-radius: 16px;
    border: 1px solid #e5e7eb;
    padding: 1.5rem;
    transition: all 0.2s ease;
  }

  .item-card:hover {
    box-shadow: 0 8px 16px rgba(0, 0, 0, 0.1);
    border-color: #d1d5db;
  }

  .item-inner {
    display: flex;
    gap: 1.25rem;
  }

  .item-cover {
    flex-shrink: 0;
    width: 96px;
    height: 128px;
    background: #f3f4f6;
    border-radius: 8px;
    overflow: hidden;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
    cursor: pointer;
    transition: transform 0.2s ease;
  }

  .item-cover:hover {
    transform: scale(1.05);
  }

  .item-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  .item-info {
    flex: 1;
    min-width: 0;
  }

  .item-title {
    font-size: 1.125rem;
    font-weight: 600;
    color: #111827;
    margin: 0 0 1rem 0;
    line-height: 1.4;
  }

  .item-title a {
    color: #111827;
    text-decoration: none;
    transition: color 0.2s ease;
  }

  .item-title a:hover {
    color: #3b82f6;
  }

  .item-badges {
    display: flex;
    gap: 0.5rem;
    flex-wrap: wrap;
  }

  .status-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.5rem 0.875rem;
    border-radius: 8px;
    font-size: 0.875rem;
    font-weight: 500;
  }

  .badge-active {
    background: #dcfce7;
    color: #15803d;
  }

  .badge-overdue {
    background: #fee2e2;
    color: #991b1b;
  }

  .badge-position {
    background: #dbeafe;
    color: #1e40af;
  }

  .badge-date {
    background: #e9d5ff;
    color: #6b21a8;
  }

  .badge-status {
    background: #f3f4f6;
    color: #4b5563;
  }

  .empty-state {
    background: #ffffff;
    border-radius: 16px;
    border: 1px solid #e5e7eb;
    padding: 3rem 2rem;
    text-align: center;
  }

  .empty-state-icon {
    font-size: 3rem;
    color: #d1d5db;
    margin-bottom: 1rem;
  }

  .empty-state h3 {
    font-size: 1.25rem;
    font-weight: 600;
    color: #111827;
    margin: 0 0 0.5rem 0;
  }

  .empty-state p {
    font-size: 0.875rem;
    color: #6b7280;
    margin: 0;
  }

  .btn-cancel,
  .btn-review {
    margin-top: 1rem;
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.5rem;
    padding: 0.625rem 1.25rem;
    border: none;
    border-radius: 8px;
    font-weight: 500;
    cursor: pointer;
    transition: all 0.2s ease;
  }

  .btn-cancel {
    background: #ef4444;
    color: #ffffff;
  }

  .btn-cancel:hover {
    background: #dc2626;
  }

  .btn-review {
    background: var(--button-color, #d60361);
    color: var(--button-text-color, #ffffff);
  }

  .btn-review:hover {
    background: var(--primary-dark, #b4024f);
  }

  .btn-review:disabled {
    background: var(--button-color, #d60361);
    cursor: not-allowed;
    opacity: 0.7;
  }

  .alert-overdue {
    background: #fef2f2;
    border: 2px solid #fecaca;
    border-radius: 12px;
    padding: 1.25rem 1.5rem;
    margin-bottom: 2rem;
    display: flex;
    align-items: center;
    gap: 1rem;
  }

  .alert-outcome {
    border-radius: 12px;
    padding: 1rem 1.5rem;
    margin-bottom: 2rem;
    display: flex;
    align-items: center;
    gap: 0.75rem;
    font-size: 0.9rem;
    font-weight: 500;
  }

  .alert-outcome--success {
    background: #ecfdf5;
    border: 2px solid #a7f3d0;
    color: #065f46;
  }

  .alert-outcome--error {
    background: #fef2f2;
    border: 2px solid #fecaca;
    color: #991b1b;
  }

  .alert-overdue-icon {
    flex-shrink: 0;
    width: 48px;
    height: 48px;
    background: #ef4444;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #ffffff;
    font-size: 1.25rem;
  }

  .alert-overdue-content h3 {
    font-size: 1rem;
    font-weight: 700;
    color: #991b1b;
    margin: 0 0 0.25rem 0;
  }

  .alert-overdue-content p {
    font-size: 0.875rem;
    color: #7f1d1d;
    margin: 0;
  }

  .review-stars {
    color: #fbbf24;
    font-size: 1rem;
  }

  .review-text {
    font-size: 0.875rem;
    color: #6b7280;
    margin-top: 0.5rem;
    line-height: 1.5;
  }

  .review-modal {
    position: fixed;
    inset: 0;
    display: none;
    align-items: center;
    justify-content: center;
    background: rgba(15, 23, 42, 0.65);
    z-index: 1050;
    padding: 1.5rem;
  }

  .review-modal.is-active {
    display: flex;
  }

  .review-modal__dialog {
    background: #ffffff;
    border-radius: 16px;
    width: 100%;
    max-width: 600px;
    max-height: 90vh;
    overflow-y: auto;
    padding: 2rem;
    box-shadow: 0 25px 50px -12px rgba(15, 23, 42, 0.35);
  }

  .review-modal__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 1.5rem;
  }

  .review-modal__title {
    font-size: 1.5rem;
    font-weight: 700;
    margin: 0;
    color: #111827;
  }

  .review-modal__close {
    background: none;
    border: none;
    font-size: 1.5rem;
    color: #6b7280;
    cursor: pointer;
  }

  .review-modal__subtitle {
    font-size: 1.125rem;
    color: #6b7280;
    margin-bottom: 1.5rem;
  }

  .review-modal__field {
    margin-bottom: 1.5rem;
  }

  .review-modal__label {
    display: block;
    font-weight: 600;
    margin-bottom: 0.5rem;
    color: #111827;
  }

  .review-modal__input,
  .review-modal__textarea,
  .review-modal__select {
    width: 100%;
    padding: 0.625rem 0.75rem;
    border: 1px solid #d1d5db;
    border-radius: 8px;
    font-size: 0.95rem;
    color: #111827;
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
  }

  .review-modal__input:focus,
  .review-modal__textarea:focus,
  .review-modal__select:focus {
    border-color: #1f2937;
    outline: none;
    box-shadow: 0 0 0 3px rgba(31, 41, 55, 0.15);
  }

  .review-modal__textarea {
    resize: vertical;
    min-height: 140px;
  }

  .review-modal__actions {
    display: flex;
    gap: 1rem;
  }

  .review-modal__button {
    flex: 1;
    padding: 0.75rem 1rem;
    border-radius: 8px;
    border: none;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.2s ease, transform 0.2s ease;
  }

  .review-modal__button--secondary {
    background: #e5e7eb;
    color: #374151;
  }

  .review-modal__button--secondary:hover {
    background: #d1d5db;
  }

  .review-modal__button--primary {
    background: #0f172a;
    color: #ffffff;
  }

  .review-modal__button--primary:hover {
    background: #1f2937;
    transform: translateY(-1px);
  }

  .gl-star-rating {
    font-size: 2rem;
  }
</style>


<div class="loans-container">
  <header class="account-page-heading">
    <div>
      <p class="account-page-heading__eyebrow"><?= __('Area personale') ?></p>
      <h1><?= __('Prestiti e prenotazioni') ?></h1>
      <p class="account-page-heading__subtitle"><?= __('Controlla scadenze, richieste e storico dei libri associati al tuo account.') ?></p>
    </div>
    <nav class="account-page-heading__actions" aria-label="<?= htmlspecialchars(__('Collegamenti area personale'), ENT_QUOTES, 'UTF-8') ?>">
      <a class="account-page-link" href="<?= htmlspecialchars($catalogRoute, ENT_QUOTES, 'UTF-8') ?>"><?= __('Esplora catalogo') ?></a>
    </nav>
  </header>
  <?php
    // Esito delle azioni POST (M13): cancelLoan/cancelReservation/
    // changeReservationDate redirigono qui con l'esito in query string;
    // senza questi banner un annullamento fallito (es. prestito nel
    // frattempo convertito in 'in_corso' dall'admin) era un fallimento
    // silenzioso: pagina ricaricata, nessuna spiegazione all'utente.
    $outcomeSuccess = null;
    if (isset($_GET['canceled'])) {
        $outcomeSuccess = __('Annullamento effettuato correttamente.');
    } elseif (isset($_GET['updated'])) {
        $outcomeSuccess = __('Prenotazione aggiornata correttamente.');
    }
    $outcomeError = null;
    if (isset($_GET['error'])) {
        $outcomeErrorMessages = [
            'not_found' => __('Elemento non trovato o non più annullabile: lo stato potrebbe essere cambiato nel frattempo.'),
            'past_date' => __('La data richiesta è nel passato.'),
            'not_available' => \App\Support\LoanWindow::explainFromParams($_GET) ?? __('Il libro non è disponibile per il periodo richiesto.'),
            'book_not_found' => __('Libro non trovato.'),
            // changeReservationDate() refuses a reader who may not borrow
            // (LoanEligibility::checkUser()): the same wording as every
            // other request surface.
            'user_not_found' => \App\Support\LoanEligibility::errorMessage('user_not_found'),
            'user_suspended' => \App\Support\LoanEligibility::errorMessage('user_suspended'),
            'card_expired' => \App\Support\LoanEligibility::errorMessage('card_expired'),
            'debt_block' => \App\Support\LoanEligibility::errorMessage('debt_block'),
        ];
        // Normalizza prima del lookup: ?error[]=x arriverebbe come array (warning PHP 8).
        $outcomeErrorKey = is_scalar($_GET['error']) ? (string) $_GET['error'] : '';
        $outcomeError = $outcomeErrorMessages[$outcomeErrorKey]
            ?? __('Si è verificato un errore. Riprova più tardi.');
    }
  ?>

  <?php if ($outcomeSuccess !== null): ?>
    <div class="alert-outcome alert-outcome--success" role="status">
      <i class="fas fa-check-circle" aria-hidden="true"></i>
      <span><?= htmlspecialchars($outcomeSuccess, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php elseif ($outcomeError !== null): ?>
    <div class="alert-outcome alert-outcome--error" role="alert">
      <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
      <span><?= htmlspecialchars($outcomeError, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php endif; ?>

  <?php
    // The alert and cards share the server's calendar-aware overdue flag.
    $overdueCount = 0;
    foreach ($activePrestiti as $loan) {
        if (!empty($loan['is_overdue'])) {
            $overdueCount++;
        }
    }
  ?>

  <?php if ($overdueCount > 0): ?>
    <div class="alert-overdue" role="alert">
      <div class="alert-overdue-icon">
        <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
      </div>
      <div class="alert-overdue-content">
        <h3><?= __n('Attenzione: %d prestito in ritardo', 'Attenzione: %d prestiti in ritardo', $overdueCount, $overdueCount) ?></h3>
        <p><?= __('Hai libri che dovevano essere restituiti. Restituiscili al più presto per evitare sanzioni.') ?></p>
      </div>
    </div>
  <?php endif; ?>

  <?php if (!empty($pendingRequests)): ?>
    <div class="section-header">
      <div class="section-title">
        <h2><?= __("Richieste in sospeso") ?></h2>
        <p><?= count($pendingRequests); ?> <?= __n('richiesta in sospeso', 'richieste in sospeso', count($pendingRequests)) ?></p>
      </div>
    </div>

    <div class="items-grid">
      <?php foreach ($pendingRequests as $request):
        $cover = resolveCoverUrl($request);
        $loanStart = $request['data_prestito'] ?? '';
        $loanEnd = $request['data_scadenza'] ?? '';
      ?>
        <div class="item-card">
          <div class="item-inner">
            <a href="<?= htmlspecialchars(reservationBookUrl($request), ENT_QUOTES, 'UTF-8'); ?>" class="item-cover">
              <div class="pk-book__blank pk-book__blank--compact" aria-hidden="true"><div class="pk-book__blank-title"><?= HtmlHelper::e($request['titolo'] ?? ''); ?></div></div>
              <img src="<?= htmlspecialchars($cover, ENT_QUOTES, 'UTF-8'); ?>" alt="<?= htmlspecialchars(__('Copertina'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy" data-cover-fallback>
            </a>
            <div class="item-info">
              <h3 class="item-title"><a href="<?= htmlspecialchars(reservationBookUrl($request), ENT_QUOTES, 'UTF-8'); ?>"><?= HtmlHelper::e($request['titolo'] ?? ''); ?></a></h3>
              <div class="item-badges">
                <div class="status-badge badge-pending">
                  <span><?= __("In attesa di approvazione") ?></span>
                </div>
                <?php if ($loanStart && $loanEnd): ?>
                  <div class="status-badge badge-date">
                    <span><?= __("Dal %s al %s", format_date($loanStart, false, '/'), format_date($loanEnd, false, '/')) ?></span>
                  </div>
                <?php endif; ?>
                <div class="status-badge badge-date">
                  <span><?= __("Richiesto il %s", format_date($request['created_at'] ?? 'now', true, '/')) ?></span>
                </div>
              </div>
              <form method="post" action="<?= htmlspecialchars(url('/loan/cancel'), ENT_QUOTES, 'UTF-8') ?>"
                    data-swal-confirm="<?= htmlspecialchars(__('Annullare questa richiesta di prestito?'), ENT_QUOTES, 'UTF-8') ?>"
                    data-swal-confirm-button="<?= htmlspecialchars(__('Annulla richiesta'), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="loan_id" value="<?= (int)$request['id']; ?>">
                <button type="submit" class="btn-cancel">
                  <span><?= __("Annulla richiesta") ?></span>
                </button>
              </form>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="section-divider"></div>
  <?php endif; ?>

  <div class="section-header">
    <div class="section-title">
      <h2><?= __("Prestiti attivi") ?></h2>
      <p><?= count($activePrestiti); ?> <?= __n('prestito attivo', 'prestiti attivi', count($activePrestiti)) ?></p>
    </div>
  </div>

  <?php if (empty($activePrestiti)): ?>
    <div class="empty-state">
      <h3><?= __("Nessun prestito attivo") ?></h3>
      <p><?= __("Non hai libri in prestito al momento") ?></p>
    </div>
  <?php else: ?>
    <div class="items-grid">
      <?php foreach ($activePrestiti as $loan):
        $cover = resolveCoverUrl($loan);
        $scadenza = $loan['data_scadenza'] ?? '';
        $isOverdue = !empty($loan['is_overdue']);
        $scadenza = $loan['effective_due_at'] ?? $scadenza;
        $startDate = $loan['data_prestito'] ?? '';
        $hasReview = !empty($loan['has_review']);
      ?>
        <div class="item-card">
          <div class="item-inner">
            <a href="<?= htmlspecialchars(reservationBookUrl($loan), ENT_QUOTES, 'UTF-8'); ?>" class="item-cover">
              <div class="pk-book__blank pk-book__blank--compact" aria-hidden="true"><div class="pk-book__blank-title"><?= HtmlHelper::e($loan['titolo'] ?? ''); ?></div></div>
              <img src="<?= htmlspecialchars($cover, ENT_QUOTES, 'UTF-8'); ?>" alt="<?= htmlspecialchars(__('Copertina'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy" data-cover-fallback>
            </a>
            <div class="item-info">
              <h3 class="item-title"><a href="<?= htmlspecialchars(reservationBookUrl($loan), ENT_QUOTES, 'UTF-8'); ?>"><?= HtmlHelper::e($loan['titolo'] ?? ''); ?></a></h3>
              <div class="item-badges">
                <?php
                $stato = $loan['stato'] ?? 'in_corso';
                // Etichette dall'helper canonico (translate_loan_status, #333);
                // Stili compatti specifici della vista frontend.
                $statoBadges = [
                    'da_ritirare' => translate_loan_status('da_ritirare'),
                    'prenotato' => translate_loan_status('prenotato'),
                ];
                if (isset($statoBadges[$stato])): ?>
                  <div class="status-badge badge-scheduled">
                    <span><?= $statoBadges[$stato] ?></span>
                  </div>
                <?php else: ?>
                  <div class="status-badge <?= $isOverdue ? 'badge-overdue' : 'badge-active'; ?>">
                    <span><?= $isOverdue ? __('In ritardo') : __('Scadenza'); ?>: <?= $scadenza ? format_date($scadenza, false, '/') : __('N/D'); ?></span>
                  </div>
                <?php endif; ?>
                <?php if ($startDate): ?>
                  <div class="status-badge badge-date">
                    <span><?= __('Dal') ?> <?= format_date($startDate, false, '/'); ?></span>
                  </div>
                <?php endif; ?>
                <?php if ($stato === 'da_ritirare' && !empty($loan['effective_pickup_deadline'])): ?>
                  <div class="status-badge badge-scheduled">
                    <span><?= __('Da ritirare entro il %s', format_date((string) $loan['effective_pickup_deadline'], false, '/')) ?></span>
                  </div>
                <?php endif; ?>
              </div>
              <button type="button" class="btn-review" <?= $hasReview ? 'disabled' : ''; ?> data-book-id="<?= (int)$loan['libro_id']; ?>" data-book-title="<?= HtmlHelper::e($loan['titolo'] ?? ''); ?>">
                <span><?= $hasReview ? __('Già recensito') : __('Lascia una recensione') ?></span>
              </button>
              <?php // Annullabile dall'utente solo finché il prestito non è partito:
                    // 'prenotato' (attivo=1) e 'da_ritirare' (approvato, in attesa di
                    // ritiro — #381) qui, 'pendente' nella sezione richieste (M13). ?>
              <?php if (in_array($stato, ['prenotato', 'da_ritirare'], true)): ?>
              <form method="post" action="<?= htmlspecialchars(url('/loan/cancel'), ENT_QUOTES, 'UTF-8') ?>"
                    data-swal-confirm="<?= htmlspecialchars(__('Annullare questo prestito programmato?'), ENT_QUOTES, 'UTF-8') ?>"
                    data-swal-confirm-button="<?= htmlspecialchars(__('Annulla prestito'), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="loan_id" value="<?= (int)$loan['id']; ?>">
                <button type="submit" class="btn-cancel">
                  <span><?= __("Annulla prestito") ?></span>
                </button>
              </form>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="section-divider"></div>

  <div class="section-header">
    <div class="section-title">
      <h2><?= __("Prenotazioni attive") ?></h2>
      <p><?= count($items); ?> <?= __n('prenotazione attiva', 'prenotazioni attive', count($items)) ?></p>
    </div>
  </div>

  <?php if (empty($items)): ?>
    <div class="empty-state">
      <h3><?= __("Nessuna prenotazione") ?></h3>
      <p><?= __("Non hai prenotazioni attive al momento") ?></p>
    </div>
  <?php else: ?>
    <div class="items-grid">
      <?php foreach ($items as $reservation):
        $cover = resolveCoverUrl($reservation);
        $deadline = $reservation['data_scadenza_prenotazione'] ?? '';
      ?>
        <div class="item-card">
          <div class="item-inner">
            <a href="<?= htmlspecialchars(reservationBookUrl($reservation), ENT_QUOTES, 'UTF-8'); ?>" class="item-cover">
              <div class="pk-book__blank pk-book__blank--compact" aria-hidden="true"><div class="pk-book__blank-title"><?= HtmlHelper::e($reservation['titolo'] ?? ''); ?></div></div>
              <img src="<?= htmlspecialchars($cover, ENT_QUOTES, 'UTF-8'); ?>" alt="<?= htmlspecialchars(__('Copertina'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy" data-cover-fallback>
            </a>
            <div class="item-info">
              <h3 class="item-title"><a href="<?= htmlspecialchars(reservationBookUrl($reservation), ENT_QUOTES, 'UTF-8'); ?>"><?= HtmlHelper::e($reservation['titolo'] ?? ''); ?></a></h3>
              <div class="item-badges">
                <div class="status-badge badge-position">
                  <span><?= __("Posizione: %d", (int)($reservation['queue_position'] ?? 0)) ?></span>
                </div>
                <div class="status-badge badge-date">
                  <span><?= $deadline ? format_date($deadline, false, '/') : __('Non specificata') ?></span>
                </div>
              </div>
              <form method="post" action="<?= htmlspecialchars(url('/reservation/cancel'), ENT_QUOTES, 'UTF-8') ?>"
                    data-swal-confirm="<?= htmlspecialchars(__('Annullare questa prenotazione?'), ENT_QUOTES, 'UTF-8') ?>"
                    data-swal-confirm-button="<?= htmlspecialchars(__('Annulla prenotazione'), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e($csrfToken); ?>">
                <input type="hidden" name="reservation_id" value="<?= (int)$reservation['id']; ?>">
                <button type="submit" class="btn-cancel" data-reservation-id="<?= (int)$reservation['id']; ?>">
                  <span><?= __("Annulla prenotazione") ?></span>
                </button>
              </form>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="section-divider"></div>

  <?php
  // Balance and movements (plan §7). Shown only once the reader has a ledger
  // or a fine accruing: an install without fines keeps the page as it was.
  $ledgerBalanceCents = (int) ($ledgerBalanceCents ?? 0);
  $ledgerMovements = $ledgerMovements ?? [];
  $ledgerAccrued = $ledgerAccrued ?? [];
  $ledgerAccruedTotal = array_sum(array_map(static fn (array $a): int => (int) $a['cents'], $ledgerAccrued));
  if ($ledgerMovements !== [] || $ledgerAccrued !== [] || $ledgerBalanceCents !== 0):
  ?>
  <div class="section-header" id="saldo">
    <div class="section-icon">
      <i class="fas fa-coins"></i>
    </div>
    <div class="section-title">
      <h2><?= __('Saldo e movimenti') ?></h2>
      <p data-patron-balance="<?= $ledgerBalanceCents ?>"><?= htmlspecialchars(sprintf(__('Saldo da pagare: %s'), \App\Services\FineParameters::format(max(0, $ledgerBalanceCents))), ENT_QUOTES, 'UTF-8') ?></p>
    </div>
  </div>
  <?php if ($ledgerAccrued !== []): ?>
  <div class="alert-overdue" data-patron-accrued="<?= (int) $ledgerAccruedTotal ?>">
    <div class="alert-overdue-icon">
      <i class="fas fa-coins"></i>
    </div>
    <div class="alert-overdue-content">
      <h3><?= htmlspecialchars(sprintf(__('Multe in maturazione: %s'), \App\Services\FineParameters::format($ledgerAccruedTotal)), ENT_QUOTES, 'UTF-8') ?></h3>
      <p><?= __("L'importo può crescere fino alla restituzione, secondo le regole della biblioteca, e viene addebitato in quel momento.") ?></p>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($ledgerMovements !== []): ?>
  <div class="items-grid">
    <?php foreach ($ledgerMovements as $mov):
      $movCents = \App\Services\FineParameters::decimalToCents($mov['importo']);
      $movText = \App\Services\PatronLedger::describe($mov);
    ?>
      <div class="item-card" data-patron-movement="<?= htmlspecialchars((string) $mov['tipo'], ENT_QUOTES, 'UTF-8') ?>">
        <div class="item-inner">
          <div class="item-info">
            <h3 class="item-title"><?= htmlspecialchars(\App\Services\PatronLedger::typeLabel((string) $mov['tipo']), ENT_QUOTES, 'UTF-8') ?></h3>
            <div class="item-badges">
              <div class="status-badge <?= $movCents > 0 ? 'badge-overdue' : 'badge-active' ?>">
                <i class="fas <?= $movCents > 0 ? 'fa-arrow-up' : 'fa-arrow-down' ?>"></i>
                <span><?= htmlspecialchars(\App\Services\FineParameters::format($movCents), ENT_QUOTES, 'UTF-8') ?></span>
              </div>
              <div class="status-badge badge-date">
                <i class="fas fa-calendar"></i>
                <span><?= format_date((string) $mov['created_at'], false, '/') ?></span>
              </div>
              <?php if (!empty($mov['libro_titolo']) || $movText !== ''): ?>
              <div class="status-badge badge-date">
                <i class="fas fa-info-circle"></i>
                <span><?= htmlspecialchars(trim(($movText !== '' ? $movText : '') . (!empty($mov['libro_titolo']) ? ' — ' . (string) $mov['libro_titolo'] : ''), ' —'), ENT_QUOTES, 'UTF-8') ?></span>
              </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="section-divider"></div>
  <?php endif; ?>

  <div class="section-header">
    <div class="section-title">
      <h2><?= __("Prestiti passati") ?></h2>
      <p><?= count($pastPrestiti); ?> <?= __n('prestito passato', 'prestiti passati', count($pastPrestiti)) ?></p>
    </div>
  </div>

  <?php if (empty($pastPrestiti)): ?>
    <div class="empty-state">
      <h3><?= __("Nessun prestito passato") ?></h3>
      <p><?= __("Non hai prestiti passati") ?></p>
    </div>
  <?php else: ?>
    <div class="items-grid">
      <?php foreach ($pastPrestiti as $loan):
        $cover = resolveCoverUrl($loan);
        // Etichetta canonica dello stato (translate_loan_status, #333): lo storico
        // contiene solo stati chiusi (restituito/perso/danneggiato/annullato/scaduto).
        $statusLabel = translate_loan_status((string) $loan['stato']);
        $hasReview = !empty($loan['has_review']);
        // Un prestito annullato/scaduto non è mai uscito: nessuna recensione
        // proponibile (il server la rifiuterebbe: richiede restituito/in corso).
        $canReview = !in_array($loan['stato'], ['annullato', 'scaduto'], true);
        $returnDate = $loan['data_restituzione'] ?? '';
      ?>
        <div class="item-card">
          <div class="item-inner">
            <a href="<?= htmlspecialchars(reservationBookUrl($loan), ENT_QUOTES, 'UTF-8'); ?>" class="item-cover">
              <div class="pk-book__blank pk-book__blank--compact" aria-hidden="true"><div class="pk-book__blank-title"><?= HtmlHelper::e($loan['titolo'] ?? ''); ?></div></div>
              <img src="<?= htmlspecialchars($cover, ENT_QUOTES, 'UTF-8'); ?>" alt="<?= htmlspecialchars(__('Copertina'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy" data-cover-fallback>
            </a>
            <div class="item-info">
              <h3 class="item-title"><a href="<?= htmlspecialchars(reservationBookUrl($loan), ENT_QUOTES, 'UTF-8'); ?>"><?= HtmlHelper::e($loan['titolo'] ?? ''); ?></a></h3>
              <div class="item-badges">
                <div class="status-badge badge-status">
                  <span><?= HtmlHelper::e($statusLabel); ?></span>
                </div>
                <?php if ($returnDate): ?>
                  <div class="status-badge badge-date">
                    <span><?= format_date($returnDate, false, '/'); ?></span>
                  </div>
                <?php endif; ?>
              </div>
              <?php if ($hasReview || $canReview): ?>
              <button type="button" class="btn-review" <?= $hasReview ? 'disabled' : ''; ?> data-book-id="<?= (int)$loan['libro_id']; ?>" data-book-title="<?= htmlspecialchars((string) ($loan['titolo'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                <span><?= $hasReview ? __('Già recensito') : __('Lascia una recensione') ?></span>
              </button>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="section-divider"></div>

  <div class="section-header">
    <div class="section-title">
      <h2><?= __("Le tue recensioni") ?></h2>
      <p><?= count($myReviews); ?> <?= __n('recensione', 'recensioni', count($myReviews)) ?></p>
    </div>
  </div>

  <?php if (empty($myReviews)): ?>
    <div class="empty-state">
      <h3><?= __("Nessuna recensione") ?></h3>
      <p><?= __("Non hai ancora lasciato recensioni") ?></p>
    </div>
  <?php else: ?>
    <div class="items-grid">
      <?php foreach ($myReviews as $review):
        $cover = resolveCoverUrl($review, 'libro_copertina');
        $statusLabels = [
          'pendente' => __('In attesa di approvazione'),
          'approvata' => __('Approvata'),
          'rifiutata' => __('Rifiutata'),
        ];
        $status = (string)($review['stato'] ?? 'pendente');
        $statusLabel = $statusLabels[$status] ?? ucfirst($status);
      ?>
        <div class="item-card">
          <div class="item-inner">
            <a href="<?= htmlspecialchars(reservationBookUrl($review), ENT_QUOTES, 'UTF-8'); ?>" class="item-cover">
              <div class="pk-book__blank pk-book__blank--compact" aria-hidden="true"><div class="pk-book__blank-title"><?= HtmlHelper::e($review['libro_titolo'] ?? ''); ?></div></div>
              <img src="<?= htmlspecialchars($cover, ENT_QUOTES, 'UTF-8'); ?>" alt="<?= htmlspecialchars(__('Copertina'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy" data-cover-fallback>
            </a>
            <div class="item-info">
              <h3 class="item-title"><a href="<?= htmlspecialchars(reservationBookUrl($review), ENT_QUOTES, 'UTF-8'); ?>"><?= HtmlHelper::e($review['libro_titolo'] ?? ''); ?></a></h3>
              <div class="item-badges">
                <div class="status-badge badge-review--<?= HtmlHelper::e($status) ?>">
                  <span><?= HtmlHelper::e($statusLabel); ?></span>
                </div>
                <div class="status-badge badge-date">
                  <span><?= format_date($review['created_at'] ?? '', false, '/'); ?></span>
                </div>
              </div>
              <div class="review-stars" aria-label="<?= htmlspecialchars(__('%d stelle su 5', (int) $review['stelle']), ENT_QUOTES, 'UTF-8') ?>">
                <?php for ($i = 1; $i <= 5; $i++): ?>
                  <i class="<?= $i <= (int)$review['stelle'] ? 'fas' : 'far'; ?> fa-star" aria-hidden="true"></i>
                <?php endfor; ?>
              </div>
              <?php if (!empty($review['titolo'])): ?>
                <div class="review-heading">
                  "<?= HtmlHelper::e($review['titolo']); ?>"
                </div>
              <?php endif; ?>
              <?php if (!empty($review['descrizione'])): ?>
                <div class="review-text">
                  <?= nl2br(HtmlHelper::e($review['descrizione'])); ?>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<div id="reviewModal" class="review-modal" role="dialog" aria-modal="true" aria-hidden="true">
  <div class="review-modal__dialog">
    <div class="review-modal__header">
      <h3 class="review-modal__title">
        <?= __('Lascia una recensione') ?>
      </h3>
      <button type="button" class="review-modal__close" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>" data-review-modal-close>&times;</button>
    </div>
    <div id="reviewBookTitle" class="review-modal__subtitle"></div>
    <form id="reviewForm">
      <input type="hidden" id="review-book-id" name="libro_id">
      <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e($csrfToken); ?>">

      <div class="review-modal__field">
        <label class="review-modal__label" for="review-stelle"><?= __('Valutazione *') ?></label>
        <select id="review-stelle" name="stelle" class="review-modal__select" required aria-required="true">
          <option value=""><?= __("Seleziona") ?></option>
          <option value="5">★★★★★ - <?= __('Eccellente') ?></option>
          <option value="4">★★★★☆ - <?= __('Molto buono') ?></option>
          <option value="3">★★★☆☆ - <?= __('Buono') ?></option>
          <option value="2">★★☆☆☆ - <?= __('Mediocre') ?></option>
          <option value="1">★☆☆☆☆ - <?= __('Scarso') ?></option>
        </select>
      </div>

      <div class="review-modal__field">
        <label class="review-modal__label" for="review-titolo"><?= __('Titolo (opzionale)') ?></label>
        <input type="text" id="review-titolo" name="titolo" maxlength="255" class="review-modal__input" placeholder="<?= htmlspecialchars(__('Es. Un libro straordinario!'), ENT_QUOTES, 'UTF-8') ?>">
      </div>

      <div class="review-modal__field">
        <label class="review-modal__label" for="review-descrizione"><?= __('Recensione (opzionale)') ?></label>
        <textarea id="review-descrizione" name="descrizione" rows="5" maxlength="2000" class="review-modal__textarea" placeholder="<?= htmlspecialchars(__('Condividi la tua opinione su questo libro...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
      </div>

      <div class="review-modal__actions">
        <button type="button" class="review-modal__button review-modal__button--secondary" data-review-modal-close><?= __("Annulla") ?></button>
        <button type="submit" class="review-modal__button review-modal__button--primary"><?= __('Invia recensione') ?></button>
      </div>
    </form>
  </div>
</div>

<script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('star-rating/dist/star-rating.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script<?= csp_nonce_attr() ?>>
// Global __ function for JavaScript inline handlers (onsubmit, onclick, etc.)
if (typeof window.__ === 'undefined') {
  window.__ = function(key) {
    return key; // Return key as-is if translation not available
  };
}

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('img[data-cover-fallback]').forEach(image => {
    const swapToPlaceholder = () => {
      image.src = (window.BASE_PATH || '') + '/uploads/copertine/placeholder.jpg';
    };
    image.addEventListener('error', swapToPlaceholder, { once: true });
    // Un 404 immediato può scattare prima di DOMContentLoaded: a quel punto
    // l'evento error è già passato e il listener non verrà mai chiamato.
    if (image.complete && image.naturalWidth === 0) {
      swapToPlaceholder();
    }
  });

  const modal = document.getElementById('reviewModal');
  const form = document.getElementById('reviewForm');
  const bookTitleEl = document.getElementById('reviewBookTitle');
  const bookIdInput = document.getElementById('review-book-id');
  const starSelect = document.getElementById('review-stelle');
  const closeButtons = modal.querySelectorAll('[data-review-modal-close]');
  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  const hiddenCsrfInput = form.querySelector('input[name="csrf_token"]');

  let starRatingInstance = null;

  if (starSelect && typeof StarRating !== 'undefined') {
    starRatingInstance = new StarRating(starSelect, {
      classNames: {
        active: 'gl-active',
        base: 'gl-star-rating',
        selected: 'gl-selected'
      },
      clearable: false,
      maxStars: 5,
      tooltip: <?= json_encode(__('Seleziona la valutazione'), JSON_HEX_TAG) ?>
    });
  }

  const resetStars = () => {
    if (!starSelect) {
      return;
    }
    starSelect.value = '';
    starSelect.dispatchEvent(new Event('change'));

  };

  const openModal = (bookId, title) => {
    form.reset();
    if (hiddenCsrfInput && csrfMeta) {
      hiddenCsrfInput.value = csrfMeta.getAttribute('content') || hiddenCsrfInput.value;
    }
    resetStars();
    bookIdInput.value = bookId;
    bookTitleEl.textContent = title;

    modal.classList.add('is-active');
    modal.setAttribute('aria-hidden', 'false');
  };

  const closeModal = () => {
    modal.classList.remove('is-active');
    modal.setAttribute('aria-hidden', 'true');
  };

  document.querySelectorAll('.btn-review').forEach(button => {
    if (button.disabled) {
      return;
    }

    button.addEventListener('click', () => {
      const bookId = button.dataset.bookId;
      const title = button.dataset.bookTitle || '';
      openModal(bookId, title);
    });
  });

  closeButtons.forEach(btn => {
    btn.addEventListener('click', closeModal);
  });

  modal.addEventListener('click', event => {
    if (event.target === modal) {
      closeModal();
    }
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && modal.classList.contains('is-active')) {
      closeModal();
    }
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();

    const formData = new FormData(form);
    const stelleValue = formData.get('stelle');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : formData.get('csrf_token');

    if (!stelleValue) {
      Swal.fire({
        icon: 'warning',
        title: __('Attenzione'),
        text: __('Seleziona una valutazione prima di inviare la recensione.'),
        confirmButtonText: __('OK')
      });
      return;
    }

    const payload = {
      libro_id: formData.get('libro_id'),
      stelle: stelleValue,
      titolo: (formData.get('titolo') || '').trim(),
      descrizione: (formData.get('descrizione') || '').trim(),
      csrf_token: csrfToken || ''
    };

    try {
      const response = await fetch(window.BASE_PATH + '/api/user/recensioni', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-Token': payload.csrf_token
        },
        credentials: 'same-origin',
        body: JSON.stringify(payload)
      });

      const result = await response.json();

      if (result.success) {
        Swal.fire({
          icon: 'success',
          title: __('Successo!'),
          text: result.message || __('Recensione inviata con successo!'),
          confirmButtonText: __('OK')
        }).then(() => {
          closeModal();
          window.location.reload();
        });
      } else {
        Swal.fire({
          icon: 'error',
          title: __('Errore'),
          text: result.message || <?= json_encode(__("Impossibile inviare la recensione."), JSON_HEX_TAG) ?>,
          confirmButtonText: __('OK')
        });
      }
    } catch (error) {
      console.error('Errore invio recensione:', error);
      Swal.fire({
        icon: 'error',
        title: __('Errore di connessione'),
        text: __('Impossibile comunicare con il server. Riprova più tardi.'),
        confirmButtonText: __('OK')
      });
    }
  });
});
</script>
