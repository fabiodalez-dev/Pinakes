<?php
/** @var string|\Psr\Http\Message\StreamInterface $content */
// Expects $content

use App\Support\Branding;
use App\Support\ConfigStore;
use App\Support\HtmlHelper;
use App\Support\I18n;

$appName = (string) ConfigStore::get('app.name', 'Pinakes');
$logoPath = Branding::logo();
$appLogo = $logoPath !== '' ? url($logoPath) : '';
$appInitial = mb_strtoupper(mb_substr($appName, 0, 1));
$isCatalogueMode = ConfigStore::isCatalogueMode();
$adminSearchLabel = __('Cerca nel catalogo');
$versionFile = __DIR__ . '/../../version.json';
$versionData = file_exists($versionFile) ? json_decode(file_get_contents($versionFile), true) : null;
$appVersion = $versionData['version'] ?? '0.1.0';
$assetRoot = __DIR__ . '/../../public/assets';
$vendorCssVersion = (string) (@filemtime($assetRoot . '/vendor.css') ?: $appVersion);
$mainBundleVersion = (string) (@filemtime($assetRoot . '/main.bundle.js') ?: $appVersion);
$vendorBundleVersion = (string) (@filemtime($assetRoot . '/vendor.bundle.js') ?: $appVersion);
$currentLocale = I18n::getLocale();
$htmlLang = substr($currentLocale, 0, 2);
?><!doctype html>
<html lang="<?= htmlspecialchars($htmlLang, ENT_QUOTES, 'UTF-8') ?>">

