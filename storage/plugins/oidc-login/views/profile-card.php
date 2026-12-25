<?php
/**
 * @var bool $linked
 * @var bool $needsLink no link opens the account as things are
 * @var bool $available the provider is configured
 * @var bool $noticeOk
 * @var string|null $noticeText
 * @var string $linkAction
 * @var string $unlinkAction
 */
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<div class="card" id="oidc-login">
  <h2 class="card-title">
    <i class="fas fa-right-to-bracket"></i>
    <?= $e(__('Accesso esterno')) ?>
  </h2>
  <?php if ($noticeText !== null): ?>
    <div class="alert <?= $noticeOk ? 'alert-success' : 'alert-error' ?>" role="alert"><?= $e($noticeText) ?></div>
  <?php endif; ?>
  <?php if ($linked): ?>
    <p style="color: #6b7280; font-size: 0.875rem; margin-bottom: 1rem;">
      <?= $e(__('Il tuo account è collegato al servizio di accesso esterno. Se lo scolleghi potrai accedere solo con la password: se non ne hai una, impostala prima con "Password dimenticata?".')) ?>
    </p>
    <form method="post" action="<?= $e($unlinkAction) ?>">
      <input type="hidden" name="csrf_token" value="<?= $e(\App\Support\Csrf::ensureToken()) ?>">
      <div class="form-actions">
        <button type="submit" class="ui-button btn-danger btn-secondary"><?= $e(__('Scollega')) ?></button>
      </div>
    </form>
  <?php endif; ?>
  <?php if ($needsLink && $available): ?>
    <p style="color: #6b7280; font-size: 0.875rem; margin-bottom: 1rem;">
      <?= $e($linked
          ? __('Questo collegamento per ora non basta per entrare: confermalo con la password attuale.')
          : __('Collega il tuo account al servizio di accesso esterno per entrare anche senza password. Per sicurezza ti chiediamo la password attuale.')) ?>
    </p>
    <form method="post" action="<?= $e($linkAction) ?>">
      <input type="hidden" name="csrf_token" value="<?= $e(\App\Support\Csrf::ensureToken()) ?>">
      <div class="form-group">
        <label class="form-label" for="oidc-current-password"><?= $e(__('Password attuale')) ?></label>
        <input class="form-input" type="password" id="oidc-current-password" name="current_password" autocomplete="current-password" required aria-required="true">
      </div>
      <div class="form-actions">
        <button type="submit" class="ui-button btn-primary">
          <i class="fas fa-link"></i>
          <?= $e(__('Collega')) ?>
        </button>
      </div>
    </form>
  <?php endif; ?>
</div>
