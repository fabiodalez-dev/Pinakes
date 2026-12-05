<?php
/** @var string $title */
/** @var string $privacyText */

// Intestazione condivisa (catalog-hero.php): ne serve il foglio di stile.
$catalogPageStyles = true;

$additional_css = "
    .static-page {
        padding: 3rem 0 4rem;
        background: var(--white);
    }

    .static-content {
        font-size: 1.0625rem;
        line-height: 1.8;
        color: var(--text-color);
        max-width: 72ch;
        margin: 0 0 2.5rem;
    }

    .static-content > :last-child {
        margin-bottom: 0;
    }

    .contact-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 3rem;
    }

    /* Senza email, telefono né mappa resta solo il modulo: una colonna. */
    .contact-grid--single {
        grid-template-columns: minmax(0, 72ch);
    }

    .contact-map-spaced {
        margin-top: 2rem;
    }

    @media (max-width: 968px) {
        .contact-grid {
            grid-template-columns: 1fr;
            gap: 2rem;
        }
    }

    .contact-aside {
        background: none;
        border-radius: 0;
        padding: 2rem 0 0;
        border: none;
        border-top: 1px solid var(--border-color);
    }

    .contact-info-title {
        font-family: var(--serif);
        font-size: 1.5rem;
        font-weight: 460;
        color: var(--text-color);
        letter-spacing: -0.02em;
        margin-bottom: 1.5rem;
    }

    .contact-info-item {
        display: flex;
        align-items: flex-start;
        gap: 1rem;
        margin-bottom: 1.5rem;
    }

    .contact-info-icon {
        width: 48px;
        height: 48px;
        background: var(--text-color);
        color: var(--white);
        border-radius: 2px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 1.25rem;
    }

    .contact-info-content h4 {
        font-size: 0.75rem;
        font-weight: 600;
        color: var(--primary-text, var(--primary-color));
        text-transform: uppercase;
        letter-spacing: 0.14em;
        margin: 0 0 0.5rem 0;
    }

    .contact-info-content p {
        font-size: 1.125rem;
        font-weight: 500;
        color: var(--text-color);
        margin: 0;
    }

    .contact-info-content a {
        color: var(--text-color);
        text-decoration: none;
        transition: color 0.2s;
    }

    .contact-info-content a:hover {
        color: var(--primary-text, var(--primary-color));
    }

    .contact-map {
        border-radius: 2px;
        overflow: hidden;
        border: 1px solid var(--border-color);
        height: 400px;
        position: relative;
    }

    .contact-map iframe {
        width: 100%;
        height: 100%;
        border: 0;
    }

    .map-blocked-placeholder {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        height: 100%;
        background: var(--light-bg);
        padding: 2rem;
        text-align: center;
    }

    .map-blocked-icon {
        width: 64px;
        height: 64px;
        background: var(--text-color);
        color: var(--white);
        border-radius: 2px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 2rem;
        margin-bottom: 1.5rem;
    }

    .map-blocked-title {
        font-family: var(--serif);
        font-size: 1.25rem;
        font-weight: 460;
        color: var(--text-color);
        margin-bottom: 0.75rem;
    }

    .map-blocked-description {
        font-size: 0.9375rem;
        color: var(--text-light);
        margin-bottom: 1.5rem;
        max-width: 400px;
    }

    .map-blocked-button {
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        padding: 0.75rem 1.5rem;
        background: var(--text-color);
        color: var(--white);
        border: none;
        border-radius: 2px;
        font-size: 0.9375rem;
        font-weight: 600;
        cursor: pointer;
        min-height: 44px;
        transition: background-color 0.2s;
    }

    /* The button is hidden until a consent manager exists to answer it, and
       `hidden` alone does not do that here: the rule above sets a display, and
       a class beats the [hidden] rule on specificity, so the attribute is set
       and the button stays on screen. Measured before this line existed:
       hidden=true, computed display flex, 265x50 px. */
    .map-blocked-button[hidden] {
        display: none;
    }

    .map-blocked-button:hover {
        background: var(--primary-color);
    }

    .external-content-wrapper[data-consent-required='analytics'] .map-embed-slot,
    .external-content-wrapper[data-consent-required='analytics'] iframe {
        display: none;
    }

    /* The slot fills the map box, so the frame's height: 100% has something to resolve against. */
    .external-content-wrapper[data-consent-required='analytics'].consent-granted .map-embed-slot {
        display: block;
        width: 100%;
        height: 100%;
    }

    .external-content-wrapper[data-consent-required='analytics'].consent-granted iframe {
        display: block;
    }

    .external-content-wrapper[data-consent-required='analytics'].consent-granted .map-blocked-placeholder {
        display: none;
    }

    .contact-form-box {
        background: none;
        border-radius: 0;
        padding: 2rem 0 0;
        border: none;
        border-top: 1px solid var(--border-color);
    }

    .form-row {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 1.25rem;
        margin-bottom: 1.25rem;
    }

    @media (max-width: 640px) {
        .form-row {
            grid-template-columns: 1fr;
        }
    }

    .form-group {
        margin-bottom: 1.25rem;
    }

    .form-label {
        display: block;
        font-size: 0.875rem;
        font-weight: 600;
        color: var(--text-color);
        margin-bottom: 0.5rem;
    }

    .form-label .required {
        color: var(--danger-color);
        margin-left: 0.25rem;
    }

    .form-input,
    .form-textarea {
        width: 100%;
        padding: 0.875rem 1rem;
        min-height: 44px;
        border: 1px solid var(--border-color);
        border-radius: 2px;
        font-size: 1rem;
        color: var(--text-color);
        transition: border-color 0.2s;
        font-family: inherit;
    }

    .form-input:focus,
    .form-textarea:focus {
        border-color: var(--primary-color);
    }

    .form-textarea {
        min-height: 150px;
        resize: vertical;
    }

    .checkbox-field {
        display: flex;
        align-items: flex-start;
        gap: 0.75rem;
        margin: 1.5rem 0;
    }

    .checkbox-field input[type=\"checkbox\"] {
        width: 24px;
        height: 24px;
        margin-top: 0;
        cursor: pointer;
        flex-shrink: 0;
    }

    .checkbox-field label {
        font-size: 0.9375rem;
        color: var(--text-color);
        line-height: 1.6;
        cursor: pointer;
        flex: 1;
    }

    .btn-submit {
        width: 100%;
        padding: 1rem 2rem;
        min-height: 44px;
        background: var(--button-color, #d70262);
        color: var(--button-text-color, white);
        border: none;
        border-radius: 2px;
        font-size: 1.0625rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 0.2s;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.75rem;
    }

    .btn-submit:hover {
        background: var(--primary-dark, #b6014f);
    }

    .btn-submit:disabled {
        opacity: 0.6;
        cursor: not-allowed;
    }

    .alert {
        padding: 1rem 1.25rem;
        border-radius: 2px;
        margin-bottom: 2rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .alert-success {
        background: color-mix(in srgb, var(--success-color) 10%, var(--white));
        border: 1px solid color-mix(in srgb, var(--success-color) 40%, var(--white));
        color: var(--success-color);
    }

    .alert-error {
        background: color-mix(in srgb, var(--danger-color) 10%, var(--white));
        border: 1px solid color-mix(in srgb, var(--danger-color) 40%, var(--white));
        color: var(--danger-color);
    }

    .alert i {
        font-size: 1.25rem;
    }
";

ob_start();
?>

<?php
$heroTitle = (string) $title;
$breadcrumbItems = [['label' => __('Home'), 'href' => url('/')], ['label' => $heroTitle]];
include __DIR__ . '/partials/catalog-hero.php';
?>

<section class="static-page">
    <div class="container">
        <?php if (!empty($content)): ?>
            <div class="static-content">
                <?= $content ?>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <span><?= __("Messaggio inviato con successo! Ti risponderemo al più presto.") ?></span>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['error']) && is_scalar($_GET['error'])): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-triangle"></i>
                <span>
                    <?php
                    $errorMsg = match((string) $_GET['error']) {
                        'csrf' => __('Errore di sicurezza. Riprova.'),
                        'recaptcha' => __('Verifica reCAPTCHA fallita. Riprova.'),
                        'required' => __('Compila tutti i campi obbligatori.'),
                        'length' => __('Uno o più campi superano la lunghezza massima consentita.'),
                        'rate_limit' => __('Troppi tentativi. Attendi qualche minuto prima di riprovare'),
                        'email' => __('Inserisci un\'email valida.'),
                        'privacy' => __('Devi accettare l\'informativa sulla privacy.'),
                        'db' => __('Errore di salvataggio. Riprova più tardi.'),
                        default => __('Si è verificato un errore. Riprova.')
                    };
                    echo htmlspecialchars($errorMsg);
                    ?>
                </span>
            </div>
        <?php endif; ?>

        <?php
        // The stored embed is never printed as it is: an <iframe src> in the
        // markup can be fetched before the visitor consents. Only its URL is
        // kept, in a slot the script below turns into a frame after consent.
        $deferredMapHtml = !empty($googleMapsEmbed)
            ? \App\Support\MapEmbed::buildDeferredPlaceholder((string) $googleMapsEmbed)
            : '';
        $contactHasAside = !empty($contactEmail) || !empty($contactPhone) || $deferredMapHtml !== '';
        ?>
        <div class="contact-grid<?= $contactHasAside ? '' : ' contact-grid--single' ?>">
            <!-- Informazioni e Mappa -->
            <?php if ($contactHasAside): ?>
            <div>
                <?php if (!empty($contactEmail) || !empty($contactPhone)): ?>
                <div class="contact-aside">
                    <h2 class="contact-info-title"><?= __("Informazioni di contatto") ?></h2>

                    <?php if (!empty($contactEmail)): ?>
                    <div class="contact-info-item">
                        <div class="contact-info-icon">
                            <i class="fas fa-envelope"></i>
                        </div>
                        <div class="contact-info-content">
                            <h4><?= __("Email") ?></h4>
                            <p><a href="mailto:<?= htmlspecialchars($contactEmail) ?>"><?= htmlspecialchars($contactEmail) ?></a></p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($contactPhone)): ?>
                    <div class="contact-info-item">
                        <div class="contact-info-icon">
                            <i class="fas fa-phone"></i>
                        </div>
                        <div class="contact-info-content">
                            <h4><?= __("Telefono") ?></h4>
                            <p><a href="tel:<?= htmlspecialchars($contactPhone) ?>"><?= htmlspecialchars($contactPhone) ?></a></p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($deferredMapHtml !== ''): ?>
                <div class="contact-map external-content-wrapper<?= (!empty($contactEmail) || !empty($contactPhone)) ? ' contact-map-spaced' : '' ?>" data-consent-required="analytics">
                    <!-- Map Blocked Placeholder -->
                    <div class="map-blocked-placeholder">
                        <div class="map-blocked-icon">
                            <i class="fas fa-map-marked-alt"></i>
                        </div>
                        <p class="map-blocked-title" role="status"><?= __("Mappa non disponibile") ?></p>
                        <p class="map-blocked-description">
                            <?= __("Per visualizzare la mappa, accetta i cookie di Analytics nelle preferenze cookie.") ?>
                        </p>
                        <button type="button" class="map-blocked-button" data-needs-consent-manager hidden data-pk-action="contact-cookie-preferences">
                            <i class="fas fa-cookie-bite"></i>
                            <?= __("Gestisci preferenze cookie") ?>
                        </button>
                    </div>

                    <!-- Map slot: the iframe is created by script only after consent -->
                    <?= $deferredMapHtml ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Form -->
            <div class="contact-form-box">
                <h2 class="contact-info-title"><?= __("Inviaci un messaggio") ?></h2>

                <form method="post" action="<?= htmlspecialchars(route_path('contact_submit'), ENT_QUOTES, 'UTF-8') ?>" id="contact-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="recaptcha_token" id="recaptcha_token">

                    <div class="form-row">
                        <div class="form-group">
                            <label for="nome" class="form-label"><?= __("Nome") ?><span class="required">*</span></label>
                            <input type="text" id="nome" name="nome" maxlength="100" class="form-input" required aria-required="true" aria-describedby="nome-error">
                            <span id="nome-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
                        </div>
                        <div class="form-group">
                            <label for="cognome" class="form-label"><?= __("Cognome") ?><span class="required">*</span></label>
                            <input type="text" id="cognome" name="cognome" maxlength="100" class="form-input" required aria-required="true" aria-describedby="cognome-error">
                            <span id="cognome-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="email" class="form-label"><?= __("Email") ?><span class="required">*</span></label>
                        <input type="email" id="email" name="email" maxlength="255" class="form-input" required aria-required="true" aria-describedby="email-error">
                        <span id="email-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
                    </div>

                    <div class="form-group">
                        <label for="telefono" class="form-label"><?= __("Telefono") ?></label>
                        <input type="tel" id="telefono" name="telefono" maxlength="50" class="form-input">
                    </div>

                    <div class="form-group">
                        <label for="indirizzo" class="form-label"><?= __("Indirizzo") ?></label>
                        <input type="text" id="indirizzo" name="indirizzo" maxlength="500" class="form-input">
                    </div>

                    <div class="form-group">
                        <label for="messaggio" class="form-label"><?= __("Messaggio") ?><span class="required">*</span></label>
                        <textarea id="messaggio" name="messaggio" maxlength="10000" class="form-textarea" required aria-required="true" aria-describedby="messaggio-error"></textarea>
                        <span id="messaggio-error" class="text-sm text-red-600 mt-1 hidden" role="alert" aria-live="polite"></span>
                    </div>

                    <div class="checkbox-field">
                        <input type="checkbox" name="privacy" id="privacy" required aria-required="true" aria-describedby="privacy-error">
                        <label for="privacy"><?= htmlspecialchars($privacyText) ?><span class="required">*</span></label>
                        <span id="privacy-error" class="text-sm text-red-600 mt-1 hidden block" role="alert" aria-live="polite"></span>
                    </div>

                    <button type="submit" class="btn-submit">
                        <i class="fas fa-paper-plane"></i>
                        <span><?= __("Invia messaggio") ?></span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</section>

