<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\SettingsRepository;
use App\Support\ConfigStore;
use App\Support\ContentSanitizer;
use App\Support\HtmlHelper;
use App\Support\SettingsMailTemplates;
use App\Support\SecureLogger;
use App\Support\SettingsEncryption;
use App\Support\SharingProviders;
use App\Support\SitemapGenerator;
use App\Support\LiteSpeedCache;
use App\Support\QueryCache;
use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class SettingsController
{
    /**
     * Render the settings page with every tab's current values, including the
     * catalogue header of each active language and its shipped default.
     */
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        $repository = new SettingsRepository($db);
        $repository->ensureTables();
        $queryParams = $request->getQueryParams();
        $templateLocales = \App\Support\I18n::getAvailableLocales();
        $templateLocale = $this->resolveTemplateEditorLocale($queryParams['template_locale'] ?? null);
        // Seed the locale currently edited. Other recipient locales continue to
        // use their shipped translation until an administrator opens/customizes
        // them, at which point they get an independent stored row.
        $repository->ensureEmailTemplates($this->templateDefaults($templateLocale), $templateLocale);
        // #299: repair any stored template whose links were double-prefixed with
        // the admin base by the old WYSIWYG behaviour. Idempotent, cheap (LIKE
        // filter), runs before the templates are read for display below.
        $repository->healCorruptedTemplateUrls();

        // The stale Content-Security-Policy in public/.htaccess is also
        // repaired by the updater, but an in-app upgrade runs runMigrations()
        // on the Updater instance already compiled in memory — the OLD one,
        // which has no such call; the file on disk is replaced underneath it.
        // The codebase has been bitten by that before (see the note on
        // updateBundledPlugins) and it bites hardest here, because the installs
        // carrying the stale header are precisely those upgrading from before
        // it was removed. So it runs here too, under the new code, on a page
        // an operator reaches while looking at exactly these settings.
        // Idempotent and cheap: a read that returns immediately once the
        // directive is gone.
        //
        // A failure is said out loud rather than swallowed. It means the file
        // still carries the old policy — so embeds stay blocked and the site
        // still runs on `script-src 'unsafe-inline'` — and the operator would
        // otherwise be left looking at a map that does not work with nothing
        // anywhere to explain it. The message names the one line to remove.
        if (!\App\Support\StaleCspHeader::heal()) {
            SecureLogger::error('[Settings] stale CSP header could not be removed from public/.htaccess');
            $_SESSION['error_message'] = __('Il file public/.htaccess contiene ancora una vecchia direttiva Content-Security-Policy che non è stato possibile rimuovere, e finché resta prevale su quella dell\'applicazione: mappe e altri contenuti incorporati restano bloccati. Rimuovere a mano la riga che inizia con "Header always set Content-Security-Policy".');
        }

        $appSettings = $this->resolveAppSettings($repository);
        $emailSettings = $this->resolveEmailSettings($repository);
        $templates = $this->resolveEmailTemplates($repository, $templateLocale);
        $contactSettings = $this->resolveContactSettings($repository);
        $privacySettings = $this->resolvePrivacySettings($repository);
        $labelSettings = $this->resolveLabelSettings($repository);
        $cardSettings = \App\Support\PatronCardSettings::resolve($repository);
        $eventSettings = $this->resolveEventSettings($repository);
        // Catalogue header (Settings → CMS): edit the configured site language.
        // Historical translations stay stored for later language changes.
        $catalogHeaderLocales = \App\Support\I18n::getContentLocales($queryParams['content_locale'] ?? null);
        $catalogHeaderTexts = \App\Support\CatalogHeader::stored($repository);
        $catalogHeaderDefaults = \App\Support\CatalogHeader::defaultsFor(array_map('strval', array_keys($catalogHeaderLocales)));
        // The events page header, edited the same way (Settings → CMS → Eventi).
        $eventsHeaderTexts = \App\Support\CatalogHeader::stored($repository, 'events');
        $eventsHeaderDefaults = \App\Support\CatalogHeader::defaultsFor(array_map('strval', array_keys($catalogHeaderLocales)), 'events');
        $advancedSettings = $this->resolveAdvancedSettings($repository);
        // HTTPS seen only through untrusted forwarded headers: HSTS would
        // silently never be sent, so the advanced tab says why.
        $canonicalUrl = getenv('APP_CANONICAL_URL') ?: ($_ENV['APP_CANONICAL_URL'] ?? '');
        $hstsProxyNotice = \App\Support\Hsts::untrustedForwardedHttps(
            $_SERVER,
            \App\Support\HtmlHelper::isRemoteAddrTrustedProxy(),
            is_string($canonicalUrl) ? $canonicalUrl : ''
        );
        $loansSettings = $this->resolveLoansSettings($repository);
        // Patron types and rules matrix (Settings → Circulation): reserved to
        // administrators like every CirculationSettingsController action, so
        // staff gets no data and the view renders no panel (the section is
        // absent from the settings catalogue for them too).
        $circulationData = \App\Support\Permissions::mayConfigure()
            ? CirculationSettingsController::viewData($db)
            : null;
        // Optional modules (Settings → Modules): the saved switches.
        $moduleSettings = \App\Support\Features::snapshot();
        $legacyPenaltyImpact = ['count' => 0, 'cents' => 0];
        // Only while loss mirroring is off: the notice describes switching it on.
        if (\App\Support\Permissions::mayConfigure() && !\App\Support\Features::stored('loss_penalties') && \App\Services\PatronLedger::schemaReady($db)) {
            $row = $db->query("SELECT COUNT(*) AS n, COALESCE(SUM(p.sanzione),0) AS amount FROM prestiti p WHERE p.sanzione > 0 AND NOT EXISTS (SELECT 1 FROM movimenti_lettore m WHERE m.chiave_idempotenza = CONCAT('penalty:',p.id))")->fetch_assoc();
            $legacyPenaltyImpact = ['count' => (int) ($row['n'] ?? 0), 'cents' => \App\Services\FineParameters::decimalToCents($row['amount'] ?? 0)];
        }
        $attendanceRetentionDays = \App\Models\AttendanceRepository::retentionDays($repository);
        $contactMessages = $this->loadContactMessages($db);
        $cookieBannerTexts = $this->resolveCookieBannerTexts($repository);
        // Custom registration fields (issue #255) — edited from the email tab's
        // "Registrazione utenti" block; include inactive ones so the admin can
        // re-enable them.
        $registrationCustomFields = \App\Support\RegistrationFields::definitions($db, false);

        $activeTab = $queryParams['tab'] ?? 'general';

        // Security scan F11 (CWE-522): the settings page is reachable by 'staff'
        // (AdminAuthMiddleware admits them), but the advanced/contacts tabs echo
        // admin secrets (API keys, reCAPTCHA secret) verbatim. Only real admins
        // may see those values; the partials gate secret output on $isAdmin.
        $isAdmin = (($_SESSION['user']['tipo_utente'] ?? '') === 'admin');

        // A just-created API key is shown exactly once: only its hash is
        // stored, so this session copy is the last place the full key exists.
        $newApiKey = null;
        if (isset($_SESSION['new_api_key'])) {
            if ($isAdmin && is_string($_SESSION['new_api_key']) && $_SESSION['new_api_key'] !== '') {
                $newApiKey = $_SESSION['new_api_key'];
            }
            unset($_SESSION['new_api_key']);
        }

        ob_start();
        $data = compact(
            'appSettings',
            'emailSettings',
            'templates',
            'templateLocale',
            'templateLocales',
            'contactSettings',
            'privacySettings',
            'labelSettings',
            'cardSettings',
            'eventSettings',
            'catalogHeaderLocales',
            'catalogHeaderTexts',
            'catalogHeaderDefaults',
            'eventsHeaderTexts',
            'eventsHeaderDefaults',
            'advancedSettings',
            'hstsProxyNotice',
            'loansSettings',
            'circulationData',
            'moduleSettings',
            'attendanceRetentionDays',
            'legacyPenaltyImpact',
            'contactMessages',
            'activeTab',
            'db',
            'cookieBannerTexts',
            'isAdmin',
            'newApiKey'
        );
        require __DIR__ . '/../Views/settings/index.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        if ($newApiKey !== null) {
            // The page carries a secret that is never shown again: keep it out
            // of the browser and proxy caches (back button, shared machines).
            return $response->withHeader('Cache-Control', 'no-store, private');
        }
        return $response;
    }

    public function updateGeneral(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $appName = trim(strip_tags((string) ($data['app_name'] ?? '')));
        if ($appName === '') {
            $appName = __('Biblioteca');
        }
        $repository->set('app', 'name', $appName);
        ConfigStore::set('app.name', $appName);

        $logoPath = $repository->get('app', 'logo_path', ConfigStore::get('app.logo', ''));
        $removeLogo = (string) ($data['remove_logo'] ?? '') === '1';
        if ($removeLogo) {
            if ($logoPath !== '') {
                $absoluteLogoPath = self::removableLogoFile(dirname(__DIR__, 2) . '/public', $logoPath);
                if ($absoluteLogoPath !== null) {
                    @unlink($absoluteLogoPath);
                }
            }
            $repository->delete('app', 'logo_path');
            ConfigStore::set('app.logo', '');
            $logoPath = '';
        }

        if (isset($_FILES['app_logo']) && is_array($_FILES['app_logo']) && ($_FILES['app_logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $uploadResult = $this->handleLogoUpload($_FILES['app_logo']);
            if ($uploadResult['success']) {
                $logoPath = $uploadResult['path'];
                $repository->set('app', 'logo_path', $logoPath);
                ConfigStore::set('app.logo', $logoPath);
            } else {
                $_SESSION['error_message'] = $uploadResult['message'];
                return $this->redirect($response, '/admin/settings?tab=general');
            }
        } elseif (isset($_FILES['app_logo']) && is_array($_FILES['app_logo']) && ($_FILES['app_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $_SESSION['error_message'] = __('Caricamento del logo non riuscito. Verifica le dimensioni e il formato del file.');
            return $this->redirect($response, '/admin/settings?tab=general');
        } elseif (!$removeLogo && $logoPath !== '') {
            // Ensure ConfigStore reflects DB stored logo when no upload occurs AND logo was not removed
            ConfigStore::set('app.logo', $logoPath);
        }

        // Save footer description (allow empty to clear it)
        $footerDescription = trim(strip_tags((string) ($data['footer_description'] ?? '')));
        $repository->set('app', 'footer_description', $footerDescription);
        ConfigStore::set('app.footer_description', $footerDescription);

        // Save social media links
        $socialLinks = [
            'social_facebook' => trim((string) ($data['social_facebook'] ?? '')),
            'social_twitter' => trim((string) ($data['social_twitter'] ?? '')),
            'social_instagram' => trim((string) ($data['social_instagram'] ?? '')),
            'social_linkedin' => trim((string) ($data['social_linkedin'] ?? '')),
            'social_bluesky' => trim((string) ($data['social_bluesky'] ?? '')),
            'social_telegram' => trim((string) ($data['social_telegram'] ?? '')),
        ];

        foreach ($socialLinks as $key => $value) {
            $repository->set('app', $key, $value);
            ConfigStore::set("app.{$key}", $value);
        }

        // Identity/footer values appear on every public page.
        LiteSpeedCache::queuePurge([LiteSpeedCache::TAG_ALL]);

        $_SESSION['success_message'] = __('Impostazioni generali aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=general');
    }

    /**
     * Send a test email with the current mail settings and return a JSON result
     * with the real outcome — the specific SMTP error on failure — so the admin
     * can diagnose an email configuration without guessing (Nikola #238).
     */
    public function sendTestEmail(Request $request, Response $response, mysqli $db): Response
    {
        // Uses the stored SMTP credentials and returns the provider's concrete
        // failure reason. Keep both the outbound side effect and diagnostic
        // details admin-only (AdminAuthMiddleware also admits staff).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $response->getBody()->write((string) json_encode([
                'success' => false,
                'message' => __('Operazione riservata agli amministratori'),
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $data = (array) $request->getParsedBody();

        // Recipient: an explicit address from the form, else the logged-in admin's.
        $to = trim((string) ($data['test_email'] ?? ''));
        if ($to === '') {
            $adminId = (int) ($_SESSION['user']['id'] ?? 0);
            if ($adminId > 0) {
                $stmt = $db->prepare('SELECT email FROM utenti WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $adminId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $to = (string) ($row['email'] ?? '');
            }
        }

        if ($to === '') {
            $response->getBody()->write((string) json_encode([
                'success' => false,
                'message' => __('Nessun destinatario: inserisci un indirizzo email o assicurati che il tuo account admin ne abbia uno.'),
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $result = \App\Support\Mailer::sendTest($to);
        $response->getBody()->write((string) json_encode([
            'success' => $result['ok'],
            'message' => $result['ok']
                ? sprintf(__('Email di prova inviata a %s. Controlla la casella (anche lo spam).'), $to)
                : sprintf(__('Invio fallito: %s'), $result['error']),
        ]));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($result['ok'] ? 200 : 502);
    }

    public function updateEmailSettings(Request $request, Response $response, mysqli $db): Response
    {
        // AdminAuthMiddleware also admits staff; the mail configuration
        // (SMTP host/credentials) is admin-only, so re-check the role inline.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=email');
        }

        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $driver = (string) ($data['mail_driver'] ?? 'mail');
        $allowedDrivers = ['mail', 'smtp', 'phpmailer'];
        if (!in_array($driver, $allowedDrivers, true)) {
            $driver = 'mail';
        }

        $fromEmail = trim((string) ($data['from_email'] ?? ''));
        $fromName = trim((string) ($data['from_name'] ?? ''));
        $smtpHost = trim((string) ($data['smtp_host'] ?? ''));
        $smtpPort = (string) max(1, min(65535, (int) ($data['smtp_port'] ?? 587)));
        $smtpUser = trim((string) ($data['smtp_username'] ?? ''));
        $smtpPass = (string) ($data['smtp_password'] ?? '');
        $encryption = (string) ($data['smtp_encryption'] ?? 'tls');
        $allowedEncryption = ['tls', 'ssl', 'none'];
        if (!in_array($encryption, $allowedEncryption, true)) {
            $encryption = 'tls';
        }

        // Resolve SMTP password first: encrypt if non-empty, clear if empty
        try {
            $encryptedSmtpPass = $smtpPass !== ''
                ? SettingsEncryption::encrypt($smtpPass, 'email', 'smtp_password')
                : '';
        } catch (\Throwable $e) {
            SecureLogger::error('SettingsController::updateEmailSettings encryption failed: ' . $e->getMessage());
            $_SESSION['error_message'] = __('Impossibile salvare la password SMTP.');
            return $this->redirect($response, '/admin/settings?tab=email');
        }

        $repository->set('email', 'driver_mode', $driver);
        $repository->set('email', 'type', $driver === 'phpmailer' ? 'mail' : $driver);
        $repository->set('email', 'from_email', $fromEmail);
        $repository->set('email', 'from_name', $fromName);
        $repository->set('email', 'smtp_host', $smtpHost);
        $repository->set('email', 'smtp_port', $smtpPort);
        $repository->set('email', 'smtp_username', $smtpUser);
        if ($smtpPass !== '') {
            $repository->set('email', 'smtp_password', $encryptedSmtpPass);
        }
        $repository->set('email', 'smtp_security', $encryption);

        // Registration settings moved to their own tab/form (issue #255):
        // see updateRegistrationSettings().

        ConfigStore::set('mail.driver', $driver);
        ConfigStore::set('mail.from_email', $fromEmail);
        ConfigStore::set('mail.from_name', $fromName);
        ConfigStore::set('mail.smtp.host', $smtpHost);
        ConfigStore::set('mail.smtp.port', (int) $smtpPort);
        ConfigStore::set('mail.smtp.username', $smtpUser);
        if ($smtpPass !== '') {
            ConfigStore::set('mail.smtp.password', $encryptedSmtpPass);
        }
        ConfigStore::set('mail.smtp.encryption', $encryption);

        $_SESSION['success_message'] = __('Impostazioni email aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=email');
    }

    /**
     * Save the Registration tab (issue #255): admin-approval flag, the
     * built-in field requirement toggles and the custom field definitions.
     */
    public function updateRegistrationSettings(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        // Persist the custom-field definitions FIRST (own transaction). On
        // failure, bail BEFORE writing the toggles — so a field-batch failure
        // never leaves the toggles applied under a "save failed" flash.
        if (!$this->saveRegistrationCustomFields($db, $data)) {
            if (empty($_SESSION['error_message'])) {
                $_SESSION['error_message'] = __('Salvataggio dei campi personalizzati non riuscito. Riprova.');
            }
            return $this->redirect($response, '/admin/settings?tab=registration');
        }

        $requireApproval = isset($data['require_admin_approval']) ? '1' : '0';
        $repository->set('registration', 'require_admin_approval', $requireApproval);
        ConfigStore::set('registration.require_admin_approval', (bool) $requireApproval);

        foreach (\App\Support\RegistrationFields::BUILTIN_TOGGLES as $toggleKey) {
            $flag = isset($data[$toggleKey]) ? '1' : '0';
            $repository->set('registration', $toggleKey, $flag);
            ConfigStore::set('registration.' . $toggleKey, (bool) $flag);
        }

        // Visibility of the always-optional sesso / codice fiscale fields.
        foreach (\App\Support\RegistrationFields::BUILTIN_VISIBILITY as $visibilityKey) {
            $flag = isset($data[$visibilityKey]) ? '1' : '0';
            $repository->set('registration', $visibilityKey, $flag);
            ConfigStore::set('registration.' . $visibilityKey, (bool) $flag);
        }

        $_SESSION['success_message'] = __('Impostazioni di registrazione aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=registration');
    }

    /**
     * Persist the admin-defined custom registration fields (issue #255).
     * Existing rows arrive as custom_fields[<id>][etichetta|tipo|obbligatorio|attivo|delete];
     * one optional new row arrives as new_custom_field_*. Deleting a definition
     * cascades its per-user values (FK) — an explicit admin action.
     * No-ops gracefully when the tables are not migrated yet.
     *
     * @param array<string,mixed> $data
     * @return bool true when the batch committed (or there was nothing to do);
     *              false when it rolled back — the caller decides the flash.
     */
    private function saveRegistrationCustomFields(mysqli $db, array $data): bool
    {
        try {
            $probe = $db->prepare(
                'SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
            );
            if ($probe === false) {
                return true;
            }
            $tableName = 'registrazione_campi';
            $probe->bind_param('s', $tableName);
            $probe->execute();
            $exists = $probe->get_result()->fetch_row() !== null;
            $probe->close();
            if (!$exists) {
                return true;
            }

            // All row mutations land atomically: a mid-batch failure must not
            // leave half the definitions updated while the page reports success.
            $db->begin_transaction();
            try {
                $rows = $data['custom_fields'] ?? [];
                if (is_array($rows)) {
                    $currentTypes = [];
                    foreach (\App\Support\RegistrationFields::definitions($db, false) as $definition) {
                        $currentTypes[$definition['id']] = $definition['tipo'];
                    }
                    $update = $db->prepare(
                        'UPDATE registrazione_campi SET etichetta = ?, tipo = ?, obbligatorio = ?, attivo = ? WHERE id = ?'
                    );
                    $delete = $db->prepare('DELETE FROM registrazione_campi WHERE id = ?');
                    if ($update === false || $delete === false) {
                        throw new \RuntimeException('Unable to prepare custom field statements');
                    }
                    foreach ($rows as $id => $row) {
                        $id = (int) $id;
                        if ($id <= 0 || !is_array($row)) {
                            continue;
                        }
                        // Crafted nested payloads (custom_fields[5][etichetta][]=x)
                        // must abort the batch: an array is truthy for empty()
                        // (phantom delete) and casts to "Array" (garbage label).
                        foreach (['delete', 'etichetta', 'tipo', 'obbligatorio', 'attivo'] as $rowKey) {
                            if (isset($row[$rowKey]) && !is_scalar($row[$rowKey])) {
                                throw new \RuntimeException('Non-scalar custom field payload rejected');
                            }
                        }
                        if (!empty($row['delete'])) {
                            // Deleting a definition cascades every stored
                            // per-user value (FK) — destructive, so admin-only
                            // even though staff may save the rest of the tab
                            // (AdminAuthMiddleware also admits staff).
                            if (!\App\Support\Permissions::mayConfigure()) {
                                throw new \DomainException(__('Operazione riservata agli amministratori'));
                            }
                            $delete->bind_param('i', $id);
                            if (!$delete->execute()) {
                                throw new \RuntimeException('Custom field delete failed: ' . $delete->error);
                            }
                            continue;
                        }
                        $label = trim(strip_tags((string) ($row['etichetta'] ?? '')));
                        $tipo = (string) ($row['tipo'] ?? 'text');
                        if ($label === '' || mb_strlen($label) > 100
                            || !in_array($tipo, \App\Support\RegistrationFields::TYPES, true)
                        ) {
                            continue;
                        }
                        $currentType = $currentTypes[$id] ?? null;
                        if ($currentType !== null && $currentType !== $tipo
                            && \App\Support\RegistrationFields::hasStoredValues($db, $id)
                        ) {
                            throw new \DomainException(
                                __('Non puoi cambiare il tipo di un campo che contiene già valori. Crea un nuovo campo o elimina prima i dati esistenti.')
                            );
                        }
                        $required = !empty($row['obbligatorio']) ? 1 : 0;
                        $active = !empty($row['attivo']) ? 1 : 0;
                        $update->bind_param('ssiii', $label, $tipo, $required, $active, $id);
                        if (!$update->execute()) {
                            throw new \RuntimeException('Custom field update failed: ' . $update->error);
                        }
                    }
                    $update->close();
                    $delete->close();
                }

                // Same non-scalar guard for the add-new inputs: an array here
                // would cast to "Array" and create a garbage definition.
                foreach (['new_custom_field_label', 'new_custom_field_type', 'new_custom_field_required'] as $newKey) {
                    if (isset($data[$newKey]) && !is_scalar($data[$newKey])) {
                        throw new \RuntimeException('Non-scalar custom field payload rejected');
                    }
                }
                $newLabel = trim(strip_tags((string) ($data['new_custom_field_label'] ?? '')));
                $newType = (string) ($data['new_custom_field_type'] ?? 'text');
                if ($newLabel !== '' && mb_strlen($newLabel) <= 100
                    && in_array($newType, \App\Support\RegistrationFields::TYPES, true)
                ) {
                    $newRequired = !empty($data['new_custom_field_required']) ? 1 : 0;
                    $insert = $db->prepare(
                        'INSERT INTO registrazione_campi (etichetta, tipo, obbligatorio, attivo, ordine)
                         SELECT ?, ?, ?, 1, COALESCE(MAX(ordine), 0) + 1 FROM registrazione_campi'
                    );
                    if ($insert === false) {
                        throw new \RuntimeException('Unable to prepare custom field insert');
                    }
                    $insert->bind_param('ssi', $newLabel, $newType, $newRequired);
                    if (!$insert->execute()) {
                        throw new \RuntimeException('Custom field insert failed: ' . $insert->error);
                    }
                    $insert->close();
                }
                $db->commit();
            } catch (\Throwable $inner) {
                try {
                    $db->rollback();
                } catch (\Throwable) {
                    // best-effort — surface the original error below
                }
                throw $inner;
            }
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('[Settings] custom registration fields save failed', ['error' => $e->getMessage()]);
            if ($e instanceof \DomainException) {
                $_SESSION['error_message'] = $e->getMessage();
            }
            return false;
        }
        return true;
    }

    public function updateEmailTemplate(Request $request, Response $response, mysqli $db, string $template): Response
    {
        // AdminAuthMiddleware also admits staff; email templates land verbatim
        // in outgoing mail, so editing them is admin-only — re-check inline.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=templates');
        }

        $definition = SettingsMailTemplates::get($template);
        if ($definition === null) {
            return $response->withStatus(404);
        }

        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware
        $templateLocale = $this->resolveTemplateEditorLocale($data['template_locale'] ?? null);
        $localizedDefinition = SettingsMailTemplates::get($template, $templateLocale) ?? $definition;

        $subject = trim((string) ($data['subject'] ?? $localizedDefinition['subject']));
        if ($subject === '') {
            $subject = $localizedDefinition['subject'];
        }
        $body = \App\Support\EmailLayout::normalizeContent((string) ($data['body'] ?? $localizedDefinition['body']));

        $repository = new SettingsRepository($db);
        $repository->ensureTables();
        // Each recipient locale owns an independently editable row. This keeps
        // localized sends from bypassing the administrator's customization.
        $repository->saveEmailTemplate($template, $subject, $body, $localizedDefinition['description'] ?? null, true, $templateLocale);

        $_SESSION['success_message'] = 'Template email "' . $definition['label'] . '" aggiornato correttamente.';
        return $this->redirect(
            $response,
            '/admin/settings?tab=templates&template_locale=' . rawurlencode($templateLocale) . '&template=' . rawurlencode($template)
        );
    }

    private function resolveAppSettings(SettingsRepository $repository): array
    {
        // Use ConfigStore as primary source - it already merges database values with localized defaults
        $config = ConfigStore::get('app', []);

        $name = $repository->get('app', 'name', $config['name'] ?? 'Pinakes');
        $logo = $repository->get('app', 'logo_path', $config['logo'] ?? '');

        if ($logo === null) {
            $logo = '';
        }

        $liteSpeedBlockedByContainer = LiteSpeedCache::blockedByContainer();
        $liteSpeedEnabled = $repository->get(
            'cache',
            'litespeed_enabled',
            (bool) ConfigStore::get('cache.litespeed_enabled', false) ? '1' : '0'
        );

        return [
            'name' => $name,
            'logo' => $logo,
            'footer_description' => $repository->get('app', 'footer_description', $config['footer_description'] ?? ''),
            'social_facebook' => $repository->get('app', 'social_facebook', $config['social_facebook'] ?? ''),
            'social_twitter' => $repository->get('app', 'social_twitter', $config['social_twitter'] ?? ''),
            'social_instagram' => $repository->get('app', 'social_instagram', $config['social_instagram'] ?? ''),
            'social_linkedin' => $repository->get('app', 'social_linkedin', $config['social_linkedin'] ?? ''),
            'social_bluesky' => $repository->get('app', 'social_bluesky', $config['social_bluesky'] ?? ''),
            'social_telegram' => $repository->get('app', 'social_telegram', $config['social_telegram'] ?? ''),
            // Never render a stale database opt-in as active in Docker. The
            // runtime and POST handler enforce the same restriction.
            'litespeed_enabled' => $liteSpeedBlockedByContainer ? '0' : $liteSpeedEnabled,
            'litespeed_container_blocked' => $liteSpeedBlockedByContainer,
            'litespeed_home_ttl' => (int) $repository->get('cache', 'litespeed_home_ttl', (string) ConfigStore::get('cache.litespeed_home_ttl', 300)),
            'litespeed_catalog_ttl' => (int) $repository->get('cache', 'litespeed_catalog_ttl', (string) ConfigStore::get('cache.litespeed_catalog_ttl', 120)),
            'litespeed_book_ttl' => (int) $repository->get('cache', 'litespeed_book_ttl', (string) ConfigStore::get('cache.litespeed_book_ttl', 300)),
            'litespeed_server_detected' => LiteSpeedCache::serverDetected(),
            'litespeed_cli_purge_configured' => LiteSpeedCache::cliPurgeConfigured(),
            'litespeed_lookup_bypass_installed' => LiteSpeedCache::lookupBypassInstalled(),
            // Application-level query cache (runs on every server, LiteSpeed or
            // not): expose its active backend so the maintenance panel can label
            // where the cached datasets actually live (APCu vs storage/cache).
            'query_cache_backend' => QueryCache::stats()['backend'],
        ];
    }

    /** @param int[] $allowed */
    private function validatedCacheTtl(mixed $value, int $default, array $allowed): int
    {
        $ttl = (int) $value;
        return in_array($ttl, $allowed, true) ? $ttl : $default;
    }

    private function resolveEmailSettings(SettingsRepository $repository): array
    {
        $stored = $repository->getCategory('email');
        $defaults = [
            'type' => ConfigStore::get('mail.driver', 'mail'),
            'from_email' => ConfigStore::get('mail.from_email', ''),
            'from_name' => ConfigStore::get('mail.from_name', __('Biblioteca')),
            'smtp_host' => ConfigStore::get('mail.smtp.host', ''),
            'smtp_port' => (string) ConfigStore::get('mail.smtp.port', 587),
            'smtp_username' => ConfigStore::get('mail.smtp.username', ''),
            'smtp_password' => ConfigStore::get('mail.smtp.password', ''),
            'smtp_security' => ConfigStore::get('mail.smtp.encryption', 'tls'),
        ];
        $settings = array_merge($defaults, $stored);

        // Registration approval flag lives in its own config group and is edited
        // from the Registration tab (issue #255); surface it here only because
        // resolveEmailSettings feeds several tabs' pre-fill.
        $settings['require_admin_approval'] = (bool) ConfigStore::get('registration.require_admin_approval', true);
        // Built-in field requirements (issue #255) — defaults keep the historical
        // all-required behaviour.
        foreach (\App\Support\RegistrationFields::BUILTIN_TOGGLES as $toggleKey) {
            $settings[$toggleKey] = (bool) ConfigStore::get('registration.' . $toggleKey, true);
        }
        foreach (\App\Support\RegistrationFields::BUILTIN_VISIBILITY as $visibilityKey) {
            $settings[$visibilityKey] = (bool) ConfigStore::get('registration.' . $visibilityKey, true);
        }
        $driver = $stored['driver_mode'] ?? $settings['type'] ?? $defaults['type'];
        $settings['type'] = $driver;

        // Decrypt SMTP password for form display (only when actually encrypted)
        if (isset($settings['smtp_password']) && is_string($settings['smtp_password'])
            && str_starts_with($settings['smtp_password'], SettingsEncryption::PREFIX)) {
            $decrypted = SettingsEncryption::decrypt($settings['smtp_password'], 'email', 'smtp_password');
            if ($decrypted !== null) {
                $settings['smtp_password'] = $decrypted;
            } else {
                $settings['smtp_password'] = '';
            }
        }

        return $settings;
    }

    private function resolveEmailTemplates(SettingsRepository $repository, string $locale): array
    {
        $definitions = SettingsMailTemplates::all($locale);
        $records = $repository->getEmailTemplates(array_keys($definitions), $locale);

        $templates = [];
        foreach ($definitions as $name => $meta) {
            $stored = $records[$name] ?? null;
            $templates[$name] = [
                'name' => $name,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'subject' => $stored['subject'] ?? $meta['subject'],
                // Show the same cleaned visual language in the editor that the
                // recipient gets, including templates saved before the restyle.
                'body' => \App\Support\EmailLayout::normalizeContent((string) ($stored['body'] ?? $meta['body'])),
                'placeholders' => $meta['placeholders'] ?? [],
            ];
        }

        return $templates;
    }

    /**
     * @return array<string, array{subject:string, body:string, description?:string}>
     */
    private function templateDefaults(?string $locale = null): array
    {
        $defaults = [];
        foreach (SettingsMailTemplates::all($locale) as $name => $meta) {
            $defaults[$name] = [
                'subject' => $meta['subject'],
                'body' => \App\Support\EmailLayout::normalizeContent((string) $meta['body']),
                'description' => $meta['description'] ?? null,
            ];
        }
        return $defaults;
    }

    private function resolveTemplateEditorLocale(mixed $requested): string
    {
        $available = \App\Support\I18n::getAvailableLocales();
        $candidate = is_string($requested)
            ? \App\Support\I18n::normalizeLocaleCode($requested)
            : '';

        if ($candidate !== '' && isset($available[$candidate])) {
            return $candidate;
        }

        // Fall back to the admin's own session locale (validated against the
        // shipped locales, installation locale as last resort) rather than
        // forcing the installation locale — otherwise an en_US admin on an
        // it_IT install would open the editor on the Italian templates.
        return \App\Support\I18n::resolveUserLocale(\App\Support\I18n::getLocale());
    }

    /**
     * The file a stored logo path may delete, or null. Only the two places a
     * logo is ever written qualify: anything under public/uploads/settings
     * (this controller's upload handler) and a logo_* image directly in
     * public/assets (the installer's step 5), resolved with realpath() so a
     * '..' segment or a symlink cannot point the unlink at another file.
     */
    public static function removableLogoFile(string $publicDir, string $logoPath): ?string
    {
        $real = realpath($publicDir . '/' . ltrim($logoPath, '/'));
        if ($real === false || !is_file($real)) {
            return null;
        }
        $settingsDir = realpath($publicDir . '/uploads/settings');
        if ($settingsDir !== false && str_starts_with($real, $settingsDir . DIRECTORY_SEPARATOR)) {
            return $real;
        }
        $assetsDir = realpath($publicDir . '/assets');
        if ($assetsDir !== false
            && dirname($real) === $assetsDir
            && preg_match('/^logo[\w.-]*\.(?:png|jpe?g|webp|gif|svg)$/i', basename($real)) === 1) {
            return $real;
        }
        return null;
    }

    /**
     * @param array{name:string, type:string, tmp_name:string, error:int, size:int} $file
     * @return array{success:bool, path?:string, message?:string}
     */
    private function handleLogoUpload(array $file): array
    {
        $tmpPath = $file['tmp_name'];
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            return ['success' => false, 'message' => 'Upload logo non valido.'];
        }

        $size = (int) $file['size'];
        if ($size > 2 * 1024 * 1024) {
            return ['success' => false, 'message' => 'Il logo supera il limite massimo di 2MB.'];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath) ?: '';
        // Bug-hunt #4-2: SVG dropped — it's XML, browsers render embedded
        // <script>/onload as same-origin code. Until we ship a server-side
        // SVG sanitizer (e.g. enshrined/svg-sanitize), only raster formats.
        $allowed = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];

        if (!isset($allowed[$mime])) {
            return ['success' => false, 'message' => __('Formato logo non supportato. Usa PNG, JPG o WEBP.')];
        }

        $extension = $allowed[$mime];
        try {
            $randomSuffix = bin2hex(random_bytes(3));
        } catch (\Throwable $e) {
            $randomSuffix = substr(hash('sha1', (string) mt_rand()), 0, 6);
        }
        $filename = 'logo_' . date('Ymd_His') . '_' . $randomSuffix . '.' . $extension;
        $targetDir = dirname(__DIR__, 2) . '/public/uploads/settings';
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0775, true);
        }
        $targetPath = $targetDir . '/' . $filename;
        if (!move_uploaded_file($tmpPath, $targetPath)) {
            return ['success' => false, 'message' => 'Impossibile salvare il logo caricato.'];
        }

        // Ensure files are world-readable
        @chmod($targetPath, 0644);

        $publicPath = '/uploads/settings/' . $filename;
        return ['success' => true, 'path' => $publicPath];
    }

    private function resolveContactSettings(SettingsRepository $repository): array
    {
        $config = ConfigStore::get('contacts', []);
        $storedSecret = trim((string) $repository->get('contacts', 'recaptcha_secret_key', ''));
        return [
            'page_title' => $repository->get('contacts', 'page_title', $config['page_title'] ?? 'Contattaci'),
            'page_content' => $repository->get('contacts', 'page_content', $config['page_content'] ?? ''),
            'contact_email' => $repository->get('contacts', 'contact_email', $config['contact_email'] ?? ''),
            'contact_phone' => $repository->get('contacts', 'contact_phone', $config['contact_phone'] ?? ''),
            'google_maps_embed' => $repository->get('contacts', 'google_maps_embed', $config['google_maps_embed'] ?? ''),
            'privacy_text' => $repository->get('contacts', 'privacy_text', $config['privacy_text'] ?? 'Accetto il trattamento dei dati personali secondo la privacy policy'),
            'recaptcha_site_key' => $repository->get('contacts', 'recaptcha_site_key', $config['recaptcha_site_key'] ?? ''),
            // The secret itself never travels to the view, encrypted or not:
            // the page only needs to know whether one is stored.
            'recaptcha_secret_key' => '',
            'recaptcha_secret_set' => $storedSecret !== '',
            // Stored but not decryptable (APP_KEY / PLUGIN_ENCRYPTION_KEY
            // changed or lost): ConfigStore fails closed and every form with
            // reCAPTCHA refuses its submissions. The page must say so, or it
            // only shows the key as "already set".
            'recaptcha_secret_unreadable' => $storedSecret !== ''
                && SettingsEncryption::decrypt($storedSecret, 'contacts', 'recaptcha_secret_key') === null,
            'notification_email' => $repository->get('contacts', 'notification_email', $config['notification_email'] ?? ''),
        ];
    }

    public function updateContactSettings(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        // Salva impostazioni contatti
        $settings = [
            'page_title' => trim(strip_tags((string) ($data['page_title'] ?? 'Contattaci'))),
            'page_content' => HtmlHelper::sanitizeHtml((string) ($data['page_content'] ?? '')),
            'contact_email' => trim(strip_tags((string) ($data['contact_email'] ?? ''))),
            'contact_phone' => trim(strip_tags((string) ($data['contact_phone'] ?? ''))),
            'google_maps_embed' => trim((string) ($data['google_maps_embed'] ?? '')),
            'privacy_text' => trim(strip_tags((string) ($data['privacy_text'] ?? ''))),
            'recaptcha_site_key' => trim(strip_tags((string) ($data['recaptcha_site_key'] ?? ''))),
            'notification_email' => trim(strip_tags((string) ($data['notification_email'] ?? ''))),
        ];

        // The reCAPTCHA secret is write-only, like the SMTP password: the page
        // never prints it, so an empty field means "leave it as it is" and
        // removing it takes the explicit checkbox. A new value is stored
        // encrypted (ENC:v2:, bound to contacts/recaptcha_secret_key).
        // Admin only (see F11 below): a staff save never changes the secret.
        if (($_SESSION['user']['tipo_utente'] ?? '') === 'admin') {
            $newRecaptchaSecret = trim(strip_tags((string) ($data['recaptcha_secret_key'] ?? '')));
            if (!empty($data['recaptcha_secret_key_clear'])) {
                $settings['recaptcha_secret_key'] = '';
            } elseif ($newRecaptchaSecret !== '') {
                try {
                    $settings['recaptcha_secret_key'] = SettingsEncryption::encrypt($newRecaptchaSecret, 'contacts', 'recaptcha_secret_key');
                } catch (\Throwable $e) {
                    // No encryption key: refuse, as the SMTP password save does,
                    // rather than fall back to storing the secret in clear text.
                    SecureLogger::error('SettingsController::updateContactSettings encryption failed: ' . $e->getMessage());
                    $_SESSION['error_message'] = __('Impossibile salvare la chiave segreta reCAPTCHA.');
                    return $this->redirect($response, '/admin/settings?tab=contacts');
                }
            }
        }

        // F11 follow-up: the reCAPTCHA secret is admin-only. Its input is
        // rendered disabled for staff (so it isn't submitted), which means a
        // staff save would otherwise persist an empty string and silently wipe
        // the admin-configured secret — disabling spam protection on the public
        // contact form (fail-open). Drop the key entirely for non-admins so
        // neither a normal save nor a forged POST can overwrite it; the stored
        // value is preserved. Admins keep full edit (including clearing it).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            unset($settings['recaptcha_secret_key']);
        }

        // Validate and sanitize Maps embed code (Google Maps or OpenStreetMap)
        if (!empty($settings['google_maps_embed'])) {
            $mapUrl = \App\Support\MapEmbed::extractUrl((string) $settings['google_maps_embed']);

            if (!\App\Support\MapEmbed::isSafeHttpsUrl($mapUrl)) {
                $_SESSION['error_message'] = __('URL non valido. Deve essere un URL HTTPS valido.');
                return $this->redirect($response, '/admin/settings?tab=contacts');
            }

            $mapProvider = \App\Support\MapEmbed::provider($mapUrl);
            if ($mapProvider === \App\Support\MapEmbed::PROVIDER_NONE) {
                $_SESSION['error_message'] = __('URL non valido. Deve essere un URL di Google Maps (https://www.google.com/maps/embed?...) o OpenStreetMap (https://www.openstreetmap.org/export/embed?...).');
                return $this->redirect($response, '/admin/settings?tab=contacts');
            }

            // Our attributes around the provider's URL — nothing pasted survives.
            $settings['google_maps_embed'] = \App\Support\MapEmbed::buildIframe($mapUrl, $mapProvider);
        }

        foreach ($settings as $key => $value) {
            $repository->set('contacts', $key, $value);
            ConfigStore::set("contacts.$key", $value);
        }

        $_SESSION['success_message'] = __('Impostazioni contatti aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=contacts');
    }

    private function resolvePrivacySettings(SettingsRepository $repository): array
    {
        $config = ConfigStore::get('privacy', []);

        $enabledValue = $repository->get('privacy', 'cookie_banner_enabled', null);
        if ($enabledValue === null) {
            $cookieBannerEnabled = $config['cookie_banner_enabled'] ?? true;
        } else {
            $cookieBannerEnabled = filter_var($enabledValue, FILTER_VALIDATE_BOOLEAN);
        }

        // Get cookie banner category visibility flags
        $showAnalyticsValue = $repository->get('cookie_banner', 'show_analytics', null);
        if ($showAnalyticsValue === null) {
            $showAnalytics = (bool) ConfigStore::get('cookie_banner.show_analytics', true);
        } else {
            $showAnalytics = filter_var($showAnalyticsValue, FILTER_VALIDATE_BOOLEAN);
        }

        $showMarketingValue = $repository->get('cookie_banner', 'show_marketing', null);
        if ($showMarketingValue === null) {
            $showMarketing = (bool) ConfigStore::get('cookie_banner.show_marketing', true);
        } else {
            $showMarketing = filter_var($showMarketingValue, FILTER_VALIDATE_BOOLEAN);
        }

        return [
            'page_title' => $repository->get('privacy', 'page_title', $config['page_title'] ?? 'Privacy Policy'),
            'page_content' => $repository->get('privacy', 'page_content', $config['page_content'] ?? ''),
            'cookie_policy_content' => $repository->get('privacy', 'cookie_policy_content', $config['cookie_policy_content'] ?? ''),
            'cookie_banner_enabled' => $cookieBannerEnabled,
            'cookie_statement_link' => $repository->get('privacy', 'cookie_statement_link', $config['cookie_statement_link'] ?? ''),
            'cookie_technologies_link' => $repository->get('privacy', 'cookie_technologies_link', $config['cookie_technologies_link'] ?? ''),
            'show_analytics' => $showAnalytics,
            'show_marketing' => $showMarketing,
        ];
    }

    /**
     * The two public pages, and nothing else.
     *
     * Everything about the cookie banner — whether it appears, which
     * categories it offers, the links it shows, its wording — is saved by
     * updateCookieBannerSettings() instead. The split used to run the other
     * way and cut through the middle of one subject: a button labelled "Salva
     * Privacy Policy" also wrote the banner switch and the category
     * visibility, while that same banner's texts needed a second button
     * nobody was told about.
     *
     * Keeping each switch in exactly one form is not only tidiness. An
     * unchecked checkbox is simply absent from the post, so a handler that
     * writes a flag its form does not carry writes `false` every time — which
     * is how a save of one thing silently turns off another.
     */
    public function updatePrivacySettings(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $settings = [
            'page_title' => trim(strip_tags((string) ($data['page_title'] ?? 'Privacy Policy'))),
            'page_content' => HtmlHelper::sanitizeHtml((string) ($data['page_content'] ?? '')),
            'cookie_policy_content' => HtmlHelper::sanitizeHtml((string) ($data['cookie_policy_content'] ?? '')),
        ];

        foreach ($settings as $key => $value) {
            $repository->set('privacy', $key, (string) $value);
            ConfigStore::set("privacy.$key", $value);
        }

        $_SESSION['success_message'] = __('Pagine privacy e cookie aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=privacy');
    }

    private function resolveAdvancedSettings(SettingsRepository $repository): array
    {
        $config = ConfigStore::get('advanced', []);
        return [
            'custom_js_essential' => ContentSanitizer::normalizeExternalAssets(
                $repository->get('advanced', 'custom_js_essential', $config['custom_js_essential'] ?? '')
            ),
            'custom_js_analytics' => ContentSanitizer::normalizeExternalAssets(
                $repository->get('advanced', 'custom_js_analytics', $config['custom_js_analytics'] ?? '')
            ),
            'custom_js_marketing' => ContentSanitizer::normalizeExternalAssets(
                $repository->get('advanced', 'custom_js_marketing', $config['custom_js_marketing'] ?? '')
            ),
            'custom_header_css' => ContentSanitizer::sanitizeCustomCss(
                $repository->get('advanced', 'custom_header_css', $config['custom_header_css'] ?? '')
            ),
            'site_verification_meta' => ContentSanitizer::formatVerificationMetaTags(
                ContentSanitizer::parseVerificationMetaTags(
                    (string) $repository->get('advanced', 'site_verification_meta', $config['site_verification_meta'] ?? '')
                )
            ),
            'days_before_expiry_warning' => (int) $repository->get('advanced', 'days_before_expiry_warning', (string) ($config['days_before_expiry_warning'] ?? 3)),
            'session_lifetime' => (int) $repository->get('advanced', 'session_lifetime', (string) ($config['session_lifetime'] ?? 180)),
            'force_https' => $repository->get('advanced', 'force_https', $config['force_https'] ?? '0'),
            'enable_hsts' => $repository->get('advanced', 'enable_hsts', $config['enable_hsts'] ?? '0'),
            'private_mode' => $repository->get('advanced', 'private_mode', $config['private_mode'] ?? '0'),
            'sitemap_last_generated_at' => $repository->get('advanced', 'sitemap_last_generated_at', $config['sitemap_last_generated_at'] ?? ''),
            'sitemap_last_generated_total' => (int) $repository->get('advanced', 'sitemap_last_generated_total', (string) ($config['sitemap_last_generated_total'] ?? 0)),
            'api_enabled' => $repository->get('api', 'enabled', '0'),
            'llms_txt_enabled' => $repository->get('seo', 'llms_txt_enabled', '0'),
        ];
    }

    public function updateAdvancedSettings(Request $request, Response $response, mysqli $db): Response
    {
        // AdminAuthMiddleware also admits staff; this tab persists custom
        // JS/CSS injected on every public page plus security toggles, so the
        // whole save is admin-only — re-check the role inline.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, url('/admin/settings') . '?tab=advanced');
        }

        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $liteSpeedBlockedByContainer = LiteSpeedCache::blockedByContainer();
        $requestedLiteSpeed = isset($data['litespeed_enabled']) && $data['litespeed_enabled'] === '1';
        // A forged POST and a stale DB value must not enable LiteSpeed in the
        // Apache Docker image. Persist 0 so exported/restored settings agree
        // with the runtime restriction as well.
        $wantsLiteSpeed = !$liteSpeedBlockedByContainer && $requestedLiteSpeed;
        if ($wantsLiteSpeed && !LiteSpeedCache::ensureLookupBypass()) {
            $_SESSION['error_message'] = __('Impossibile abilitare LiteSpeed: public/.htaccess non è scrivibile o non può essere aggiornato in sicurezza.');
            return $this->redirect($response, url('/admin/settings') . '?tab=advanced');
        }

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $daysBeforeWarning = max(1, min(30, (int) ($data['days_before_expiry_warning'] ?? 3)));

        // Session inactivity timeout (issue #142), stored in minutes. Snap to the
        // allowed presets exposed in the UI; fall back to 180 (3h) on anything else
        // so a tampered POST can't set an absurd value. index.php re-clamps to
        // [5, 1440] before applying it to session.gc_maxlifetime.
        $allowedSessionLifetimes = [30, 60, 120, 180, 360, 720, 1440];
        $sessionLifetime = (int) ($data['session_lifetime'] ?? 180);
        if (!in_array($sessionLifetime, $allowedSessionLifetimes, true)) {
            $sessionLifetime = 180;
        }

        // Search-engine ownership tags: only well-formed verification <meta>
        // tags survive, rebuilt one per line. Count what was pasted so a line
        // that was dropped (a bare code, a script snippet) is reported rather
        // than silently lost.
        $verificationInput = trim((string) ($data['site_verification_meta'] ?? ''));
        $verificationTags = ContentSanitizer::parseVerificationMetaTags($verificationInput);
        // Counted line by line: a line with two good tags must not hide another
        // line that was dropped. A line counts once, however many bad tags it has.
        $droppedVerificationLines = 0;
        foreach (preg_split('/\R/u', $verificationInput) ?: [] as $verificationLine) {
            if (trim($verificationLine) === '') {
                continue;
            }
            $kept = count(ContentSanitizer::parseVerificationMetaTags($verificationLine));
            $pasted = preg_match_all('#<meta\b#i', $verificationLine);
            if ($kept === 0 || $kept < $pasted) {
                $droppedVerificationLines++;
            }
        }

        $settings = [
            'custom_js_essential' => ContentSanitizer::normalizeExternalAssets(trim((string) ($data['custom_js_essential'] ?? ''))),
            'custom_js_analytics' => ContentSanitizer::normalizeExternalAssets(trim((string) ($data['custom_js_analytics'] ?? ''))),
            'custom_js_marketing' => ContentSanitizer::normalizeExternalAssets(trim((string) ($data['custom_js_marketing'] ?? ''))),
            'custom_header_css' => ContentSanitizer::sanitizeCustomCss(trim((string) ($data['custom_header_css'] ?? ''))),
            'site_verification_meta' => ContentSanitizer::formatVerificationMetaTags($verificationTags),
            'days_before_expiry_warning' => (string) $daysBeforeWarning,
            'session_lifetime' => (string) $sessionLifetime,
            'force_https' => isset($data['force_https']) && $data['force_https'] === '1' ? '1' : '0',
            'enable_hsts' => isset($data['enable_hsts']) && $data['enable_hsts'] === '1' ? '1' : '0',
            // Private mode (issue #158): restrict the whole public site to logged-in users
            'private_mode' => isset($data['private_mode']) && $data['private_mode'] === '1' ? '1' : '0',
        ];

        // public/sitemap.xml is served by the web server without running PHP,
        // so PrivateModeMiddleware cannot gate it: withdraw the published copy
        // when private mode is on, and /sitemap.xml goes back through the gated
        // route. The flag is written and the copy withdrawn while holding the
        // lock SitemapGenerator::saveTo() holds when it re-reads the flag and
        // renames its file into public/, so a publisher can never put a sitemap
        // there after the flag is set. The static calendar copy is withdrawn
        // too. A copy that cannot be removed stays public, so it is reported
        // instead of hidden behind the success message.
        $withdrawalErrors = [];
        if ($settings['private_mode'] === '1') {
            if (!\App\Support\SitemapCache::acquirePublishLock()) {
                $_SESSION['error_message'] = __('Impossibile acquisire il lock. Riprova tra qualche secondo.');
                return $this->redirect($response, '/admin/settings?tab=advanced');
            }
            try {
                $repository->set('advanced', 'private_mode', '1');
                ConfigStore::set('advanced.private_mode', true);
                if (!\App\Support\SitemapCache::withdraw('private mode enabled')) {
                    $withdrawalErrors[] = __('Impossibile rimuovere la sitemap pubblicata (public/sitemap.xml), che resta accessibile a chiunque. Verifica i permessi della cartella public/ e rimuovi il file.');
                }
                if (!\App\Support\MaintenanceService::withdrawPublicIcsFile()) {
                    $withdrawalErrors[] = __('Impossibile rimuovere il calendario pubblico (storage/calendar/library-calendar.ics), che resta accessibile a chiunque. Verifica i permessi della cartella storage/calendar/ e rimuovi il file.');
                }
            } finally {
                \App\Support\SitemapCache::releasePublishLock();
            }
        }

        foreach ($settings as $key => $value) {
            if ($key === 'private_mode' && $value === '1') {
                continue; // written above, under the sitemap publish lock
            }
            $repository->set('advanced', $key, $value);
            if ($key === 'days_before_expiry_warning' || $key === 'session_lifetime') {
                ConfigStore::set("advanced.$key", (int) $value);
            } elseif ($key === 'force_https' || $key === 'enable_hsts' || $key === 'private_mode') {
                ConfigStore::set("advanced.$key", $value === '1');
            } else {
                ConfigStore::set("advanced.$key", $value);
            }
        }

        // Full-page caching changes public delivery semantics; like the rest of
        // this handler it is admin-only (role re-checked at the top).
        $allowedTtls = [60, 120, 300, 600, 900, 1800, 3600, 7200, 14400, 28800, 43200, 86400];
        // The LiteSpeed controls are omitted from the POST whenever they are
        // not rendered as active inputs — the Docker image disables them, and
        // on a non-LiteSpeed server the whole section is hidden. In both cases
        // preserve the stored TTLs instead of silently resetting them to the
        // defaults while another Advanced option is being saved.
        $homeTtl = array_key_exists('litespeed_home_ttl', $data)
            ? $data['litespeed_home_ttl']
            : $repository->get('cache', 'litespeed_home_ttl', '300');
        $catalogTtl = array_key_exists('litespeed_catalog_ttl', $data)
            ? $data['litespeed_catalog_ttl']
            : $repository->get('cache', 'litespeed_catalog_ttl', '120');
        $bookTtl = array_key_exists('litespeed_book_ttl', $data)
            ? $data['litespeed_book_ttl']
            : $repository->get('cache', 'litespeed_book_ttl', '300');
        $cacheSettings = [
            'litespeed_enabled' => $wantsLiteSpeed ? '1' : '0',
            'litespeed_home_ttl' => (string) $this->validatedCacheTtl($homeTtl, 300, $allowedTtls),
            'litespeed_catalog_ttl' => (string) $this->validatedCacheTtl($catalogTtl, 120, $allowedTtls),
            'litespeed_book_ttl' => (string) $this->validatedCacheTtl($bookTtl, 300, $allowedTtls),
        ];
        foreach ($cacheSettings as $key => $value) {
            $repository->set('cache', $key, $value);
            ConfigStore::set('cache.' . $key, $key === 'litespeed_enabled' ? $value === '1' : (int) $value);
        }

        // In particular, enabling private mode must evict every public page
        // before subsequent anonymous lookups can be answered at the edge.
        // force=true also covers disabling LiteSpeed or changing its TTLs.
        LiteSpeedCache::queuePurge([LiteSpeedCache::TAG_ALL], true);

        // Auto-attivazione toggle Privacy: se c'è codice analytics/marketing, attiva i rispettivi toggle
        $hasAnalytics = !empty(trim($settings['custom_js_analytics']));
        $hasMarketing = !empty(trim($settings['custom_js_marketing']));

        if ($hasAnalytics) {
            $repository->set('cookie_banner', 'show_analytics', '1');
            ConfigStore::set('cookie_banner.show_analytics', true);
        }

        if ($hasMarketing) {
            $repository->set('cookie_banner', 'show_marketing', '1');
            ConfigStore::set('cookie_banner.show_marketing', true);
        }

        // Handle llms.txt toggle (stored in 'seo' category)
        $llmsTxtEnabled = isset($data['llms_txt_enabled']) && $data['llms_txt_enabled'] === '1' ? '1' : '0';
        $repository->set('seo', 'llms_txt_enabled', $llmsTxtEnabled);
        ConfigStore::set('seo.llms_txt_enabled', $llmsTxtEnabled);

        // Handle catalogue mode setting (stored in 'system' category)
        $catalogueMode = isset($data['catalogue_mode']) && $data['catalogue_mode'] === '1' ? '1' : '0';
        $consultationWasOn = \App\Support\Features::enabled('consultation_only');
        $repository->set('system', 'catalogue_mode', $catalogueMode);
        ConfigStore::set('system.catalogue_mode', $catalogueMode === '1');
        ConfigStore::clearCache();
        $this->refreshConsultationAvailability($db, $consultationWasOn);

        $_SESSION['success_message'] = $liteSpeedBlockedByContainer && $requestedLiteSpeed
            ? __('Impostazioni avanzate aggiornate. LiteSpeed resta disabilitato perché non è disponibile nella versione Docker.')
            : __('Impostazioni avanzate aggiornate correttamente.');
        $errorMessages = $withdrawalErrors;
        if ($droppedVerificationLines > 0) {
            $errorMessages[] = sprintf(
                __('%d righe del campo "Verifica motori di ricerca" sono state ignorate: incolla il meta tag completo fornito dal servizio, ad esempio <meta name="google-site-verification" content="...">.'),
                $droppedVerificationLines
            );
        }
        if ($errorMessages !== []) {
            $_SESSION['error_message'] = implode(' ', $errorMessages);
        }
        return $this->redirect($response, url('/admin/settings') . '?tab=advanced');
    }

    public function regenerateSitemap(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        // A published file bypasses private mode (served statically, see
        // updateAdvancedSettings()): never publish one while it is on. This
        // early check only spares the generation; the guarantee is saveTo(),
        // which re-reads the flag under the publish lock before publishing.
        try {
            $privateMode = (string) ConfigStore::get('advanced.private_mode', '0') === '1'
                || $repository->get('advanced', 'private_mode', '0') === '1';
        } catch (\Throwable $exception) {
            SecureLogger::error('SettingsController::regenerateSitemap private mode lookup failed: ' . $exception->getMessage());
            $privateMode = true;
        }
        if ($privateMode) {
            $_SESSION['error_message'] = \App\Support\SitemapCache::withdraw('private mode is on')
                ? __('La sitemap non viene pubblicata mentre la modalità privata è attiva.')
                : __('Impossibile rimuovere la sitemap pubblicata (public/sitemap.xml), che resta accessibile a chiunque. Verifica i permessi della cartella public/ e rimuovi il file.');
            return $this->redirect($response, '/admin/settings?tab=advanced');
        }

        try {
            $baseUrl = SeoController::resolveBaseUrl($request);
            $generator = new SitemapGenerator($db, $baseUrl);
            $targetPath = \App\Support\SitemapCache::publishedPath();
            if (!$generator->saveTo($targetPath)) {
                $_SESSION['error_message'] = match ($generator->getLastSkipReason()) {
                    SitemapGenerator::SKIP_PRIVATE_MODE => __('La sitemap non viene pubblicata mentre la modalità privata è attiva.'),
                    SitemapGenerator::SKIP_REVISION_CHANGED => __('Le impostazioni sono cambiate durante la generazione: la sitemap non è stata pubblicata. Riprova.'),
                    default => __('La sitemap non è stata pubblicata: la cartella storage/cache/ non è leggibile o scrivibile. Verifica i permessi della cartella.'),
                };
                return $this->redirect($response, '/admin/settings?tab=advanced');
            }
            $stats = $generator->getStats();

            $generatedAt = gmdate('c');
            $total = (int) ($stats['total'] ?? 0);

            $repository->set('advanced', 'sitemap_last_generated_at', $generatedAt);
            $repository->set('advanced', 'sitemap_last_generated_total', (string) $total);
            ConfigStore::set('advanced.sitemap_last_generated_at', $generatedAt);
            ConfigStore::set('advanced.sitemap_last_generated_total', $total);

            $_SESSION['success_message'] = sprintf(__('Sitemap rigenerata con successo (%d URL).'), $total);
        } catch (\Throwable $exception) {
            SecureLogger::error('SettingsController::regenerateSitemap error: ' . $exception->getMessage());
            $_SESSION['error_message'] = __('Impossibile rigenerare la sitemap.');
        }

        return $this->redirect($response, '/admin/settings?tab=advanced');
    }

    /**
     * Flush every cache Pinakes owns, in one action, from a single admin button.
     *
     * Two layers exist and this clears both: the application-level query cache
     * (the O(1)-invalidated dataset cache behind book detail, reviews and
     * catalog/search listings) — flushed on EVERY server — and, only where the
     * server is LiteSpeed, its full-page edge cache — dropped by emitting
     * X-LiteSpeed-Purge on this response (the interactive equivalent of the CLI
     * loopback purge; LSWS discards the tagged edge entries when it processes
     * the header, even though this admin request is itself uncacheable). A
     * non-LiteSpeed server simply has no edge layer, so only the query cache is
     * cleared and no header is sent.
     *
     * The query-cache flush runs in the PHP-FPM/web request, so QueryCache::flush()
     * reaches the SAME APCu segment that serves pages — a CLI invocation cannot
     * (CLI APCu is a separate segment), which is why this lives behind an admin
     * button rather than a console command. The caches self-invalidate on every
     * content change; this is the manual escape hatch when data was altered
     * out-of-band (a direct DB edit, an import replay).
     */
    public function flushAllCaches(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware
        $redirect = $this->redirect($response, '/admin/settings?tab=advanced');

        // AdminAuthMiddleware also admits staff; flushing a shared cache is an
        // admin-only action, so re-check the role inline before flushing.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Solo un amministratore può svuotare la cache.');
            return $redirect;
        }

        // flush() returns false only on a real apcu_delete/unlink failure; a
        // clean run over an empty cache still returns true. Surface a failure as
        // an error so the admin does not read a misleading success.
        if (!QueryCache::flush()) {
            $_SESSION['error_message'] = __('Impossibile svuotare completamente la cache dell\'applicazione. Controlla i permessi di storage/cache.');
            return $redirect;
        }

        $_SESSION['success_message'] = __('Cache svuotata.');

        // Also drop the LiteSpeed edge cache when this server actually has one;
        // on plain Apache/nginx the header is simply never sent.
        if (LiteSpeedCache::enabled() && LiteSpeedCache::serverDetected()) {
            return $redirect->withHeader(
                'X-LiteSpeed-Purge',
                LiteSpeedCache::purgeHeader([LiteSpeedCache::TAG_ALL])
            );
        }

        return $redirect;
    }

    private function loadContactMessages(mysqli $db): array
    {
        $messages = [];
        $result = $db->query("
            SELECT id, nome, cognome, email, telefono, indirizzo, messaggio,
                   privacy_accepted, ip_address, is_read, is_archived, created_at, read_at
            FROM contact_messages
            ORDER BY is_read ASC, created_at DESC
        ");

        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $messages[] = $row;
            }
            $result->free();
        }

        return $messages;
    }

    private function resolveLabelSettings(SettingsRepository $repository): array
    {
        $config = ConfigStore::get('label', []);
        return [
            'width' => (int) ($repository->get('label', 'width', (string) ($config['width'] ?? 25))),
            'height' => (int) ($repository->get('label', 'height', (string) ($config['height'] ?? 38))),
            'padding' => (float) ($repository->get('label', 'padding', '0')),
            'format_name' => (string) ($repository->get('label', 'format_name', $config['format_name'] ?? '25x38mm (Standard)')),
            'show_app_name' => $repository->get('label', 'show_app_name', '1') === '1',
            'show_title' => $repository->get('label', 'show_title', '1') === '1',
            'show_subtitle' => $repository->get('label', 'show_subtitle', '1') === '1',
            'show_author_publisher' => $repository->get('label', 'show_author_publisher', '1') === '1',
            'show_dewey' => $repository->get('label', 'show_dewey', '1') === '1',
        ];
    }

    /**
     * @return array{image_layout: string}
     */
    private function resolveEventSettings(SettingsRepository $repository): array
    {
        $allowed = ['full', 'banner', 'contained', 'thumb'];
        $layout = strtolower((string) $repository->get('cms', 'event_image_layout', 'contained'));
        if (!in_array($layout, $allowed, true) || $layout === 'thumb') {
            // 'thumb' renders as the hero cover, the same as 'contained'.
            $layout = 'contained';
        }
        return [
            'image_layout' => $layout,
        ];
    }

    public function updateLabels(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        // Persist the label content toggles on EVERY POST — they are independent
        // of dimension validity. Nesting them inside the width/height branch made
        // an invalid/empty custom format silently discard the user's toggle changes.
        foreach (['show_app_name', 'show_title', 'show_subtitle', 'show_author_publisher', 'show_dewey'] as $option) {
            $repository->set('label', $option, isset($data[$option]) ? '1' : '0');
        }

        // Configurable padding (mm) applied on every side of the label (#238).
        // Clamp to 0..30; the renderer clamps again against the actual label size.
        $padding = (float) ($data['label_padding'] ?? 0);
        if ($padding < 0) {
            $padding = 0.0;
        } elseif ($padding > 30) {
            $padding = 30.0;
        }
        $repository->set('label', 'padding', (string) $padding);

        $labelFormat = trim((string) ($data['label_format'] ?? '25x38'));
        if ($labelFormat === 'custom') {
            $labelFormat = trim((string) ($data['custom_width'] ?? ''))
                . 'x' . trim((string) ($data['custom_height'] ?? ''));
        }

        // Parse the format (e.g., "25x38" or "50x25")
        if (preg_match('/^(\d+)x(\d+)$/', $labelFormat, $matches)) {
            $width = (int) $matches[1];
            $height = (int) $matches[2];

            // Validate reasonable dimensions (between 10mm and 100mm)
            if ($width >= 10 && $width <= 100 && $height >= 10 && $height <= 100) {
                // NOTE: label.format_name is intentionally NOT persisted. It is a
                // purely derived display string ("{w}×{h}mm") that nothing reads —
                // the label PDF (LibriController) and the labels tab both work off
                // width/height. Persisting it was a dead write; drop it.
                $repository->set('label', 'width', (string) $width);
                $repository->set('label', 'height', (string) $height);

                ConfigStore::set('label.width', $width);
                ConfigStore::set('label.height', $height);

                $_SESSION['success_message'] = __('Formato etichette aggiornato correttamente.');
            } else {
                $_SESSION['error_message'] = __('Dimensioni etichetta non valide. Devono essere comprese tra 10mm e 100mm.');
            }
        } else {
            $_SESSION['error_message'] = __('Formato etichetta non valido.');
        }

        return $this->redirect($response, '/admin/settings?tab=labels');
    }

    /** Save the library card settings (Settings → Tessere). */
    public function updateCards(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();
        \App\Support\PatronCardSettings::save($repository, \App\Support\PatronCardSettings::sanitize($data));

        $_SESSION['success_message'] = __('Impostazioni tessere aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=cards');
    }

    public function toggleApi(Request $request, Response $response, mysqli $db): Response
    {
        // Exposing or withdrawing the public API changes the application's
        // external attack surface, so it follows the API-key admin boundary.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=advanced');
        }

        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $enabled = isset($data['api_enabled']) && $data['api_enabled'] === '1' ? '1' : '0';
        $repository->set('api', 'enabled', $enabled);
        ConfigStore::set('api.enabled', $enabled);

        $_SESSION['success_message'] = $enabled === '1'
            ? __('API abilitata con successo.')
            : __('API disabilitata con successo.');
        return $this->redirect($response, '/admin/settings?tab=advanced');
    }

    public function createApiKey(Request $request, Response $response, mysqli $db): Response
    {
        // AdminAuthMiddleware also admits staff; minting an API credential is
        // an admin-only action, so re-check the role inline.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=advanced');
        }

        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '') {
            $_SESSION['error_message'] = __('Il nome dell\'API key è obbligatorio.');
            return $this->redirect($response, '/admin/settings?tab=advanced');
        }

        try {
            $apiKeyRepo = new \App\Models\ApiKeyRepository($db);
            $apiKeyRepo->ensureTable();
            $newKey = $apiKeyRepo->create($name, $description !== '' ? $description : null);

            $_SESSION['success_message'] = __('API key creata con successo.');
            // One-time display: SettingsController::index() shows it once and
            // drops it; only the key's hash is stored in the database.
            $_SESSION['new_api_key'] = $newKey['api_key'];
        } catch (\Throwable $e) {
            SecureLogger::error('SettingsController::createApiKey error: ' . $e->getMessage());
            $_SESSION['error_message'] = __('Errore nella creazione dell\'API key.');
        }

        return $this->redirect($response, '/admin/settings?tab=advanced');
    }

    public function toggleApiKey(Request $request, Response $response, mysqli $db, int $id): Response
    {
        // CSRF validated by CsrfMiddleware

        // AdminAuthMiddleware also admits staff; enabling/disabling an API
        // credential is an admin-only action, so re-check the role inline.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=advanced');
        }

        try {
            $apiKeyRepo = new \App\Models\ApiKeyRepository($db);
            $apiKeyRepo->ensureTable();
            $apiKeyRepo->toggleActive($id);

            $_SESSION['success_message'] = __('Stato API key aggiornato con successo.');
        } catch (\Throwable $e) {
            SecureLogger::error('SettingsController::toggleApiKey error: ' . $e->getMessage());
            $_SESSION['error_message'] = __('Errore nell\'aggiornamento dello stato dell\'API key.');
        }

        return $this->redirect($response, '/admin/settings?tab=advanced');
    }

    public function deleteApiKey(Request $request, Response $response, mysqli $db, int $id): Response
    {
        // CSRF validated by CsrfMiddleware

        // AdminAuthMiddleware also admits staff; revoking an API credential is
        // an admin-only action, so re-check the role inline.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=advanced');
        }

        try {
            $apiKeyRepo = new \App\Models\ApiKeyRepository($db);
            $apiKeyRepo->ensureTable();
            $apiKeyRepo->delete($id);

            $_SESSION['success_message'] = __('API key eliminata con successo.');
        } catch (\Throwable $e) {
            SecureLogger::error('SettingsController::deleteApiKey error: ' . $e->getMessage());
            $_SESSION['error_message'] = __('Errore nell\'eliminazione dell\'API key.');
        }

        return $this->redirect($response, '/admin/settings?tab=advanced');
    }

    /**
     * The cookie banner as one subject: whether it appears, which categories
     * it offers, the links it shows, and everything it says.
     *
     * It used to save only the texts, while the switch that turns the banner
     * on and the category visibility were saved by the privacy page's button.
     * That put one thing under two buttons with nothing on screen to say so.
     *
     * The whole of it is admin-only, as the texts already were: this governs
     * what every visitor is asked to consent to, and turning the banner off
     * is a larger decision than rewording it.
     */
    public function updateCookieBannerSettings(Request $request, Response $response, mysqli $db): Response
    {
        // AdminAuthMiddleware also admits staff; this governs consent on every
        // public page, so editing it is reserved to administrators and to a
        // custom role holding settings.manage (never Staff) — re-check inline.
        if (!\App\Support\Permissions::mayConfigure()) {
            $_SESSION['error_message'] = __('Operazione riservata agli amministratori');
            return $this->redirect($response, '/admin/settings?tab=privacy');
        }

        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        // Refuse the whole save on a malformed link rather than storing an
        // empty one: silently dropping a link the operator typed would read
        // as "saved" while the preferences panel lost an entry.
        $statementRaw = trim((string) ($data['cookie_statement_link'] ?? ''));
        $technologiesRaw = trim((string) ($data['cookie_technologies_link'] ?? ''));
        $statementUrl = HtmlHelper::sanitizePublicHttpUrl($statementRaw);
        $technologiesUrl = HtmlHelper::sanitizePublicHttpUrl($technologiesRaw);
        if (($statementRaw !== '' && $statementUrl === '')
            || ($technologiesRaw !== '' && $technologiesUrl === '')) {
            $_SESSION['error_message'] = __('I link cookie devono essere URL HTTP o HTTPS validi, senza credenziali incorporate.');
            return $this->redirect($response, '/admin/settings?tab=privacy');
        }

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        // Behaviour. These three live in this form and only in this form, so
        // an unchecked box means "off" here and cannot mean "off" anywhere
        // else by accident.
        $bannerEnabled = isset($data['cookie_banner_enabled']) && $data['cookie_banner_enabled'] === '1';
        $showAnalytics = isset($data['show_analytics']) && $data['show_analytics'] === '1';
        $showMarketing = isset($data['show_marketing']) && $data['show_marketing'] === '1';

        foreach ([
            'cookie_banner_enabled' => $bannerEnabled ? '1' : '0',
            'cookie_statement_link' => $statementUrl,
            'cookie_technologies_link' => $technologiesUrl,
        ] as $key => $value) {
            $repository->set('privacy', $key, $value);
            ConfigStore::set("privacy.$key", $key === 'cookie_banner_enabled' ? $bannerEnabled : $value);
        }

        $repository->set('cookie_banner', 'show_analytics', $showAnalytics ? '1' : '0');
        $repository->set('cookie_banner', 'show_marketing', $showMarketing ? '1' : '0');
        ConfigStore::set('cookie_banner.show_analytics', $showAnalytics);
        ConfigStore::set('cookie_banner.show_marketing', $showMarketing);

        $fieldMap = $this->getCookieBannerTextFieldMap();
        $cookieBannerTexts = [];

        foreach ($fieldMap as $key => $inputName) {
            $cookieBannerTexts[$key] = trim((string) ($data[$inputName] ?? ''));
        }

        // The description fields are injected as HTML by the consent manager
        // (innerHTML / template literals in silktide-consent-manager.js), so
        // they must be sanitized like any other stored rich text. The other
        // fields are plain button/label texts and keep trim only.
        $htmlFields = [
            'banner_description',
            'preferences_description',
            'cookie_essential_description',
            'cookie_analytics_description',
            'cookie_marketing_description',
        ];

        foreach ($cookieBannerTexts as $key => $value) {
            if (in_array($key, $htmlFields, true)) {
                $value = HtmlHelper::sanitizeHtml($value);
            }
            if ($value === '') {
                // An empty submission reverts the text to its shipped default:
                // drop the stored override so ConfigStore falls back to it.
                $repository->delete('cookie_banner', $key);
                continue;
            }

            $repository->set('cookie_banner', $key, $value);
            ConfigStore::set("cookie_banner.$key", $value);
        }

        $_SESSION['success_message'] = __('Impostazioni del banner cookie aggiornate correttamente.');
        return $this->redirect($response, '/admin/settings?tab=privacy');
    }

    private function resolveCookieBannerTexts(SettingsRepository $repository): array
    {
        $defaults = $this->getCookieBannerDefaultMap();
        $config = ConfigStore::get('cookie_banner', []);
        $texts = [];

        foreach ($defaults as $key => $fallback) {
            $fallbackValue = $config[$key] ?? $fallback;
            $texts[$key] = $repository->get('cookie_banner', $key, $fallbackValue);
        }

        return $texts;
    }

    private function getCookieBannerDefaultMap(): array
    {
        return [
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
    }

    private function getCookieBannerTextFieldMap(): array
    {
        return [
            'banner_description' => 'cookie_banner_description',
            'accept_all_text' => 'cookie_accept_all_text',
            'reject_non_essential_text' => 'cookie_reject_non_essential_text',
            'preferences_button_text' => 'cookie_preferences_button_text',
            'save_selected_text' => 'cookie_save_selected_text',
            'preferences_title' => 'cookie_preferences_title',
            'preferences_description' => 'cookie_preferences_description',
            'cookie_essential_name' => 'cookie_essential_name',
            'cookie_essential_description' => 'cookie_essential_description',
            'cookie_analytics_name' => 'cookie_analytics_name',
            'cookie_analytics_description' => 'cookie_analytics_description',
            'cookie_marketing_name' => 'cookie_marketing_name',
            'cookie_marketing_description' => 'cookie_marketing_description',
        ];
    }

    public function updateSharingSettings(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $allowedSlugs = SharingProviders::slugs();
        $selected = $data['sharing_providers'] ?? [];
        if (!is_array($selected)) {
            $selected = [];
        }
        $selected = array_map(static fn($s) => strtolower(trim((string) $s)), $selected);
        $valid = array_values(array_intersect($allowedSlugs, array_unique($selected)));
        $value = implode(',', $valid);

        $repository->set('sharing', 'enabled_providers', $value);
        ConfigStore::set('sharing.enabled_providers', $value);

        $_SESSION['success_message'] = __('Impostazioni di condivisione aggiornate.');
        return $this->redirect($response, '/admin/settings?tab=sharing');
    }

    /**
     * Update per-section settings for the public Events page (issue #137).
     *
     * Currently exposes a single knob: the layout of the featured image on
     * the event detail page. Defaults to 'contained' which prevents wide/tall
     * outliers from dominating the viewport. Users who want the legacy
     * 100%-width rendering should pick the 'full' preset.
     */
    public function updateEventSettings(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        $allowed = ['full', 'banner', 'contained', 'thumb'];
        $submitted = strtolower(trim((string) ($data['event_image_layout'] ?? 'contained')));
        $layout = in_array($submitted, $allowed, true) ? $submitted : 'contained';
        if ($layout === 'thumb') {
            // No longer offered: it renders as the hero cover, like 'contained'.
            $layout = 'contained';
        }

        $repository->set('cms', 'event_image_layout', $layout);
        ConfigStore::set('cms.event_image_layout', $layout);
        // The cached home dataset folds in CMS/event settings; refresh it so a
        // settings change is reflected immediately rather than after the TTL.
        \App\Support\ContentCache::homeContentChanged();

        $_SESSION['success_message'] = __('Impostazioni eventi aggiornate.');
        return $this->redirect($response, '/admin/settings?tab=cms');
    }

    /**
     * Save the catalogue title and subtitle of each active language from the
     * CMS tab. A malformed post is rejected before any write; on success the
     * catalogue pages are purged from the LiteSpeed cache.
     */
    public function updateCatalogHeader(Request $request, Response $response, mysqli $db, string $page = 'catalog'): Response
    {
        $data = (array) $request->getParsedBody();
        // Keep the explicitly edited translation selected after saving.
        $contentLocale = (string) array_key_first(\App\Support\I18n::getContentLocales($data['content_locale'] ?? null));
        $siteLocale = (string) array_key_first(\App\Support\I18n::getContentLocales());
        $editUrl = '/admin/settings?tab=cms' . ($contentLocale !== $siteLocale ? '&content_locale=' . rawurlencode($contentLocale) : '');
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        $repository->ensureTables();

        // Both fields arrive as locale => text maps. Anything else (a missing
        // field, a scalar, a nested array) is rejected before touching the
        // database: read as an empty map, it would reset every language.
        $titles = $data[$page . '_title'] ?? null;
        $subtitles = $data[$page . '_subtitle'] ?? null;
        if (!\App\Support\CatalogHeader::isTextMap($titles) || !\App\Support\CatalogHeader::isTextMap($subtitles)) {
            $_SESSION['error_message'] = __('Intestazione non salvata: dati del modulo non validi.');
            return $this->redirect($response, $editUrl);
        }

        \App\Support\CatalogHeader::save($repository, $titles, $subtitles, $page);
        LiteSpeedCache::queuePurge([LiteSpeedCache::TAG_CATALOG]);

        $_SESSION['success_message'] = $page === 'events' ? __('Intestazione della pagina eventi aggiornata.') : __('Intestazione del catalogo aggiornata.');
        return $this->redirect($response, $editUrl);
    }

    /**
     * @return array{loan_duration_days: int, pickup_expiry_days: int, pickup_reminder_days: int, card_expiry_warning_days: int, max_renewals: int, max_active_loans_per_user: int, max_loan_duration_days: int, auto_approve_requests: bool, allow_multiple_loans_same_book: bool, same_day_handover_after_closure: bool, recall_auto_enabled: bool, recall_interval_days: int, recall_max_count: int, app_timezone: string, daily_fine: string, fine_grace_mode: string, card_renewal_base: string, fine_grace_days: int, fine_max_per_loan: string, debt_block_threshold: string, fine_charged_email: bool, currency: string, fines_enabled: bool, closures_calendar_enabled: bool, circulation_rules_enabled: bool}
     */
    public function resolveLoansSettings(SettingsRepository $repository): array
    {
        return [
            'loan_duration_days'       => (int) ($repository->get('loans', 'loan_duration_days', '30') ?? 30),
            'pickup_expiry_days'       => (int) ($repository->get('loans', 'pickup_expiry_days', '3') ?? 3),
            'pickup_reminder_days'     => (int) ($repository->get('loans', 'pickup_reminder_days', '2') ?? 2),
            // Card-expiry warning (circulation policy): 0 = off.
            'card_expiry_warning_days' => (int) ($repository->get('loans', 'card_expiry_warning_days', '0') ?? 0),
            'max_renewals'             => (int) ($repository->get('loans', 'max_renewals', '3') ?? 3),
            'max_active_loans_per_user' => (int) ($repository->get('loans', 'max_active_loans_per_user', '0') ?? 0),
            'max_loan_duration_days'   => (int) ($repository->get('loans', 'max_loan_duration_days', '90') ?? 90),
            'auto_approve_requests'    => $repository->autoApproveLoanRequests(),
            'allow_multiple_loans_same_book' => $repository->allowsMultipleLoansSameBook(),
            'same_day_handover_after_closure' => $repository->allowsSameDayHandover(),
            // #360: automatic recall (sollecito) schedule for overdue loans.
            'recall_auto_enabled'      => (string) ($repository->get('loans', 'recall_auto_enabled', '0') ?? '0') === '1',
            'recall_interval_days'     => (int) ($repository->get('loans', 'recall_interval_days', '7') ?? 7),
            'recall_max_count'         => (int) ($repository->get('loans', 'recall_max_count', '3') ?? 3),
            // App-wide clock for due dates and automatisms (DateHelper reads it).
            'app_timezone'             => (string) \App\Support\ConfigStore::get('app.timezone', 'Europe/Rome'),
            // Plan §7: fines and debt block. Empty string = not set (disabled).
            'daily_fine'               => (string) ($repository->get('loans', 'daily_fine', '') ?? ''),
            'fine_grace_mode'          => (string) $repository->get('loans', 'fine_grace_mode', 'threshold'),
            'card_renewal_base'        => (string) $repository->get('loans', 'card_renewal_base', 'today'),
            'fine_grace_days'          => (int) ($repository->get('loans', 'fine_grace_days', '0') ?? 0),
            'fine_max_per_loan'        => (string) ($repository->get('loans', 'fine_max_per_loan', '') ?? ''),
            'debt_block_threshold'     => (string) ($repository->get('loans', 'debt_block_threshold', '') ?? ''),
            'fine_charged_email'       => (string) ($repository->get('loans', 'fine_charged_email', '0') ?? '0') === '1',
            'currency'                 => \App\Services\FineParameters::currency(),
            // Optional circulation modules switched from this tab (the saved
            // switch, not the catalogue-mode-adjusted one).
            'fines_enabled'            => \App\Support\Features::stored('fines'),
            'closures_calendar_enabled' => \App\Support\Features::stored('closures_calendar'),
            'circulation_rules_enabled' => \App\Support\Features::stored('circulation_rules'),
        ];
    }

    /** Fine amounts of the loans tab → the patron type column with the same label (CirculationSettingsController::fieldLabel()). */
    private const FINE_AMOUNT_FIELDS = [
        'daily_fine' => 'multa_giornaliera',
        'fine_max_per_loan' => 'multa_massima_prestito',
        'debt_block_threshold' => 'soglia_blocco_debito',
    ];

    public function updateLoansSettings(Request $request, Response $response, mysqli $db, bool $ensureSchema = true): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        if ($ensureSchema) {
            $repository->ensureTables();
        }

        // Plan §7: a fine amount above FineParameters::MAX_SETTING_CENTS is a
        // typing error, not a policy: the tab is sent back untouched with the
        // field named, before anything below is written.
        if (\App\Support\Permissions::mayConfigure()) {
            foreach (self::FINE_AMOUNT_FIELDS as $amountKey => $column) {
                $raw = isset($data[$amountKey]) && is_scalar($data[$amountKey]) ? (string) $data[$amountKey] : '';
                if (\App\Services\FineParameters::exceedsSettingMax($raw)) {
                    $_SESSION['error_message'] = sprintf(
                        __('Importo non valido per "%1$s": il massimo consentito è %2$s.'),
                        \App\Controllers\CirculationSettingsController::fieldLabel($column),
                        \App\Services\FineParameters::format(\App\Services\FineParameters::MAX_SETTING_CENTS)
                    );
                    return $response->withHeader('Location', url('/admin/settings?tab=loans'))->withStatus(302);
                }
            }
        }

        // Clamp to sane bounds on BOTH ends — a hand-crafted POST must not be
        // able to persist absurd durations/renewals (the UI min/max attributes
        // are advisory; the server is the authority). Note the two zeros differ:
        // max_active_loans_per_user = 0 means "unlimited" (the check is gated by
        // `if ($maxLoans > 0)`), whereas max_renewals = 0 means "no renewals
        // allowed" (renew() blocks when currentRenewals >= maxRenewals, so 0
        // blocks every renewal) — it is NOT "unlimited".
        $loanDurationDays = min(3650, max(1, (int) ($data['loan_duration_days'] ?? 30)));         // 1 day … 10 years
        $pickupExpiryDays = min(30,   max(1, (int) ($data['pickup_expiry_days'] ?? 3)));          // 1 … 30 days (matches the loans-tab input max)
        $pickupReminderDays = min(30, max(0, (int) ($data['pickup_reminder_days'] ?? 2)));        // 0 (off) … 30 days before the pickup deadline
        $cardExpiryWarningDays = min(365, max(0, (int) ($data['card_expiry_warning_days'] ?? 0))); // 0 (off) … 365 days before the card expires
        $maxRenewals      = min(100,  max(0, (int) ($data['max_renewals'] ?? 3)));                // 0 … 100
        $maxActiveLoans   = min(1000, max(0, (int) ($data['max_active_loans_per_user'] ?? 0)));   // 0 (unlimited) … 1000
        $maxLoanDuration  = min(3650, max(1, (int) ($data['max_loan_duration_days'] ?? 90)));     // 1 day … 10 years (reservation-window cap enforced by ReservationsController)
        $autoApprove      = isset($data['auto_approve_requests'])
            && is_scalar($data['auto_approve_requests'])
            && (string) $data['auto_approve_requests'] === '1';
        $sameDayHandover = isset($data['same_day_handover_after_closure'])
            && is_scalar($data['same_day_handover_after_closure'])
            && (string) $data['same_day_handover_after_closure'] === '1';
        $allowMultipleLoansSameBook = isset($data['allow_multiple_loans_same_book'])
            && is_scalar($data['allow_multiple_loans_same_book'])
            && (string) $data['allow_multiple_loans_same_book'] === '1';
        // #360: automatic recall schedule. The same clamps are re-applied at
        // read time by NotificationService::sendLoanRecalls().
        $recallEnabled    = isset($data['recall_auto_enabled'])
            && is_scalar($data['recall_auto_enabled'])
            && (string) $data['recall_auto_enabled'] === '1';
        $recallInterval   = min(365, max(1, (int) ($data['recall_interval_days'] ?? 7)));   // 1 … 365 days
        $recallMaxCount   = min(50,  max(1, (int) ($data['recall_max_count'] ?? 3)));       // 1 … 50 recalls

        $repository->set('loans', 'loan_duration_days', (string) $loanDurationDays);
        $repository->set('loans', 'pickup_expiry_days', (string) $pickupExpiryDays);
        $repository->set('loans', 'pickup_reminder_days', (string) $pickupReminderDays);
        $repository->set('loans', 'card_expiry_warning_days', (string) $cardExpiryWarningDays);
        $repository->set('loans', 'max_renewals', (string) $maxRenewals);
        $repository->set('loans', 'max_active_loans_per_user', (string) $maxActiveLoans);
        $repository->set('loans', 'max_loan_duration_days', (string) $maxLoanDuration);
        $repository->set('loans', 'auto_approve_requests', $autoApprove ? '1' : '0');
        $repository->set('loans', 'allow_multiple_loans_same_book', $allowMultipleLoansSameBook ? '1' : '0');
        $repository->set('loans', 'same_day_handover_after_closure', $sameDayHandover ? '1' : '0');
        $repository->set('loans', 'recall_auto_enabled', $recallEnabled ? '1' : '0');
        $repository->set('loans', 'recall_interval_days', (string) $recallInterval);
        $repository->set('loans', 'recall_max_count', (string) $recallMaxCount);

        // Plan §7: fines and debt block. Amounts accept a decimal comma; an
        // empty or malformed value is stored as '' (= disabled), never coerced
        // into a number the operator did not type. They are money policy:
        // staff may save the rest of this tab, but these keys stay as they
        // are unless an administrator saves them (AdminAuthMiddleware admits
        // staff, so the check is here).
        if (\App\Support\Permissions::mayConfigure()) {
            foreach (array_keys(self::FINE_AMOUNT_FIELDS) as $amountKey) {
                $raw = isset($data[$amountKey]) && is_scalar($data[$amountKey]) ? (string) $data[$amountKey] : '';
                $cents = \App\Services\FineParameters::toCents($raw);
                $repository->set('loans', $amountKey, $cents !== null && $cents > 0 ? \App\Services\FineParameters::centsToDecimal($cents) : '');
            }
            $repository->set('loans', 'fine_grace_days', (string) min(365, max(0, (int) ($data['fine_grace_days'] ?? 0))));
            $fineEmail = isset($data['fine_charged_email']) && is_scalar($data['fine_charged_email'])
                && (string) $data['fine_charged_email'] === '1';
            $repository->set('loans', 'fine_charged_email', $fineEmail ? '1' : '0');
            // The three circulation modules of this tab (patron type rules,
            // closures calendar, fines): library policy, administrators only.
            \App\Support\Features::preserveInherited($repository);
            foreach (['fine_grace_mode' => ['threshold', 'deduct'], 'card_renewal_base' => ['today', 'expiry']] as $key => $allowed) {
                if (isset($data[$key]) && is_string($data[$key]) && in_array($data[$key], $allowed, true)) {
                    $repository->set('loans', $key, $data[$key]);
                }
            }
            $lossWasOn = \App\Support\Features::enabled('loss_penalties');
            $calendarWasOn = \App\Support\Features::enabled('closures_calendar');
            $consultationWasOn = \App\Support\Features::enabled('consultation_only');
            $this->saveFeatureSwitches($repository, $data, \App\Support\Features::LOANS_TAB);
            $this->refreshConsultationAvailability($db, $consultationWasOn);
            if (!$lossWasOn && \App\Support\Features::enabled('loss_penalties')) {
                $repository->set('loans', 'legacy_penalties_backfilled', '0');
            }
            // The calendar switched on applies its closures at once: a pending
            // pickup whose deadline now falls on a closed day moves to the
            // next open day, as when the calendar itself is saved.
            if (\App\Support\Features::enabled('closures_calendar') !== $calendarWasOn) {
                \App\Support\LibraryCalendar::reset();
                try {
                    \App\Support\LibraryCalendar::bumpRevision($db);
                } catch (\Throwable $e) {
                    \App\Support\SecureLogger::warning('Calendar: revision not recorded: ' . $e->getMessage());
                }
                if (!\App\Support\LibraryCalendar::extendDueDatesAfterSave($db)) {
                    $_SESSION['error_message'] = __('Il calendario è salvato, ma alcune scadenze dei prestiti non sono state ancora spostate: lo farà la prossima manutenzione automatica.');
                }
                try {
                    \App\Support\LibraryCalendar::extendPickupDeadlines($db);
                } catch (\Throwable $e) {
                    \App\Support\SecureLogger::warning('Calendar: pickup deadlines not extended: ' . $e->getMessage());
                }
            }
        }

        // App timezone: DateHelper computes the loan clock ("today"/"now") from
        // this. Validate against the canonical identifier list — an invalid or
        // missing value leaves the stored setting untouched (the DateHelper
        // fallback ladder keeps working either way).
        $timezone = isset($data['app_timezone']) && is_scalar($data['app_timezone'])
            ? trim((string) $data['app_timezone'])
            : '';
        if ($timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            \App\Support\ConfigStore::set('app.timezone', $timezone);
        }

        $_SESSION['success_message'] = __('Impostazioni prestiti aggiornate correttamente.');
        return $response->withHeader('Location', url('/admin/settings?tab=loans'))->withStatus(302);
    }

    /**
     * Save Settings → Modules. Switching a module off hides it everywhere, so
     * it is library policy: AdminAuthMiddleware admits staff, the check is
     * here, as for the other policy settings.
     */
    public function updateModules(Request $request, Response $response, mysqli $db, bool $ensureSchema = true): Response
    {
        if (!\App\Support\Permissions::mayConfigure()) {
            $_SESSION['error_message'] = __('Accesso negato. Permessi insufficienti.');
            return $this->redirect($response, '/admin/settings');
        }
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware

        $repository = new SettingsRepository($db);
        if ($ensureSchema) {
            $repository->ensureTables();
        }
        \App\Support\Features::preserveInherited($repository);
        $this->saveFeatureSwitches($repository, $data, \App\Support\Features::MODULES_TAB);
        $retention = filter_var($data['attendance_retention_days'] ?? null, FILTER_VALIDATE_INT);
        if ($retention !== false && $retention >= 0) {
            $days = min(\App\Models\AttendanceRepository::MAX_RETENTION_DAYS, $retention);
            $repository->set('attendance', 'retention_days', (string) $days);
        }

        $_SESSION['success_message'] = __('Moduli aggiornati correttamente.');
        return $this->redirect($response, '/admin/settings?tab=modules');
    }

    /**
     * The consultation-only switch decides which copies count as available
     * (CirculationPolicy::lendableCopySql()). When its effective value
     * changed, the stored availability of the books that have such a copy,
     * the only ones whose count moves, is recalculated at once.
     */
    private function refreshConsultationAvailability(mysqli $db, bool $wasOn): void
    {
        if (\App\Support\Features::enabled('consultation_only') === $wasOn) {
            return;
        }
        try {
            $result = $db->query("SELECT DISTINCT c.libro_id FROM copie c JOIN libri l ON l.id = c.libro_id AND l.deleted_at IS NULL WHERE c.solo_consultazione = 1");
            if (!$result instanceof \mysqli_result) {
                return;
            }
            $integrity = new \App\Support\DataIntegrity($db);
            foreach ($result->fetch_all(MYSQLI_NUM) as [$bookId]) {
                $integrity->recalculateBookAvailability((int) $bookId, insideTransaction: \App\Support\DbAtomic::inTransaction($db));
            }
        } catch (\Throwable $e) {
            if (\App\Support\DbAtomic::inTransaction($db)) {
                throw $e;
            }
            \App\Support\SecureLogger::warning('Consultation availability not recalculated: ' . $e->getMessage());
        }
    }

    /**
     * Write features.<key> for each of $keys from the checkbox feature_<key>
     * (absent = off). SettingsRepository::set() drops the ConfigStore cache,
     * so the next request already reads the new value.
     *
     * @param array<mixed> $data
     * @param list<string> $keys
     */
    private function saveFeatureSwitches(SettingsRepository $repository, array $data, array $keys): void
    {
        foreach ($keys as $key) {
            $field = 'feature_' . $key;
            // Old pages/API clients do not know the new controls: absence preserves them.
            if ((isset(\App\Support\Features::INHERITED[$key]) || $key === 'attendance_retention') && !array_key_exists($field, $data)) {
                continue;
            }
            $on = isset($data[$field]) && is_scalar($data[$field]) && (string) $data[$field] === '1';
            $repository->set('features', $key, $on ? '1' : '0');
        }
    }

    /** A 302 back to an admin path inside the application. */
    private function redirect(Response $response, string $location): Response
    {
        // BasePathMiddleware already prefixes a Location that starts with "/";
        // url() states the base path here too, and both skip a path that
        // already carries it, so the two never add it twice.
        return $response->withHeader('Location', url($location))->withStatus(302);
    }
}
