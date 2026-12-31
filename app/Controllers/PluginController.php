<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\PluginManager;
use App\Support\HtmlHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Plugin Controller
 *
 * Handles plugin management: listing, installation, activation, deactivation, and uninstallation
 */
class PluginController
{
    private PluginManager $pluginManager;
    private const GOODLIB_DEFAULT_DOMAINS = [
        'zlib_domain' => '1lib.sk',
    ];

    public function __construct(PluginManager $pluginManager)
    {
        $this->pluginManager = $pluginManager;
    }

    /**
     * Show plugins list page
     */
    public function index(Request $request, Response $response): Response
    {
        // Check authorization
        if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
            // 302 (not 403): a 403 with a Location header is NOT followed by the
            // browser, so the intended bounce to the dashboard never happened.
            return $response->withHeader('Location', url('/admin/dashboard'))->withStatus(302);
        }

        $plugins = $this->pluginManager->getAllPlugins();
        $pluginSettings = [];
        // Which plugins expose a settings page (so the list can show a generic
        // "Impostazioni" button for ANY such plugin, not just a hardcoded few —
        // otherwise e.g. the Mobile API gate is unreachable from the UI).
        $pluginHasSettings = [];
        foreach ($plugins as $plugin) {
            $settings = $this->pluginManager->getSettings((int) $plugin['id']);

            // Settings-page detection: only meaningful for active plugins (the
            // instance must be loaded). Mirror the settings-route guard.
            $hasSettingsPage = false;
            if (!empty($plugin['is_active'])) {
                try {
                    $instance = $this->pluginManager->getPluginInstance((int) $plugin['id']);
                    if ($instance !== null
                        && is_callable([$instance, 'hasSettingsPage'])
                        && $instance->hasSettingsPage()
                        && is_callable([$instance, 'getSettingsViewPath'])
                    ) {
                        // Mirror settingsPage()'s guard exactly: a declared view
                        // path that doesn't exist on disk must NOT surface a button
                        // (the click would 404).
                        $viewPath = $instance->getSettingsViewPath();
                        $hasSettingsPage = is_string($viewPath) && is_file($viewPath);
                    }
                } catch (\Throwable $e) {
                    $hasSettingsPage = false;
                }
            }
            $pluginHasSettings[$plugin['id']] = $hasSettingsPage;

            // Handle Google Books API key
            if (array_key_exists('google_books_api_key', $settings)) {
                $settings['google_books_api_key_exists'] = $settings['google_books_api_key'] !== '';
                unset($settings['google_books_api_key']);
            }

            // Handle API Book Scraper settings - never expose the actual API key
            if ($plugin['name'] === 'api-book-scraper' && array_key_exists('api_key', $settings)) {
                $settings['api_key_exists'] = $settings['api_key'] !== '' && $settings['api_key'] !== '••••••••';
                $settings['api_key'] = $settings['api_key_exists'] ? '••••••••' : '';
            }

            // Redact Discogs token — never expose to template
            if ($plugin['name'] === 'discogs' && array_key_exists('api_token', $settings)) {
                $settings['api_token_exists'] = $settings['api_token'] !== '';
                $settings['api_token'] = '';
            }

            // Redact the OpenID Connect client secret — never expose to template
            if ($plugin['name'] === 'oidc-login') {
                unset($settings['client_secret']);
            }

            $pluginSettings[$plugin['id']] = $settings;
        }

