<?php
declare(strict_types=1);

use App\Support\ConfigStore;

// Check if cookie banner is enabled
$cookieBannerEnabled = ConfigStore::get('privacy.cookie_banner_enabled', true);
$bannerSuppressed = ($cookieBannerEnabled === false || $cookieBannerEnabled === '0' || $cookieBannerEnabled === 0);

// Content that is only shown once a visitor consents — today the contacts
// map. Reported from a live library: with the banner switched off the
// consent manager was never loaded at all, so `window.CookieControl` did not
// exist. The map is hidden until a class the manager sets, the placeholder
// offers a button that calls the manager to open preferences, and the
// listener that would reveal the map returns early when the manager is
// missing. The result was a map that could never appear and a button that
// did nothing when clicked, with no way out from the visitor's side.
//
// So "no banner" is honoured as what it says — no banner on arrival — rather
// than as "no consent mechanism at all": the manager still loads, the
// floating cookie icon and the preferences panel still exist, and a visitor
// who wants the map has a way to ask for it.
$hasMapIframe = !empty(ConfigStore::get('contacts.google_maps_embed'));
// The same holds for the analytics and marketing scripts of Settings ›
// Advanced: custom-js.php injects them only once their category is accepted.
// Without the manager nobody can accept anything, so with the banner off they
// were configured, shown as active in the settings, and never ran.
$hasAnalyticsCode = !empty(ConfigStore::get('advanced.custom_js_analytics'));
$hasMarketingCode = !empty(ConfigStore::get('advanced.custom_js_marketing'));
$consentedContentPresent = $hasMapIframe || $hasAnalyticsCode || $hasMarketingCode;

if ($bannerSuppressed && !$consentedContentPresent) {
    return; // Nothing needs consent and no banner was asked for.
}

if (!defined('SILKTIDE_COOKIE_BANNER_CSS_LOADED')) {
    define('SILKTIDE_COOKIE_BANNER_CSS_LOADED', true);
    echo '<link rel="stylesheet" href="' . assetUrl('/css/silktide-consent-manager.css') . '">';
}

if (!defined('SILKTIDE_COOKIE_BANNER_JS_LOADED')) {
    define('SILKTIDE_COOKIE_BANNER_JS_LOADED', true);
    echo '<script' . csp_nonce_attr() . ' src="' . htmlspecialchars(assetUrl('/js/silktide-consent-manager.js'), ENT_QUOTES, 'UTF-8') . '"></script>';
}

$showAnalytics = (bool)ConfigStore::get('cookie_banner.show_analytics', true) || $hasAnalyticsCode || $hasMapIframe;
// A marketing script needs its category to exist, exactly as analytics does:
// with the switch off there was nothing to accept and the script never ran.
$showMarketing = (bool)ConfigStore::get('cookie_banner.show_marketing', true) || $hasMarketingCode;
// The texts an administrator never rewrote are the built-in Italian ones: those
// — and only those — are served in the visitor's language. A customised text
// is the library's own wording and is printed as written.
$cookieBannerBuiltIn = [
    'banner_description' => '<p>Utilizziamo i cookie per migliorare la tua esperienza. Continuando a visitare questo sito, accetti il nostro uso dei cookie.</p>',
    'accept_all_text' => 'Accetta tutti',
    'reject_non_essential_text' => 'Rifiuta non essenziali',
    'preferences_button_text' => 'Preferenze',
    'save_selected_text' => 'Accetta selezionati',
    'preferences_title' => 'Personalizza le tue preferenze sui cookie',
    'preferences_description' => '<p>Rispettiamo il tuo diritto alla privacy. Puoi scegliere di non consentire alcuni tipi di cookie. Le tue preferenze si applicheranno all\'intero sito web.</p>',
    'cookie_essential_name' => 'Cookie Essenziali',
    'cookie_essential_description' => 'Questi cookie sono necessari per il funzionamento del sito e non possono essere disabilitati.',
    'cookie_analytics_name' => 'Cookie Analitici',
    'cookie_analytics_description' => 'Questi cookie ci aiutano a capire come i visitatori interagiscono con il sito web.',
    'cookie_marketing_name' => 'Cookie di Marketing',
    'cookie_marketing_description' => 'Questi cookie vengono utilizzati per fornire annunci personalizzati.',
];
$cookieBannerTexts = [];
foreach ($cookieBannerBuiltIn as $cookieBannerKey => $cookieBannerDefault) {
    $cookieBannerValue = (string) ConfigStore::get('cookie_banner.' . $cookieBannerKey, $cookieBannerDefault);
    if ($cookieBannerValue === $cookieBannerDefault) {
        // The two HTML defaults are translated by their sentence, keeping the <p>.
        $cookieBannerValue = preg_match('#^<p>(.*)</p>$#s', $cookieBannerDefault, $cookieBannerMatch) === 1
            ? '<p>' . __($cookieBannerMatch[1]) . '</p>'
            : __($cookieBannerDefault);
    }
    $cookieBannerTexts[$cookieBannerKey] = $cookieBannerValue;
}

