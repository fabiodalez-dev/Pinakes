<?php
/** @var string $activeTab */
/** @var string $csrfToken */
/** @var bool $isAdmin */
/** @var array<string, mixed> $appSettings */
use App\Support\HtmlHelper;
?>
<section data-settings-panel="advanced" class="settings-panel <?php echo $activeTab === 'advanced' ? 'block' : 'hidden'; ?>">
  <?php if (!empty($isAdmin)):
    $queryCacheBackend = ($appSettings['query_cache_backend'] ?? 'file') === 'apcu' ? 'APCu' : 'storage/cache'; ?>
  <!-- Unified cache maintenance: one button clears the application query cache
       everywhere, plus the LiteSpeed edge cache where the server has one. -->
  <div class="bg-white border border-gray-200 rounded-2xl overflow-hidden mb-6 max-sm:!bg-transparent max-sm:!rounded-none max-sm:!shadow-none max-sm:!border-0">
    <div class="p-6 space-y-3 max-sm:!p-0">
      <p class="text-sm text-gray-600"><i class="fas fa-broom text-gray-400 mr-1"></i><?= __("Le modifiche ai contenuti invalidano già la cache in automatico. Usa questo pulsante per svuotare subito tutta la cache: le query interne (scheda libro, recensioni, elenchi di catalogo e ricerca) e, se il server è LiteSpeed, anche le pagine memorizzate nell'edge cache.") ?></p>
      <form action="<?= htmlspecialchars(url('/admin/settings/advanced/flush-cache'), ENT_QUOTES, 'UTF-8') ?>" method="post">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit"
                class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-black transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
          <i class="fas fa-broom"></i>
          <?= __("Svuota cache") ?>
        </button>
      </form>
      <p class="text-xs text-gray-500"><?= __("Backend attivo:") ?> <code class="bg-gray-100 px-1 py-0.5 rounded"><?= htmlspecialchars($queryCacheBackend, ENT_QUOTES, 'UTF-8') ?></code></p>
    </div>
  </div>
  <?php endif; ?>

  <form action="<?= htmlspecialchars(url('/admin/settings/advanced'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="space-y-6">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">

    <?php
    // Only surface the LiteSpeed cache controls where they make sense: on a
    // detected LiteSpeed/OpenLiteSpeed server, or when the option is already
    // enabled (so an admin can still turn it off). On plain Apache/nginx the
    // whole section is hidden instead of showing a "not detected" badge next to
    // an active enable checkbox. The Docker image is Apache-only and NEVER has
    // LiteSpeed, so the section is unconditionally hidden there. The controller
    // preserves the stored TTLs when these fields are omitted from the POST.
    $liteSpeedApplicable = empty($appSettings['litespeed_container_blocked'])
        && (!empty($appSettings['litespeed_server_detected'])
            || ($appSettings['litespeed_enabled'] ?? '0') === '1');
    ?>
    <?php if (!empty($isAdmin) && $liteSpeedApplicable): ?>
    <!-- LiteSpeed full-page cache -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-bolt text-gray-500"></i>
          <?= __("Cache pagine LiteSpeed") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Accelera home, catalogo e schede libro per i visitatori anonimi. Utenti autenticati, sessioni e richieste private vengono sempre escluse.") ?></p>
        <div class="flex flex-wrap gap-2 text-xs">
          <?php if (!empty($appSettings['litespeed_container_blocked'])): ?>
          <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 bg-gray-200 text-gray-800">
            <i class="fab fa-docker"></i>
            <?= __("LiteSpeed non disponibile nella versione Docker") ?>
          </span>
          <?php else: ?>
          <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 <?= !empty($appSettings['litespeed_server_detected']) ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800' ?>">
            <i class="fas <?= !empty($appSettings['litespeed_server_detected']) ? 'fa-check-circle' : 'fa-exclamation-triangle' ?>"></i>
            <?= !empty($appSettings['litespeed_server_detected']) ? __("Server LiteSpeed rilevato") : __("LiteSpeed non rilevato in questa richiesta") ?>
          </span>
          <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 <?= !empty($appSettings['litespeed_cli_purge_configured']) ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' ?>">
            <i class="fas fa-terminal"></i>
            <?= !empty($appSettings['litespeed_cli_purge_configured']) ? __("Purge CLI configurato") : __("Purge CLI non configurato") ?>
          </span>
          <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 <?= !empty($appSettings['litespeed_lookup_bypass_installed']) ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800' ?>">
            <i class="fas <?= !empty($appSettings['litespeed_lookup_bypass_installed']) ? 'fa-shield-alt' : 'fa-exclamation-triangle' ?>"></i>
            <?= !empty($appSettings['litespeed_lookup_bypass_installed']) ? __("Protezione pre-cache installata") : __("Protezione pre-cache non installata") ?>
          </span>
          <?php endif; ?>
        </div>
      </div>
      <div class="bg-gray-50 border border-gray-200 rounded-2xl p-5 space-y-5 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <label class="flex items-start gap-3 cursor-pointer">
          <input type="checkbox" id="litespeed_enabled" name="litespeed_enabled" value="1"
                 <?= (($appSettings['litespeed_enabled'] ?? '0') === '1') ? 'checked' : '' ?>
                 <?= !empty($appSettings['litespeed_container_blocked']) ? 'disabled aria-disabled="true"' : '' ?>
                 class="mt-1 h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-500">
          <span>
            <span class="block text-sm font-medium text-gray-900"><?= __("Abilita cache full-page LiteSpeed") ?></span>
            <span class="block text-xs text-gray-500 mt-1">
              <?= !empty($appSettings['litespeed_container_blocked'])
                ? __("La versione Docker usa Apache e mantiene LiteSpeed permanentemente disabilitato.")
                : __("Attivala solo su LiteSpeed/OpenLiteSpeed con LSCache abilitata. Se il modulo non è presente, gli header vengono ignorati senza interrompere il sito.") ?>
            </span>
          </span>
        </label>

        <?php
        $ttlOptions = [60 => __('1 minuto'), 120 => __('2 minuti'), 300 => __('5 minuti'), 600 => __('10 minuti'), 900 => __('15 minuti'), 1800 => __('30 minuti'), 3600 => __('1 ora'), 7200 => __('2 ore'), 14400 => __('4 ore'), 28800 => __('8 ore'), 43200 => __('12 ore'), 86400 => __('24 ore')];
        $ttlFields = [
            'litespeed_home_ttl' => __('Home'),
            'litespeed_catalog_ttl' => __('Catalogo e ricerca'),
            'litespeed_book_ttl' => __('Scheda libro'),
        ];
        ?>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <?php foreach ($ttlFields as $field => $label): ?>
          <div>
            <label for="<?= $field ?>" class="block text-xs font-medium text-gray-700 mb-1"><?= $label ?></label>
            <select id="<?= $field ?>" name="<?= $field ?>" <?= !empty($appSettings['litespeed_container_blocked']) ? 'disabled aria-disabled="true"' : '' ?> class="block w-full rounded-lg border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-2 px-3">
              <?php $selectedTtl = (int) ($appSettings[$field] ?? ($field === 'litespeed_catalog_ttl' ? 120 : 300)); ?>
              <?php foreach ($ttlOptions as $seconds => $ttlLabel): ?>
              <option value="<?= $seconds ?>" <?= $selectedTtl === $seconds ? 'selected' : '' ?>><?= htmlspecialchars($ttlLabel, ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endforeach; ?>
        </div>
        <p class="text-xs text-gray-500"><i class="fas fa-shield-alt mr-1"></i><?= __("Disponibilità copie e azioni di prestito restano live e non vengono affidate all'HTML in cache.") ?></p>
      </div>
    </div>
    <?php endif; ?>

    <!-- JavaScript Personalizzato - Informazioni Generali -->
    <div class="bg-blue-50 border border-blue-200 rounded-xl p-5 mb-6">
      <div class="flex items-start gap-3">
        <i class="fas fa-info-circle text-blue-600 text-xl mt-0.5"></i>
        <div class="flex-1">
          <h3 class="text-sm font-semibold text-blue-900 mb-2"><?= __("Gestione JavaScript Personalizzati basata su Cookie") ?></h3>
          <div class="text-xs text-blue-800 space-y-2">
            <p><?= __("Gli script JavaScript sono divisi in 3 categorie in base alla tipologia di cookie:") ?></p>
            <ul class="list-disc pl-5 space-y-1">
              <li><strong><?= __("Essenziali:") ?></strong> <?= __("Si caricano sempre, indipendentemente dal consenso cookie") ?></li>
              <li><strong><?= __("Analitici:") ?></strong> <?= __("Si caricano solo se l'utente accetta i cookie Analytics nel banner") ?></li>
              <li><strong><?= __("Marketing:") ?></strong> <?= __("Si caricano solo se l'utente accetta i cookie Marketing nel banner") ?></li>
            </ul>
            <p class="mt-3">
              <?= sprintf(__("⚙️ Comportamento Automatico: Se inserisci codice in \"JavaScript Analitici\" o \"JavaScript Marketing\", i rispettivi toggle in <a href=\"%s\" class=\"underline font-semibold\">Impostazioni Privacy</a> verranno automaticamente selezionati."), htmlspecialchars(url('/admin/settings?tab=privacy'), ENT_QUOTES, 'UTF-8')) ?>
            </p>
            <p class="mt-2">
              <?= sprintf(__("📋 Importante: Devi elencare manualmente i cookie tracciati da questi script nella <a href=\"%s\" target=\"_blank\" class=\"underline font-semibold\">Pagina Cookie</a> per conformità GDPR."), htmlspecialchars(route_path('cookies'), ENT_QUOTES, 'UTF-8')) ?>
            </p>
          </div>
        </div>
      </div>
    </div>

    <!-- <?= __("JavaScript Essenziali") ?> -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-shield-alt text-gray-500"></i>
          <?= __("JavaScript Essenziali") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Script necessari per il funzionamento del sito (es. chat support, accessibility tools)") ?></p>
        <div class="pk-inline-note">
          <div class="flex items-start gap-2">
            <i class="fas fa-bolt text-gray-600 mt-0.5"></i>
            <div class="text-xs text-gray-700">
              <strong><?= __("Caricamento automatico:") ?></strong> <?= __("Questi script si caricano sempre, senza richiedere consenso cookie.") ?>
            </div>
          </div>
        </div>
        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-exclamation-triangle text-yellow-600 mt-0.5"></i>
            <div class="text-xs text-yellow-800">
              <strong><?= __("Attenzione:") ?></strong> <?= __("Inserisci solo script che NON tracciano utenti. Per analytics/marketing usa le sezioni dedicate.") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-3 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <label for="custom_js_essential" class="block text-sm font-medium text-gray-700"><?= __("Codice JavaScript") ?></label>
        <textarea id="custom_js_essential"
                  name="custom_js_essential"
                  rows="10"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4 font-mono"
                  placeholder="<?= htmlspecialchars(__('// Script essenziali (es. chat, accessibility)
// Esempio:
// console.log(\'Essential JS loaded\');'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($advancedSettings['custom_js_essential'] ?? ''); ?></textarea>
        <p class="text-xs text-gray-500">
          <i class="fas fa-info-circle mr-1"></i>
          <?= __("Non includere tag") ?> &lt;script&gt;&lt;/script&gt;
        </p>
      </div>
    </div>

    <!-- <?= __("JavaScript Analitici") ?> -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-chart-line text-gray-500"></i>
          <?= __("JavaScript Analitici") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Script di analisi e statistiche (es. Google Analytics, Matomo, Hotjar)") ?></p>
        <div class="bg-blue-50 border border-blue-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-cookie-bite text-blue-600 mt-0.5"></i>
            <div class="text-xs text-blue-800">
              <strong><?= __("Caricamento condizionale:") ?></strong> <?= __("Questi script si caricano solo se l'utente accetta i cookie Analytics nel banner.") ?>
            </div>
          </div>
        </div>
        <div class="bg-green-50 border border-green-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-magic text-green-600 mt-0.5"></i>
            <div class="text-xs text-green-800">
              <strong><?= __("Auto-attivazione:") ?></strong> <?= __("Se compili questo campo, il toggle \"Mostra Cookie Analitici\" in Privacy verrà attivato automaticamente.") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-3 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <label for="custom_js_analytics" class="block text-sm font-medium text-gray-700"><?= __("Codice JavaScript") ?></label>
        <textarea id="custom_js_analytics"
                  name="custom_js_analytics"
                  rows="10"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4 font-mono"
                  placeholder="<?= htmlspecialchars(__('// Script analytics (es. Google Analytics)
// Esempio Google Analytics 4:
// (function(i,s,o,g,r,a,m){i[\'GoogleAnalyticsObject\']=r;i[r]=i[r]||function(){
// (i[r].q=i[r].q||[]).push(arguments)},i[r].l=1*new Date();a=s.createElement(o),
// m=s.getElementsByTagName(o)[0];a.async=1;a.src=g;m.parentNode.insertBefore(a,m)
// })(window,document,\'script\',\'https://www.google-analytics.com/analytics.js\',\'ga\');
// ga(\'create\', \'UA-XXXXX-Y\', \'auto\');
// ga(\'send\', \'pageview\');'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($advancedSettings['custom_js_analytics'] ?? ''); ?></textarea>
        <p class="text-xs text-gray-500">
          <i class="fas fa-info-circle mr-1"></i>
          <?= __("Non includere tag") ?> &lt;script&gt;&lt;/script&gt;
        </p>
      </div>
    </div>

    <!-- <?= __("JavaScript Marketing") ?> -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-bullhorn text-gray-500"></i>
          <?= __("JavaScript Marketing") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Script pubblicitari e remarketing (es. Facebook Pixel, Google Ads, LinkedIn Insight)") ?></p>
        <div class="bg-purple-50 border border-purple-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-cookie-bite text-purple-600 mt-0.5"></i>
            <div class="text-xs text-purple-800">
              <strong><?= __("Caricamento condizionale:") ?></strong> <?= __("Questi script si caricano solo se l'utente accetta i cookie Marketing nel banner.") ?>
            </div>
          </div>
        </div>
        <div class="bg-green-50 border border-green-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-magic text-green-600 mt-0.5"></i>
            <div class="text-xs text-green-800">
              <strong><?= __("Auto-attivazione:") ?></strong> <?= __("Se compili questo campo, il toggle \"Mostra Cookie Marketing\" in Privacy verrà attivato automaticamente.") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-3 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <label for="custom_js_marketing" class="block text-sm font-medium text-gray-700"><?= __("Codice JavaScript") ?></label>
        <textarea id="custom_js_marketing"
                  name="custom_js_marketing"
                  rows="10"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4 font-mono"
                  placeholder="<?= htmlspecialchars(__('// Script marketing (es. Facebook Pixel)
// Esempio Facebook Pixel:
// !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
// n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
// n.push=n;n.loaded=!0;n.version=\'2.0\';n.queue=[];t=b.createElement(e);t.async=!0;
// t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
// document,\'script\',\'https://connect.facebook.net/en_US/fbevents.js\');
// fbq(\'init\', \'YOUR_PIXEL_ID\');
// fbq(\'track\', \'PageView\');'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($advancedSettings['custom_js_marketing'] ?? ''); ?></textarea>
        <p class="text-xs text-gray-500">
          <i class="fas fa-info-circle mr-1"></i>
          <?= __("Non includere tag") ?> &lt;script&gt;&lt;/script&gt;
        </p>
      </div>
    </div>

    <!-- Custom CSS Section -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-paint-brush text-gray-500"></i>
          <?= __("CSS Personalizzato") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Codice CSS da applicare a tutte le pagine del frontend") ?></p>
        <div class="pk-inline-note">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-gray-600 mt-0.5"></i>
            <div class="text-xs text-gray-700">
              <strong><?= __("Personalizzazione:") ?></strong> <?= __("Usa questo campo per personalizzare lo stile del sito senza modificare i file di tema.") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-3 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <label for="custom_header_css" class="block text-sm font-medium text-gray-700"><?= __("Codice CSS") ?></label>
        <textarea id="custom_header_css"
                  name="custom_header_css"
                  rows="12"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4 font-mono"
                  placeholder="<?= htmlspecialchars(__('/* Inserisci il tuo codice CSS qui */
/* Esempio: */
/* body { font-size: 16px; } */'), ENT_QUOTES, 'UTF-8') ?>"><?php echo HtmlHelper::e($advancedSettings['custom_header_css'] ?? ''); ?></textarea>
        <p class="text-xs text-gray-500">
          <i class="fas fa-info-circle mr-1"></i>
          <?= __("Il codice verrà inserito in un tag") ?> &lt;style&gt; <?= __("nell'header. Non includere i tag") ?> &lt;style&gt;&lt;/style&gt;
        </p>
      </div>
    </div>

    <!-- Search engine verification meta tags -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-search text-gray-500"></i>
          <?= __("Verifica motori di ricerca") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Meta tag di verifica della proprietà del sito (Google Search Console, Bing Webmaster Tools, Yandex, Pinterest, Facebook)") ?></p>
        <div class="pk-inline-note">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-gray-600 mt-0.5"></i>
            <div class="text-xs text-gray-700">
              <strong><?= __("Come si usa:") ?></strong> <?= __("Nel servizio scegli il metodo di verifica «Tag HTML», copia il meta tag completo e incollalo qui, uno per riga. Dopo il salvataggio torna nel servizio e premi «Verifica».") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-3 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <label for="site_verification_meta" class="block text-sm font-medium text-gray-700"><?= __("Meta tag di verifica") ?></label>
        <textarea id="site_verification_meta"
                  name="site_verification_meta"
                  rows="5"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4 font-mono"
                  placeholder="<?= htmlspecialchars('<meta name="google-site-verification" content="...">
<meta name="msvalidate.01" content="...">', ENT_QUOTES, 'UTF-8') ?>"><?php echo htmlspecialchars((string) ($advancedSettings['site_verification_meta'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
        <p class="text-xs text-gray-500">
          <i class="fas fa-info-circle mr-1"></i>
          <?= __("I tag vengono inseriti nell'header di tutte le pagine pubbliche. Sono accettati solo meta tag di verifica: gli altri tag e gli script vengono ignorati.") ?>
        </p>
      </div>
    </div>

    <!-- Security Settings: HTTPS and HSTS -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-shield-alt text-gray-500"></i>
          <?= __("Sicurezza Connessione") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Configura le impostazioni di sicurezza per le connessioni HTTPS") ?></p>
        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-exclamation-triangle text-yellow-600 mt-0.5"></i>
            <div class="text-xs text-yellow-800">
              <strong><?= __("Attenzione:") ?></strong> <?= __("Attiva HTTPS solo se hai un certificato SSL valido installato. Attivare HSTS rende permanente il reindirizzamento HTTPS nel browser.") ?>
            </div>
          </div>
        </div>
        <div class="bg-blue-50 border border-blue-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-blue-600 mt-0.5"></i>
            <div class="text-xs text-blue-800">
              <strong><?= __("Info HSTS:") ?></strong> <?= __("HTTP Strict Transport Security forza i browser a usare solo connessioni HTTPS per 1 anno (raccomandato per produzione con SSL valido).") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <div>
          <label class="inline-flex items-center gap-3 cursor-pointer">
            <input type="checkbox"
                   id="force_https"
                   name="force_https"
                   value="1"
                   <?php echo isset($advancedSettings['force_https']) && $advancedSettings['force_https'] === '1' ? 'checked' : ''; ?>
                   class="w-5 h-5 text-gray-900 border-gray-300 rounded focus:ring-gray-500">
            <div>
              <span class="text-sm font-semibold text-gray-900"><?= __("Forza HTTPS") ?></span>
              <p class="text-xs text-gray-600"><?= __("Reindirizza automaticamente tutte le richieste HTTP a HTTPS") ?></p>
            </div>
          </label>
        </div>
        <div>
          <label class="inline-flex items-center gap-3 cursor-pointer">
            <input type="checkbox"
                   id="enable_hsts"
                   name="enable_hsts"
                   value="1"
                   <?php echo isset($advancedSettings['enable_hsts']) && $advancedSettings['enable_hsts'] === '1' ? 'checked' : ''; ?>
                   class="w-5 h-5 text-gray-900 border-gray-300 rounded focus:ring-gray-500">
            <div>
              <span class="text-sm font-semibold text-gray-900"><?= __("Abilita HSTS") ?></span>
              <p class="text-xs text-gray-600"><?= __("Attiva HTTP Strict Transport Security sulle connessioni HTTPS (max-age: 1 anno, sottodomini esclusi). Disattivato per impostazione predefinita.") ?></p>
              <?php if (!isset($advancedSettings['enable_hsts']) || $advancedSettings['enable_hsts'] !== '1'): ?>
              <p class="text-xs text-amber-700 mt-1" data-testid="hsts-upgrade-note"><?= __("Fino alla versione 0.9.5 HSTS veniva inviato automaticamente su ogni risposta HTTPS. Dopo l'aggiornamento non viene più inviato finché non attivi questa opzione.") ?></p>
              <?php endif; ?>
            </div>
          </label>
        </div>
        <?php if (!empty($hstsProxyNotice)): ?>
        <div class="pk-inline-note" role="status" data-testid="hsts-proxy-notice">
          <p class="text-xs text-gray-700">
            <i class="fas fa-exclamation-triangle text-amber-600" aria-hidden="true"></i>
            <?= __("Questa richiesta arriva in HTTPS tramite un proxy non attendibile (X-Forwarded-Proto). Finché il proxy non è configurato, HSTS e upgrade-insecure-requests non vengono inviati: imposta TRUSTED_PROXIES con l'indirizzo del proxy oppure APP_CANONICAL_URL con l'indirizzo https:// del sito nel file .env.") ?>
          </p>
        </div>
        <?php endif; ?>
        <div class="pk-inline-note">
          <div class="text-xs text-gray-700 space-y-1">
            <p><strong><?= __("Requisiti:") ?></strong></p>
            <ul class="list-disc pl-5">
              <li><?= __("Certificato SSL/TLS valido") ?></li>
              <li><?= __("Tutte le risorse del sito devono essere HTTPS") ?></li>
            </ul>
          </div>
        </div>
      </div>
    </div>

    <!-- Site Access Settings: private mode (issue #158) -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-user-lock text-gray-500"></i>
          <?= __("Accesso al sito") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Controlla chi può consultare il sito pubblico") ?></p>
        <div class="pk-inline-note">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-gray-600 mt-0.5"></i>
            <div class="text-xs text-gray-700">
              <strong><?= __("Funzionamento:") ?></strong> <?= __("Con la modalità privata attiva, l'area amministrativa, l'accesso, la registrazione e gli asset restano sempre raggiungibili; tutto il resto richiede l'autenticazione.") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <div>
          <label class="inline-flex items-center gap-3 cursor-pointer">
            <input type="checkbox"
                   id="private_mode"
                   name="private_mode"
                   value="1"
                   <?php echo isset($advancedSettings['private_mode']) && $advancedSettings['private_mode'] === '1' ? 'checked' : ''; ?>
                   class="w-5 h-5 text-gray-900 border-gray-300 rounded focus:ring-gray-500">
            <div>
              <span class="text-sm font-semibold text-gray-900"><?= __("Modalità privata") ?></span>
              <p class="text-xs text-gray-600"><?= __("Limita l'accesso all'intero sito ai soli utenti registrati: i visitatori non autenticati vengono reindirizzati alla pagina di accesso") ?></p>
            </div>
          </label>
        </div>
      </div>
    </div>

    <!-- Loan Expiry Warning Settings -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-bell text-gray-500"></i>
          <?= __("Notifiche Prestiti") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Configura quando inviare l'avviso di scadenza prestiti agli utenti") ?></p>
        <div class="pk-inline-note">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-gray-600 mt-0.5"></i>
            <div class="text-xs text-gray-700">
              <strong><?= __("Funzionamento automatico:") ?></strong> <?= __("Il sistema invierà automaticamente una email di promemoria agli utenti prima della scadenza del prestito. Il valore predefinito è 3 giorni.") ?>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <div>
          <label for="days_before_expiry_warning" class="block text-sm font-medium text-gray-700 mb-2">
            <?= __("Giorni di preavviso per scadenza prestito") ?>
          </label>
          <div class="flex items-center gap-4">
            <input type="number"
                   id="days_before_expiry_warning"
                   name="days_before_expiry_warning"
                   min="1"
                   max="30"
                   value="<?php echo isset($advancedSettings['days_before_expiry_warning']) && $advancedSettings['days_before_expiry_warning'] > 0 ? (int)$advancedSettings['days_before_expiry_warning'] : 3; ?>"
                   class="block w-32 rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4 text-center font-semibold text-lg">
            <span class="text-sm text-gray-600"><?= __("giorni prima della scadenza") ?></span>
          </div>
          <p class="text-xs text-gray-500 mt-3">
            <i class="fas fa-info-circle mr-1"></i>
            <?= __("Valore compreso tra 1 e 30 giorni. Consigliato: 3 giorni") ?>
          </p>
        </div>
        <div class="pk-inline-note">
          <div class="text-xs text-gray-700">
            <strong><?= __("Esempio:") ?></strong> <?= __("Con valore 3, un prestito che scade il 15 Gennaio riceverà l'avviso il 12 Gennaio") ?>
          </div>
        </div>
      </div>
    </div>

    <!-- Session duration Setting -->
    <?php $sessionLifetime = (int) ($advancedSettings['session_lifetime'] ?? 180); ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-clock text-gray-500"></i>
          <?= __("Durata sessione") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Quanto tempo un utente resta connesso prima che la sessione scada per inattività.") ?></p>
        <div class="bg-blue-50 border border-blue-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-blue-600 mt-0.5"></i>
            <div class="text-xs text-blue-800">
              <strong><?= __("Quando aumentarla:") ?></strong>
              <p class="mt-1"><?= __("Aumenta questo valore se durante catalogazioni lunghe (ad esempio digitando un indice esteso nelle note) ricevi l'errore «sessione scaduta» al salvataggio e perdi i dati inseriti. Il valore predefinito è 3 ore.") ?></p>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <div>
          <label for="session_lifetime" class="block text-sm font-medium text-gray-700 mb-2"><?= __("Durata sessione") ?></label>
          <select id="session_lifetime"
                  name="session_lifetime"
                  class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4">
            <?php foreach ([30 => __("30 minuti"), 60 => __("1 ora"), 120 => __("2 ore"), 180 => __("3 ore"), 360 => __("6 ore"), 720 => __("12 ore"), 1440 => __("24 ore")] as $minutes => $label): ?>
            <option value="<?= $minutes ?>" <?= $sessionLifetime === $minutes ? 'selected' : '' ?>><?= HtmlHelper::e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="pk-inline-note">
          <div class="text-xs text-gray-700">
            <strong><?= __("Predefinito:") ?></strong> <?= __("3 ore") ?>
          </div>
        </div>
      </div>
    </div>

    <!-- llms.txt Setting -->
    <?php $llmsTxtEnabled = ($advancedSettings['llms_txt_enabled'] ?? '0') === '1'; ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-robot text-gray-500"></i>
          llms.txt
        </h2>
        <p class="text-sm text-gray-600"><?= __("Genera automaticamente un file llms.txt per rendere la biblioteca comprensibile ai modelli linguistici (LLM)") ?></p>
        <div class="bg-blue-50 border border-blue-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-blue-600 mt-0.5"></i>
            <div class="text-xs text-blue-800">
              <strong><?= __("Cos'è llms.txt:") ?></strong>
              <p class="mt-1"><?= __("È uno standard emergente (<a href=\"https://llmstxt.org\" target=\"_blank\" rel=\"noopener\" class=\"underline\">llmstxt.org</a>) che fornisce ai motori AI un sommario strutturato del sito in formato Markdown. Quando attivo, il file viene generato dinamicamente con le statistiche della biblioteca, le pagine pubbliche e le informazioni API.") ?></p>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <div class="flex items-center justify-between">
          <div>
            <span id="llms_txt_enabled_label" class="text-sm font-semibold text-gray-900"><?= __("Abilita llms.txt") ?></span>
            <p id="llms_txt_enabled_desc" class="text-xs text-gray-600"><?= __("Rende disponibile /llms.txt e lo aggiunge a robots.txt") ?></p>
          </div>
          <label class="relative inline-flex items-center cursor-pointer">
            <input type="checkbox"
                   id="llms_txt_enabled"
                   name="llms_txt_enabled"
                   value="1"
                   aria-labelledby="llms_txt_enabled_label"
                   aria-describedby="llms_txt_enabled_desc"
                   <?php echo $llmsTxtEnabled ? 'checked' : ''; ?>
                   class="toggle-checkbox sr-only">
            <div class="toggle-bg w-11 h-6 bg-gray-200 rounded-full transition-colors"></div>
            <div class="toggle-dot absolute top-[2px] left-[2px] bg-white border border-gray-300 rounded-full h-5 w-5 transition-transform"></div>
          </label>
        </div>
        <div class="pk-inline-note">
          <div class="text-xs text-gray-700 space-y-1">
            <p><strong><?= __("Stato attuale:") ?></strong>
              <?php if ($llmsTxtEnabled): ?>
                <span class="inline-flex items-center px-2 py-1 rounded-lg text-xs font-medium bg-green-100 text-green-800">
                  <i class="fas fa-check-circle mr-1"></i> <?= __("Attivo") ?>
                </span>
              <?php else: ?>
                <span class="inline-flex items-center px-2 py-1 rounded-lg text-xs font-medium bg-gray-100 text-gray-600">
                  <i class="fas fa-times-circle mr-1"></i> <?= __("Disattivato") ?>
                </span>
              <?php endif; ?>
            </p>
          </div>
        </div>
      </div>
    </div>

    <!-- Catalogue Mode Setting -->
    <?php $catalogueMode = \App\Support\ConfigStore::isCatalogueMode(); ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="space-y-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-book-reader text-gray-500"></i>
          <?= __("Modalità Catalogo") ?>
        </h2>
        <p class="text-sm text-gray-600"><?= __("Trasforma Pinakes in un catalogo di sola consultazione") ?></p>
        <div class="bg-amber-50 border border-amber-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-exclamation-triangle text-amber-600 mt-0.5"></i>
            <div class="text-xs text-amber-800">
              <strong><?= __("Attenzione:") ?></strong> <?= __("Attivando questa modalità verranno disabilitati completamente i prestiti, le prenotazioni e la wishlist. Gli utenti potranno solo consultare il catalogo.") ?>
            </div>
          </div>
        </div>
        <div class="bg-blue-50 border border-blue-200 rounded-xl p-4">
          <div class="flex items-start gap-2">
            <i class="fas fa-info-circle text-blue-600 mt-0.5"></i>
            <div class="text-xs text-blue-800">
              <strong><?= __("Cosa viene nascosto:") ?></strong>
              <ul class="list-disc pl-5 mt-1 space-y-1">
                <li><?= __("Pulsanti \"Richiedi Prestito\" e \"Prenota\" nel catalogo") ?></li>
                <li><?= __("Sezione wishlist nel profilo utente") ?></li>
                <li><?= __("Sezione prestiti nel profilo utente") ?></li>
                <li><?= __("Menu \"Prestiti\" nell'admin sidebar") ?></li>
              </ul>
            </div>
          </div>
        </div>
      </div>
      <div class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4 max-sm:!bg-transparent max-sm:!border-0 max-sm:!rounded-none max-sm:!shadow-none max-sm:!p-0">
        <div class="flex items-center justify-between">
          <div>
            <span class="text-sm font-semibold text-gray-900"><?= __("Abilita Modalità Catalogo") ?></span>
            <p class="text-xs text-gray-600"><?= __("Disabilita tutte le funzionalità di prestito e prenotazione") ?></p>
          </div>
          <label class="relative inline-flex items-center cursor-pointer">
            <input type="checkbox"
                   id="catalogue_mode"
                   name="catalogue_mode"
                   value="1"
                   <?php echo $catalogueMode ? 'checked' : ''; ?>
                   class="toggle-checkbox sr-only">
            <div class="toggle-bg w-11 h-6 bg-gray-200 rounded-full transition-colors"></div>
            <div class="toggle-dot absolute top-[2px] left-[2px] bg-white border border-gray-300 rounded-full h-5 w-5 transition-transform"></div>
          </label>
        </div>
        <div class="pk-inline-note">
          <div class="text-xs text-gray-700 space-y-1">
            <p><strong><?= __("Stato attuale:") ?></strong>
              <?php if ($catalogueMode): ?>
                <span class="inline-flex items-center px-2 py-1 rounded-lg text-xs font-medium bg-amber-100 text-amber-800">
                  <i class="fas fa-book mr-1"></i> <?= __("Solo Catalogo") ?>
                </span>
              <?php else: ?>
                <span class="inline-flex items-center px-2 py-1 rounded-lg text-xs font-medium bg-green-100 text-green-800">
                  <i class="fas fa-exchange-alt mr-1"></i> <?= __("Prestiti Attivi") ?>
                </span>
              <?php endif; ?>
            </p>
          </div>
        </div>
      </div>
    </div>

    <div class="flex justify-end">
      <button type="submit" class="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-black transition-colors">
        <i class="fas fa-save"></i>
        <?= __("Salva Impostazioni Avanzate") ?>
      </button>
    </div>
  </form>

  <?php
    $lastGeneratedRaw = $advancedSettings['sitemap_last_generated_at'] ?? '';
    $lastGeneratedDisplay = null;
    if ($lastGeneratedRaw !== '') {
        try {
            $dt = new DateTimeImmutable($lastGeneratedRaw);
            $tz = new DateTimeZone(date_default_timezone_get());
            $locale = \App\Support\I18n::getLocale();
            $isItalian = str_starts_with($locale, 'it');
            $dateFormat = $isItalian ? 'd/m/Y H:i:s' : 'Y-m-d H:i:s';
            $lastGeneratedDisplay = $dt->setTimezone($tz)->format($dateFormat) . ' ' . $tz->getName();
        } catch (\Throwable $exception) {
            $lastGeneratedDisplay = $lastGeneratedRaw;
        }
    }

    $totalUrls = isset($advancedSettings['sitemap_last_generated_total'])
        ? (int)$advancedSettings['sitemap_last_generated_total']
        : 0;
    $projectRoot = dirname(__DIR__, 3);
    $cronExample = '0 2 * * * cd ' . $projectRoot . ' && /usr/bin/php scripts/generate-sitemap.php >> storage/logs/sitemap.log 2>&1';
    $filesystemPath = \App\Support\SitemapCache::publishedPath();
    $sitemapExists = file_exists($filesystemPath) && is_readable($filesystemPath);
    $sitemapFileModified = $sitemapExists ? @filemtime($filesystemPath) : null;
    $publicBaseUrl = \App\Controllers\SeoController::resolveBaseUrl();
    $publicSitemapUrl = rtrim($publicBaseUrl, '/') . '/sitemap.xml';
  ?>

  <!-- <?= __("Sitemap XML") ?> Section -->
  <div class="bg-white border border-gray-200 rounded-2xl overflow-hidden mt-6 max-sm:!bg-transparent max-sm:!rounded-none max-sm:!shadow-none max-sm:!border-0">
    <div class="border-b border-gray-200 px-6 py-4 max-sm:!px-0 max-sm:!border-0">
      <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
        <i class="fas fa-sitemap text-gray-500"></i>
        <?= __("Sitemap XML") ?>
      </h2>
      <p class="text-sm text-gray-600 mt-1"><?= __("Mappa del sito per i motori di ricerca") ?></p>
    </div>
    <div class="p-6 space-y-6 max-sm:!p-0">
      <!-- Sitemap Info -->
      <div class="space-y-3">
        <div class="flex items-start gap-2 text-sm">
          <i class="fas fa-link text-gray-400 mt-0.5"></i>
          <div class="min-w-0">
            <span class="text-gray-600"><?= __("URL pubblico:") ?></span>
            <a href="<?php echo HtmlHelper::e($publicSitemapUrl); ?>" class="text-gray-900 hover:text-black underline ml-2 break-all" target="_blank" rel="noopener noreferrer"><?php echo HtmlHelper::e($publicSitemapUrl); ?></a>
            <button type="button"
                    data-pk-action="settings-copy" data-copy-text="<?php echo htmlspecialchars((string) $publicSitemapUrl, ENT_QUOTES, 'UTF-8'); ?>"
                    class="inline-flex items-center gap-1 ml-2 px-2 py-1 text-xs bg-gray-100 hover:bg-gray-200 text-gray-700 rounded transition-colors">
              <i class="fas fa-copy"></i> <?= __("Copia") ?>
            </button>
            <p class="mt-1 flex items-start gap-1.5 text-xs text-green-700">
              <i class="fas fa-arrow-right mt-0.5" aria-hidden="true"></i>
              <span><?= __("Invia questo URL a Google Search Console.") ?></span>
            </p>
          </div>
        </div>
        <div class="flex items-start gap-2 text-sm">
          <i class="fas fa-file-code text-gray-400 mt-0.5"></i>
          <div class="min-w-0">
            <span class="text-gray-600"><?= __("Percorso file:") ?></span>
            <code class="bg-gray-100 px-2 py-1 rounded text-xs ml-2 break-all"><?php echo HtmlHelper::e($filesystemPath); ?></code>
            <p class="mt-1 text-xs text-gray-500"><?= __("Percorso sul server (per cron/CLI) — non inviarlo a Google.") ?></p>
          </div>
        </div>
        <div class="flex items-start gap-2 text-sm">
          <i class="fas fa-clock text-gray-400 mt-0.5"></i>
          <div>
            <span class="text-gray-600"><?= __("Ultima generazione:") ?></span>
            <?php if ($lastGeneratedDisplay !== null): ?>
              <span class="text-gray-900 ml-2"><?php echo HtmlHelper::e($lastGeneratedDisplay); ?></span>
              <?php if ($totalUrls > 0): ?>
                <span class="ml-2 text-xs bg-gray-100 px-2 py-1 rounded-full text-gray-700"><?php echo $totalUrls; ?> URL</span>
              <?php endif; ?>
            <?php elseif ($sitemapExists && $sitemapFileModified): ?>
              <span class="text-gray-900 ml-2"><?php echo format_date(date('Y-m-d H:i:s', $sitemapFileModified), true, '/'); ?></span>
              <span class="inline-flex items-center ml-2 text-xs bg-yellow-100 px-2 py-1 rounded-full text-yellow-800">
                <i class="fas fa-info-circle"></i> <?= __("File esistente (data modifica)") ?>
              </span>
            <?php else: ?>
              <span class="inline-flex items-center gap-2 text-red-600 ml-2">
                <i class="fas fa-exclamation-triangle"></i><?= __("Mai generata") ?>
              </span>
            <?php endif; ?>
          </div>
        </div>
        <?php if ($sitemapExists): ?>
        <div class="flex items-start gap-2 text-sm">
          <i class="fas fa-check-circle text-green-500 mt-0.5"></i>
          <div>
            <span class="text-green-700 font-medium"><?= __("File sitemap presente") ?></span>
            <span class="text-xs text-gray-500 ml-2">(<?php echo HtmlHelper::e($filesystemPath); ?>)</span>
          </div>
        </div>
        <?php else: ?>
        <div class="flex items-start gap-2 text-sm">
          <i class="fas fa-times-circle text-red-500 mt-0.5"></i>
          <div>
            <span class="text-red-700 font-medium"><?= __("File sitemap non trovato") ?></span>
            <span class="text-xs text-gray-500 ml-2"><?= sprintf(__("Usa il pulsante \"%s\" per crearla"), __("Rigenera adesso")) ?></span>
            <?php if ($lastGeneratedDisplay !== null): ?>
            <?php // Generata in passato e ora assente: il caso tipico è una
                  // modifica ai plugin, che cambia le pagine pubbliche e fa
                  // rimuovere il file perché non annunci più indirizzi spariti. ?>
            <p class="mt-1 text-xs text-gray-600"><?= __("Il file è stato rimosso perché le pagine pubbliche sono cambiate: nel frattempo /sitemap.xml continua a rispondere, generata al momento. Rigenerala per ripubblicare il file.") ?></p>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <!-- Cron Configuration -->
      <div class="pk-inline-note space-y-3">
        <div class="flex items-center gap-2"><i class="fas fa-terminal text-gray-600"></i><strong><?= __("Configurazione Cron Job") ?></strong></div>
        <code class="block text-xs bg-gray-900 text-green-400 border border-gray-800 rounded-lg p-3 overflow-x-auto"><?php echo HtmlHelper::e($cronExample); ?></code>
        <p class="text-xs text-gray-600"><?= __("Esegue la rigenerazione ogni giorno alle 02:00 e registra il log in") ?> <code class="bg-gray-100 px-1 py-0.5 rounded">storage/logs/sitemap.log</code>.</p>
      </div>

      <div class="pk-inline-note">
        <p class="text-xs text-gray-600">
          <i class="fas fa-info-circle mr-1"></i>
          <?= __("Lo script CLI utilizza il valore di") ?> <code class="bg-gray-100 px-1 py-0.5 rounded">APP_CANONICAL_URL</code>. <?= __("Assicurati che sia configurato correttamente per evitare URL duplicati.") ?>
        </p>
      </div>

      <!-- Regenerate Button -->
      <div class="border-t border-gray-200 pt-6">
        <h4 class="text-base font-semibold text-gray-900 mb-3 flex items-center gap-2">
          <i class="fas fa-sync-alt text-gray-500"></i>
          <?= __("Rigenera Sitemap") ?>
        </h4>
        <p class="text-sm text-gray-600 mb-4">
          <?= __("La sitemap viene aggiornata automaticamente quando premi il pulsante oppure tramite lo script CLI") ?>
          <code class="bg-gray-100 px-1 py-0.5 rounded text-xs">php scripts/generate-sitemap.php</code>.
          <?= __("Usa questa azione dopo aver importato un grande numero di libri o modifiche ai contenuti CMS.") ?>
        </p>
        <form action="<?= htmlspecialchars(url('/admin/settings/advanced/regenerate-sitemap'), ENT_QUOTES, 'UTF-8') ?>" method="post">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
          <button type="submit"
                  class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-black transition-colors">
            <i class="fas fa-cogs"></i>
            <?= __("Rigenera adesso") ?>
          </button>
        </form>
        <div class="pk-inline-note text-xs text-gray-600 space-y-2 mt-4">
          <div class="flex items-center gap-2"><i class="fas fa-terminal text-gray-600"></i><strong><?= __("Configurazione Cron Job") ?></strong></div>
          <ul class="list-disc pl-5 space-y-1">
            <li><?= __("Il file generato si trova in") ?> <code class="bg-gray-100 px-1 py-0.5 rounded">public/sitemap.xml</code></li>
            <li><?= __("Il cron utilizza gli stessi permessi dell'utente di sistema che lo esegue") ?></li>
            <li><?= __("Dopo la rigenerazione, invia l'URL della sitemap a Google Search Console e Bing Webmaster Tools") ?></li>
          </ul>
        </div>
      </div>
    </div>
  </div>

  <!-- Public API Section -->
  <?php
    use App\Models\ApiKeyRepository;
    $apiKeyRepo = new ApiKeyRepository($GLOBALS['db'] ?? $db ?? null);
    try {
      $apiKeyRepo->ensureTable();
    } catch (\Throwable $e) {
      \App\Support\SecureLogger::warning('Failed to ensure API keys table: ' . $e->getMessage());
    }
    $apiKeys = [];
    try {
      $apiKeys = $apiKeyRepo->getAll();
    } catch (\Throwable $e) {
      \App\Support\SecureLogger::warning('Failed to get API keys: ' . $e->getMessage());
    }
    $apiEnabled = ($advancedSettings['api_enabled'] ?? '0') === '1';
    $apiEndpoint = \App\Controllers\SeoController::resolveBaseUrl() . '/api/public/books/search';
    // Security scan F11 (CWE-522): only real admins may see the API key VALUES.
    // 'staff' can reach this page but must never receive the secrets in the HTML.
  ?>

  <div class="bg-white border border-gray-200 rounded-2xl overflow-hidden mt-6 max-sm:!bg-transparent max-sm:!rounded-none max-sm:!shadow-none max-sm:!border-0">
    <div class="border-b border-gray-200 px-6 py-4 cursor-pointer hover:bg-gray-50 transition-colors max-sm:!px-0 max-sm:!border-0" data-pk-action="settings-toggle-api-section">
      <div class="flex items-center justify-between gap-3">
        <div>
          <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-key text-gray-500"></i>
            <?= __("API Pubblica") ?>
          </h2>
          <p class="text-sm text-gray-600 mt-1"><?= __("Gestisci l'accesso all'API per cercare libri via EAN, ISBN e autore") ?></p>
        </div>
        <i class="fas fa-chevron-down text-gray-400 transition-transform" id="api-section-icon"></i>
      </div>
    </div>

    <div id="api-section-content" class="p-6 space-y-6 max-sm:!p-0">
      <!-- Enable/Disable API -->
      <?php if (!empty($isAdmin)): ?>
      <form action="<?= htmlspecialchars(url('/admin/settings/api/toggle'), ENT_QUOTES, 'UTF-8') ?>" method="post" id="api-toggle-form">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="pk-setting-row">
          <div>
            <h4 class="text-sm font-semibold text-gray-900"><?= __("Stato API") ?></h4>
            <p class="text-xs text-gray-600 mt-1"><?= __("Abilita o disabilita l'accesso all'API pubblica") ?></p>
          </div>
          <label class="relative inline-flex items-center cursor-pointer">
            <input type="checkbox"
                   id="api_enabled"
                   name="api_enabled"
                   value="1"
                   <?php echo $apiEnabled ? 'checked' : ''; ?>
                   class="toggle-checkbox sr-only"
                   data-pk-action="submit-form">
            <div class="toggle-bg w-11 h-6 bg-gray-200 rounded-full transition-colors"></div>
            <div class="toggle-dot absolute top-[2px] left-[2px] bg-white border border-gray-300 rounded-full h-5 w-5 transition-transform"></div>
          </label>
        </div>
      </form>
      <?php else: ?>
      <div class="pk-setting-row">
        <div>
          <h4 class="text-sm font-semibold text-gray-900"><?= __("Stato API") ?></h4>
          <p class="text-xs text-gray-600 mt-1"><?= __("Operazione riservata agli amministratori") ?></p>
        </div>
        <span class="text-sm font-semibold <?= $apiEnabled ? 'text-green-700' : 'text-gray-500' ?>">
          <?= $apiEnabled ? __("Attiva") : __("Disattivata") ?>
        </span>
      </div>
      <?php endif; ?>

      <!-- <?= __("API Keys") ?> Management -->
      <?php if (!empty($isAdmin)): ?>
      <div class="space-y-4">
        <div class="flex items-center justify-between">
          <h4 class="text-base font-semibold text-gray-900 flex items-center gap-2">
            <i class="fas fa-shield-alt text-gray-500"></i>
            <?= __("API Keys") ?>
          </h4>
          <button type="button"
                  data-pk-action="settings-show-api-key-modal"
                  class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-black transition-colors">
            <i class="fas fa-plus"></i>
            <?= __("Crea Nuova API Key") ?>
          </button>
        </div>

        <?php if (!empty($newApiKey) && is_string($newApiKey)): ?>
          <div class="p-4 rounded-xl border border-yellow-300 bg-yellow-50" id="new-api-key-once" role="alert">
            <p class="text-sm font-semibold text-gray-900 flex items-center gap-2">
              <i class="fas fa-exclamation-triangle text-yellow-600"></i>
              <?= __("Copia ora la nuova API key: non verrà più mostrata.") ?>
            </p>
            <p class="text-xs text-gray-600 mt-1"><?= __("Viene salvata solo un'impronta della chiave. Se la perdi, eliminala e creane una nuova.") ?></p>
            <div class="mt-3 p-3 bg-gray-900 rounded-lg">
              <code class="text-xs text-green-400 font-mono break-all"><?php echo HtmlHelper::e($newApiKey); ?></code>
              <button type="button"
                      data-pk-action="settings-copy" data-copy-text="<?php echo htmlspecialchars((string) $newApiKey, ENT_QUOTES, 'UTF-8'); ?>"
                      class="ml-2 text-xs text-gray-300 hover:text-white">
                <i class="fas fa-copy"></i> <?= __("Copia") ?>
              </button>
            </div>
          </div>
        <?php endif; ?>

        <?php if (empty($apiKeys)): ?>
          <div class="text-center py-12">
            <i class="fas fa-key text-4xl text-gray-300 mb-4"></i>
            <p class="text-gray-600 mb-4"><?= __("Nessuna API key configurata") ?></p>
            <button type="button"
                    data-pk-action="settings-show-api-key-modal"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-black transition-colors">
              <i class="fas fa-plus"></i>
              <?= __("Crea Prima API Key") ?>
            </button>
          </div>
        <?php else: ?>
          <div class="space-y-3">
            <?php foreach ($apiKeys as $key): ?>
              <div class="pk-setting-row hover:border-gray-300 transition-colors">
                <div class="flex-1 min-w-0">
                  <div class="flex items-center gap-3">
                    <h5 class="text-sm font-semibold text-gray-900"><?php echo HtmlHelper::e($key['name']); ?></h5>
                    <span class="inline-flex items-center px-2 py-1 rounded-lg text-xs font-medium <?php echo $key['is_active'] ? 'bg-gray-900 text-white' : 'bg-gray-200 text-gray-600'; ?>">
                      <?php echo $key['is_active'] ? __("Attiva") : __("Disattivata"); ?>
                    </span>
                  </div>
                  <?php if (!empty($key['description'])): ?>
                    <p class="text-xs text-gray-600 mt-1"><?php echo HtmlHelper::e($key['description']); ?></p>
                  <?php endif; ?>
                  <div class="mt-2 flex items-center gap-4 text-xs text-gray-500">
                    <span><i class="fas fa-clock mr-1"></i><?= __("Creata:") ?> <?= format_date($key['created_at'], true, '/') ?></span>
                    <?php if ($key['last_used_at']): ?>
                      <span><i class="fas fa-history mr-1"></i><?= __("Ultimo uso:") ?> <?= format_date($key['last_used_at'], true, '/') ?></span>
                    <?php else: ?>
                      <span class="text-yellow-600"><i class="fas fa-exclamation-triangle mr-1"></i><?= __("Mai utilizzata") ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="mt-2 text-xs text-gray-500">
                    <!-- Only the key's hash is stored: the full key was shown once, at creation. -->
                    <code class="font-mono text-gray-700"><?php echo HtmlHelper::e((string) ($key['key_prefix'] ?? '')); ?>…</code>
                  </div>
                </div>
                <div class="flex items-center gap-2 ml-4">
                  <form action="<?= htmlspecialchars(url('/admin/settings/api/keys/' . (int)$key['id'] . '/toggle'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="inline">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit"
                            class="p-2 rounded-lg <?php echo $key['is_active'] ? 'bg-gray-200 text-gray-700 hover:bg-gray-300' : 'bg-gray-900 text-white hover:bg-black'; ?> transition-colors"
                            title="<?php echo htmlspecialchars($key['is_active'] ? __('Disattiva') : __('Attiva API key'), ENT_QUOTES, 'UTF-8'); ?>">
                      <i class="fas <?php echo $key['is_active'] ? 'fa-pause' : 'fa-play'; ?>"></i>
                    </button>
                  </form>
                  <form action="<?= htmlspecialchars(url('/admin/settings/api/keys/' . (int)$key['id'] . '/delete'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="inline"
                        data-swal-confirm="<?= htmlspecialchars(__('Sei sicuro di voler eliminare questa API key? Questa azione è irreversibile.'), ENT_QUOTES, 'UTF-8') ?>"
                        data-swal-confirm-button="<?= htmlspecialchars(__('Elimina'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit"
                            class="p-2 rounded-lg bg-red-100 text-red-700 hover:bg-red-200 transition-colors"
                            title="<?= htmlspecialchars(__("Elimina"), ENT_QUOTES, 'UTF-8') ?>">
                      <i class="fas fa-trash"></i>
                    </button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
      <?php else: ?>
      <div class="p-4 bg-gray-50 rounded-xl border border-gray-200 text-sm text-gray-600 flex items-center gap-2">
        <i class="fas fa-lock text-gray-400"></i>
        <?= __("Solo gli amministratori possono visualizzare e gestire le API key.") ?>
      </div>
      <?php endif; ?>

      <!-- API Documentation -->
      <details class="pk-section-disclosure pk-inline-note">
        <summary class="cursor-pointer bg-gray-50 px-5 py-4 font-semibold text-gray-900 hover:bg-gray-100 transition-colors flex items-center gap-2">
          <i class="fas fa-book text-gray-500"></i>
          <?= __("Documentazione API") ?>
        </summary>
        <div class="p-5 space-y-4">
          <div>
            <h5 class="text-sm font-semibold text-gray-900 mb-2"><?= __("Endpoint") ?></h5>
            <div class="bg-gray-900 rounded-xl p-4">
              <code class="text-sm text-green-400 font-mono break-all"><?php echo HtmlHelper::e($apiEndpoint); ?></code>
              <button type="button"
                      data-pk-action="settings-copy" data-copy-text="<?php echo htmlspecialchars((string) $apiEndpoint, ENT_QUOTES, 'UTF-8'); ?>"
                      class="ml-2 text-xs text-gray-300 hover:text-white">
                <i class="fas fa-copy"></i> <?= __("Copia") ?>
              </button>
            </div>
          </div>

          <div>
            <h5 class="text-sm font-semibold text-gray-900 mb-2"><?= __("Autenticazione") ?></h5>
            <p class="text-xs text-gray-600 mb-3"><?= __("L'API key può essere fornita in due modi:") ?></p>
            <div class="space-y-2 text-xs">
              <div class="pk-inline-note">
                <strong class="text-gray-900"><?= __("Header HTTP (consigliato):") ?></strong>
                <pre class="mt-2 bg-gray-900 text-green-400 p-2 rounded overflow-x-auto"><code>X-API-Key: your-api-key-here</code></pre>
              </div>
              <div class="pk-inline-note">
                <strong class="text-gray-900"><?= __("Authorization header:") ?></strong>
                <pre class="mt-2 bg-gray-900 text-green-400 p-2 rounded overflow-x-auto"><code>Authorization: Bearer your-api-key-here</code></pre>
              </div>
            </div>
          </div>

          <div>
            <h5 class="text-sm font-semibold text-gray-900 mb-2"><?= __("Parametri di Ricerca") ?></h5>
            <p class="text-xs text-gray-600 mb-3"><?= __("Almeno uno dei seguenti parametri è richiesto:") ?></p>
            <div class="space-y-2">
              <div class="pk-inline-note">
                <code class="text-xs font-mono text-gray-900">ean</code>
                <span class="text-xs text-gray-600 ml-2">- <?= __("Cerca per codice EAN") ?></span>
              </div>
              <div class="pk-inline-note">
                <code class="text-xs font-mono text-gray-900">isbn13</code>
                <span class="text-xs text-gray-600 ml-2">- <?= __("Cerca per ISBN-13") ?></span>
              </div>
              <div class="pk-inline-note">
                <code class="text-xs font-mono text-gray-900">isbn10</code>
                <span class="text-xs text-gray-600 ml-2">- <?= __("Cerca per ISBN-10") ?></span>
              </div>
              <div class="pk-inline-note">
                <code class="text-xs font-mono text-gray-900">author</code>
                <span class="text-xs text-gray-600 ml-2">- <?= __("Cerca per nome autore (corrispondenza parziale)") ?></span>
              </div>
            </div>
          </div>

          <div>
            <h5 class="text-sm font-semibold text-gray-900 mb-2"><?= __("Esempio di Chiamata") ?></h5>
            <div class="bg-gray-900 rounded-xl p-4 overflow-x-auto">
              <pre class="text-xs text-green-400 font-mono"><code>curl -X GET "<?php echo HtmlHelper::e($apiEndpoint); ?>?isbn13=9788804668619" \
  -H "X-API-Key: your-api-key-here"</code></pre>
            </div>
          </div>

          <div>
            <h5 class="text-sm font-semibold text-gray-900 mb-2"><?= __("Risposta JSON") ?></h5>
            <p class="text-xs text-gray-600 mb-2"><?= __("La risposta include tutti i dati del libro:") ?></p>
            <ul class="text-xs text-gray-600 space-y-1 list-disc pl-5">
              <li><?= __("Dati bibliografici completi (titolo, sottotitolo, ISBN, EAN, ecc.)") ?></li>
              <li><?= __("Informazioni editore") ?></li>
              <li><?= __("Autori con biografie") ?></li>
              <li><?= __("Genere letterario") ?></li>
              <li><?= __("Stato prestito corrente") ?></li>
              <li><?= __("Recensioni utenti") ?></li>
              <li><?= __("Numero prenotazioni attive") ?></li>
              <li><?= __("Disponibilità copie") ?></li>
            </ul>
          </div>

          <div class="pk-inline-note">
            <div class="flex items-start gap-2">
              <i class="fas fa-info-circle text-gray-600 mt-0.5"></i>
              <div class="text-xs text-gray-700">
                <p class="font-semibold mb-1"><?= __("Note Importanti") ?></p>
                <ul class="list-disc pl-5 space-y-1">
                  <li><?= __("L'API è limitata a 50 risultati per richiesta") ?></li>
                  <li><?= __("Tutte le date sono in formato ISO 8601 (YYYY-MM-DD HH:MM:SS)") ?></li>
                  <li><?= __("I campi null indicano dati non disponibili") ?></li>
                  <li><?= __("Le API key disattivate restituiranno errore 401") ?></li>
                </ul>
              </div>
            </div>
          </div>
        </div>
      </details>
    </div>
  </div>
</section>

<!-- Create API Key Modal -->
<div id="create-api-key-modal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center p-4">
  <div class="bg-white rounded-2xl max-w-md w-full p-6">
    <div class="flex items-center justify-between mb-4">
      <h3 class="text-xl font-bold text-gray-900"><?= __("Crea Nuova API Key") ?></h3>
      <button type="button" data-pk-action="settings-hide-api-key-modal" class="text-gray-400 hover:text-gray-600">
        <i class="fas fa-times text-xl"></i>
      </button>
    </div>
    <form action="<?= htmlspecialchars(url('/admin/settings/api/keys/create'), ENT_QUOTES, 'UTF-8') ?>" method="post">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
      <div class="space-y-4">
        <div>
          <label for="api_key_name" class="block text-sm font-medium text-gray-700 mb-1"><?= __("Nome *") ?></label>
          <input type="text"
                 id="api_key_name"
                 name="name"
                 required aria-required="true"
                 class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                 placeholder="<?= htmlspecialchars(__('es. Integrazione Sito Web'), ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div>
          <label for="api_key_description" class="block text-sm font-medium text-gray-700 mb-1"><?= __("Descrizione") ?></label>
          <textarea id="api_key_description"
                    name="description"
                    rows="3"
                    class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
                    placeholder="<?= htmlspecialchars(__('Descrivi l\'utilizzo di questa API key...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
        </div>
        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-3">
          <div class="flex items-start gap-2">
            <i class="fas fa-exclamation-triangle text-yellow-600 mt-0.5"></i>
            <p class="text-xs text-yellow-800">
              <strong><?= __("Importante:") ?></strong> <?= __("Salva la API key in un luogo sicuro. Non sarà possibile visualizzarla nuovamente dopo la creazione.") ?>
            </p>
          </div>
        </div>
      </div>
      <div class="flex gap-3 mt-6">
        <button type="submit"
                class="flex-1 inline-flex items-center justify-center gap-2 px-4 py-3 rounded-xl bg-gray-900 text-white text-sm font-semibold hover:bg-black transition-colors">
          <i class="fas fa-plus"></i>
          <?= __("Crea API Key") ?>
        </button>
        <button type="button"
                data-pk-action="settings-hide-api-key-modal"
                class="px-4 py-3 rounded-xl bg-gray-200 text-gray-700 text-sm font-semibold hover:bg-gray-300 transition-colors">
          <?= __("Annulla") ?>
        </button>
      </div>
    </form>
  </div>
</div>

<script<?= csp_nonce_attr() ?>>
function showCreateApiKeyModal() {
  document.getElementById('create-api-key-modal').classList.remove('hidden');
}

function hideCreateApiKeyModal() {
  document.getElementById('create-api-key-modal').classList.add('hidden');
}

function copyToClipboard(text, button) {
  navigator.clipboard.writeText(text).then(() => {
    const originalHTML = button.innerHTML;
    button.innerHTML = '<i class="fas fa-check"></i> ' + escapeHtml(<?= json_encode(__("Copiato!"), JSON_HEX_TAG) ?>);
    setTimeout(() => {
      button.innerHTML = originalHTML;
    }, 2000);
  }).catch(err => {
    window.SwalApp.error(undefined, <?= json_encode(__("Errore nella copia:"), JSON_HEX_TAG) ?> + ' ' + err);
  });
}

// Close modal on escape key
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    hideCreateApiKeyModal();
  }
});

// Toggle API Section
function toggleApiSection() {
  const content = document.getElementById('api-section-content');
  const icon = document.getElementById('api-section-icon');

  if (content.style.display === 'none') {
    content.style.display = 'block';
    icon.classList.add('rotate-180');
  } else {
    content.style.display = 'none';
    icon.classList.remove('rotate-180');
  }
}

// Delegated actions (CSP script-src-attr 'none': no inline on* attributes).
PinakesActions.register('settings-show-api-key-modal', () => showCreateApiKeyModal());
PinakesActions.register('settings-hide-api-key-modal', () => hideCreateApiKeyModal());
PinakesActions.register('settings-toggle-api-section', () => toggleApiSection());
PinakesActions.register('settings-copy', (el) => copyToClipboard(el.dataset.copyText || '', el));
</script>