<?php if (!empty($recaptchaSiteKey)): ?>
<template id="contact-recaptcha-error">
    <div class="alert alert-error" id="contact-recaptcha-alert" role="alert">
        <i class="fas fa-exclamation-triangle"></i>
        <span><?= htmlspecialchars(__('Verifica reCAPTCHA fallita. Riprova.'), ENT_QUOTES, 'UTF-8') ?></span>
    </div>
</template>
<script<?= csp_nonce_attr() ?> src="https://www.google.com/recaptcha/api.js?render=<?= rawurlencode($recaptchaSiteKey) ?>"></script>
<script<?= csp_nonce_attr() ?>>
document.getElementById('contact-form').addEventListener('submit', function(e) {
    e.preventDefault();
    const form = this;
    const submitBtn = form.querySelector('.btn-submit');
    const originalBtnHtml = submitBtn.innerHTML;

    // reCAPTCHA is a third-party script: a blocker, a network fault or a
    // refused key must not leave the visitor with a button disabled for good.
    // The button comes back and the page says why, in its own error box.
    function recaptchaFailed() {
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalBtnHtml;
        const template = document.getElementById('contact-recaptcha-error');
        if (template && !document.getElementById('contact-recaptcha-alert')) {
            form.parentNode.insertBefore(template.content.cloneNode(true), form);
        }
    }

    if (typeof grecaptcha === 'undefined' || typeof grecaptcha.ready !== 'function') {
        recaptchaFailed();
        return;
    }

    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>' + <?= json_encode(htmlspecialchars(__("Invio in corso..."), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG) ?> + '</span>';

    try {
        grecaptcha.ready(function() {
            try {
                Promise.resolve(
                    grecaptcha.execute(<?= json_encode($recaptchaSiteKey, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP) ?>, {action: 'contact_form'})
                ).then(function(token) {
                    document.getElementById('recaptcha_token').value = token;
                    form.submit();
                }).catch(recaptchaFailed);
            } catch (err) {
                recaptchaFailed();
            }
        });
    } catch (err) {
        recaptchaFailed();
    }
});
</script>
<?php endif; ?>

