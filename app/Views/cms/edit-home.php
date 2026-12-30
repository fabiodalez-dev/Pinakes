<?php
/** @var array $sections */
use App\Support\HtmlHelper;
use App\Support\Csrf;

$hero = $sections['hero'] ?? null;
$featuresTitle = $sections['features_title'] ?? null;
$feature1 = $sections['feature_1'] ?? null;
$feature2 = $sections['feature_2'] ?? null;
$feature3 = $sections['feature_3'] ?? null;
$feature4 = $sections['feature_4'] ?? null;
$latestBooksTitle = $sections['latest_books_title'] ?? null;
$genreCarousel = $sections['genre_carousel'] ?? null;
$eventsSection = $sections['events'] ?? null;
$cta = $sections['cta'] ?? null;
$catalogRoute = route_path('catalog');

// Helper function to get section display names
function getSectionDisplayName($key) {
    $names = [
        'hero' => __('Hero - Testata principale'),
        'features_title' => __('Features - Caratteristiche'),
        'feature_1' => __('Feature 1'),
        'feature_2' => __('Feature 2'),
        'feature_3' => __('Feature 3'),
        'feature_4' => __('Feature 4'),
        'text_content' => __('Contenuto Testuale'),
        'latest_books_title' => __('Ultimi Libri Aggiunti'),
        'genre_carousel' => __('Caroselli Generi'),
        'events' => __('Eventi e Incontri'),
        'cta' => __('Call to Action')
    ];
    // A plugin-owned section has no entry here, and the humanised key
    // ("Desiderata") is rarely what the operator should read. The filter lets
    // the owning plugin name its own row; with no handler the fallback is the
    // unchanged behaviour. The label is echoed, so a handler that returns
    // anything but a string is discarded rather than left to trip an
    // "Array to string conversion" in the middle of the sortable list.
    $default = $names[$key] ?? ucfirst(str_replace('_', ' ', $key));
    $filtered = \App\Support\Hooks::apply('cms.home.section_name', $default, [$key]);

    return is_string($filtered) ? $filtered : $default;
}
?>