?>
<!-- Silktide Consent Manager -->
<script<?= csp_nonce_attr() ?>>
    (function() {
        function initCookieBannerConfig() {
            try {
                if (typeof silktideCookieBannerManager !== 'undefined' && typeof silktideCookieBannerManager.updateCookieBannerConfig === 'function') {
                    silktideCookieBannerManager.updateCookieBannerConfig({
            cookieTypes: [
                {
                    id: 'essential',
                    name: <?= json_encode($cookieBannerTexts['cookie_essential_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    description: <?= json_encode($cookieBannerTexts['cookie_essential_description'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    required: true,
                    defaultValue: true,
                },
                <?php if ($showAnalytics): ?>
                {
                    id: 'analytics',
                    name: <?= json_encode($cookieBannerTexts['cookie_analytics_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    description: <?= json_encode($cookieBannerTexts['cookie_analytics_description'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    defaultValue: false,
                    onAccept: function() {},
                    onReject: function() {},
                },
                <?php endif; ?>
                <?php if ($showMarketing): ?>
                {
                    id: 'marketing',
                    name: <?= json_encode($cookieBannerTexts['cookie_marketing_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    description: <?= json_encode($cookieBannerTexts['cookie_marketing_description'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    defaultValue: false,
                    onAccept: function() {},
                    onReject: function() {},
                },
                <?php endif; ?>
            ],
            text: {
                banner: {
                    description: <?= json_encode($cookieBannerTexts['banner_description'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    acceptAllButtonText: <?= json_encode($cookieBannerTexts['accept_all_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    acceptAllButtonAccessibleLabel: <?= json_encode($cookieBannerTexts['accept_all_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    rejectNonEssentialButtonText: <?= json_encode($cookieBannerTexts['reject_non_essential_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    rejectNonEssentialButtonAccessibleLabel: <?= json_encode($cookieBannerTexts['reject_non_essential_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    preferencesButtonText: <?= json_encode($cookieBannerTexts['preferences_button_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    preferencesButtonAccessibleLabel: <?= json_encode($cookieBannerTexts['preferences_button_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    saveSelectedButtonText: <?= json_encode($cookieBannerTexts['save_selected_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    saveSelectedButtonAccessibleLabel: <?= json_encode($cookieBannerTexts['save_selected_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                },
                preferences: {
                    title: <?= json_encode($cookieBannerTexts['preferences_title'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    description: <?php
                        // Append the admin-entered "Cookie technologies" link to the
                        // preferences description when set (silktide has no dedicated
                        // field for it), so the previously-inert setting now surfaces
                        // a real, clickable link in the preferences modal.
                        $prefDescription = (string) $cookieBannerTexts['preferences_description'];
                        // Revalidate at the output boundary too: an existing row
                        // may predate the save-time allow-list.
                        $cookieStatementLink = \App\Support\HtmlHelper::sanitizePublicHttpUrl(
                            (string) ConfigStore::get('privacy.cookie_statement_link', '')
                        );
                        if ($cookieStatementLink === '') {
                            $cookieStatementLink = route_path('cookies');
                        }
                        $cookieTechLink = \App\Support\HtmlHelper::sanitizePublicHttpUrl(
                            (string) ConfigStore::get('privacy.cookie_technologies_link', '')
                        );
                        $prefDescription .= '<p><a href="' . htmlspecialchars($cookieStatementLink, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">'
                            . htmlspecialchars(__('Cookie Policy'), ENT_QUOTES, 'UTF-8') . '</a></p>';
                        if ($cookieTechLink !== '') {
                            $prefDescription .= '<p><a href="' . htmlspecialchars($cookieTechLink, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">'
                                . htmlspecialchars(__('Tecnologie e cookie utilizzati'), ENT_QUOTES, 'UTF-8') . '</a></p>';
                        }
                        echo json_encode($prefDescription, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>,
                },
            },
            position: {
                banner: 'bottomRight',
                cookieIcon: 'bottomLeft',
            },
            // false skips the banner on arrival and shows the cookie icon
            // instead, which is the whole difference between "no banner" and
            // "no way to consent".
            showBanner: <?= $bannerSuppressed ? 'false' : 'true' ?>,
                    });
                    return true;
                }
                return false;
            } catch (e) {
                console.error('Cookie banner: initialization error', e);
                return false;
            }
        }

        // Try to initialize immediately
        if (!initCookieBannerConfig()) {
            // Max retry attempts to prevent infinite loop
            var maxRetries = 30; // 30 retries × 100ms = 3 seconds max
            var retryCount = 0;

            // Centralized retry function with consistent behavior
            function retry() {
                if (retryCount >= maxRetries) {
                    console.warn('Cookie banner: silktideCookieBannerManager not available after ' + maxRetries + ' retries');
                    return; // Stop retrying after max attempts
                }
                if (!initCookieBannerConfig()) {
                    retryCount++;
                    setTimeout(retry, 100);
                }
            }

            // Start retry loop after DOM is ready
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', retry);
            } else {
                // DOM already loaded, start retry with short initial delay
                setTimeout(retry, 50);
            }
        }
    })();
</script>