<!-- External Content Consent Manager -->
<script<?= csp_nonce_attr() ?>>
(function() {
    'use strict';

    window.PinakesActions.register('contact-cookie-preferences', function () {
        if (window.CookieControl) window.CookieControl.open();
    });

    // A control that silently does nothing is worse than no control. The
    // button that opens cookie preferences starts hidden and is only shown
    // once the manager that answers it is actually on the page.
    function revealConsentControls() {
        const ready = !!(window.CookieControl && window.CookieControl.open);
        document.querySelectorAll('[data-needs-consent-manager]').forEach(function (el) {
            el.hidden = !ready;
        });
    }

    // The map frame exists only while consent does: created from the slot's
    // data-map-src when the category is accepted, removed when it is withdrawn.
    function mountMaps(wrapper) {
        wrapper.querySelectorAll('.map-embed-slot').forEach(function (slot) {
            if (slot.querySelector('iframe')) {
                return;
            }
            const src = slot.getAttribute('data-map-src') || '';
            // Scheme compared case-insensitively, like MapEmbed::isSafeHttpsUrl()
            // on the server (HTTPS://... is stored as typed); the URL itself
            // is used as it is.
            if (src.slice(0, 8).toLowerCase() !== 'https://') {
                return;
            }
            const iframe = document.createElement('iframe');
            iframe.setAttribute('src', src);
            iframe.setAttribute('width', '100%');
            iframe.setAttribute('height', '450');
            iframe.setAttribute('allowfullscreen', '');
            iframe.setAttribute('loading', 'lazy');
            iframe.setAttribute('referrerpolicy', 'no-referrer-when-downgrade');
            iframe.setAttribute('data-map-provider', slot.getAttribute('data-map-provider') || '');
            slot.appendChild(iframe);
        });
    }

    function unmountMaps(wrapper) {
        wrapper.querySelectorAll('.map-embed-slot').forEach(function (slot) {
            slot.querySelectorAll('iframe').forEach(function (iframe) {
                iframe.remove();
            });
        });
    }

    function checkAndUpdateExternalContent() {
        revealConsentControls();

        // Check if Silktide Cookie Control is loaded
        if (!window.CookieControl || !window.CookieControl.getCategoryConsent) {
            // Cookie Control not ready yet, will retry
            return;
        }

        // Get all external content wrappers
        const externalWrappers = document.querySelectorAll('.external-content-wrapper[data-consent-required]');

        externalWrappers.forEach(function(wrapper) {
            const requiredCategory = wrapper.getAttribute('data-consent-required');

            // Check if user has consented to the required category
            const hasConsent = window.CookieControl.getCategoryConsent(requiredCategory);

            if (hasConsent) {
                // User has consented - create and show the content
                wrapper.classList.add('consent-granted');
                mountMaps(wrapper);
            } else {
                // User has not consented - hide the content and drop the frame
                wrapper.classList.remove('consent-granted');
                unmountMaps(wrapper);
            }
        });
    }

    // Check consent on page load
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() {
            setTimeout(checkAndUpdateExternalContent, 100);
        });
    } else {
        setTimeout(checkAndUpdateExternalContent, 100);
    }

    // Listen for consent changes from Silktide
    window.addEventListener('silktideConsentChanged', function(event) {
        // User has changed their consent preferences
        setTimeout(checkAndUpdateExternalContent, 100);
    });

    // Also check every second for the first 5 seconds (in case Cookie Control loads slowly)
    let attempts = 0;
    const checkInterval = setInterval(function() {
        attempts++;
        checkAndUpdateExternalContent();

        if (attempts >= 5 || (window.CookieControl && window.CookieControl.getCategoryConsent)) {
            clearInterval(checkInterval);
        }
    }, 1000);
})();
</script>

<?php
$content = ob_get_clean();
include 'layout.php';
?>
