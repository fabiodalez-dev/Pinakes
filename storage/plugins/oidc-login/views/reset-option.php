<?php
declare(strict_types=1);
/**
 * On the password reset page, for an account that an external identity opens too.
 *
 * @var bool $asked ticked already, before the new password was refused
 */
?>
<div>
  <input type="hidden" name="close_access_offered[]" value="oidc-login">
  <label for="oidc_unlink" class="auth-check">
    <input id="oidc_unlink" name="close_access[]" type="checkbox" value="oidc-login" aria-describedby="oidc_unlink-help"<?= $asked ? ' checked' : '' ?> />
    <span><?= htmlspecialchars(__('Scollega anche il servizio di accesso esterno'), ENT_QUOTES, 'UTF-8') ?></span>
  </label>
  <p id="oidc_unlink-help" class="auth-help"><?= htmlspecialchars(__("Questo account si apre anche con un'identità esterna, e la nuova password non la scollega. Spunta la casella se non l'hai collegata tu."), ENT_QUOTES, 'UTF-8') ?></p>
</div>
