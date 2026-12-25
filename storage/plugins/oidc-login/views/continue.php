<?php
/**
 * Page between a form of the application and the identity provider.
 *
 * @var string $href the provider's address, already escaped
 */
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(substr(\App\Support\I18n::getLocale(), 0, 2), ENT_QUOTES, 'UTF-8') ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <meta http-equiv="refresh" content="0;url=<?= $href ?>">
  <title><?= htmlspecialchars(__('Reindirizzamento in corso'), ENT_QUOTES, 'UTF-8') ?></title>
</head>
<body>
  <p><a href="<?= $href ?>" rel="noreferrer"><?= htmlspecialchars(__('Continua verso il servizio di accesso esterno'), ENT_QUOTES, 'UTF-8') ?></a></p>
</body>
</html>