<div class="pk-cms-editor max-w-7xl mx-auto py-6 px-4">
  <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-bold text-gray-900 flex items-center gap-3"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>

          <?= __("Modifica Homepage") ?>
        <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

        <p class="mt-1 text-sm text-gray-600">
          <?= __("Personalizza tutti i contenuti della homepage del sito") ?>
        </p>



    <?php if (isset($_SESSION['success_message'])): ?>
      <div class="mt-4 p-4 bg-green-50 text-green-800 border border-green-200 rounded-xl" role="alert">
        <i class="fas fa-check-circle mr-2"></i><?php echo HtmlHelper::e($_SESSION['success_message']); ?>
      </div>
      <?php unset($_SESSION['success_message']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error_message'])): ?>
      <div class="mt-4 p-4 bg-red-50 text-red-800 border border-red-200 rounded-xl" role="alert">
        <i class="fas fa-exclamation-triangle mr-2"></i><?php echo HtmlHelper::e($_SESSION['error_message']); ?>
      </div>
      <?php unset($_SESSION['error_message']); ?>
    <?php endif; ?>
  <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?><a href="<?= htmlspecialchars(url('/admin/settings?tab=cms'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white border border-gray-300 text-gray-700 hover:bg-gray-50 text-sm font-medium transition-colors">
        <i class="fas fa-arrow-left"></i>
        <?= __("Torna alle Impostazioni") ?>
      </a><?php
$workspaceHeader['back'] = (string) ob_get_clean();
ob_start();
?>


    <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

  <!-- Section Order Manager -->
  <div class="pk-home-sections bg-white rounded-3xl shadow-xl border border-gray-200 mb-6">
    <div class="border-b border-gray-200 px-6 py-4">
      <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
        <i class="fas fa-sort text-purple-600"></i>
        <?= __("Ordina Sezioni Homepage") ?>
      </h2>
      <p class="text-sm text-gray-600 mt-1">
        <?= __("Trascina le sezioni per riordinarle. L'ordine sarà salvato automaticamente e rispecchiato nella homepage.") ?>
      </p>
    </div>
    <div class="p-6">
      <ul id="sections-sortable" class="pk-home-section-list">
        <?php
        // Get all sections ordered by display_order
        $allSections = $sections;
        uasort($allSections, function($a, $b) {
          return ($a['display_order'] ?? 0) <=> ($b['display_order'] ?? 0);
        });

        $sectionPosition = 0;
        foreach ($allSections as $key => $section):
          if (!isset($section['id'])) continue; // Skip sections without ID
        ?>
          <li class="section-item pk-home-section-row"
              data-section-id="<?= (int) $section['id'] ?>"
              data-section-key="<?= HtmlHelper::e($key) ?>">
            <button type="button" class="btn-icon btn-secondary pk-home-section-handle"
                    aria-label="<?= HtmlHelper::e(__('Riordina trascinando gli elementi') . ': ' . getSectionDisplayName($key)) ?>"
                    title="<?= HtmlHelper::e(__('Trascina o usa le frecce su e giù per riordinare.')) ?>"
                    aria-keyshortcuts="ArrowUp ArrowDown">
              <i class="fas fa-grip-vertical" aria-hidden="true"></i>
            </button>
            <div class="pk-home-section-identity">
              <span id="home-section-name-<?= (int) $section['id'] ?>" class="pk-home-section-name"><?= HtmlHelper::e(getSectionDisplayName($key)) ?></span>
              <span class="pk-home-section-order text-xs text-gray-500"><?= __("ordine:") ?> <?= ++$sectionPosition ?></span>
            </div>
            <label class="pk-home-section-visibility">
              <span id="home-section-visibility-<?= (int) $section['id'] ?>"><?= __("Visibile") ?></span>
              <input type="checkbox"
                     class="toggle-visibility rounded border-gray-300"
                     aria-labelledby="home-section-name-<?= (int) $section['id'] ?> home-section-visibility-<?= (int) $section['id'] ?>"
                     data-section-id="<?= (int) $section['id'] ?>"
                     <?= !empty($section['is_active']) ? 'checked' : '' ?>>
            </label>
          </li>
        <?php endforeach; ?>
      </ul>
      <div id="sort-status" class="mt-4 text-sm text-gray-600" role="status" aria-live="polite"></div>
    </div>
  </div>

  <form action="<?= htmlspecialchars(url('/admin/cms/home'), ENT_QUOTES, 'UTF-8') ?>" method="post" enctype="multipart/form-data" class="space-y-6">
    <input type="hidden" name="csrf_token" value="<?php echo HtmlHelper::e(Csrf::ensureToken()); ?>">

    <!-- Hero Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-star text-yellow-500"></i>
          <?= __("Sezione Hero (Testata principale)") ?>
        </h2>
        <p class="text-sm text-gray-600 mt-1"><?= __("La sezione principale che appare per prima sulla home") ?></p>
      </div>
      <div class="p-6 space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <div>
            <label for="hero_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo principale (H1)") ?></label>
            <input type="text" id="hero_title" name="hero[title]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::label($hero ?? null, 'hero', 'title'), ENT_QUOTES, 'UTF-8'); ?>" required
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                   placeholder="<?= htmlspecialchars(__('Es. La Tua Biblioteca Digitale'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div>
            <label for="hero_subtitle" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Sottotitolo") ?></label>
            <input type="text" id="hero_subtitle" name="hero[subtitle]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($hero ?? null, 'hero', 'subtitle'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                   placeholder="<?= htmlspecialchars(__('Descrizione breve'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>

        <?php
        // Hero covers (2026 design): the fan of covers beside the title.
        $heroCoverConfig = $heroCoverConfig ?? \App\Controllers\FrontendController::heroCoverConfig($hero['content'] ?? null);
        $heroCoverBooks = $heroCoverBooks ?? [];
        $heroCoverSelected = $heroCoverConfig['mode'] === 'selected';
        ?>
        <fieldset class="space-y-3" id="hero-covers-config">
          <legend class="block text-sm font-medium text-gray-700 mb-2"><?= __("Copertine accanto al titolo") ?></legend>
          <div class="flex flex-col sm:flex-row gap-3 sm:gap-6">
            <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
              <input type="radio" name="hero[cover_mode]" value="latest" class="text-gray-900 focus:ring-gray-500" <?= $heroCoverSelected ? '' : 'checked' ?>>
              <?= __("Le ultime copertine caricate") ?>
            </label>
            <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
              <input type="radio" name="hero[cover_mode]" value="selected" class="text-gray-900 focus:ring-gray-500" <?= $heroCoverSelected ? 'checked' : '' ?>>
              <?= __("Libri scelti") ?>
            </label>
          </div>
          <div id="hero-cover-picker" class="space-y-3"<?= $heroCoverSelected ? '' : ' hidden' ?>>
            <div class="relative">
              <input type="search" id="hero-cover-search" autocomplete="off" role="combobox"
                     aria-autocomplete="list" aria-controls="hero-cover-results" aria-expanded="false"
                     aria-describedby="hero-cover-feedback"
                     class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                     placeholder="<?= htmlspecialchars(__('Cerca un libro per titolo, autore o ISBN…'), ENT_QUOTES, 'UTF-8') ?>"
                     aria-label="<?= htmlspecialchars(__('Cerca un libro per titolo, autore o ISBN…'), ENT_QUOTES, 'UTF-8') ?>">
              <ul id="hero-cover-results" role="listbox" aria-label="<?= htmlspecialchars(__('Libri scelti'), ENT_QUOTES, 'UTF-8') ?>" class="absolute z-10 left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-lg max-h-64 overflow-y-auto hidden"></ul>
            </div>
            <p id="hero-cover-feedback" class="text-xs text-gray-500" role="status" aria-live="polite" hidden></p>
            <ol id="hero-cover-selected" class="space-y-2">
              <?php foreach ($heroCoverBooks as $coverBook): ?>
              <li class="flex items-center gap-3 p-2 rounded-xl border border-gray-200 bg-gray-50" data-book-id="<?= (int) $coverBook['id'] ?>">
                <input type="hidden" name="hero[cover_books][]" value="<?= (int) $coverBook['id'] ?>">
                <i class="fas fa-book text-gray-400" aria-hidden="true"></i>
                <span class="flex-1 text-sm text-gray-800"><?= htmlspecialchars((string) $coverBook['titolo'], ENT_QUOTES, 'UTF-8') ?><?php if (trim((string) ($coverBook['copertina_url'] ?? '')) === ''): ?> <span class="text-xs text-amber-700">(<?= __("senza copertina: verrà saltato") ?>)</span><?php endif; ?></span>
                <button type="button" class="btn-icon btn-secondary hero-cover-remove text-gray-500 hover:text-red-600 px-2" aria-label="<?= htmlspecialchars(__('Rimuovi'), ENT_QUOTES, 'UTF-8') ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
              </li>
              <?php endforeach; ?>
            </ol>
            <p class="text-xs text-gray-500"><?= __("Fino a 4 libri, nell'ordine in cui li scegli. Un libro senza copertina viene saltato; se non ne resta nessuno, compaiono le ultime copertine.") ?></p>
          </div>
        </fieldset>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>
            <label for="hero_button_text" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Testo pulsante") ?></label>
            <input type="text" id="hero_button_text" name="hero[button_text]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::label($hero ?? null, 'hero', 'button_text'), ENT_QUOTES, 'UTF-8'); ?>" required
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
          <div>
            <label for="hero_button_link" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Link pulsante") ?></label>
            <input type="text" id="hero_button_link" name="hero[button_link]" value="<?php echo HtmlHelper::e($hero['button_link'] ?? $catalogRoute); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                   placeholder="<?= HtmlHelper::e($catalogRoute) ?>">
          </div>
        </div>
      </div>
    </div>

    <!-- Features Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-th text-purple-500"></i>
            <?= __("Sezione Caratteristiche") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("Titolo della sezione e le 4 card con le caratteristiche") ?></p>
        </div>
        <div class="flex items-center gap-2">
          <label for="features_visible" class="text-sm font-medium text-gray-700"><?= __("Visibile") ?></label>
          <input type="checkbox" id="features_visible" name="features_title[is_active]" value="1"
                 <?php echo (!isset($featuresTitle['is_active']) || $featuresTitle['is_active'] == 1) ? 'checked' : ''; ?>
                 class="h-5 w-5 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
        </div>
      </div>
      <div class="p-6 space-y-6">
        <!-- Features Title -->
        <div class="pb-4 border-b border-gray-200">
          <h3 class="text-sm font-semibold text-gray-900 uppercase tracking-wide mb-4"><?= __("Intestazione sezione") ?></h3>
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <div>
              <label for="features_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo sezione") ?></label>
              <input type="text" id="features_title" name="features_title[title]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($featuresTitle ?? null, 'features_title', 'title'), ENT_QUOTES, 'UTF-8'); ?>"
                     class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
            </div>
            <div>
              <label for="features_subtitle" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Sottotitolo sezione") ?></label>
              <input type="text" id="features_subtitle" name="features_title[subtitle]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($featuresTitle ?? null, 'features_title', 'subtitle'), ENT_QUOTES, 'UTF-8'); ?>"
                     class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
            </div>
          </div>
        </div>

        <!-- Features Cards -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <?php
          $defaultFeatures = [
            1 => ['icon' => 'fas fa-book', 'title' => 'Catalogo Completo', 'desc' => 'Migliaia di libri organizzati e facilmente ricercabili'],
            2 => ['icon' => 'fas fa-clock', 'title' => 'Disponibilità 24/7', 'desc' => 'Prenota e gestisci i tuoi libri in qualsiasi momento'],
            3 => ['icon' => 'fas fa-heart', 'title' => 'Wishlist Personale', 'desc' => 'Crea la tua lista dei desideri e ricevi notifiche'],
            4 => ['icon' => 'fas fa-users', 'title' => 'Comunità Attiva', 'desc' => 'Condividi recensioni e scopri nuove letture']
          ];
          foreach ([1, 2, 3, 4] as $num): ?>
            <?php $feature = ${"feature{$num}"}; ?>
            <div class="pk-cms-feature">
              <h3 class="text-sm font-semibold text-gray-900 mb-3 flex items-center gap-2">
                <i class="<?php echo HtmlHelper::e($feature['content'] ?? 'fas fa-star'); ?> text-gray-600"></i>
                <?= __("Caratteristica") ?> <?php echo $num; ?>
              </h3>
              <div class="space-y-3">
                <div>
                  <label for="feature<?php echo $num; ?>_icon" class="block text-xs font-medium text-gray-700 mb-1"><?= __("Icona FontAwesome") ?></label>
                  <div class="flex gap-2">
                    <input type="text" id="feature<?php echo $num; ?>_icon" name="feature_<?php echo $num; ?>[content]"
                           value="<?php echo HtmlHelper::e($feature['content'] ?? $defaultFeatures[$num]['icon']); ?>"
                           class="block flex-1 rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"
                           placeholder="<?= htmlspecialchars(__('fas fa-users'), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="button" data-pk-action="cms-open-icon-picker" data-icon-input="feature<?php echo (int) $num; ?>_icon"
                            class="inline-flex items-center gap-1 px-3 py-2 bg-gray-900 text-white text-xs rounded-lg hover:bg-gray-700 transition-colors">
                      <i class="fas fa-icons"></i>
                      <?= __("Scegli") ?>
                    </button>
                  </div>
                  <div class="mt-1 flex items-center gap-2">
                    <span class="text-xs text-gray-500"><?= __("Anteprima:") ?></span>
                    <i class="<?php echo HtmlHelper::e($feature['content'] ?? $defaultFeatures[$num]['icon']); ?> text-lg" id="preview_feature<?php echo $num; ?>_icon"></i>
                  </div>
                </div>
                <div>
                  <label for="feature<?php echo $num; ?>_title" class="block text-xs font-medium text-gray-700 mb-1"><?= __("Titolo") ?></label>
                  <input type="text" id="feature<?php echo $num; ?>_title" name="feature_<?php echo $num; ?>[title]"
                         value="<?php echo HtmlHelper::e($feature['title'] ?? $defaultFeatures[$num]['title']); ?>"
                         class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3">
                </div>
                <div>
                  <label for="feature<?php echo $num; ?>_subtitle" class="block text-xs font-medium text-gray-700 mb-1"><?= __("Descrizione") ?></label>
                  <textarea id="feature<?php echo $num; ?>_subtitle" name="feature_<?php echo $num; ?>[subtitle]" rows="2"
                            class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3"><?php echo HtmlHelper::e($feature['subtitle'] ?? $defaultFeatures[$num]['desc']); ?></textarea>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Text Content Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-align-left text-indigo-500"></i>
            <?= __("Sezione Testo Libero") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("Contenuto testuale HTML con editor avanzato") ?></p>
        </div>
        <div class="flex items-center gap-2">
          <label for="text_content_visible" class="text-sm font-medium text-gray-700"><?= __("Visibile") ?></label>
          <input type="checkbox" id="text_content_visible" name="text_content[is_active]" value="1"
                 <?php
                 $textContent = $sections['text_content'] ?? null;
                 echo (!isset($textContent['is_active']) || $textContent['is_active'] == 1) ? 'checked' : '';
                 ?>
                 class="h-5 w-5 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
        </div>
      </div>
      <div class="p-6 space-y-4">
        <div>
          <label for="text_content_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo (opzionale)") ?></label>
          <input type="text" id="text_content_title" name="text_content[title]"
                 value="<?php echo HtmlHelper::e($textContent['title'] ?? ''); ?>"
                 class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                 placeholder="<?= htmlspecialchars(__('Lascia vuoto per nascondere il titolo'), ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div>
          <label for="text_content_body" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Contenuto") ?></label>
          <textarea id="text_content_body" name="text_content[content]"><?php echo htmlspecialchars($textContent['content'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
          <p class="mt-2 text-xs text-gray-500">
            <i class="fas fa-info-circle"></i> <?= __("Usa l'editor per formattare il testo, aggiungere link, immagini e altro.") ?>
          </p>
        </div>
      </div>
    </div>

    <!-- Latest Books Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-book text-green-500"></i>
            <?= __("Sezione Ultimi Libri") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("Mostra gli ultimi libri aggiunti al catalogo") ?></p>
        </div>
        <div class="flex items-center gap-2">
          <label for="latest_books_visible" class="text-sm font-medium text-gray-700"><?= __("Visibile") ?></label>
          <input type="checkbox" id="latest_books_visible" name="latest_books_title[is_active]" value="1"
                 <?php echo (!isset($latestBooksTitle['is_active']) || $latestBooksTitle['is_active'] == 1) ? 'checked' : ''; ?>
                 class="h-5 w-5 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
        </div>
      </div>
      <div class="p-6 space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>
            <label for="latest_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo sezione") ?></label>
            <input type="text" id="latest_title" name="latest_books_title[title]"
                   value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($latestBooksTitle ?? null, 'latest_books_title', 'title'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
          <div>
            <label for="latest_subtitle" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Sottotitolo") ?></label>
            <input type="text" id="latest_subtitle" name="latest_books_title[subtitle]"
                   value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($latestBooksTitle ?? null, 'latest_books_title', 'subtitle'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
        </div>
        <div>
          <label for="latest_sort" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Ordinamento libri") ?></label>
          <?php $latestBooksSort = $latestBooksTitle['content'] ?? 'created_at'; ?>
          <select id="latest_sort" name="latest_books_title[content]"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
            <option value="created_at" <?= $latestBooksSort === 'created_at' ? 'selected' : '' ?>>
              <?= __("Ultimi aggiunti (data creazione)") ?>
            </option>
            <option value="updated_at" <?= $latestBooksSort === 'updated_at' ? 'selected' : '' ?>>
              <?= __("Ultimi modificati (data aggiornamento)") ?>
            </option>
          </select>
          <p class="mt-1 text-xs text-gray-500">
            <?= __("Scegli come ordinare i libri nella sezione") ?>
          </p>
        </div>
      </div>
    </div>

    <!-- Genre Carousel Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-swatchbook text-purple-500"></i>
            <?= __("Sezione Carosello Generi") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("Titolo e descrizione mostrati sopra i caroselli dei generi") ?></p>
        </div>
        <div class="flex items-center gap-2">
          <label for="genre_carousel_visible" class="text-sm font-medium text-gray-700"><?= __("Visibile") ?></label>
          <input type="checkbox" id="genre_carousel_visible" name="genre_carousel[is_active]" value="1"
                 <?php echo (!isset($genreCarousel['is_active']) || (int)$genreCarousel['is_active'] === 1) ? 'checked' : ''; ?>
                 class="h-5 w-5 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
        </div>
      </div>
      <div class="p-6 space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>
            <label for="genre_carousel_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo sezione") ?></label>
            <input type="text" id="genre_carousel_title" name="genre_carousel[title]"
                   value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($genreCarousel ?? null, 'genre_carousel', 'title'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
          <div>
            <label for="genre_carousel_subtitle" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Sottotitolo") ?></label>
            <input type="text" id="genre_carousel_subtitle" name="genre_carousel[subtitle]"
                   value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($genreCarousel ?? null, 'genre_carousel', 'subtitle'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
        </div>
      </div>
    </div>

    <!-- Events Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-calendar-alt text-purple-500"></i>
            <?= __("Eventi e Incontri") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("Titolo e descrizione mostrati sopra gli eventi in programma") ?></p>
        </div>
        <div class="flex items-center gap-2">
          <label for="events_visible" class="text-sm font-medium text-gray-700"><?= __("Visibile") ?></label>
          <input type="checkbox" id="events_visible" name="events[is_active]" value="1"
                 <?php echo (!isset($eventsSection['is_active']) || (int)$eventsSection['is_active'] === 1) ? 'checked' : ''; ?>
                 class="h-5 w-5 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
        </div>
      </div>
      <div class="p-6 space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>
            <label for="events_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo sezione") ?></label>
            <input type="text" id="events_title" name="events[title]"
                   value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($eventsSection ?? null, 'events', 'title'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
          <div>
            <label for="events_subtitle" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Sottotitolo") ?></label>
            <input type="text" id="events_subtitle" name="events[subtitle]"
                   value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($eventsSection ?? null, 'events', 'subtitle'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
        </div>
      </div>
    </div>

    <!-- CTA Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-bullhorn text-red-500"></i>
            <?= __("Call to Action (CTA)") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("L'ultima sezione che invita all'azione") ?></p>
        </div>
        <div class="flex items-center gap-2">
          <label for="cta_visible" class="text-sm font-medium text-gray-700"><?= __("Visibile") ?></label>
          <input type="checkbox" id="cta_visible" name="cta[is_active]" value="1"
                 <?php echo (!isset($cta['is_active']) || $cta['is_active'] == 1) ? 'checked' : ''; ?>
                 class="h-5 w-5 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
        </div>
      </div>
      <div class="p-6 space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>
            <label for="cta_title" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Titolo CTA") ?></label>
            <input type="text" id="cta_title" name="cta[title]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($cta ?? null, 'cta', 'title'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
          <div>
            <label for="cta_subtitle" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Sottotitolo CTA") ?></label>
            <input type="text" id="cta_subtitle" name="cta[subtitle]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::text($cta ?? null, 'cta', 'subtitle'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
        </div>
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>
            <label for="cta_button_text" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Testo pulsante") ?></label>
            <input type="text" id="cta_button_text" name="cta[button_text]" value="<?php echo htmlspecialchars(\App\Support\HomeTexts::label($cta ?? null, 'cta', 'button_text'), ENT_QUOTES, 'UTF-8'); ?>" required
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
          <div>
            <label for="cta_button_link" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Link pulsante") ?></label>
            <input type="text" id="cta_button_link" name="cta[button_link]" value="<?php echo HtmlHelper::e($cta['button_link'] ?? '/registrati'); ?>"
                   class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
          </div>
        </div>
      </div>
    </div>

    <!-- SEO & Social Media Section -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-search text-blue-600"></i>
          <?= __("Ottimizzazione SEO e Social Media") ?>
        </h2>
        <p class="text-sm text-gray-600 mt-1">
          <?= __("Personalizza i meta tag per i motori di ricerca e i social media. Se lasciati vuoti, verranno utilizzati i valori predefiniti della sezione Hero.") ?>
        </p>
      </div>
      <div class="p-6">
        <!-- Accordion Container -->
        <div class="space-y-3">

          <!-- Basic SEO Accordion Item -->
          <div class="pk-cms-accordion">
            <button type="button" class="pk-cms-accordion__trigger w-full py-3 flex items-center justify-between transition-colors"
                    data-pk-action="cms-toggle-accordion" data-accordion="seo-basic" aria-expanded="false" aria-controls="seo-basic-content">
              <span class="font-medium text-gray-900 flex items-center gap-2">
                <i class="fas fa-globe text-blue-600"></i>
                <?= __("SEO Base (Meta Tags)") ?>
              </span>
              <i class="fas fa-chevron-down transition-transform" id="seo-basic-icon"></i>
            </button>
            <div id="seo-basic-content" class="hidden p-4 space-y-4 bg-white">
              <div>
                <label for="hero_seo_title" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Titolo SEO") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - max 60 caratteri)") ?></span>
                </label>
                <input type="text" id="hero_seo_title" name="hero[seo_title]" maxlength="255"
                       value="<?php echo HtmlHelper::e($hero['seo_title'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. Biblioteca Digitale - Migliaia di libri da esplorare'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Apparirà nei risultati di ricerca Google. Se vuoto, usa il titolo hero o il nome dell'app.") ?>
                </p>
              </div>

              <div>
                <label for="hero_seo_description" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Descrizione SEO") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - max 160 caratteri)") ?></span>
                </label>
                <textarea id="hero_seo_description" name="hero[seo_description]" rows="3" maxlength="500"
                          class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                          placeholder="<?= htmlspecialchars(__('Es. Scopri il nostro catalogo digitale con migliaia di libri disponibili per il prestito. Registrati gratuitamente e inizia a leggere oggi stesso.'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($hero['seo_description'] ?? ''); ?></textarea>
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Apparirà sotto il titolo nei risultati di ricerca. Se vuoto, usa il sottotitolo hero o una descrizione generica.") ?>
                </p>
              </div>

              <div>
                <label for="hero_seo_keywords" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Parole Chiave SEO") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - separate da virgola)") ?></span>
                </label>
                <input type="text" id="hero_seo_keywords" name="hero[seo_keywords]" maxlength="500"
                       value="<?php echo HtmlHelper::e($hero['seo_keywords'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. biblioteca digitale, prestito libri, catalogo online, libri gratis'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Parole chiave per i motori di ricerca (impatto SEO limitato). Separate da virgola.") ?>
                </p>
              </div>
            </div>
          </div>

          <!-- Open Graph Accordion Item -->
          <div class="pk-cms-accordion">
            <button type="button" class="pk-cms-accordion__trigger w-full py-3 flex items-center justify-between transition-colors"
                    data-pk-action="cms-toggle-accordion" data-accordion="seo-og" aria-expanded="false" aria-controls="seo-og-content">
              <span class="font-medium text-gray-900 flex items-center gap-2">
                <i class="fab fa-facebook text-blue-600"></i>
                <?= __("Open Graph (Facebook, LinkedIn)") ?>
              </span>
              <i class="fas fa-chevron-down transition-transform" id="seo-og-icon"></i>
            </button>
            <div id="seo-og-content" class="hidden p-4 space-y-4 bg-white">
              <div>
                <label for="hero_og_title" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Titolo Open Graph") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale)") ?></span>
                </label>
                <input type="text" id="hero_og_title" name="hero[og_title]" maxlength="255"
                       value="<?php echo HtmlHelper::e($hero['og_title'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. La Tua Biblioteca Digitale'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Titolo mostrato quando condividi su Facebook/LinkedIn. Se vuoto, usa il titolo SEO o hero.") ?>
                </p>
              </div>

              <div>
                <label for="hero_og_description" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Descrizione Open Graph") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale)") ?></span>
                </label>
                <textarea id="hero_og_description" name="hero[og_description]" rows="3" maxlength="500"
                          class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                          placeholder="<?= htmlspecialchars(__('Es. Esplora migliaia di libri, prenota online e gestisci i tuoi prestiti.'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($hero['og_description'] ?? ''); ?></textarea>
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Descrizione per anteprima social. Se vuoto, usa la descrizione SEO.") ?>
                </p>
              </div>

              <div>
                <label for="hero_og_image" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Immagine Open Graph") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - URL completo)") ?></span>
                </label>
                <input type="text" id="hero_og_image" name="hero[og_image]" maxlength="500"
                       value="<?php echo HtmlHelper::e($hero['og_image'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. https://tuosito.com/uploads/og-image.jpg'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Immagine mostrata quando condividi su social. Dimensioni consigliate: 1200x630px (rapporto 1.91:1). Se vuoto, usa l'immagine hero di sfondo.") ?>
                </p>
              </div>

              <div>
                <label for="hero_og_url" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("URL Canonico") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale)") ?></span>
                </label>
                <input type="url" id="hero_og_url" name="hero[og_url]" maxlength="500"
                       value="<?php echo HtmlHelper::e($hero['og_url'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. https://tuosito.com'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("URL principale del sito. Se vuoto, usa l'URL corrente.") ?>
                </p>
              </div>

              <div>
                <label for="hero_og_type" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Tipo Contenuto") ?>
                </label>
                <select id="hero_og_type" name="hero[og_type]"
                        class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
                  <option value="website" <?php echo (($hero['og_type'] ?? 'website') === 'website') ? 'selected' : ''; ?>>
                    <?= __("Website (Sito Web)") ?>
                  </option>
                  <option value="article" <?php echo (($hero['og_type'] ?? '') === 'article') ? 'selected' : ''; ?>>
                    <?= __("Article (Articolo/Blog)") ?>
                  </option>
                  <option value="profile" <?php echo (($hero['og_type'] ?? '') === 'profile') ? 'selected' : ''; ?>>
                    <?= __("Profile (Profilo)") ?>
                  </option>
                </select>
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Tipo di contenuto per Open Graph. Scegli 'Website' per la homepage.") ?>
                </p>
              </div>
            </div>
          </div>

          <!-- Twitter Card Accordion Item -->
          <div class="pk-cms-accordion">
            <button type="button" class="pk-cms-accordion__trigger w-full py-3 flex items-center justify-between transition-colors"
                    data-pk-action="cms-toggle-accordion" data-accordion="seo-twitter" aria-expanded="false" aria-controls="seo-twitter-content">
              <span class="font-medium text-gray-900 flex items-center gap-2">
                <i class="fab fa-twitter text-blue-400"></i>
                <?= __("Twitter Cards (X)") ?>
              </span>
              <i class="fas fa-chevron-down transition-transform" id="seo-twitter-icon"></i>
            </button>
            <div id="seo-twitter-content" class="hidden p-4 space-y-4 bg-white">
              <div>
                <label for="hero_twitter_card" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Tipo Twitter Card") ?>
                </label>
                <select id="hero_twitter_card" name="hero[twitter_card]"
                        class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
                  <option value="summary_large_image" <?php echo (($hero['twitter_card'] ?? 'summary_large_image') === 'summary_large_image') ? 'selected' : ''; ?>>
                    <?= __("Summary Large Image (Immagine Grande)") ?>
                  </option>
                  <option value="summary" <?php echo (($hero['twitter_card'] ?? '') === 'summary') ? 'selected' : ''; ?>>
                    <?= __("Summary (Immagine Piccola)") ?>
                  </option>
                </select>
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Consigliato: Summary Large Image per homepage.") ?>
                </p>
              </div>

              <div>
                <label for="hero_twitter_title" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Titolo Twitter") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - max 70 caratteri)") ?></span>
                </label>
                <input type="text" id="hero_twitter_title" name="hero[twitter_title]" maxlength="255"
                       value="<?php echo HtmlHelper::e($hero['twitter_title'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. La Tua Biblioteca Digitale'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Titolo per Twitter/X. Se vuoto, usa il titolo Open Graph.") ?>
                </p>
              </div>

              <div>
                <label for="hero_twitter_description" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Descrizione Twitter") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - max 200 caratteri)") ?></span>
                </label>
                <textarea id="hero_twitter_description" name="hero[twitter_description]" rows="3" maxlength="500"
                          class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                          placeholder="<?= htmlspecialchars(__('Es. Esplora migliaia di libri, prenota online e gestisci i tuoi prestiti.'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($hero['twitter_description'] ?? ''); ?></textarea>
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Descrizione per Twitter/X. Se vuoto, usa la descrizione Open Graph.") ?>
                </p>
              </div>

              <div>
                <label for="hero_twitter_image" class="block text-sm font-medium text-gray-700 mb-2">
                  <?= __("Immagine Twitter") ?>
                  <span class="text-xs text-gray-500 font-normal"><?= __("(opzionale - URL completo)") ?></span>
                </label>
                <input type="text" id="hero_twitter_image" name="hero[twitter_image]" maxlength="500"
                       value="<?php echo HtmlHelper::e($hero['twitter_image'] ?? ''); ?>"
                       class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                       placeholder="<?= htmlspecialchars(__('Es. https://tuosito.com/uploads/twitter-image.jpg'), ENT_QUOTES, 'UTF-8') ?>">
                <p class="mt-1 text-xs text-gray-500">
                  <?= __("Immagine per Twitter/X. Dimensioni consigliate: 1200x675px o 1200x1200px. Se vuoto, usa l'immagine Open Graph.") ?>
                </p>
              </div>
            </div>
          </div>

        </div>
      </div>
    </div>