<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title><?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars(__("Library Management System"), ENT_QUOTES, 'UTF-8') ?></title>
  <meta name="csrf-token" content="<?php echo App\Support\Csrf::ensureToken(); ?>" />
  <?php // Read by libraries that create <style> at runtime (FullCalendar looks
        // for meta[name="csp-nonce"]). The admin area is never shared-cached,
        // so the per-request value never outlives its response. ?>
  <meta name="csp-nonce" content="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>" />
  <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(url('/favicon.ico'), ENT_QUOTES, 'UTF-8') ?>">
  <script<?= csp_nonce_attr() ?>>window.BASE_PATH = <?= json_encode(\App\Support\HtmlHelper::getBasePath(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('vendor.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($vendorCssVersion, ENT_QUOTES, 'UTF-8') ?>" />
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('flatpickr-custom.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" />
  <?php $mainCssVersion = (string) (@filemtime(__DIR__ . '/../../public/assets/main.css') ?: $appVersion); ?>
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('main.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($mainCssVersion, ENT_QUOTES, 'UTF-8') ?>" />
  <?php $adminUiVersion = (string) (@filemtime(__DIR__ . '/../../public/assets/admin-ui.css') ?: $appVersion); ?>
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('admin-ui.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($adminUiVersion, ENT_QUOTES, 'UTF-8') ?>" />
  <?php require __DIR__ . '/partials/interface-theme.php';
  $interfaceVersion = (string) max((int) @filemtime($assetRoot . '/interface-tokens.css'), (int) @filemtime($assetRoot . '/interface-ui.css')); ?>
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('fonts/fonts.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('interface-tokens.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($interfaceVersion, ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('interface-ui.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($interfaceVersion, ENT_QUOTES, 'UTF-8') ?>">
  <?php $workspaceUiVersion = (string) (@filemtime($assetRoot . '/workspace-ui.css') ?: $appVersion); ?>
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('workspace-ui.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($workspaceUiVersion, ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('css/swal-theme.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" />
  <?php // Translation table: one cacheable script per locale, see TranslationScript. In the
  // head, like the frontend layout: at the end of the body this blocking request held back
  // the deferred bundles (SweetAlert among them) while the page above it was already
  // clickable, so an early click on a confirm button fell back to window.confirm(). ?>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(\App\Support\TranslationScript::url(I18n::getLocale()), ENT_QUOTES, 'UTF-8') ?>"></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('js/pk-actions.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>"></script>
  <script<?= csp_nonce_attr() ?>>
    (function () {
      if (typeof window.__ !== 'function') {
        window.__ = function (message, ...args) {
          if (typeof message !== 'string') {
            return '';
          }
          // The table is already loaded (script above): scripts inside the page run
          // before the full helper at the end of the body, and must be translated too.
          message = (window.i18nTranslations || {})[message] || message;
          if (!args.length) {
            return message;
          }
	          let argIndex = 0;
	          return message.replace(/%(\d+\$)?[sd]/g, function (match, position) {
	            const index = position ? parseInt(position, 10) - 1 : argIndex++;
	            const value = args[index];
	            return value !== undefined ? String(value) : '';
	          });
	        };
      }
      if (typeof window.__n !== 'function') {
        window.__n = function (singular, plural, count, ...args) {
          const base = count === 1 ? singular : plural;
          return window.__(base, ...args);
        };
      }
    })();
  </script>

  <?php
  // Hook: Allow plugins to enqueue assets in the head (e.g., CSS, fonts, meta tags)
  do_action('assets.head');

  if (!empty($headLinks) && is_array($headLinks)) {
    foreach ($headLinks as $hl) {
      if (!is_array($hl)) { continue; }
      $out = '<link';
      foreach (['rel', 'type', 'title', 'href'] as $attr) {
        if (!empty($hl[$attr])) {
          $val = (string) $hl[$attr];
          if ($attr === 'href') {
            $sanitized = filter_var($val, FILTER_SANITIZE_URL);
            if ($sanitized === false || !preg_match('#^(https?://|/)#i', $sanitized)) { continue; }
            $val = $sanitized;
          }
          $out .= ' ' . $attr . '="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '"';
        }
      }
      echo $out . ">\n";
    }
  }
  ?>

  <style<?= csp_nonce_attr() ?>>
    /* Mobile fixes */
    @media (max-width: 1024px) {
      #notifications-badge {
        margin-top: 8px;
      }
    }
    /* "99+" is wider than the 1.5rem circle: grow into a pill instead of clipping. */
    #notifications-badge {
      width: auto;
      min-width: 1.5rem;
      padding: 0 0.3rem;
      font-size: 0.75rem;
    }
    /* Notifications dropdown: on phones the panel is anchored to the (right-hand)
       bell button, so a near-full-width panel overflowed the right edge and was
       clipped. Pin it to the viewport instead and centre it within the screen.
       Kept as explicit CSS (not Tailwind classes) because main.css is a purged
       JIT build and would not include new utility classes without a rebuild.
       Above the md breakpoint the Tailwind classes (absolute, right-0) apply. */
    @media (max-width: 767px) {
      #notifications-dropdown {
        position: fixed;
        left: 1rem;
        right: 1rem;
        top: 4rem;
        width: auto;
        max-width: 28rem;
        margin-left: auto;
        margin-right: auto;
        transform: none;
      }
    }
  </style>
  <?php
  // Issue #291: apply the admin-configured custom CSS to the admin chrome too
  // (it previously reached only the frontend layout + auth pages), so rules
  // targeting admin pages — e.g. hiding unused fields on the book form — take
  // effect. Emitted LAST in <head> so it can override the app's own styles.
  // Same render-time ContentSanitizer::sanitizeCustomCss() guard as elsewhere.
  require __DIR__ . '/auth/partials/custom-css.php';
  ?>
</head>

<body class="admin-shell bg-gray-50 text-gray-900 antialiased">
  <a class="pk-skip-link" href="#workspace-content"><?= __("Vai al contenuto") ?></a>
  <!-- Mobile Menu Overlay -->
  <div id="mobile-menu-overlay"
    class="fixed inset-0 bg-black/50 backdrop-blur-sm z-40 lg:hidden hidden transition-opacity duration-300"></div>

  <div class="min-h-screen flex">
    <!-- Minimal White Sidebar -->
    <?php
    // Only show sidebar for admin/staff users
    $isAdminOrStaff = \App\Support\Permissions::can('backend.access');
    // Notifications are an operator surface a custom role cannot open (/admin/notifications).
    $isBuiltInOperator = in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true);
    $sidebarStyle = !$isAdminOrStaff ? 'display: none;' : '';
    ?>
    <aside id="sidebar"
      class="fixed lg:static inset-y-0 left-0 z-50 w-72 lg:w-64 xl:w-72 bg-white border-r border-gray-200 shadow-lg transform -translate-x-full lg:translate-x-0 transition-all duration-300 ease-in-out flex flex-col"
      style="<?= $sidebarStyle ?>">

      <!-- Sidebar Header: blocco logo centrato; il close mobile è in absolute
           così non sbilancia il centraggio (visibile solo < lg) -->
      <div class="relative flex items-center justify-center px-6 shrink-0">
        <a href="<?= htmlspecialchars(url('/'), ENT_QUOTES, 'UTF-8') ?>" class="flex flex-col items-center gap-2 hover:opacity-80 transition-opacity cursor-pointer">
          <div class="w-12 h-12 rounded-xl bg-white flex items-center justify-center">
            <?php if ($appLogo !== ''): ?>
              <img src="<?php echo HtmlHelper::e($appLogo); ?>" alt="<?php echo HtmlHelper::e($appName); ?>"
                class="max-h-[45px] w-auto object-contain">
            <?php else: ?>
              <span class="text-gray-700 font-semibold text-lg"><?php echo HtmlHelper::e($appInitial); ?></span>
            <?php endif; ?>
          </div>
          <div class="leading-none text-center">
            <span class="font-bold text-lg leading-tight text-gray-900 block"><?php echo HtmlHelper::e($appName); ?></span>
            <div class="text-[11px] uppercase tracking-wide font-semibold text-gray-500">
              <?= __("Library Management System") ?>
            </div>
            <div class="text-[10px] text-gray-600 font-mono mt-0.5">v<?php echo HtmlHelper::e($appVersion); ?></div>
          </div>
        </a>

        <!-- Mobile Close Button -->
        <button id="close-mobile-menu" type="button" aria-label="<?= HtmlHelper::e(__('Chiudi menu')) ?>" class="lg:hidden absolute right-3 top-6 p-2 rounded-lg hover:bg-gray-100 transition-colors">
          <i class="fas fa-times text-gray-500"></i>
        </button>
      </div>

      <div class="pk-nav-search" data-navigation-search hidden>
        <label for="workspace-nav-search"><?= __('Trova una sezione') ?></label>
        <input id="workspace-nav-search" type="search" placeholder="<?= HtmlHelper::e(__('Cerca nel menu…')) ?>" autocomplete="off" aria-controls="workspace-navigation">
        <p data-navigation-empty role="status" hidden><?= __('Nessuna sezione trovata. Prova un altro termine.') ?></p>
      </div>

      <!-- Navigation Menu (includes Quick Actions — single scrollable area) -->
      <nav id="workspace-navigation" aria-label="<?= HtmlHelper::e(__('Navigazione gestione')) ?>" class="flex-1 px-4 pt-2 pb-24 space-y-2 overflow-y-auto scrollbar-thin scrollbar-thumb-gray-300">
<?php if (!in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true)): require __DIR__ . '/partials/role-navigation.php'; else: ?>
            <?php
            // The layout is required inside the controller method, so the
            // connection that controller holds is usually in scope: use it
            // rather than let the sidebar open one of its own.
            $layoutHintDb = null;
            if (isset($container) && $container instanceof \Psr\Container\ContainerInterface && $container->has('db') && $container->get('db') instanceof \mysqli) {
                $layoutHintDb = $container->get('db');
            } elseif (isset($db) && $db instanceof \mysqli) {
                $layoutHintDb = $db;
            }
            ?>
            <?php
            $layoutArticlesActive = \App\Support\PeriodicalArticlesHint::stateForLayout($layoutHintDb) === \App\Support\PeriodicalArticlesHint::ACTIVE;
            // The quick search finds articles and periodicals too when the
            // emeroteca is active (#453): its label says so.
            $adminSearchLabel = $layoutArticlesActive
                ? __('Cerca libri, articoli, periodici, autori, editori, utenti...')
                : __('Cerca libri, autori, editori, utenti...');
            ?>
        <!-- Main Navigation -->
        <div class="space-y-1">
          <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">
            <?= __("Menu Principale") ?>
          </div>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-tachometer-alt text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Dashboard") ?></div>
              <div class="text-xs text-gray-600"><?= __("Panoramica generale") ?></div>
            </div>
          </a>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/books'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-book text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Libri") ?></div>
              <div class="text-xs text-gray-500"><?= __("Gestione collezione") ?></div>
            </div>
          </a>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/authors'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-user-edit text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Autori") ?></div>
              <div class="text-xs text-gray-500"><?= __("Gestione autori") ?></div>
            </div>
          </a>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/publishers'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-building text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Editori") ?></div>
              <div class="text-xs text-gray-500"><?= __("Case editrici") ?></div>
            </div>
          </a>

          <?php if (\App\Support\Features::enabled('suppliers')): // optional module (Settings → Modules) ?>
          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/suppliers'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-truck text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Fornitori") ?></div>
              <div class="text-xs text-gray-500"><?= __("Acquisti e forniture") ?></div>
            </div>
          </a>
          <?php endif; ?>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/genres'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-tags text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Generi") ?></div>
              <div class="text-xs text-gray-500"><?= __("Generi e sottogeneri") ?></div>
            </div>
          </a>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/series'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-layer-group text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Collane") ?></div>
              <div class="text-xs text-gray-500"><?= __("Serie e collane di libri") ?></div>
            </div>
          </a>

          <?php if (!$isCatalogueMode): ?>
            <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
              href="<?= htmlspecialchars(url('/admin/loans'), ENT_QUOTES, 'UTF-8') ?>">
              <div
                class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
                <i class="fas fa-handshake text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium"><?= __("Prestiti") ?></div>
                <div class="text-xs text-gray-500"><?= __("Gestione prestiti") ?></div>
              </div>
            </a>
          <?php endif; ?>

          <?php if (\App\Support\Features::enabled('visitor_log')): // optional module; also off in catalogue mode ?>
          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/attendance'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-door-open text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Presenze") ?></div>
              <div class="text-xs text-gray-500"><?= __("Registro ingressi") ?></div>
            </div>
          </a>
          <?php endif; ?>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/placement'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-warehouse text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Collocazione") ?></div>
              <div class="text-xs text-gray-500"><?= __("Scaffali e mensole") ?></div>
            </div>
          </a>

          <?php if (\App\Support\Features::enabled('stocktake')): // optional module (Settings → Modules) ?>
          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/inventory'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-clipboard-check text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Revisione inventariale") ?></div>
              <div class="text-xs text-gray-500"><?= __("Verifica le copie sugli scaffali") ?></div>
            </div>
          </a>
          <?php endif; ?>

          <?php
          // Plugin hook: lets optional plugins (e.g. archives) inject their own
          // sidebar menu entries. Handlers echo HTML directly. Matches the
          // existing admin-sidebar Tailwind pattern used above. Only fire for
          // admin/staff — the sidebar is already hidden via `display: none` for
          // regular users, but running the hook would still execute plugin
          // callbacks and embed admin markup in the DOM for non-privileged users.
          if ($isAdminOrStaff) {
              \App\Support\Hooks::do('admin.menu.render');
          }
          ?>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/users'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-users text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Utenti") ?></div>
              <div class="text-xs text-gray-500"><?= __("Gestione utenti") ?></div>
            </div>
          </a>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/statistics'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-chart-bar text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Statistiche") ?></div>
              <div class="text-xs text-gray-500"><?= __("Report e analisi") ?></div>
            </div>
          </a>

          <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
            href="<?= htmlspecialchars(url('/admin/reviews'), ENT_QUOTES, 'UTF-8') ?>">
            <div
              class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
              <i class="fas fa-star text-gray-600"></i>
            </div>
            <div class="ml-3">
              <div class="font-medium"><?= __("Recensioni") ?></div>
              <div class="text-xs text-gray-500"><?= __("Gestione recensioni") ?></div>
            </div>
          </a>

          <?php if (isset($_SESSION['user']['tipo_utente']) && $_SESSION['user']['tipo_utente'] === 'admin'): ?>
            <a class="nav-link group flex items-center px-4 py-3 rounded-lg text-gray-700" href="<?= htmlspecialchars(url('/admin/roles'), ENT_QUOTES, 'UTF-8') ?>"><i class="fas fa-user-shield"></i><span class="ml-3"><?= __('Ruoli e permessi') ?></span></a>
            <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
              href="<?= htmlspecialchars(url('/admin/plugins'), ENT_QUOTES, 'UTF-8') ?>">
              <div
                class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
                <i class="fas fa-puzzle-piece text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium"><?= __("Plugin") ?></div>
                <div class="text-xs text-gray-500"><?= __("Estensioni") ?></div>
              </div>
            </a>

            <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
              href="<?= htmlspecialchars(url('/admin/themes'), ENT_QUOTES, 'UTF-8') ?>">
              <div
                class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
                <i class="fas fa-palette text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium"><?= __("Temi") ?></div>
                <div class="text-xs text-gray-500"><?= __("Personalizzazione aspetto") ?></div>
              </div>
            </a>

            <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
              href="<?= htmlspecialchars(url('/admin/books/bulk-enrich'), ENT_QUOTES, 'UTF-8') ?>">
              <div
                class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
                <i class="fas fa-magic text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium"><?= __("Arricchimento") ?></div>
                <div class="text-xs text-gray-500"><?= __("Arricchimento massivo ISBN") ?></div>
              </div>
            </a>
          <?php endif; ?>
        </div>

        <!-- System Configuration Section -->
        <?php if (isset($_SESSION['user']['tipo_utente']) && $_SESSION['user']['tipo_utente'] === 'admin'): ?>
          <div class="pt-6 mt-6 border-t border-gray-200">
            <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">
              <?= __("Configurazione") ?>
            </div>
            <div class="space-y-1 mt-3">
              <?php
              $workspaceSettingsSections = require __DIR__ . '/partials/settings-sections.php';
              $workspaceIsSettings = (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '') === url('/admin/settings');
              $workspaceSettingsCurrent = is_string($_GET['tab'] ?? null) && isset($workspaceSettingsSections[$_GET['tab']]) ? $_GET['tab'] : 'general';
              ?>
              <details id="workspace-settings-menu" class="pk-settings-nav" <?= $workspaceIsSettings ? 'open' : '' ?>>
                <summary class="pk-settings-nav__parent">
                  <i class="fas fa-cog" aria-hidden="true"></i>
                  <span><?= __('Impostazioni') ?><small><?= __('Configurazione sistema') ?></small></span>
                  <i class="fas fa-chevron-down pk-settings-nav__chevron" aria-hidden="true"></i>
                </summary>
                <div class="pk-settings-submenu">
                  <?php
                  $workspaceSettingsGroups = [];
                  foreach ($workspaceSettingsSections as $workspaceSettingsKey => $workspaceSettingsSection) {
                      $workspaceSettingsGroups[$workspaceSettingsSection['group']][$workspaceSettingsKey] = $workspaceSettingsSection;
                  }
                  foreach ($workspaceSettingsGroups as $workspaceSettingsGroupLabel => $workspaceSettingsGroupItems): ?>
                  <p class="pk-settings-submenu__group"><?= HtmlHelper::e($workspaceSettingsGroupLabel) ?></p>
                  <?php foreach ($workspaceSettingsGroupItems as $workspaceSettingsKey => $workspaceSettingsSection): ?>
                  <a class="nav-link pk-settings-link" href="<?= HtmlHelper::e(url('/admin/settings') . '?tab=' . $workspaceSettingsKey) ?>"
                     id="settings-nav-<?= HtmlHelper::e($workspaceSettingsKey) ?>"
                     data-settings-section="<?= HtmlHelper::e($workspaceSettingsKey) ?>"
                     data-navigation-keywords="<?= HtmlHelper::e(__('Impostazioni') . ' ' . $workspaceSettingsSection['label']) ?>"
                     <?= $workspaceIsSettings && $workspaceSettingsCurrent === $workspaceSettingsKey ? 'aria-current="page"' : '' ?>>
                    <i class="fas <?= HtmlHelper::e($workspaceSettingsSection['icon']) ?>" aria-hidden="true"></i>
                    <span><?= HtmlHelper::e($workspaceSettingsSection['label']) ?></span>
                  </a>
                  <?php endforeach; ?>
                  <?php endforeach; ?>
                </div>
              </details>

              <?php if (!$isCatalogueMode && \App\Support\Features::enabled('closures_calendar')): ?>
              <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
                href="<?= htmlspecialchars(url('/admin/calendar'), ENT_QUOTES, 'UTF-8') ?>">
                <div
                  class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
                  <i class="fas fa-calendar-times text-gray-600"></i>
                </div>
                <div class="ml-3">
                  <div class="font-medium"><?= __("Calendario chiusure") ?></div>
                  <div class="text-xs text-gray-500"><?= __("Giorni di chiusura e festività") ?></div>
                </div>
              </a>
              <?php endif; ?>

              <a class="nav-link group flex items-center px-4 py-3 rounded-lg transition-all duration-200 hover:bg-gray-100 text-gray-700 hover:text-gray-900"
                href="<?= htmlspecialchars(url('/admin/languages'), ENT_QUOTES, 'UTF-8') ?>">
                <div
                  class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-100 group-hover:bg-gray-200 transition-all duration-200">
                  <i class="fas fa-language text-gray-600"></i>
                </div>
                <div class="ml-3">
                  <div class="font-medium"><?= __("Lingue") ?></div>
                  <div class="text-xs text-gray-500"><?= __("Traduzioni e localizzazione") ?></div>
                </div>
              </a>
            </div>
          </div>
        <?php endif; ?>

        <!-- Statistics Section -->
        <div class="pt-6 mt-6 border-t border-gray-200">
          <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">
            <?= __("Statistiche Rapide") ?>
          </div>
          <div class="grid grid-cols-<?= $isCatalogueMode ? '1' : '2' ?> gap-3 mt-3">
            <div class="p-3 rounded-lg bg-gray-100 border border-gray-200 text-center">
              <div class="text-2xl font-bold text-gray-900" id="stats-books">-</div>
              <div class="text-xs text-gray-600 font-medium"><?= __("Libri") ?></div>
            </div>
            <?php if (!$isCatalogueMode): ?>
              <div class="p-3 rounded-lg bg-gray-100 border border-gray-200 text-center">
                <div class="text-2xl font-bold text-gray-900" id="stats-loans">-</div>
                <div class="text-xs text-gray-600 font-medium"><?= __("Prestiti") ?></div>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Quick Actions Section -->
        <div class="pb-4 mb-4 border-b border-gray-200">
          <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider"><?= __("Azioni Rapide") ?>
          </div>
          <div class="space-y-2 mt-3">
            <a href="<?= htmlspecialchars(url('/admin/books/create'), ENT_QUOTES, 'UTF-8') ?>"
              class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
              <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200">
                <i class="fas fa-plus text-sm text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium text-sm"><?= __("Nuovo Libro") ?></div>
                <div class="text-xs text-gray-600"><?= __("Aggiungi alla collezione") ?></div>
              </div>
            </a>

            <?php if ($layoutArticlesActive): ?>
            <a href="<?= htmlspecialchars(url('/admin/periodicals/articles/create'), ENT_QUOTES, 'UTF-8') ?>" id="sidebar-new-article"
              class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
              <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200">
                <i class="fas fa-newspaper text-sm text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium text-sm"><?= __("Nuovo articolo") ?></div>
                <div class="text-xs text-gray-600"><?= __("Da rivista o giornale") ?></div>
              </div>
            </a>
            <?php endif; ?>

            <?php if (!$isCatalogueMode): ?>
              <a href="<?= htmlspecialchars(url('/admin/loans/create'), ENT_QUOTES, 'UTF-8') ?>"
                class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
                <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200">
                  <i class="fas fa-handshake text-sm text-gray-600"></i>
                </div>
                <div class="ml-3">
                  <div class="font-medium text-sm"><?= __("Nuovo Prestito") ?></div>
                  <div class="text-xs text-gray-600"><?= __("Registra prestito") ?></div>
                </div>
              </a>

              <a href="<?= htmlspecialchars(url('/admin/loans/pending'), ENT_QUOTES, 'UTF-8') ?>"
                class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
                <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200">
                  <i class="fas fa-clock text-sm text-gray-600"></i>
                </div>
                <div class="ml-3">
                  <div class="font-medium text-sm"><?= __("Approva Prestiti") ?></div>
                  <div class="text-xs text-gray-600"><?= __("Richieste pendenti") ?></div>
                </div>
              </a>
            <?php endif; ?>

            <a href="<?= htmlspecialchars(url('/admin/maintenance/integrity-report'), ENT_QUOTES, 'UTF-8') ?>"
              class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
              <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200">
                <i class="fas fa-shield-alt text-sm text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium text-sm"><?= __("Manutenzione") ?></div>
                <div class="text-xs text-gray-600"><?= __("Integrità dati") ?></div>
              </div>
            </a>

            <a href="https://fabiodalez-dev.github.io/Pinakes/" target="_blank" rel="noopener noreferrer"
              class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
              <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200">
                <i class="fas fa-book text-sm text-gray-600"></i>
              </div>
              <div class="ml-3">
                <div class="font-medium text-sm"><?= __("Documentazione") ?></div>
                <div class="text-xs text-gray-600"><?= __("Guida online") ?></div>
              </div>
            </a>

            <?php if (isset($_SESSION['user']['tipo_utente']) && $_SESSION['user']['tipo_utente'] === 'admin'): ?>
            <a href="<?= htmlspecialchars(url('/admin/updates'), ENT_QUOTES, 'UTF-8') ?>" id="sidebar-updates-link"
              class="group flex items-center px-4 py-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 transition-all duration-200">
              <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-gray-200 relative">
                <i class="fas fa-sync-alt text-sm text-gray-600"></i>
                <span id="sidebar-update-badge" class="hidden absolute -top-1 -right-1 w-3 h-3 bg-green-500 rounded-full border-2 border-gray-100"></span>
              </div>
              <div class="ml-3">
                <div class="font-medium text-sm"><?= __("Aggiornamenti") ?></div>
                <div class="text-xs text-gray-600"><?= __("Verifica versioni") ?></div>
              </div>
            </a>
            <?php endif; ?>
          </div>
        </div>

      <?php endif; ?>
</nav>

      <!-- Sidebar Footer -->
      <div class="shrink-0 p-4 border-t border-gray-200 bg-white">
        <div class="flex items-center space-x-3">
          <div class="w-8 h-8 rounded-full bg-gray-200 flex items-center justify-center">
            <i class="fas fa-user text-gray-600 text-sm"></i>
          </div>
          <div class="flex-1">
            <div class="text-sm font-medium text-gray-900"><?= __("Admin") ?></div>
            <div class="text-xs text-gray-500"><?= __("Sistema attivo") ?></div>
          </div>
          <?php if (\App\Support\Permissions::can('settings.manage')): ?><a href="<?= htmlspecialchars(url('/admin/settings'), ENT_QUOTES, 'UTF-8') ?>"
            class="p-3 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20"
            title="<?= htmlspecialchars(__('Impostazioni'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas fa-cog text-lg text-gray-600 transform hover:rotate-12 transition-transform"></i>
          </a><?php endif; ?>
        </div>
      </div>
    </aside>

    <!-- Main Content -->
    <div class="flex-1 min-w-0">
      <!-- Enhanced Responsive Header -->
      <header class="sticky top-0 z-30 bg-white border-b border-gray-200 shadow-sm">
        <div class="px-4 sm:px-6 lg:px-8">
          <div class="flex items-center justify-between h-16 lg:h-20">

            <!-- Mobile Menu Button & Branding -->
            <div class="flex items-center gap-4 lg:hidden">
              <button id="mobile-menu-button" type="button" aria-controls="sidebar" aria-expanded="false" aria-label="<?= HtmlHelper::e(__('Apri menu')) ?>"
                class="p-2 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20">
                <i class="fas fa-bars text-xl text-gray-600"></i>
              </button>
              <div class="flex items-center space-x-3">
                <div class="w-10 h-10 rounded-xl bg-white border border-gray-100 flex items-center justify-center">
                  <?php if ($appLogo !== ''): ?>
                    <img src="<?php echo HtmlHelper::e($appLogo); ?>" alt="<?php echo HtmlHelper::e($appName); ?>"
                      class="w-9 h-9 object-contain">
                  <?php else: ?>
                    <span class="text-gray-800 font-semibold"><?php echo HtmlHelper::e($appInitial); ?></span>
                  <?php endif; ?>
                </div>
                <div class="hidden sm:block leading-none">
                  <span class="font-bold text-base text-gray-900 block"><?php echo HtmlHelper::e($appName); ?></span>
                  <div class="text-[11px] font-semibold uppercase tracking-wide" style="color:#d70161;">
                    <?= __("Library Management System") ?>
                  </div>
                </div>
              </div>
            </div>

            <!-- Enhanced Global Search (Desktop) -->
            <div class="hidden lg:flex flex-1 max-w-2xl mx-4 lg:mx-8">
              <div class="relative group w-full">
                <div
                  class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none transition-opacity duration-200">
                  <div class="flex items-center space-x-2">
                    <i class="fas fa-search text-gray-400 group-focus-within:text-gray-600 transition-colors"></i>
                    <span
                      class="hidden sm:inline text-xs text-gray-600 transition-colors"><?= htmlspecialchars($adminSearchLabel, ENT_QUOTES, 'UTF-8') ?></span>
                  </div>
                </div>
                <input type="text" id="global-search" title="<?= htmlspecialchars(__('Usa le virgolette per la grafia esatta: "Häffner" trova solo Häffner, non Haffner.'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($adminSearchLabel, ENT_QUOTES, 'UTF-8') ?>"
                  class="w-full pl-12 pr-4 py-3 lg:py-3.5 text-sm text-gray-800 bg-gray-50 border border-gray-300 rounded-2xl shadow-sm hover:shadow-md focus:border-gray-500 focus:outline-none focus:ring-2 focus:ring-gray-500/20 focus:bg-white transition-all duration-200 placeholder:text-gray-400"
                  autocomplete="off">

                <!-- Search Results Dropdown -->
                <div id="global-search-results"
                  class="absolute z-50 w-full mt-2 bg-white border border-gray-200 rounded-2xl shadow-2xl hidden max-h-96 overflow-y-auto">
                  <!-- Results populated via JavaScript -->
                </div>

                <!-- Search Shortcuts (visible on focus) -->
                <div
                  class="absolute right-3 top-1/2 -translate-y-1/2 hidden lg:flex items-center gap-1 opacity-0 group-focus-within:opacity-100 transition-opacity">
                  <kbd
                    class="px-2 py-1 text-xs font-medium bg-gray-100 text-gray-500 border border-gray-300 rounded" data-mod-key>Ctrl</kbd>
                  <kbd
                    class="px-2 py-1 text-xs font-medium bg-gray-100 text-gray-500 border border-gray-300 rounded">K</kbd>
                </div>
              </div>
            </div>

            <!-- Enhanced Header Actions -->
            <div class="flex items-center gap-1 sm:gap-2">

              <!-- Mobile Search Button -->
              <button id="mobile-search-button"
                class="lg:hidden p-3 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20"
                title="<?= htmlspecialchars(__("Cerca"), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas fa-search text-lg text-gray-600"></i>
              </button>

              <!-- Quick Stats (hidden on mobile) -->
              <div class="hidden xl:flex items-center gap-4 mr-4">
                <div class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200">
                  <div class="text-sm font-bold text-gray-900" id="header-books-count">-</div>
                  <div class="text-xs text-gray-600"><?= __("Libri") ?></div>
                </div>
                <?php if (!$isCatalogueMode): ?>
                  <div class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200">
                    <div class="text-sm font-bold text-gray-900" id="header-loans-count">-</div>
                    <div class="text-xs text-gray-600"><?= __("Prestiti") ?></div>
                  </div>
                <?php endif; ?>
              </div>

              <!-- Notifications with Enhanced Badge -->
              <?php if ($isBuiltInOperator): ?>
              <div class="relative">
                <button id="notifications-button"
                  class="relative p-3 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20"
                  title="<?= htmlspecialchars(__('Notifiche'), ENT_QUOTES, 'UTF-8') ?>">
                  <i class="fas fa-bell text-lg text-gray-600"></i>
                  <span id="notifications-badge"
                    class="hidden absolute -top-1 -right-1 w-6 h-6 rounded-full bg-red-500 text-white text-sm font-bold flex items-center justify-center shadow-lg ring-2 ring-white"></span>
                </button>

                <!-- Notifications Dropdown -->
                <div id="notifications-dropdown"
                  class="absolute left-1/2 -translate-x-1/2 md:left-auto md:right-0 md:translate-x-0 mt-2 w-[calc(100vw-2rem)] md:w-96 max-w-md bg-white border border-gray-200 rounded-2xl shadow-2xl hidden z-[100]">
                  <div class="p-4 border-b border-gray-200 flex items-center justify-between">
                    <h3 class="text-lg font-semibold text-gray-900"><?= __("Notifiche") ?></h3>
                    <button type="button" data-pk-action="admin-notifications-read-all"
                      class="text-xs text-gray-900 hover:text-gray-700 font-medium">
                      <?= __("Segna tutte come lette") ?>
                    </button>
                  </div>
                  <div class="max-h-96 overflow-y-auto" id="notifications-list">
                    <div id="notifications-empty" class="p-8 text-center text-sm text-gray-500">
                      <i class="fas fa-bell-slash text-3xl mb-2 text-gray-300"></i>
                      <p><?= __("Nessuna notifica") ?></p>
                    </div>
                  </div>
                  <div class="p-4 border-t border-gray-200 flex items-center justify-between">
                    <a href="<?= htmlspecialchars(url('/admin/notifications'), ENT_QUOTES, 'UTF-8') ?>" class="text-sm text-gray-900 hover:text-gray-700 font-medium">
                      <?= __("Vedi tutte le notifiche") ?>
                    </a>
                  </div>
                </div>
              </div>
              <?php endif; ?>

              <!-- Keyboard Shortcuts -->
              <button id="shortcuts-help"
                aria-label="<?= htmlspecialchars(__('Scorciatoie da tastiera'), ENT_QUOTES, 'UTF-8') ?>"
                class="hidden md:flex p-3 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20"
                title="<?= htmlspecialchars(__('Scorciatoie da tastiera'), ENT_QUOTES, 'UTF-8') ?> (?)">
                <i class="fas fa-keyboard text-lg text-gray-600"></i>
              </button>

              <!-- Settings Button -->
              <?php if (\App\Support\Permissions::can('settings.manage')): ?><a href="<?= htmlspecialchars(url('/admin/settings'), ENT_QUOTES, 'UTF-8') ?>"
                class="p-3 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20"
                title="<?= htmlspecialchars(__('Impostazioni'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas fa-cog text-lg text-gray-600 transform hover:rotate-12 transition-transform"></i>
              </a><?php endif; ?>

              <!-- Enhanced User Menu / Public Login -->
              <div class="relative ml-2">
                <?php $isLogged = !empty($_SESSION['user'] ?? null); ?>
                <?php if ($isLogged): ?>
                  <button id="user-menu-button"
                    class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-gray-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500/20">
                    <div class="w-10 h-10 rounded-xl flex items-center justify-center bg-gray-900 text-white shadow">
                      <i class="fas fa-user"></i>
                    </div>
                    <div class="hidden sm:block text-left">
                      <div class="text-sm font-medium text-gray-900">
                        <?php echo \App\Support\HtmlHelper::safe((string) ($_SESSION['user']['name'] ?? $_SESSION['user']['email'] ?? 'Utente')); ?>
                      </div>
                      <div class="text-xs text-gray-500">
                        <?php echo htmlspecialchars((string) ($_SESSION['user']['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                      </div>
                    </div>
                    <i class="fas fa-chevron-down text-sm text-gray-400 hidden sm:block transition-transform duration-200"
                      id="user-menu-arrow"></i>
                  </button>
                  <div id="user-menu-dropdown"
                    class="absolute right-0 mt-2 w-48 sm:w-56 bg-white border border-gray-200 rounded-2xl shadow-2xl hidden z-50 max-w-[calc(100vw-2rem)]">
                    <div class="p-2">
                      <a href="<?= htmlspecialchars(route_path('profile'), ENT_QUOTES, 'UTF-8') ?>"
                        class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-gray-100 transition-colors text-gray-700 no-underline">
                        <i class="fas fa-user-cog w-4 h-4"></i>
                        <span class="text-sm"><?= __("Profilo") ?></span>
                      </a>
                      <a href="<?= htmlspecialchars(route_path('wishlist'), ENT_QUOTES, 'UTF-8') ?>"
                        class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-gray-100 transition-colors text-gray-700 no-underline">
                        <i class="fas fa-heart w-4 h-4"></i>
                        <span class="text-sm"><?= __("Preferiti") ?></span>
                      </a>
                      <?php if (\App\Support\Permissions::can('settings.manage')): ?><a href="<?= htmlspecialchars(url('/admin/settings'), ENT_QUOTES, 'UTF-8') ?>"
                        class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-gray-100 transition-colors text-gray-700 no-underline">
                        <i class="fas fa-cog w-4 h-4"></i>
                        <span class="text-sm"><?= __("Impostazioni") ?></span>
                      </a><?php endif; ?>
                      <?php if (($_SESSION['user']['tipo_utente'] ?? '') === 'admin'): ?>
                        <a href="<?= htmlspecialchars(url('/admin/imports-history'), ENT_QUOTES, 'UTF-8') ?>"
                          class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-gray-100 transition-colors text-gray-700 no-underline">
                          <i class="fas fa-history w-4 h-4 text-blue-600"></i>
                          <span class="text-sm"><?= __("Storico Import") ?></span>
                        </a>
                        <a href="<?= htmlspecialchars(url('/admin/security-logs'), ENT_QUOTES, 'UTF-8') ?>"
                          class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-gray-100 transition-colors text-gray-700 no-underline">
                          <i class="fas fa-shield-alt w-4 h-4 text-red-600"></i>
                          <span class="text-sm"><?= __("Log Sicurezza") ?></span>
                        </a>
                      <?php endif; ?>
                      <hr class="my-2 border-gray-200">
                      <form method="post" action="<?= htmlspecialchars(route_path('logout'), ENT_QUOTES, 'UTF-8') ?>" style="display:contents;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(\App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <a href="<?= htmlspecialchars(route_path('logout'), ENT_QUOTES, 'UTF-8') ?>" data-pk-action="submit-form"
                          class="flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-red-50 transition-colors text-red-600 no-underline">
                          <i class="fas fa-sign-out-alt w-4 h-4"></i>
                          <span class="text-sm"><?= __("Esci") ?></span>
                        </a>
                      </form>
                    </div>
                  </div>
                <?php else: ?>
                  <a href="<?= htmlspecialchars(route_path('login'), ENT_QUOTES, 'UTF-8') ?>"
                    class="px-4 py-2 border border-gray-300 text-gray-700 rounded-xl hover:bg-gray-100 hidden sm:inline-flex items-center">
                    <i class="fas fa-sign-in-alt mr-2"></i> <?= __("Accedi") ?>
                  </a>
                  <a href="<?= htmlspecialchars(route_path('register'), ENT_QUOTES, 'UTF-8') ?>"
                    class="px-4 py-2 bg-gray-900 text-white rounded-xl hover:bg-gray-800 ml-2 hidden sm:inline-flex items-center">
                    <i class="fas fa-user-plus mr-2"></i> <?= __("Registrati") ?>
                  </a>
                  <div class="sm:hidden">
                    <a href="<?= htmlspecialchars(route_path('login'), ENT_QUOTES, 'UTF-8') ?>" class="p-2 rounded-xl hover:bg-gray-100"><i
                        class="fas fa-sign-in-alt"></i></a>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>

        <!-- Mobile Search Bar (Expandable) -->
        <div id="mobile-search-bar" class="lg:hidden border-t border-gray-200 bg-white hidden">
          <div class="px-4 py-3">
            <div class="relative">
              <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                <i class="fas fa-search text-gray-400"></i>
              </div>
              <input type="text" id="mobile-global-search" aria-label="<?= htmlspecialchars($adminSearchLabel, ENT_QUOTES, 'UTF-8') ?>"
                class="w-full pl-14 pr-12 py-3 text-sm text-gray-800 bg-gray-50 border border-gray-300 rounded-2xl focus:border-gray-500 focus:outline-none focus:ring-2 focus:ring-gray-500/20 focus:bg-white transition-all"
                placeholder="<?= htmlspecialchars($adminSearchLabel, ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
              <button id="mobile-search-close" class="absolute inset-y-0 right-0 pr-4 flex items-center">
                <i class="fas fa-times text-gray-400 hover:text-gray-600"></i>
              </button>

              <!-- Mobile Search Results -->
              <div id="mobile-search-results"
                class="absolute z-50 w-full mt-2 bg-white border border-gray-200 rounded-2xl shadow-2xl hidden max-h-96 overflow-y-auto">
                <!-- Results populated via JavaScript -->
              </div>
            </div>
          </div>
        </div>
      </header>

      <!-- Page Content -->
      <main id="workspace-content" tabindex="-1">
        <div class="pk-workspace-page" data-workspace-page>
        <!-- Flash Messages -->
        <?php if (!flash_deferred() && (isset($_SESSION['error_message']) || isset($_SESSION['success_message']))): ?>
          <div class="px-4 sm:px-6 lg:px-8 pt-6">
            <?php if (isset($_SESSION['error_message'])): ?>
              <div class="mb-6 p-4 rounded-xl border border-red-200 bg-red-50 text-red-700" role="alert">
                <i class="fas fa-exclamation-circle mr-2"></i>
                <?php echo App\Support\HtmlHelper::e($_SESSION['error_message']); ?>
              </div>
              <?php unset($_SESSION['error_message']); ?>
            <?php endif; ?>
            <?php if (isset($_SESSION['success_message'])): ?>
              <div class="mb-6 p-4 rounded-xl border border-green-200 bg-green-50 text-green-700" role="alert">
                <i class="fas fa-check-circle mr-2"></i>
                <?php echo App\Support\HtmlHelper::e($_SESSION['success_message']); ?>
              </div>
              <?php unset($_SESSION['success_message']); ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php
        if ($content instanceof \Psr\Http\Message\StreamInterface) {
            while (!$content->eof()) {
                echo $content->read(8192);
            }
        } else {
            echo $content;
        }
        ?>
        </div>
      </main>
    </div>
  </div>

  <!-- Scripts -->
  <script<?= csp_nonce_attr() ?>>
    window.i18nTranslations = window.i18nTranslations || {};
    window.userIsAdminOrStaff = <?= json_encode($isBuiltInOperator, JSON_HEX_TAG) ?>;

    // Override translation helper function to use i18nTranslations (overrides head fallback)
    window.__ = function (key, ...args) {
      // First try translation from i18nTranslations
      let translated = window.i18nTranslations[key] || key;

      // If args provided, do string replacement (for %s, %d placeholders)
      if (args.length > 0) {
	        let argIndex = 0;
	        translated = translated.replace(/%(\d+\$)?[sd]/g, function (match, position) {
	          const index = position ? parseInt(position, 10) - 1 : argIndex++;
	          const value = args[index];
	          return value !== undefined ? String(value) : '';
	        });
	      }

      return translated;
    };
  </script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('vendor.bundle.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($vendorBundleVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('js/dt-page-scroll.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('flatpickr-init.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('main.bundle.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($mainBundleVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('js/csrf-helper.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('js/swal-config.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('tinymce/tinymce.min.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script<?= csp_nonce_attr() ?>>

    function escapeHtml(value) {
      const div = document.createElement('div');
      div.textContent = value ?? '';
      return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // Injected from PHP: both quick-search renderers (desktop in
    // initializeGlobalSearch, mobile in initializeDropdowns) build their HTML by
    // string concatenation, so the label arrives already escaped for a JS
    // string. Declared here, at the shared script scope, precisely so there is
    // ONE of it — inside either function the other renderer could not see it.
    const WANTED_LABEL = <?= json_encode(__('Cercato dalla biblioteca'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    // Locale-aware date formatting (matches PHP format_date helper)
    const appLocale = '<?= \App\Support\I18n::getLocale() ?>';
    function formatDateLocale(date, includeTime = false, separator = '/') {
      if (!date) return '';
      const d = date instanceof Date ? date : new Date(date);
      if (isNaN(d.getTime())) return String(date);
      const day = String(d.getDate()).padStart(2, '0');
      const month = String(d.getMonth() + 1).padStart(2, '0');
      const year = d.getFullYear();
      let result;
      if (appLocale.startsWith('it')) {
        result = separator === '/' ? `${day}/${month}/${year}` : `${day}-${month}-${year}`;
      } else {
        result = `${year}-${month}-${day}`;
      }
      if (includeTime) {
        const hours = String(d.getHours()).padStart(2, '0');
        const mins = String(d.getMinutes()).padStart(2, '0');
        result += ` ${hours}:${mins}`;
      }
      return result;
    }

    // Modern library management system initialization
    document.addEventListener('DOMContentLoaded', function () {
      initializeGlobalSearch();
      initializeDarkMode();
      initializeMobileMenu();
      initializeActiveNavigation();
      initializeDropdowns();
      initializeKeyboardShortcuts();
      loadQuickStats();
      checkForUpdates();

      // Auto-refresh stats every 5 minutes
      setInterval(loadQuickStats, 5 * 60 * 1000);

      // Check for updates every hour (admin only)
      setInterval(checkForUpdates, 60 * 60 * 1000);

    });

    // Global search with enhanced UI
    function initializeGlobalSearch() {
      const searchInput = document.getElementById('global-search');
      const resultsDiv = document.getElementById('global-search-results');
      let searchTimeout;

      if (searchInput && resultsDiv) {
        // Hide placeholder on focus/blur
        searchInput.addEventListener('focus', function () {
          const visualPlaceholder = document.querySelector('.absolute.inset-y-0.left-0.pl-4');
          visualPlaceholder.style.opacity = '0';
        });

        searchInput.addEventListener('blur', function () {
          const visualPlaceholder = document.querySelector('.absolute.inset-y-0.left-0.pl-4');
          if (this.value.trim().length === 0) {
            visualPlaceholder.style.opacity = '1';
          }
        });

        searchInput.addEventListener('input', function () {
          clearTimeout(searchTimeout);
          const query = this.value.trim();

          // Hide/show visual placeholder based on input (fallback)
          const visualPlaceholder = document.querySelector('.absolute.inset-y-0.left-0.pl-4');
          if (query.length > 0) {
            visualPlaceholder.style.opacity = '0';
          } else {
            visualPlaceholder.style.opacity = '1';
          }

          if (query.length < 2) {
            resultsDiv.classList.add('hidden');
            return;
          }

          // Show loading state
          resultsDiv.innerHTML = `<div class="p-4 text-center"><i class="fas fa-spinner fa-spin text-gray-400"></i> <span class="ml-2 text-sm text-gray-500">${escapeHtml(window.__('Ricerca in corso...'))}</span></div>`;
          resultsDiv.classList.remove('hidden');

          searchTimeout = setTimeout(async () => {
            try {
              // Use unified search endpoint
              const response = await fetch(`${window.BASE_PATH}/api/search/unified?q=${encodeURIComponent(query)}`);
              const results = await response.json();

              let html = '';

              if (results.length > 0) {
                results.forEach(item => {
                  // Determine icon and color based on type
                  let iconClass = 'fas fa-question';
                  let iconColor = 'text-gray-500';
                  let identifierHtml = '';
                  const safeLabel = escapeHtml(String(item.label ?? ''));
                  const rawUrl = item.url ? String(item.url) : '';
                  const safeUrl = rawUrl && !/^javascript:/i.test(rawUrl)
                    ? encodeURI(rawUrl)
                    : '#';

                  switch (item.type) {
                    case 'book':
                      iconClass = 'fas fa-book-open';
                      iconColor = 'text-blue-500';
                      // Show subtitle, author and optionally ISBN
                      if (item.subtitle) {
                        identifierHtml = `<div class="text-xs italic text-gray-500 dark:text-gray-400 mt-0.5">${escapeHtml(String(item.subtitle))}</div>`;
                      }
                      if (item.identifier) {
                        identifierHtml += `<div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      if (item.isbn) {
                        identifierHtml += `<div class="text-xs text-gray-400 dark:text-gray-500 font-mono">${escapeHtml(String(item.isbn))}</div>`;
                      }
                      if (item.wanted) {
                        identifierHtml += '<div class="text-xs font-medium text-amber-700 mt-0.5">' + WANTED_LABEL + '</div>';
                      }
                      break;
                    case 'author':
                      iconClass = 'fas fa-user-edit';
                      iconColor = 'text-purple-500';
                      break;
                    case 'publisher':
                      iconClass = 'fas fa-building';
                      iconColor = 'text-orange-500';
                      break;
                    case 'archive':
                      iconClass = 'fas fa-archive';
                      iconColor = 'text-green-600';
                      if (item.identifier) {
                        identifierHtml = `<div class="text-xs text-gray-500 dark:text-gray-400 font-mono mt-0.5">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      break;
                    case 'article':
                      // Emeroteca (#453): the authors and where it was published
                      iconClass = 'fas fa-file-alt';
                      iconColor = 'text-gray-600';
                      if (item.author) {
                        identifierHtml = `<div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">${escapeHtml(String(item.author))}</div>`;
                      }
                      if (item.identifier) {
                        identifierHtml += `<div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      break;
                    case 'periodical':
                      iconClass = 'fas fa-newspaper';
                      iconColor = 'text-gray-600';
                      if (item.identifier) {
                        identifierHtml = `<div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      break;
                    case 'user':
                      iconClass = 'fas fa-user';
                      iconColor = 'text-pink-500';
                      break;
                  }

                  html += `<a href="${safeUrl}" class="flex items-start p-3 hover:bg-gray-50 dark:hover:bg-gray-700 rounded-lg text-sm transition-colors">
                      <i class="${iconClass} ${iconColor} w-4 h-4 mr-3 mt-1"></i>
                      <div class="flex-1">
                        <div class="text-gray-800 dark:text-gray-200 font-medium">${safeLabel}</div>
                        ${identifierHtml}
                      </div>
                    </a>`;
                });
              } else {
                const label = window.__('Nessun risultato trovato per');
                html = `<div class="p-4 text-center"><i class="fas fa-search text-gray-300 text-2xl mb-2"></i><div class="text-sm text-gray-500 dark:text-gray-400">${escapeHtml(label)} "<span class="font-medium">${escapeHtml(query)}</span>"</div></div>`;
              }

              resultsDiv.innerHTML = html;
              resultsDiv.classList.remove('hidden');
            } catch (error) {
              console.error('Search error:', error);
              resultsDiv.innerHTML = `<div class="p-4 text-center text-red-500"><i class="fas fa-exclamation-triangle mr-2"></i>${escapeHtml(window.__('Errore durante la ricerca'))}</div>`;
            }
          }, 300);
        });

        // Enhanced click outside behavior
        document.addEventListener('click', function (e) {
          if (!searchInput.contains(e.target) && !resultsDiv.contains(e.target)) {
            resultsDiv.classList.add('hidden');
          }
        });

        // Enhanced keyboard navigation
        searchInput.addEventListener('keydown', function (e) {
          if (e.key === 'Escape') {
            resultsDiv.classList.add('hidden');
            searchInput.blur();
          }
        });
      }
    }

    // Dark mode with persistence
    function initializeDarkMode() {
      // Check for saved theme or default to light mode
      const savedTheme = localStorage.getItem('theme') || 'light';
      if (savedTheme === 'dark') {
        document.documentElement.classList.add('dark');
      }
    }

    function toggleDarkMode() {
      if (document.documentElement.classList.contains('dark')) {
        document.documentElement.classList.remove('dark');
        localStorage.setItem('theme', 'light');
      } else {
        document.documentElement.classList.add('dark');
        localStorage.setItem('theme', 'dark');
      }
    }

    // Enhanced Mobile menu functionality
    function initializeMobileMenu() {
      const mobileMenuButton = document.getElementById('mobile-menu-button');
      const closeMobileMenuButton = document.getElementById('close-mobile-menu');
      const mobileMenuOverlay = document.getElementById('mobile-menu-overlay');
      const sidebar = document.getElementById('sidebar');
      let scrollLockY = 0;
      let menuReturnFocus = null;
      const menuViewport = window.matchMedia('(min-width: 1024px)');
      const menuFocusables = () => Array.from(sidebar.querySelectorAll('a[href], button, summary, input, select, textarea, [tabindex="0"]')).filter(el => !el.disabled && el.getClientRects().length > 0);

      function openMobileMenu() {
        menuReturnFocus = document.activeElement;
        mobileMenuButton?.setAttribute('aria-expanded', 'true');
        sidebar.classList.remove('-translate-x-full');
        sidebar.classList.add('translate-x-0');
        mobileMenuOverlay.classList.remove('hidden');
        // Lock the page behind the overlay. `overflow:hidden` on <body> alone is
        // not enough on iOS Safari — touch-drag still scrolls the content under
        // the overlay — so pin the body in place and restore on close.
        scrollLockY = window.scrollY || document.documentElement.scrollTop || 0;
        document.body.classList.add('overflow-hidden');
        document.body.style.position = 'fixed';
        document.body.style.top = `-${scrollLockY}px`;
        document.body.style.left = '0';
        document.body.style.right = '0';
        document.body.style.width = '100%';
        menuFocusables()[0]?.focus();
      }

      function closeMobileMenu() {
        mobileMenuButton?.setAttribute('aria-expanded', 'false');
        sidebar.classList.add('-translate-x-full');
        sidebar.classList.remove('translate-x-0');
        mobileMenuOverlay.classList.add('hidden');
        const wasLocked = document.body.style.position === 'fixed';
        document.body.classList.remove('overflow-hidden');
        document.body.style.position = '';
        document.body.style.top = '';
        document.body.style.left = '';
        document.body.style.right = '';
        document.body.style.width = '';
        // Only restore scroll when we actually locked (avoid jumping to top when
        // close fires on desktop / nav-link clicks where no lock was applied).
        if (wasLocked) {
          window.scrollTo(0, scrollLockY);
          if (!menuViewport.matches) menuReturnFocus?.focus();
        }
      }

      document.addEventListener('keydown', event => {
        if (menuViewport.matches || mobileMenuButton?.getAttribute('aria-expanded') !== 'true') return;
        if (event.key === 'Escape') { event.preventDefault(); event.stopImmediatePropagation(); closeMobileMenu(); }
        if (event.key !== 'Tab') return;
        const items = menuFocusables();
        const first = items[0];
        const last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
      });
      menuViewport.addEventListener('change', event => { if (event.matches) closeMobileMenu(); });

      if (mobileMenuButton) {
        mobileMenuButton.addEventListener('click', openMobileMenu);
      }

      if (closeMobileMenuButton) {
        closeMobileMenuButton.addEventListener('click', closeMobileMenu);
      }

      if (mobileMenuOverlay) {
        mobileMenuOverlay.addEventListener('click', closeMobileMenu);
      }

      // Close mobile menu on escape key
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
          closeMobileMenu();
        }
      });

      // Close mobile menu when clicking on nav links (mobile)
      const navLinks = document.querySelectorAll('.nav-link');
      navLinks.forEach(link => {
        link.addEventListener('click', () => {
          if (window.innerWidth < 1024) { // lg breakpoint
            setTimeout(closeMobileMenu, 150);
          }
        });
      });
    }

    // Initialize dropdown menus
    function initializeDropdowns() {
      // Notifications dropdown
      const notificationsButton = document.getElementById('notifications-button');
      const notificationsDropdown = document.getElementById('notifications-dropdown');
      const notificationsBadge = document.getElementById('notifications-badge');

      if (notificationsButton && notificationsDropdown) {
        notificationsButton.addEventListener('click', async function (e) {
          e.stopPropagation();
          notificationsDropdown.classList.toggle('hidden');
          if (!notificationsDropdown.classList.contains('hidden')) {
            await loadNotifications();
          }
          // Close other dropdowns
          const userDropdown = document.getElementById('user-menu-dropdown');
          if (userDropdown) userDropdown.classList.add('hidden');
          const languageDropdown = document.getElementById('language-menu-dropdown');
          if (languageDropdown) languageDropdown.classList.add('hidden');
        });
      }

      // Load notification count on page load (only for admin/staff)
      if (window.userIsAdminOrStaff) {
        loadNotificationCount();
      }

      // User menu dropdown
      const userMenuButton = document.getElementById('user-menu-button');
      const userMenuDropdown = document.getElementById('user-menu-dropdown');
      const userMenuArrow = document.getElementById('user-menu-arrow');

      if (userMenuButton && userMenuDropdown) {
        userMenuButton.addEventListener('click', function (e) {
          e.stopPropagation();
          userMenuDropdown.classList.toggle('hidden');
          if (userMenuArrow) {
            userMenuArrow.classList.toggle('rotate-180');
          }
          // Close other dropdowns
          if (notificationsDropdown) notificationsDropdown.classList.add('hidden');
        });
      }

      // Close dropdowns when clicking outside
      document.addEventListener('click', function () {
        if (notificationsDropdown) notificationsDropdown.classList.add('hidden');
        if (userMenuDropdown) userMenuDropdown.classList.add('hidden');
        if (userMenuArrow) userMenuArrow.classList.remove('rotate-180');
      });

      // Mobile search functionality
      const mobileSearchButton = document.getElementById('mobile-search-button');
      const mobileSearchBar = document.getElementById('mobile-search-bar');
      const mobileSearchClose = document.getElementById('mobile-search-close');
      const mobileGlobalSearch = document.getElementById('mobile-global-search');
      const mobileSearchResults = document.getElementById('mobile-search-results');

      if (mobileSearchButton && mobileSearchBar) {
        mobileSearchButton.addEventListener('click', function () {
          mobileSearchBar.classList.remove('hidden');
          setTimeout(() => mobileGlobalSearch.focus(), 100);
        });
      }

      if (mobileSearchClose) {
        mobileSearchClose.addEventListener('click', function () {
          mobileSearchBar.classList.add('hidden');
          mobileGlobalSearch.value = '';
          if (mobileSearchResults) mobileSearchResults.classList.add('hidden');
        });
      }

      // Mobile search with same functionality as desktop
      if (mobileGlobalSearch && mobileSearchResults) {
        let mobileSearchTimeout;

        mobileGlobalSearch.addEventListener('input', function () {
          clearTimeout(mobileSearchTimeout);
          const query = this.value.trim();

          if (query.length < 2) {
            mobileSearchResults.classList.add('hidden');
            return;
          }

          // Show loading state
          mobileSearchResults.innerHTML = `<div class="p-4 text-center"><i class="fas fa-spinner fa-spin text-gray-400"></i> <span class="ml-2 text-sm text-gray-500">${escapeHtml(window.__('Ricerca in corso...'))}</span></div>`;
          mobileSearchResults.classList.remove('hidden');

          mobileSearchTimeout = setTimeout(async () => {
            try {
              const response = await fetch(`${window.BASE_PATH}/api/search/unified?q=${encodeURIComponent(query)}`);
              const results = await response.json();

              let html = '';

              if (results.length > 0) {
                results.forEach(item => {
                  let iconClass = 'fas fa-question';
                  let iconColor = 'text-gray-500';
                  let identifierHtml = '';
                  const safeLabel = escapeHtml(String(item.label || item.title || ''));
                  const rawUrl = item.url ? String(item.url) : '';
                  const safeUrl = rawUrl && !/^javascript:/i.test(rawUrl)
                    ? encodeURI(rawUrl)
                    : '#';
                  const safeDescription = escapeHtml(String(item.description || ''));

                  switch (item.type) {
                    case 'book':
                      iconClass = 'fas fa-book-open';
                      iconColor = 'text-blue-500';
                      if (item.subtitle) {
                        identifierHtml = `<div class="text-xs italic text-gray-500 mt-1">${escapeHtml(String(item.subtitle))}</div>`;
                      }
                      if (item.identifier) {
                        identifierHtml += `<div class="text-xs text-gray-500 mt-1">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      if (item.wanted) {
                        identifierHtml += '<div class="text-xs font-medium text-amber-700 mt-0.5">' + WANTED_LABEL + '</div>';
                      }
                      break;
                    case 'author':
                      iconClass = 'fas fa-user-edit';
                      iconColor = 'text-purple-500';
                      break;
                    case 'publisher':
                      iconClass = 'fas fa-building';
                      iconColor = 'text-orange-500';
                      break;
                    case 'archive':
                      iconClass = 'fas fa-archive';
                      iconColor = 'text-green-600';
                      if (item.identifier) {
                        identifierHtml = `<div class="text-xs text-gray-500 font-mono mt-0.5">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      break;
                    case 'article':
                      iconClass = 'fas fa-file-alt';
                      iconColor = 'text-gray-600';
                      if (item.author) {
                        identifierHtml = `<div class="text-xs text-gray-500 mt-1">${escapeHtml(String(item.author))}</div>`;
                      }
                      if (item.identifier) {
                        identifierHtml += `<div class="text-xs text-gray-500 mt-1">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      break;
                    case 'periodical':
                      iconClass = 'fas fa-newspaper';
                      iconColor = 'text-gray-600';
                      if (item.identifier) {
                        identifierHtml = `<div class="text-xs text-gray-500 mt-1">${escapeHtml(String(item.identifier))}</div>`;
                      }
                      break;
                    case 'user':
                      iconClass = 'fas fa-user';
                      iconColor = 'text-pink-500';
                      break;
                  }

                  html += `<a href="${safeUrl}" class="flex items-start gap-3 p-3 hover:bg-gray-50 rounded-lg text-sm transition-colors">
                      <div class="shrink-0 w-5 flex items-center justify-center mt-1">
                        <i class="${iconClass} ${iconColor}"></i>
                      </div>
                      <div class="flex-1 min-w-0">
                        <div class="font-medium text-gray-900">${safeLabel}</div>
                        ${item.description ? `<div class="text-xs text-gray-500 mt-0.5">${safeDescription}</div>` : ''}
                        ${identifierHtml}
                      </div>
                    </a>`;
                });
              } else {
                html = `<div class="p-4 text-center text-sm text-gray-500">${escapeHtml(window.__('Nessun risultato trovato'))}</div>`;
              }

              mobileSearchResults.innerHTML = html;
            } catch (error) {
              console.error('Search error:', error);
              mobileSearchResults.innerHTML = `<div class="p-4 text-center text-sm text-red-500">${escapeHtml(window.__('Errore durante la ricerca'))}</div>`;
            }
          }, 300);
        });
      }
    }

    // Load notifications
    // A fetch still in flight when the operator navigates away is cancelled by
    // the browser and rejects with "Failed to fetch". That is not a failure of
    // the notification endpoint, and reporting it as one filled the console
    // with a false error on every quick page change.
    let notificationsPageLeaving = false;
    window.addEventListener('pagehide', () => { notificationsPageLeaving = true; });
    window.addEventListener('beforeunload', () => { notificationsPageLeaving = true; });

    async function loadNotifications() {
      const list = document.getElementById('notifications-list');
      const empty = document.getElementById('notifications-empty');

      try {
        const response = await fetch(window.BASE_PATH + '/admin/notifications/recent?limit=5');
        if (!response.ok) {
          throw new Error('Failed to load notifications');
        }

        const data = await response.json();
        const notifications = data.notifications || [];

        if (notifications.length === 0) {
          if (empty) empty.classList.remove('hidden');
          list.innerHTML = '';
        } else {
          if (empty) empty.classList.add('hidden');
          list.innerHTML = '';

          notifications.forEach(notif => {
            const item = document.createElement('div');
            item.className = 'p-4 transition-colors border-b border-gray-100 last:border-0';

            let iconClass = 'fas fa-bell';
            let iconBg = 'bg-gray-100 text-gray-600';

            switch (notif.type) {
              case 'new_message':
                iconClass = 'fas fa-envelope';
                iconBg = 'bg-blue-100 text-blue-600';
                break;
              case 'new_reservation':
                iconClass = 'fas fa-book';
                iconBg = 'bg-green-100 text-green-600';
                break;
              case 'new_user':
                iconClass = 'fas fa-user-plus';
                iconBg = 'bg-purple-100 text-purple-600';
                break;
              case 'overdue_loan':
                iconClass = 'fas fa-exclamation-triangle';
                iconBg = 'bg-red-100 text-red-600';
                break;
              case 'new_loan_request':
                iconClass = 'fas fa-calendar-check';
                iconBg = 'bg-orange-100 text-orange-600';
                break;
              case 'new_review':
                iconClass = 'fas fa-star';
                iconBg = 'bg-yellow-100 text-yellow-600';
                break;
            }

            const isUnread = !notif.is_read;
            // Allow-list, not a javascript: deny-list: a leading space or
            // control character would slip past /^javascript:/ and still run
            // once assigned to window.location. Only an app-relative path
            // ('/x', never '//host') or an absolute http(s) URL on
            // this same origin is followed.
            const isSafeNotificationLink = (value) => {
              const s = String(value || '');
              // Browsers drop tabs/newlines inside a URL ('/\t/evil' becomes
              // '//evil') and read '\\' as '/': refuse any of them outright.
              if (/[\u0000-\u0020\u007F\\]/.test(s)) {
                return false;
              }
              if (s.startsWith('/')) {
                return !s.startsWith('//');
              }
              if (!/^https?:\/\//i.test(s)) {
                return false;
              }
              try {
                return new URL(s).origin === window.location.origin;
              } catch (e) {
                return false;
              }
            };
            const hasLink = Boolean(notif.link) && isSafeNotificationLink(notif.link);
            const basePath = window.BASE_PATH || '';
            const link = String(notif.link || '');
            const rawLink = hasLink
              ? (link.startsWith('http') ? link : (basePath && link.startsWith('/') && !link.startsWith(basePath + '/') && link !== basePath ? basePath + link : link))
              : '';
            const escapedLink = hasLink ? escapeHtml(rawLink) : '';

            if (hasLink) {
              item.classList.add('cursor-pointer', 'hover:bg-gray-50', 'group');
              item.dataset.link = rawLink;
              item.tabIndex = 0;
              item.setAttribute('role', 'link');
            } else {
              item.classList.add('bg-white');
            }

            item.innerHTML = `
                <div class="flex items-start gap-3">
                  <div class="${iconBg} w-10 h-10 rounded-xl flex items-center justify-center shrink-0">
                    <i class="${iconClass}"></i>
                  </div>
                  <div class="flex-1 min-w-0">
                    <div class="text-xs text-gray-500 font-medium uppercase tracking-wide mb-2">${escapeHtml(notif.relative_time || formatNotificationTime(notif.created_at))}</div>
                    <p class="text-sm font-semibold text-gray-900 group-hover:text-gray-800 transition-colors">
                      ${escapeHtml(notif.title || '')}
                      ${isUnread ? '<span class="ml-1 inline-block w-2 h-2 bg-blue-500 rounded-full"></span>' : ''}
                    </p>
                    <p class="text-xs text-gray-600 mt-1 group-hover:text-gray-700 transition-colors">${escapeHtml(notif.message || '')}</p>
            ${hasLink ? `
              <?php $openLabel = json_encode(__('Apri'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
              <div class="mt-3">
                <button type="button" class="inline-flex items-center gap-2 px-3 py-1.5 text-xs font-semibold text-white bg-gray-900 rounded-lg shadow-sm hover:bg-gray-800 focus:outline-none focus:ring-2 focus:ring-gray-500/40" data-open-link="${escapedLink}">
                  <i class="fas fa-external-link-alt text-[11px]"></i>
                  ${<?= $openLabel ?>}
                </button>
              </div>
            ` : ''}
                  </div>
                </div>
              `;

            if (hasLink) {
              const navigate = () => {
                window.location.href = rawLink;
              };

              item.addEventListener('click', navigate);
              item.addEventListener('keydown', event => {
                if (event.key === 'Enter' || event.key === ' ') {
                  event.preventDefault();
                  navigate();
                }
              });

              const button = item.querySelector('[data-open-link]');
              if (button) {
                button.addEventListener('click', event => {
                  event.stopPropagation();
                  navigate();
                });
              }
            }

            list.appendChild(item);
          });
        }
      } catch (error) {
        if (notificationsPageLeaving) { return; }
        console.error('Error loading notifications:', error);
        if (empty) empty.classList.remove('hidden');
        list.innerHTML = '';
      }
    }

    // Load notification count
    async function loadNotificationCount() {
      try {
        const response = await fetch(window.BASE_PATH + '/admin/notifications/unread-count');
        if (response.ok) {
          const data = await response.json();
          const badge = document.getElementById('notifications-badge');
          if (badge) {
            const count = parseInt(data.count || 0, 10);
            if (count > 0) {
              // Three digits do not fit the round badge: 99+ like other apps.
              badge.textContent = count > 99 ? '99+' : String(count);
              badge.setAttribute('aria-label', String(count));
              badge.classList.remove('hidden');
            } else {
              badge.classList.add('hidden');
            }
          }
        }
      } catch (error) {
        if (notificationsPageLeaving) { return; }
        console.error('Error loading notification count:', error);
      }
    }

    // Mark all notifications as read
    async function markAllNotificationsAsRead() {
      try {
        const response = await csrfFetch(window.BASE_PATH + '/admin/notifications/mark-all-read', { method: 'POST' });
        if (response.ok) {
          loadNotificationCount();
          loadNotifications();
        }
      } catch (error) {
        console.error('Error marking notifications as read:', error);
      }
    }
    window.PinakesActions.register('admin-notifications-read-all', () => markAllNotificationsAsRead());

    // Format notification time
    function formatNotificationTime(dateString) {
      if (!dateString) {
        return '-';
      }

      const date = new Date(dateString);
      if (Number.isNaN(date.getTime())) {
        return '-';
      }

      const now = new Date();
      const diffMs = now - date;
      const diffMins = Math.floor(diffMs / 60000);
      const diffHours = Math.floor(diffMs / 3600000);
      const diffDays = Math.floor(diffMs / 86400000);

      if (diffMins < 1) return <?= json_encode(__("Adesso"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      if (diffMins < 60) return `${diffMins} ${<?= json_encode(__("minuti fa"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}`;
      if (diffHours < 24) return `${diffHours} ${<?= json_encode(__("ore fa"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}`;
      if (diffDays === 1) return <?= json_encode(__("Ieri"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      return formatDateLocale(date);
    }

    // Load quick statistics
    async function loadQuickStats() {
      // Check if user is logged in
      const isLogged = <?php echo !empty($_SESSION['user'] ?? null) ? 'true' : 'false'; ?>;
      if (!isLogged) {
        return; // Don't load stats if not authenticated
      }

      try {
        // Load books count
        const booksResponse = await fetch(window.BASE_PATH + '/api/stats/books-count', {
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store'
        });
        if (booksResponse.ok) {
          const booksData = await booksResponse.json();
          const booksCount = booksData.count || 0;
          const booksEl = document.getElementById('stats-books');
          const headerBooksEl = document.getElementById('header-books-count');
          if (booksEl) booksEl.textContent = booksCount.toLocaleString();
          if (headerBooksEl) headerBooksEl.textContent = booksCount.toLocaleString();
        } else {
          console.warn('Books stats request failed', booksResponse.status);
        }

        // Load loans count
        const loansResponse = await fetch(window.BASE_PATH + '/api/stats/active-loans-count', {
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store'
        });
        if (loansResponse.ok) {
          const loansData = await loansResponse.json();
          const loansCount = loansData.count || 0;
          const loansEl = document.getElementById('stats-loans');
          const headerLoansEl = document.getElementById('header-loans-count');
          if (loansEl) loansEl.textContent = loansCount.toLocaleString();
          if (headerLoansEl) headerLoansEl.textContent = loansCount.toLocaleString();
        } else {
          console.warn('Loans stats request failed', loansResponse.status);
        }
      } catch (error) {
        // Silently handle network errors - stats are optional
        console.debug('Quick stats temporarily unavailable:', error.message);
      }
    }

    // Check for application updates (admin only)
    async function checkForUpdates() {
      // Only check for admins
      const isAdmin = <?php echo (($_SESSION['user']['tipo_utente'] ?? '') === 'admin') ? 'true' : 'false'; ?>;
      if (!isAdmin) return;

      try {
        const response = await fetch(window.BASE_PATH + '/admin/updates/available', {
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store'
        });

        if (response.ok) {
          const data = await response.json();
          const sidebarBadge = document.getElementById('sidebar-update-badge');

          if (data.available) {
            // Show update badge in sidebar
            if (sidebarBadge) {
              sidebarBadge.classList.remove('hidden');
              sidebarBadge.title = `v${data.latest} ${window.__('disponibile')}`;
            }
          } else {
            // Hide badge if no updates
            if (sidebarBadge) {
              sidebarBadge.classList.add('hidden');
            }
          }
        }
      } catch (error) {
        // Silently handle errors - update check is optional
        console.debug('Update check temporarily unavailable:', error.message);
      }
    }

    // Keyboard shortcuts
    function initializeKeyboardShortcuts() {
      var gPrefixActive = false;
      var gPrefixTimer = null;
      var basePath = window.BASE_PATH || '';

      // G-prefix navigation map
      var gNavMap = {
        d: basePath + '/admin/dashboard',
        b: basePath + '/admin/books',
        a: basePath + '/admin/authors',
        e: basePath + '/admin/publishers',
        p: basePath + '/admin/loans',
        u: basePath + '/admin/users',
        s: basePath + '/admin/settings'
      };

      // Show/hide books-only shortcuts section based on current page
      var booksSection = document.getElementById('shortcuts-books-section');
      if (booksSection && window.location.pathname.indexOf('/admin/books') !== -1) {
        booksSection.classList.remove('hidden');
      }

      // Update modifier key labels for Mac (userAgentData with navigator.platform fallback)
      var isMac = (navigator.userAgentData && navigator.userAgentData.platform === 'macOS') ||
                  (navigator.platform && navigator.platform.indexOf('Mac') !== -1);
      if (isMac) {
        document.querySelectorAll('[data-mod-key]').forEach(function(el) {
          el.textContent = '⌘';
        });
      }

      // Shortcuts modal helpers
      var lastShortcutsFocus = null;
      function openShortcutsModal() {
        var modal = document.getElementById('shortcuts-modal');
        if (!modal) return;
        lastShortcutsFocus = document.activeElement;
        modal.classList.remove('hidden');
        var close = document.getElementById('close-shortcuts');
        if (close) close.focus();
      }
      function closeShortcutsModal() {
        var modal = document.getElementById('shortcuts-modal');
        if (!modal) return;
        modal.classList.add('hidden');
        if (lastShortcutsFocus && typeof lastShortcutsFocus.focus === 'function') {
          lastShortcutsFocus.focus();
        }
      }

      // Button click handler
      var helpBtn = document.getElementById('shortcuts-help');
      if (helpBtn) {
        helpBtn.addEventListener('click', openShortcutsModal);
      }

      // Close button
      var closeBtn = document.getElementById('close-shortcuts');
      if (closeBtn) {
        closeBtn.addEventListener('click', closeShortcutsModal);
      }

      // Backdrop click
      var shortcutsModal = document.getElementById('shortcuts-modal');
      if (shortcutsModal) {
        shortcutsModal.addEventListener('click', function(e) {
          if (e.target === this) closeShortcutsModal();
        });
      }

      document.addEventListener('keydown', function (e) {
        // Ignore if typing in input/textarea/select (except Escape)
        var tag = e.target.tagName;
        var isInput = (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.target.isContentEditable);

        // Cmd/Ctrl + K to focus search (works even in inputs)
        if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
          e.preventDefault();
          e.stopPropagation();
          var searchInput = document.getElementById('global-search');
          if (searchInput) {
            searchInput.focus();
            searchInput.select();
          }
          return;
        }

        // ESC to close all popups
        if (e.key === 'Escape') {
          gPrefixActive = false;
          clearTimeout(gPrefixTimer);

          // Close shortcuts modal
          closeShortcutsModal();

          // Close SweetAlert2 if open
          if (window.Swal && typeof window.Swal.close === 'function') {
            window.Swal.close();
          }

          // Close search results
          var searchResults = document.getElementById('global-search-results');
          if (searchResults && !searchResults.classList.contains('hidden')) {
            searchResults.classList.add('hidden');
          }

          var mobileSearchResults = document.getElementById('mobile-search-results');
          if (mobileSearchResults && !mobileSearchResults.classList.contains('hidden')) {
            mobileSearchResults.classList.add('hidden');
          }

          // Close mobile search bar
          var mobileSearchBar = document.getElementById('mobile-search-bar');
          if (mobileSearchBar && !mobileSearchBar.classList.contains('hidden')) {
            mobileSearchBar.classList.add('hidden');
          }

          // Close notifications dropdown
          var notificationsDropdown = document.getElementById('notifications-dropdown');
          if (notificationsDropdown && !notificationsDropdown.classList.contains('hidden')) {
            notificationsDropdown.classList.add('hidden');
          }

          // Close user menu dropdown
          var userMenuDropdown = document.getElementById('user-menu-dropdown');
          if (userMenuDropdown && !userMenuDropdown.classList.contains('hidden')) {
            userMenuDropdown.classList.add('hidden');
          }

          // Blur focused input/button
          if (document.activeElement && (document.activeElement.tagName === 'INPUT' || document.activeElement.tagName === 'BUTTON')) {
            document.activeElement.blur();
          }
          return;
        }

        // Skip remaining shortcuts when typing in inputs
        if (isInput) return;

        // ? to open shortcuts modal
        if (e.key === '?' && !e.ctrlKey && !e.metaKey) {
          e.preventDefault();
          gPrefixActive = false;
          clearTimeout(gPrefixTimer);
          openShortcutsModal();
          return;
        }

        // G-prefix navigation (two-key combo)
        if (gPrefixActive) {
          var dest = gNavMap[e.key.toLowerCase()];
          if (dest) {
            e.preventDefault();
            window.location.href = dest;
          }
          gPrefixActive = false;
          clearTimeout(gPrefixTimer);
          return;
        }

        if (e.key === 'g' && !e.ctrlKey && !e.metaKey && !e.altKey) {
          gPrefixActive = true;
          gPrefixTimer = setTimeout(function() {
            gPrefixActive = false;
          }, 1000);
          return;
        }
      });
    }

    // Active navigation highlighting
    function initializeActiveNavigation() {
      const currentPath = window.location.pathname;
      const basePath = window.BASE_PATH || '';
      const navLinks = document.querySelectorAll('.nav-link');

      // Only the most specific entry lights up: on /admin/periodicals/articles
      // both "Emeroteca" (/admin/periodicals) and "Articoli" match as prefixes,
      // and the page belongs to the longer one. Entries sharing that href (the
      // same page linked twice) all light up.
      let bestLength = 0;
      const matches = [];
      navLinks.forEach(link => {
        const href = link.getAttribute('href');
        if (href && (currentPath === href || currentPath.startsWith(href.replace(/\/$/, '') + '/')) && href !== '/' && href !== basePath && href !== basePath + '/') {
          matches.push(link);
          bestLength = Math.max(bestLength, href.length);
        }
      });
      matches.forEach(link => {
        if (link.getAttribute('href').length !== bestLength) {
          return;
        }
        link.classList.add('pk-nav-current');
        link.setAttribute('aria-current', 'page');
        link.classList.remove('text-gray-700');
      });
    }
  </script>

  <script<?= csp_nonce_attr() ?>>
    (function () {
      const nativeAlert = typeof window.alert === 'function' ? window.alert.bind(window) : null;
      const alertTitle = <?= json_encode(__('Avviso'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const alertButton = <?= json_encode(__('OK'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

      window.alert = function (message) {
        const text = (message === undefined || message === null) ? '' : String(message);
        if (window.Swal && typeof window.Swal.fire === 'function') {
          window.Swal.fire({
            icon: 'info',
            title: alertTitle,
            text,
            confirmButtonText: alertButton
          });
        } else if (nativeAlert) {
          nativeAlert(text);
        }
      };
    })();
  </script>

  <?php
  // Hook: Allow plugins to enqueue scripts before closing body tag
  do_action('assets.footer');
  ?>

  <?php require __DIR__ . '/partials/scroll-to-top.php'; ?>

<!-- Keyboard Shortcuts Modal -->
<?php $kbdClass = 'px-2 py-1 bg-gray-50 border border-gray-300 rounded text-xs font-mono text-gray-900'; ?>
<div id="shortcuts-modal" role="dialog" aria-modal="true" aria-labelledby="shortcuts-title" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center">
  <div class="bg-white rounded-xl shadow-xl max-w-md w-full mx-4">
    <div class="p-4 border-b border-gray-200 flex items-center justify-between">
      <h3 id="shortcuts-title" class="font-semibold text-gray-900 flex items-center gap-2">
        <i class="fas fa-keyboard text-gray-900"></i>
        <?= __("Scorciatoie da tastiera") ?>
      </h3>
      <button id="close-shortcuts" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>" class="text-gray-400 hover:text-gray-600 transition-colors">
        <i class="fas fa-times"></i>
      </button>
    </div>
    <div class="p-4 space-y-4">
      <!-- Global Navigation -->
      <div>
        <h4 class="text-xs font-semibold text-gray-400 uppercase tracking-wider mb-2"><?= __("Navigazione") ?></h4>
        <div class="space-y-2">
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Cerca globale") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>" data-mod-key>Ctrl</kbd>
              <kbd class="<?= $kbdClass ?>">K</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Mostra scorciatoie") ?></span>
            <kbd class="<?= $kbdClass ?>">?</kbd>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Chiudi popup") ?></span>
            <kbd class="<?= $kbdClass ?>">Esc</kbd>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Dashboard") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">D</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Libri") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">B</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Autori") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">A</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Editori") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">E</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Prestiti") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">P</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Utenti") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">U</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Vai a Impostazioni") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>">G</kbd>
              <span class="text-gray-400 text-xs"><?= __("poi") ?></span>
              <kbd class="<?= $kbdClass ?>">S</kbd>
            </div>
          </div>
        </div>
      </div>
      <!-- Books Page Only -->
      <div id="shortcuts-books-section" class="hidden">
        <h4 class="text-xs font-semibold text-gray-400 uppercase tracking-wider mb-2"><?= __("Gestione Libri") ?></h4>
        <div class="space-y-2">
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Nuova ricerca") ?></span>
            <kbd class="<?= $kbdClass ?>">/</kbd>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Nuovo libro") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>" data-mod-key>Ctrl</kbd>
              <kbd class="<?= $kbdClass ?>">N</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Seleziona tutti") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>" data-mod-key>Ctrl</kbd>
              <kbd class="<?= $kbdClass ?>">A</kbd>
            </div>
          </div>
          <div class="flex items-center justify-between text-sm">
            <span class="text-gray-600"><?= __("Cambia vista") ?></span>
            <div class="flex gap-1">
              <kbd class="<?= $kbdClass ?>" data-mod-key>Ctrl</kbd>
              <kbd class="<?= $kbdClass ?>">G</kbd>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script<?= csp_nonce_attr() ?>>
// .pk-stack-table (workspace-ui.css): each cell carries its column name as
// text, shown above the value when the table stacks as cards on a phone. Rows added later
// by the page (live scans, paged lists) are labelled as they arrive.
(function () {
  function label(table) {
    var heads = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); });
    Array.prototype.forEach.call(table.querySelectorAll('tbody > tr'), function (tr) {
      Array.prototype.forEach.call(tr.children, function (td, i) {
        if (td.hasAttribute('colspan') || !heads[i] || td.hasAttribute('data-label')) { return; }
        td.setAttribute('data-label', heads[i]);
        var name = document.createElement('span');
        name.className = 'pk-stack-label';
        name.textContent = heads[i];
        td.insertBefore(name, td.firstChild);
      });
    });
  }
  document.querySelectorAll('table.pk-stack-table').forEach(function (table) {
    label(table);
    var body = table.querySelector('tbody');
    if (body && window.MutationObserver) { new MutationObserver(function () { label(table); }).observe(body, { childList: true }); }
  });
})();
</script>
</body>

</html>
