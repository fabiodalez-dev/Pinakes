<?php
/**
 * @var string $href
 * @var string $label
 */
?>
<p class="auth-switch"><?= htmlspecialchars(__('oppure'), ENT_QUOTES, 'UTF-8') ?></p>
<p class="auth-switch">
  <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="auth-btn" data-testid="oidc-login">
    <i class="fas fa-right-to-bracket" aria-hidden="true"></i>
    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
  </a>
</p>