        // Render view
        ob_start();
        require __DIR__ . '/../Views/admin/plugins.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Handle plugin upload and installation
     */
    public function upload(Request $request, Response $response): Response
    {
        try {
            // Check authorization
            if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Non autorizzato.')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }

            // CSRF validated by CsrfMiddleware
            $uploadedFiles = $request->getUploadedFiles();

            if (!isset($uploadedFiles['plugin_file'])) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('File non trovato nell\'upload.')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $uploadError = $uploadedFiles['plugin_file']->getError();
            if ($uploadError !== UPLOAD_ERR_OK) {
                error_log("[Plugin Upload] Upload error code: $uploadError");
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Errore durante il caricamento del file (code: %s).', $uploadError)
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $uploadedFile = $uploadedFiles['plugin_file'];

            // Validate file type
            // PSR-7 allows a missing client filename (null).
            $filename = (string) ($uploadedFile->getClientFilename() ?? '');
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

            if ($extension !== 'zip') {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Solo file ZIP sono accettati.')
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Save uploaded file temporarily
            $uploadsDir = __DIR__ . '/../../storage/uploads/plugins';
            if (!is_dir($uploadsDir)) {
                mkdir($uploadsDir, 0755, true);
            }

            $tempPath = $uploadsDir . '/' . uniqid('plugin_', true) . '.zip';
            $uploadedFile->moveTo($tempPath);

            // Install plugin
            $result = $this->pluginManager->installFromZip($tempPath);

            // Delete temporary file
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }

            $response->getBody()->write(json_encode($result));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            error_log("[Plugin Upload] Exception: " . $e->getMessage());
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Errore interno: %s', $e->getMessage())
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Activate a plugin
     */
    public function activate(Request $request, Response $response, array $args): Response
    {
        // Check authorization
        if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Non autorizzato.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        // CSRF validated by CsrfMiddleware
        $pluginId = (int) $args['id'];
        $result = $this->pluginManager->activatePlugin($pluginId);

        $response->getBody()->write(json_encode($result));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Deactivate a plugin
     */
    public function deactivate(Request $request, Response $response, array $args): Response
    {
        // Check authorization
        if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Non autorizzato.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        // CSRF validated by CsrfMiddleware
        $pluginId = (int) $args['id'];
        $result = $this->pluginManager->deactivatePlugin($pluginId);

        $response->getBody()->write(json_encode($result));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Uninstall a plugin
     */
    public function uninstall(Request $request, Response $response, array $args): Response
    {
        // Check authorization
        if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Non autorizzato.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        // CSRF validated by CsrfMiddleware
        $pluginId = (int) $args['id'];
        $result = $this->pluginManager->uninstallPlugin($pluginId);

        $response->getBody()->write(json_encode($result));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function settingsPage(Request $request, Response $response, array $args): Response
    {
        if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
            return $response->withStatus(403);
        }

        $pluginId = (int) $args['id'];
        $plugin = $this->pluginManager->getPlugin($pluginId);
        if (!$plugin) {
            return $response->withStatus(404);
        }

        $pluginInstance = $this->pluginManager->getPluginInstance($pluginId);
        try {
            $hasSettingsPage = $pluginInstance !== null
                && is_callable([$pluginInstance, 'hasSettingsPage'])
                && $pluginInstance->hasSettingsPage();
        } catch (\BadMethodCallException) {
            // A wrapper with __call() is callable for any name and throws when
            // its plugin has no such method.
            $hasSettingsPage = false;
        }
        if ($pluginInstance === null || !$hasSettingsPage) {
            return $response->withStatus(404);
        }

        if (!is_callable([$pluginInstance, 'getSettingsViewPath'])) {
            return $response->withStatus(404);
        }

        $settingsViewPath = $pluginInstance->getSettingsViewPath();
        if (!is_string($settingsViewPath) || !is_file($settingsViewPath)) {
            return $response->withStatus(404);
        }

        if (!isset($GLOBALS['plugins'])) {
            $GLOBALS['plugins'] = [];
        }
        $GLOBALS['plugins'][$plugin['name']] = $pluginInstance;

        ob_start();
        require $settingsViewPath;
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Update plugin settings (limited to supported plugins)
     */
    public function updateSettings(Request $request, Response $response, array $args): Response
    {
        if (!isset($_SESSION['user']) || $_SESSION['user']['tipo_utente'] !== 'admin') {
            error_log('[PluginController] Unauthorized access attempt');
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Non autorizzato.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        // CSRF validated by CsrfMiddleware
        $body = $request->getParsedBody();

        $pluginId = (int) $args['id'];

        $plugin = $this->pluginManager->getPlugin($pluginId);

        if (!$plugin) {
            error_log('[PluginController] Plugin not found: ' . $pluginId);
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Plugin non trovato.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        // Self-rendering settings pages (e.g. Mobile API) post flat form fields and
        // handle their OWN POST inside the view — CSRF, persistence via the plugin's
        // saveSettings(), success message, re-render. The legacy AJAX handlers below
        // require a nested `settings` payload; when it's absent, this is such a
        // self-handling form, so render the settings page (which runs that logic)
        // instead of falling through to "questo plugin non supporta impostazioni".
        if (!is_array($body) || !array_key_exists('settings', $body)) {
            return $this->settingsPage($request, $response, $args);
        }

        $settings = $body['settings'] ?? [];
        if (!is_array($settings)) {
            error_log('[PluginController] Invalid settings format');
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Formato impostazioni non valido.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Handle settings based on plugin type
        if ($plugin['name'] === 'open-library') {
            // Open Library: Google Books API key
            $apiKey = trim((string) ($settings['google_books_api_key'] ?? ''));
            $apiKeyLength = strlen($apiKey);

            if (!$this->pluginManager->setSetting($pluginId, 'google_books_api_key', $apiKey, false)) {
                \App\Support\SecureLogger::error('[PluginController] Google Books API key not saved for plugin ' . $pluginId);
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Errore nel salvataggio delle impostazioni.'),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => $apiKey !== ''
                    ? __('Chiave Google Books salvata correttamente.')
                    : __('Chiave Google Books rimossa.'),
                'data' => [
                    'google_books_api_key' => $apiKey !== '' ? 'saved' : 'removed',
                    'key_length' => $apiKeyLength
                ]
            ]));
        } elseif ($plugin['name'] === 'api-book-scraper') {
            // Through the plugin's own saveSettings(): it is the single place that
            // refuses enabling without an endpoint and a key, saves in one
            // transaction and re-registers the hooks. Writing each value with
            // setSetting() here skipped all three, so the "Configura API" modal
            // could enable a plugin with no endpoint — or no key at all — and
            // report success while registerHooks() registered nothing.
            $apiEndpoint = trim((string) ($settings['api_endpoint'] ?? ''));
            $apiKey = trim((string) ($settings['api_key'] ?? ''));
            $timeout = max(5, min(60, (int) ($settings['timeout'] ?? 10)));
            $enabled = isset($settings['enabled']) && $settings['enabled'] === '1';

            $toSave = ['api_endpoint' => $apiEndpoint, 'timeout' => (string) $timeout, 'enabled' => $enabled ? '1' : '0'];
            // A blank key keeps the stored one: the modal clears the key input on
            // open and tells the admin that blank means "keep the existing key".
            if ($apiKey !== '') {
                $toSave['api_key'] = $apiKey;
            }

            $instance = $this->pluginManager->getPluginInstance($pluginId);
            if ($instance === null || !is_callable([$instance, 'saveSettings'])) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Errore nel salvataggio delle impostazioni.'),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }
            try {
                $saved = $instance->saveSettings($toSave);
            } catch (\InvalidArgumentException $e) {
                // The input itself cannot be saved. The message is the plugin's
                // own translated reason — a missing value or a malformed URL.
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => $e->getMessage(),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(422);
            } catch (\Throwable $e) {
                // A database or hook failure: saveSettings() already rolled back.
                \App\Support\SecureLogger::error('[PluginController] api-book-scraper settings save failed: ' . $e->getMessage());
                $saved = false;
            }
            if (!$saved) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => __('Errore nel salvataggio delle impostazioni.'),
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Impostazioni API Book Scraper salvate correttamente.'),
                'data' => [
                    'api_endpoint' => $apiEndpoint !== '' ? 'saved' : 'empty',
                    'api_key' => $apiKey !== '' ? 'saved' : 'preserved',
                    'timeout' => $timeout,
                    'enabled' => $enabled
                ]
            ]));
        } elseif ($plugin['name'] === 'z39-server') {
            // Z39.50/SRU Integration settings
            // Note: Use 'server_enabled' key to match DEFAULT_SETTINGS in Z39ServerPlugin
            // Form may send 'enable_server' for backwards compatibility - accept both
            $enableServer = (isset($settings['server_enabled']) && $settings['server_enabled'] === '1')
                         || (isset($settings['enable_server']) && $settings['enable_server'] === '1');
            $enableClient = isset($settings['enable_client']) && $settings['enable_client'] === '1';
            $servers = $settings['servers'] ?? '[]';

            // Validate JSON and decode once for reuse
            $decoded = [];
            if (is_string($servers)) {
                $decoded = json_decode($servers, true);
                // Validate: must be array and no JSON errors
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                    $servers = '[]';
                    $decoded = [];
                }
            } elseif (is_array($servers)) {
                $decoded = $servers;
                $servers = json_encode($servers);
            } else {
                $servers = '[]';
            }

            // Save with correct key name and value format matching Z39ServerPlugin::DEFAULT_SETTINGS
            // IMPORTANT: endpoint.php checks for 'true'/'false' strings, not '1'/'0'
            // The endpoint is up while EITHER of the two historical keys is
            // truthy (installs before 0.9.7 hold enable_server='1' from the
            // installer): write both, or unchecking the box changes nothing.
            // All four in one unit: setSetting() refuses to store a value in
            // clear when no encryption key is configured, and reporting
            // success then left the SRU server the admin had switched off
            // answering. A failure on a later key must not leave the switch
            // half-written either.
            $saved = $this->pluginManager->setSettingsAtomic($pluginId, [
                'server_enabled' => $enableServer ? 'true' : 'false',
                'enable_server' => $enableServer ? '1' : '0',
                'enable_client' => $enableClient ? '1' : '0',
                'servers' => $servers,
            ], true);
            if (!$saved) {
                \App\Support\SecureLogger::error('[PluginController] Z39.50 settings not saved for plugin ' . $pluginId);
                return $this->settingsNotSavedResponse($response);
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Impostazioni Z39.50 salvate correttamente.'),
                'data' => [
                    'server_enabled' => $enableServer ? 'true' : 'false',
                    'enable_client' => $enableClient,
                    'servers_count' => count($decoded)
                ]
            ]));
        } elseif ($plugin['name'] === 'goodlib') {
            // GoodLib: validate domains first, then persist everything
            $boolKeys = ['archive_enabled', 'zlib_enabled', 'gutenberg_enabled', 'show_frontend', 'show_admin'];
            $normalizedDomains = [];

            foreach (self::GOODLIB_DEFAULT_DOMAINS as $domainKey => $defaultDomain) {
                if (isset($settings[$domainKey])) {
                    $domain = self::normalizeGoodLibDomain((string) $settings[$domainKey], $defaultDomain);
                    if ($domain === null) {
                        $response->getBody()->write(json_encode([
                            'success' => false,
                            'message' => __('Dominio non valido. Inserisci solo host o host:porta, senza percorsi.')
                        ]));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                    $normalizedDomains[$domainKey] = $domain;
                }
            }

            // All validated — now persist, as one unit: a failure on a later
            // key used to leave the flags written before it in place.
            $toSave = [];
            foreach ($boolKeys as $key) {
                // The form sends every switch, on or off. One it does not send
                // is one it does not show (a page opened before an update).
                if (isset($settings[$key])) {
                    $toSave[$key] = $settings[$key] === '1' ? '1' : '0';
                }
            }
            foreach ($normalizedDomains as $domainKey => $domain) {
                $toSave[$domainKey] = $domain;
            }

            if (!$this->pluginManager->setSettingsAtomic($pluginId, $toSave, true)) {
                return $this->settingsNotSavedResponse($response);
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Impostazioni GoodLib salvate correttamente.'),
                'data' => $normalizedDomains,
            ]));
        } elseif ($plugin['name'] === 'discogs') {
            // Discogs: personal access token
            $apiToken = trim((string) ($settings['api_token'] ?? ''));

            $saved = $this->pluginManager->setSetting($pluginId, 'api_token', $apiToken, true);
            if (!$saved) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => __('Errore durante il salvataggio.')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __('Impostazioni Discogs salvate correttamente.'),
                'data' => [
                    'has_token' => $apiToken !== ''
                ]
            ]));
        } else {
            // Plugin not supported
            error_log('[PluginController] Plugin does not support settings: ' . $plugin['name']);
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __('Questo plugin non supporta impostazioni personalizzate.')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    private static function normalizeGoodLibDomain(string $value, string $defaultDomain): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return $defaultDomain;
        }

        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://' . $value;
        }

        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }

        $host = strtolower(trim((string) $parts['host']));
        if (
            $host === ''
            || !preg_match(
                '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/i',
                $host
            )
        ) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return $host . $port;
    }

    /**
     * The answer to a settings save that wrote nothing (PluginManager::
     * setSettingsAtomic() rolled back). It names the encryption key only when
     * the key is what is missing: with a key configured the cause is a failed
     * database write, which is in the log, and pointing the administrator at
     * the key would send them to check the wrong thing.
     */
    private function settingsNotSavedResponse(Response $response): Response
    {
        $message = $this->pluginManager->hasEncryptionKey()
            ? __('Impostazioni non salvate, nessuna modifica è stata applicata. Il dettaglio dell\'errore è nel log dell\'applicazione.')
            : __('Impostazioni non salvate, nessuna modifica è stata applicata. Verifica che PLUGIN_ENCRYPTION_KEY o APP_KEY sia impostata nel file .env.');
        $response->getBody()->write((string) json_encode([
            'success' => false,
            'message' => $message,
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
    }
}