<?php
// Plugin-owned sections render their own card here: inside the <form>, so their
// fields post with everything else and are picked up by the cms.home.save
// filter in CmsController::updateHome(). No handler, no output — the tag pair
// is closed tight against the surrounding markup so the emitted HTML is
// unchanged byte for byte while the hook is unused.
\App\Support\Hooks::do('cms.home.section.fields', [$sections, $contentLocale ?? null]);
?>
    <!-- Submit Button -->
    <div class="pk-form-actions flex justify-end gap-3">
      <a href="<?= htmlspecialchars(url('/admin/settings?tab=cms'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-white border border-gray-300 text-gray-700 hover:bg-gray-50 text-sm font-semibold transition-colors">
        <i class="fas fa-times"></i>
        <?= __("Annulla") ?>
      </a>
      <button type="submit" class="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-gray-700 transition-colors">
        <i class="fas fa-save"></i>
        <?= __("Salva modifiche Homepage") ?>
      </button>
    </div>
  </form>
</div>

<script<?= csp_nonce_attr() ?>>
document.addEventListener('DOMContentLoaded', function() {

    // Hero covers: "latest" or up to four picked books, searched by
    // /api/search/libri and kept in order as hero[cover_books][].
    (function () {
        const picker = document.getElementById('hero-cover-picker');
        const search = document.getElementById('hero-cover-search');
        const results = document.getElementById('hero-cover-results');
        const selected = document.getElementById('hero-cover-selected');
        if (!picker || !search || !results || !selected) { return; }
        const feedback = document.getElementById('hero-cover-feedback');
        const labels = <?= json_encode([
            'loading' => __('Ricerca in corso...'),
            'empty' => __('Nessun libro trovato'),
            'error' => __('Errore durante la ricerca'),
            'short' => __('Inserisci almeno 2 caratteri per avviare la ricerca.'),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const MAX = 4;
        const removeLabel = <?= json_encode(__('Rimuovi'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const fullLabel = <?= json_encode(__('Hai già scelto 4 libri.'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        document.querySelectorAll('input[name="hero[cover_mode]"]').forEach(function (radio) {
            radio.addEventListener('change', function () { picker.hidden = this.value !== 'selected' || !this.checked; });
        });
        function ids() { return Array.from(selected.querySelectorAll('input[name="hero[cover_books][]"]')).map(function (i) { return i.value; }); }
        function add(id, label) {
            if (ids().indexOf(String(id)) !== -1) { return; }
            if (ids().length >= MAX) { (window.SwalApp && window.SwalApp.info) ? window.SwalApp.info(undefined, fullLabel) : alert(fullLabel); return; }
            const li = document.createElement('li');
            li.className = 'flex items-center gap-3 p-2 rounded-xl border border-gray-200 bg-gray-50';
            li.dataset.bookId = String(id);
            const hidden = document.createElement('input');
            hidden.type = 'hidden'; hidden.name = 'hero[cover_books][]'; hidden.value = String(id);
            const icon = document.createElement('i'); icon.className = 'fas fa-book text-gray-400'; icon.setAttribute('aria-hidden', 'true');
            const text = document.createElement('span'); text.className = 'flex-1 text-sm text-gray-800'; text.textContent = label;
            const btn = document.createElement('button'); btn.type = 'button'; btn.className = 'hero-cover-remove text-gray-500 hover:text-red-600 px-2';
            btn.setAttribute('aria-label', removeLabel); btn.innerHTML = '<i class="fas fa-times" aria-hidden="true"></i>';
            li.append(hidden, icon, text, btn);
            selected.appendChild(li);
        }
        selected.addEventListener('click', function (ev) {
            const btn = ev.target.closest('.hero-cover-remove');
            if (btn) { btn.closest('li').remove(); }
        });
        let timer = null, controller = null, active = -1;
        function message(text) {
            feedback.textContent = text;
            feedback.hidden = !text;
        }
        function closeResults() {
            clearTimeout(timer);
            if (controller) { controller.abort(); controller = null; }
            results.classList.add('hidden');
            results.replaceChildren();
            search.setAttribute('aria-expanded', 'false');
            search.removeAttribute('aria-activedescendant');
            active = -1;
        }
        function highlight(index) {
            const options = Array.from(results.querySelectorAll('button'));
            active = index;
            options.forEach(function (option, i) {
                option.setAttribute('aria-selected', String(i === active));
                option.classList.toggle('bg-gray-100', i === active);
            });
            search.setAttribute('aria-activedescendant', options[active].id);
            options[active].scrollIntoView({ block: 'nearest' });
        }
        search.addEventListener('input', function () {
            // Cancel immediately, including during the next debounce window.
            closeResults();
            const q = this.value.trim();
            if (q.length < 2) { message(q ? labels.short : ''); return; }
            message(labels.loading);
            timer = setTimeout(function () {
                const request = new AbortController();
                controller = request;
                fetch((window.BASE_PATH || '') + '/api/search/libri?q=' + encodeURIComponent(q), { signal: request.signal, headers: { 'Accept': 'application/json' } })
                    .then(function (r) {
                        if (!r.ok) { throw new Error('Search request failed'); }
                        return r.json();
                    })
                    .then(function (rows) {
                        if (controller !== request || request.signal.aborted || search.value.trim() !== q) { return; }
                        if (!Array.isArray(rows)) { throw new Error('Invalid search response'); }
                        controller = null;
                        rows.slice(0, 10).forEach(function (row, index) {
                            const li = document.createElement('li');
                            li.setAttribute('role', 'presentation');
                            const b = document.createElement('button');
                            b.type = 'button'; b.tabIndex = -1;
                            b.id = 'hero-cover-option-' + index;
                            b.setAttribute('role', 'option');
                            b.setAttribute('aria-selected', 'false');
                            b.className = 'w-full text-left px-4 py-2 text-sm hover:bg-gray-50';
                            b.textContent = row.label || row.titolo || ('#' + row.id);
                            b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
                            b.addEventListener('click', function () {
                                add(row.id, b.textContent);
                                closeResults(); message(''); search.value = ''; search.focus();
                            });
                            li.appendChild(b);
                            results.appendChild(li);
                        });
                        const hasResults = results.children.length > 0;
                        results.classList.toggle('hidden', !hasResults);
                        search.setAttribute('aria-expanded', String(hasResults));
                        message(hasResults ? '' : labels.empty);
                    })
                    .catch(function (error) {
                        if (error.name === 'AbortError' || request.signal.aborted || search.value.trim() !== q) { return; }
                        closeResults(); message(labels.error);
                    });
            }, 250);
        });
        search.addEventListener('keydown', function (ev) {
            if (ev.isComposing) { return; }
            const options = Array.from(results.querySelectorAll('button'));
            if (ev.key === 'Enter') {
                // Searching must never submit the whole CMS form.
                ev.preventDefault();
                if (options.length) { options[active < 0 ? 0 : active].click(); }
            } else if ((ev.key === 'ArrowDown' || ev.key === 'ArrowUp') && options.length) {
                ev.preventDefault();
                highlight(ev.key === 'ArrowDown' ? (active + 1) % options.length : (active < 0 ? options.length - 1 : (active + options.length - 1) % options.length));
            } else if (ev.key === 'Escape') {
                ev.preventDefault(); closeResults(); message('');
            } else if (ev.key === 'Tab') {
                closeResults(); message('');
            }
        });
        document.addEventListener('click', function (ev) {
            if (!picker.contains(ev.target)) { closeResults(); message(''); }
        });
    })();

    // Icon Picker - Update preview when typing
    document.querySelectorAll('[id$="_icon"]').forEach(input => {
        if (input.id.startsWith('feature')) {
            input.addEventListener('input', function() {
                const previewId = 'preview_' + this.id;
                const preview = document.getElementById(previewId);
                if (preview) {
                    preview.className = (this.value || 'fas fa-star') + ' text-lg';
                }
            });
        }
    });
});
</script>

<!-- Font Awesome Icon Picker Modal -->
<div id="iconPickerModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-4xl w-full max-h-[90vh] flex flex-col">
        <!-- Header -->
        <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between">
            <h3 class="text-lg font-semibold text-gray-900"><?= __("Scegli Icona Font Awesome") ?></h3>
            <button data-pk-action="cms-close-icon-picker" class="btn-icon btn-secondary text-gray-400 hover:text-gray-600 transition-colors" aria-label="<?= htmlspecialchars(__('Chiudi'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas fa-times text-xl"></i>
            </button>
        </div>

        <!-- Search -->
        <div class="px-6 py-4 border-b border-gray-200">
            <div class="relative">
                <input type="text" id="iconSearch" placeholder="<?= htmlspecialchars(__('Cerca icona (es. book)'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 pl-10 pr-4 py-2 text-sm"
                       data-pk-action="cms-filter-icons" data-pk-on="input">
                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none" aria-hidden="true"></i>
            </div>
            <p class="mt-2 text-xs text-gray-500"><?= __("Clicca su un'icona per selezionarla") ?></p>
        </div>

        <!-- Icons Grid -->
        <div id="iconsGrid" class="flex-1 overflow-y-auto p-6">
            <div id="iconsGridContainer" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(48px, 1fr)); gap: 12px;">
                <!-- Icons will be inserted here by JavaScript -->
            </div>
        </div>

        <!-- Footer -->
        <div class="px-6 py-4 border-t border-gray-200 flex justify-between items-center">
            <p class="text-xs text-gray-500">
                <span id="iconCount">0</span> <?= __("icone disponibili") ?>
            </p>
            <button data-pk-action="cms-close-icon-picker"
                    class="px-4 py-2 bg-gray-100 text-gray-700 rounded-lg hover:bg-gray-200 transition-colors text-sm font-medium">
                <?= __("Chiudi") ?>
            </button>
        </div>
    </div>
</div>

<script<?= csp_nonce_attr() ?>>
// Font Awesome Solid Icons (most common)
const fontAwesomeIcons = [
    'star', 'heart', 'user', 'users', 'home', 'search', 'cog', 'bell', 'envelope', 'calendar',
    'clock', 'map-marker-alt', 'phone', 'shopping-cart', 'credit-card', 'download', 'upload', 'trash',
    'edit', 'save', 'check', 'times', 'plus', 'minus', 'info-circle', 'question-circle', 'exclamation-triangle',
    'book', 'bookmark', 'graduation-cap', 'award', 'trophy', 'medal', 'certificate', 'brain',
    'lightbulb', 'comments', 'comment', 'share', 'thumbs-up', 'thumbs-down', 'flag', 'fire',
    'bolt', 'cloud', 'sun', 'moon', 'star-half-alt', 'eye', 'eye-slash', 'lock', 'unlock',
    'key', 'shield-alt', 'user-shield', 'database', 'server', 'laptop', 'mobile-alt', 'tablet-alt',
    'desktop', 'keyboard', 'mouse', 'wifi', 'signal', 'rss', 'film', 'video', 'music',
    'headphones', 'microphone', 'camera', 'image', 'images', 'file', 'file-alt', 'folder',
    'folder-open', 'archive', 'box', 'cubes', 'cube', 'briefcase', 'clipboard', 'tasks',
    'chart-bar', 'chart-line', 'chart-pie', 'chart-area', 'percentage', 'dollar-sign', 'euro-sign',
    'pound-sign', 'yen-sign', 'wallet', 'coins', 'money-bill-wave', 'handshake', 'hands-helping',
    'hand-holding-heart', 'gift', 'birthday-cake', 'glass-cheers', 'wine-glass', 'coffee', 'utensils',
    'pizza-slice', 'hamburger', 'apple-alt', 'carrot', 'drumstick-bite', 'cookie', 'candy-cane',
    'car', 'bus', 'train', 'plane', 'rocket', 'bicycle', 'motorcycle', 'truck', 'ship',
    'subway', 'taxi', 'helicopter', 'running', 'walking', 'biking', 'swimmer', 'skiing',
    'basketball-ball', 'football-ball', 'baseball-ball', 'volleyball-ball', 'bowling-ball', 'table-tennis',
    'hockey-puck', 'golf-ball', 'futbol', 'dumbbell', 'heartbeat', 'hospital', 'stethoscope',
    'ambulance', 'medkit', 'pills', 'syringe', 'thermometer', 'band-aid', 'wheelchair', 'bed',
    'baby', 'child', 'male', 'female', 'venus', 'mars', 'transgender', 'restroom', 'toilet',
    'shower', 'bath', 'spa', 'hot-tub', 'tree', 'leaf', 'seedling', 'flower', 'sun-plant-wilt',
    'mountain', 'water', 'snowflake', 'icicles', 'rainbow', 'umbrella', 'cloud-rain', 'cloud-sun',
    'smog', 'wind', 'temperature-high', 'temperature-low', 'industry', 'building', 'store',
    'shopping-bag', 'tag', 'tags', 'barcode', 'qrcode', 'fingerprint', 'robot', 'magnet',
    'paint-brush', 'palette', 'drafting-compass', 'ruler', 'pencil-alt', 'pen', 'highlighter',
    'marker', 'eraser', 'stamp', 'print', 'fax', 'phone-alt', 'voicemail', 'at', 'hashtag',
    'link', 'unlink', 'anchor', 'paperclip', 'thumbtack', 'map', 'map-marked', 'map-pin',
    'directions', 'location-arrow', 'route', 'compass', 'globe', 'language', 'flag-usa',
    'broadcast-tower', 'satellite', 'satellite-dish', 'plug', 'power-off', 'battery-full',
    'battery-half', 'battery-empty', 'solar-panel', 'fan', 'blender', 'door-open', 'door-closed',
    'window-maximize', 'window-minimize', 'window-restore', 'window-close', 'expand', 'compress',
    'arrows-alt', 'angle-up', 'angle-down', 'angle-left', 'angle-right', 'arrow-up', 'arrow-down',
    'arrow-left', 'arrow-right', 'arrow-circle-up', 'arrow-circle-down', 'arrow-circle-left',
    'arrow-circle-right', 'chevron-up', 'chevron-down', 'chevron-left', 'chevron-right',
    'caret-up', 'caret-down', 'caret-left', 'caret-right', 'sort', 'sort-up', 'sort-down',
    'filter', 'sliders-h', 'ellipsis-h', 'ellipsis-v', 'grip-horizontal', 'grip-vertical',
    'align-left', 'align-center', 'align-right', 'align-justify', 'list', 'list-ul', 'list-ol',
    'indent', 'outdent', 'paragraph', 'heading', 'bold', 'italic', 'underline', 'strikethrough',
    'subscript', 'superscript', 'text-height', 'text-width', 'font', 'quote-left', 'quote-right',
    'code', 'terminal', 'bug', 'flask', 'vial', 'microscope', 'dna', 'atom', 'magnet'
];

let currentTargetInput = null;

function openIconPicker(inputId) {
    currentTargetInput = inputId;
    const modal = document.getElementById('iconPickerModal');
    modal.classList.remove('hidden');
    renderIcons(fontAwesomeIcons);
    document.getElementById('iconSearch').value = '';
    document.getElementById('iconSearch').focus();
}

function closeIconPicker() {
    document.getElementById('iconPickerModal').classList.add('hidden');
    currentTargetInput = null;
}

function renderIcons(icons) {
    const grid = document.getElementById('iconsGridContainer');
    grid.innerHTML = '';

    icons.forEach(icon => {
        const iconClass = 'fas fa-' + icon;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'flex items-center justify-center h-12 rounded-lg border-2 border-gray-200 hover:border-gray-900 hover:bg-gray-50 transition-all group';
        btn.style.aspectRatio = '1';
        btn.title = iconClass;
        btn.onclick = () => selectIcon(iconClass);

        const iconEl = document.createElement('i');
        iconEl.className = iconClass + ' text-xl text-gray-600 group-hover:text-gray-900';

        btn.appendChild(iconEl);
        grid.appendChild(btn);
    });

    document.getElementById('iconCount').textContent = icons.length;
}

function filterIcons(searchTerm) {
    const filtered = fontAwesomeIcons.filter(icon =>
        icon.toLowerCase().includes(searchTerm.toLowerCase())
    );
    renderIcons(filtered);
}

function selectIcon(iconClass) {
    if (!currentTargetInput) return;

    const input = document.getElementById(currentTargetInput);
    if (input) {
        input.value = iconClass;

        // Update preview
        const previewId = 'preview_' + currentTargetInput;
        const preview = document.getElementById(previewId);
        if (preview) {
            preview.className = iconClass + ' text-lg';
        }

        // Trigger input event for any other listeners
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    closeIconPicker();
}

// Close modal when clicking outside
document.getElementById('iconPickerModal')?.addEventListener('click', function(e) {
    if (e.target === this) {
        closeIconPicker();
    }
});

// Keyboard navigation
document.addEventListener('keydown', function(e) {
    const modal = document.getElementById('iconPickerModal');
    if (!modal.classList.contains('hidden') && e.key === 'Escape') {
        closeIconPicker();
    }
});

// Delegated actions (CSP script-src-attr 'none': no inline on* attributes).
PinakesActions.register('cms-open-icon-picker', (el) => openIconPicker(el.dataset.iconInput));
PinakesActions.register('cms-close-icon-picker', () => closeIconPicker());
PinakesActions.register('cms-filter-icons', (el) => filterIcons(el.value));
</script>

<!-- Load Sortable.js before the script that uses it -->
<script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('vendor/sortablejs/Sortable.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<!-- TinyMCE -->
<script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('tinymce/tinymce.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script<?= csp_nonce_attr() ?>>
// Accordion toggle function
function toggleAccordion(id) {
  const content = document.getElementById(id + '-content');
  const icon = document.getElementById(id + '-icon');
  const button = content.previousElementSibling;
  button.setAttribute('aria-expanded', String(content.classList.contains('hidden')));

  if (content.classList.contains('hidden')) {
    content.classList.remove('hidden');
    icon.classList.add('rotate-180');
  } else {
    content.classList.add('hidden');
    icon.classList.remove('rotate-180');
  }
}
PinakesActions.register('cms-toggle-accordion', (el) => toggleAccordion(el.dataset.accordion));

document.addEventListener('DOMContentLoaded', function() {
  if (typeof window.__ === 'undefined') {
    window.__ = function(key) { return key; };
  }

  if (window.tinymce) {
   tinymce.init({
     selector: '#text_content_body',
     // #299: never rewrite URLs against the admin page's base_url — it
     // prefixes links/placeholders with /admin and double-prefixes on re-edit.
     convert_urls: false,
     base_url: <?= json_encode(assetUrl('tinymce'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
     suffix: '.min',
     language: <?= json_encode(tinymce_language(), JSON_HEX_TAG) ?>,
     model: 'dom',
     license_key: 'gpl',
     height: 500,
     menubar: true,
     plugins: [
       'advlist', 'autolink', 'lists', 'link', 'image', 'charmap', 'preview',
       'anchor', 'searchreplace', 'visualblocks', 'code', 'fullscreen',
       'insertdatetime', 'media', 'table', 'help', 'wordcount'
     ],
     toolbar: 'undo redo | styles | bold italic underline strikethrough | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image | removeformat | help',
     style_formats: [
       { title: __('Paragraph'), format: 'p' },
       { title: __('Heading 1'), format: 'h1' },
       { title: __('Heading 2'), format: 'h2' },
       { title: __('Heading 3'), format: 'h3' },
       { title: __('Heading 4'), format: 'h4' },
       { title: __('Heading 5'), format: 'h5' },
       { title: __('Heading 6'), format: 'h6' }
     ],
     content_css: <?= json_encode(assetUrl('css/tinymce-content.css'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
     branding: false,
     promotion: false
   });
 }
});

// Section Order Management with Sortable.js
document.addEventListener('DOMContentLoaded', function() {
  const sortableEl = document.getElementById('sections-sortable');
  const statusEl = document.getElementById('sort-status');

  if (sortableEl) {
    // Initialize Sortable.js
    const sortable = new Sortable(sortableEl, {
      animation: 150,
      handle: '.pk-home-section-handle',
      ghostClass: 'pk-home-section-ghost',
      chosenClass: 'pk-home-section-chosen',
      dragClass: 'opacity-50',
      onEnd: function (evt) {
        saveSectionOrder();
      }
    });

    sortableEl.querySelectorAll('.pk-home-section-handle').forEach(handle => {
      handle.addEventListener('keydown', event => {
        if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
        event.preventDefault();
        const row = handle.closest('.section-item');
        const sibling = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
        if (!sibling) return;
        sortableEl.insertBefore(row, event.key === 'ArrowUp' ? sibling : sibling.nextElementSibling);
        handle.focus();
        saveSectionOrder();
      });
    });

    // Save order via AJAX
    function saveSectionOrder() {
      const items = document.querySelectorAll('#sections-sortable .section-item');
      const order = [];
      items.forEach((item, index) => {
        order.push({
          id: parseInt(item.dataset.sectionId),
          display_order: index
        });
      });

      statusEl.textContent = <?= json_encode(__("Salvataggio in corso..."), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      statusEl.className = 'mt-4 text-sm text-blue-600';

      fetch(window.BASE_PATH + '/admin/cms/home/reorder', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': <?= json_encode(Csrf::ensureToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
        },
        body: JSON.stringify({ order: order })
      })
      .then(r => r.json())
      .then(data => {
        // Check for CSRF/session errors from middleware
        if (data.error || data.code) {
          statusEl.textContent = '\u2717 ' + (data.error || <?= json_encode(__("Errore di sicurezza"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
          statusEl.className = 'mt-4 text-sm text-red-600';

          // Handle session expiration - reload page to get new CSRF token
          if (data.code === 'SESSION_EXPIRED' || data.code === 'CSRF_INVALID') {
            setTimeout(() => {
              window.location.reload();
            }, 2000);
          }
          return;
        }

        if (data.success) {
          statusEl.textContent = '\u2713 ' + <?= json_encode(__("Ordine salvato con successo!"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
          statusEl.className = 'mt-4 text-sm text-green-600';
          // Update order numbers in UI
          items.forEach((item, index) => {
            const orderBadge = item.querySelector('.pk-home-section-order');
            if (orderBadge) {
              orderBadge.textContent = <?= json_encode(__('ordine:'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + ' ' + (index + 1);
            }
          });
          setTimeout(() => {
            statusEl.textContent = '';
          }, 3000);
        } else {
          statusEl.textContent = '\u2717 ' + (data.message || <?= json_encode(__("Errore durante il salvataggio"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
          statusEl.className = 'mt-4 text-sm text-red-600';
        }
      })
      .catch(err => {
        console.error(err);
        statusEl.textContent = '\u2717 ' + <?= json_encode(__("Errore di rete"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        statusEl.className = 'mt-4 text-sm text-red-600';
      });
    }

    // Five sections carry their visibility TWICE on this page: the toggle in
    // this list, which writes to the database immediately, and the "Visibile"
    // checkbox inside the section's own card, which is written when the form is
    // submitted. They used to be independent, so the obvious sequence — switch a
    // section off up here, then press Save — sent the card's stale "on" value
    // and turned the section straight back on. Keeping them in step means the
    // page has one answer to "is this visible", whichever control is used, and
    // that the answer follows a failed request back to where it was.
    //
    // The card's field is addressed by the section key it posts under, so no
    // toggle-to-field map has to be maintained by hand. Sections whose
    // visibility lives only in this list (hero, the four feature cards) have no
    // field and are left alone — their save path does not touch is_active.
    const visibilityFieldFor = (toggle) => {
      const key = toggle.closest('.section-item')?.dataset.sectionKey;
      return key ? document.querySelector('input[name="' + key + '[is_active]"]') : null;
    };
    const syncVisibilityField = (toggle) => {
      const field = visibilityFieldFor(toggle);
      if (field) {
        field.checked = toggle.checked;
      }
    };

    // Toggle visibility
    document.querySelectorAll('.toggle-visibility').forEach(toggle => {
      const field = visibilityFieldFor(toggle);
      if (field) {
        // The other direction never hits the network: the card's checkbox is
        // saved with the form, and this list shows what is about to be saved.
        field.addEventListener('change', () => {
          toggle.checked = field.checked;
        });
      }
      toggle.addEventListener('change', function() {
        const sectionId = parseInt(this.dataset.sectionId);
        const isActive = this.checked ? 1 : 0;
        // What to go back to if the write is refused. Flipping `checked` again
        // would undo whatever the operator clicked in the meantime rather than
        // restore the value this request set out from — and now that the card's
        // field follows the toggle, a wrong restore would travel to the form.
        const previous = !this.checked;
        syncVisibilityField(this);

        fetch(window.BASE_PATH + '/admin/cms/home/toggle-visibility', {
            method: 'POST',
            credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': <?= json_encode(Csrf::ensureToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
          },
          body: JSON.stringify({
            section_id: sectionId,
            is_active: isActive
          })
        })
        .then(r => r.json())
        .then(data => {
          // Check for CSRF/session errors from middleware
          if (data.error || data.code) {
            statusEl.textContent = '\u2717 ' + (data.error || <?= json_encode(__("Errore di sicurezza"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
            statusEl.className = 'mt-4 text-sm text-red-600';
            // Restore what it was before this request — and the card's field
            // with it, so a refused write never leaves the two disagreeing.
            toggle.checked = previous;
            syncVisibilityField(toggle);

            // Handle session expiration - reload page to get new CSRF token
            if (data.code === 'SESSION_EXPIRED' || data.code === 'CSRF_INVALID') {
              setTimeout(() => {
                window.location.reload();
              }, 2000);
            }
            return;
          }

          if (data.success) {
            statusEl.textContent = '\u2713 ' + <?= json_encode(__("Visibilità aggiornata!"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            statusEl.className = 'mt-4 text-sm text-green-600';
            setTimeout(() => {
              statusEl.textContent = '';
            }, 2000);
          } else {
            statusEl.textContent = '\u2717 ' + (data.message || <?= json_encode(__("Errore durante l'aggiornamento"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
            statusEl.className = 'mt-4 text-sm text-red-600';
            // Restore what it was before this request — and the card's field
            // with it, so a refused write never leaves the two disagreeing.
            toggle.checked = previous;
            syncVisibilityField(toggle);
          }
        })
        .catch(err => {
          console.error(err);
          statusEl.textContent = '\u2717 ' + <?= json_encode(__("Errore di rete"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
          statusEl.className = 'mt-4 text-sm text-red-600';
          // Restore what it was before this request — and the card's field too.
          this.checked = previous;
          syncVisibilityField(this);
        });
      });
    });
  }

});
</script>
