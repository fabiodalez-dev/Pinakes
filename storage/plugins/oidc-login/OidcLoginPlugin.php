<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Plugins\OidcLogin\AccountLinker;
use App\Plugins\OidcLogin\FlowStore;
use App\Plugins\OidcLogin\GroupRoles;
use App\Plugins\OidcLogin\IdTokenVerifier;
use App\Plugins\OidcLogin\LinkNotice;
use App\Plugins\OidcLogin\OidcException;
use App\Plugins\OidcLogin\ProviderClient;
use App\Plugins\OidcLogin\UrlPolicy;
use App\Support\AfterResponse;
use App\Support\HookManager;
use App\Support\Hooks;
use App\Support\HtmlHelper;
use App\Support\Log;
use App\Support\PluginManager;
use App\Support\RouteTranslator;
use App\Support\SafeRedirect;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Sign in through an OpenID Connect provider (issue #98), next to the password.
 *
 * Authorization code flow with PKCE. The password form is never touched: a
 * wrong setting here can only make this button fail.
 */
class OidcLoginPlugin
{
    private const NAME = 'oidc-login';
    /** Literal paths, like the public routes of the other bundled plugins. PrivateModeMiddleware lists the first two. */
    private const PATH_START = '/auth/oidc/start';
    private const PATH_CALLBACK = '/auth/oidc/callback';
    private const PATH_LINK = '/auth/oidc/link';
    private const PATH_UNLINK = '/auth/oidc/unlink';

    /** The ID token of this session and the provider that issued it, for that provider's sign-out page. */
    private const SESSION_ID_TOKEN = 'oidc_id_token';
    /** Outcome to show in the profile card: ['ok' => bool, 'code' => string]. */
    private const SESSION_NOTICE = 'oidc_notice';

    /**
     * Plugin setting that changes with every save and every activation, and is
     * empty while the plugin is off. A sign-in locks it before it writes
     * anything: one that started with other settings writes nothing.
     */
    private const REVISION = 'revision';

    private const HOOKS = [
        'app.routes.register' => 'registerRoutes',
        'login.form.after' => 'renderLoginButton',
        'login.error.message' => 'loginErrorMessage',
        'login.success' => 'forgetProviderSession',
        'logout.response' => 'logoutResponse',
        'profile.security.sections' => 'renderProfileCard',
        'user.form.permissions' => 'showPutAside',
        'user.type.changed' => 'typeChangedByHand',
        'user.permissions.waiting' => 'keepPutAside',
        'password.reset.form' => 'renderResetOption',
        'password.reset' => 'unlinkOnReset',
    ];

    private const DEFAULTS = [
        'issuer' => '',
        'client_id' => '',
        'client_secret' => '',
        'button_label' => '',
        'scopes' => 'openid profile email',
        'link_by_email' => '0',
        'create_users' => '0',
        'groups_claim' => 'groups',
        'groups_standard' => '',
        'groups_premium' => '',
        'groups_staff' => '',
        'groups_admin' => '',
        'allow_admin' => '0',
        'on_group_loss' => 'revert',
        'provider_logout' => '0',
    ];

    private ?int $pluginId = null;

    public function __construct(private readonly mysqli $db, private readonly HookManager $hookManager)
    {
    }

    public function setPluginId(int $pluginId): void
    {
        $this->pluginId = $pluginId;
    }

    // ─── Lifecycle ──────────────────────────────────────────────────────────

    public function onInstall(): void
    {
        $this->requireSchema($this->ensureSchema());
    }

    public function onActivate(): void
    {
        $this->requireSchema($this->ensureSchema());
        $pluginId = $this->pluginId();
        \App\Support\DbAtomic::run($this->db, function () use ($pluginId): void {
            $wasOff = !$this->lockActive();
            // A revision that outlived the plugin: it went off without
            // onDeactivate(), because its files were missing. PluginManager
            // does that; what was left undone is done now.
            $interrupted = $wasOff && $this->revision(true) !== '';
            $this->setActive(true);
            $this->deleteHooks($pluginId);
            $this->setRevision(true);
            $linker = new AccountLinker($this->db);
            if ($interrupted && $this->getSettings()['on_group_loss'] !== 'keep') {
                $linker->withdrawExcept([]);
            }
            if ($wasOff) {
                $linker->distrustRecovered();
            }
            $stmt = $this->db->prepare(
                'INSERT INTO plugin_hooks (plugin_id, hook_name, callback_class, callback_method, priority, is_active, created_at)
                 VALUES (?, ?, ?, ?, 10, 1, NOW())'
            );
            foreach (self::HOOKS as $hook => $method) {
                $class = self::class;
                $stmt->bind_param('isss', $pluginId, $hook, $class, $method);
                $stmt->execute();
            }
            $stmt->close();
        }, 'OidcLogin::onActivate');
    }

    /**
     * Settings and links stay: turning the plugin on again finds them. The
     * user types given by the groups do not, unless the setting says to keep
     * them: nobody would take them back any more. A sign-in still on its way
     * is refused, or it would give them again.
     *
     * While the plugin is off, a password reset cannot offer to unlink:
     * distrustRecovered() makes up for it when the plugin is turned on again.
     */
    public function onDeactivate(): void
    {
        $pluginId = $this->pluginId();
        \App\Support\DbAtomic::run($this->db, function () use ($pluginId): void {
            $this->setActive(false);
            $this->setRevision(false);
            // Read only now, that nobody can save another choice.
            if ($this->getSettings()['on_group_loss'] !== 'keep') {
                (new AccountLinker($this->db))->withdrawExcept([]);
            }
            (new AccountLinker($this->db))->rememberPasswords();
            $this->deleteHooks($pluginId);
        }, 'OidcLogin::onDeactivate');
    }

    /**
     * The links stay on purpose: losing them would lock out, after a
     * reinstallation, whoever has always signed in through the provider.
     */
    public function onUninstall(): void
    {
    }

    /** @return list<string> */
    public function expectedTables(): array
    {
        return ['oidc_identities', 'oidc_accounts'];
    }

    /**
     * Idempotent.
     *
     * issuer and subject are VARBINARY: they are compared byte by byte, while a
     * text collation takes "Anna" for "anna" and would let one person of the
     * provider into the account of another.
     *
     * oidc_accounts is apart from the links because it outlives them: what an
     * account was before its groups raised it, and that its owner unlinked it.
     *
     * @return array{created: list<string>, failed: list<string>}
     */
    public function ensureSchema(): array
    {
        $tables = [
            'oidc_identities' => "CREATE TABLE IF NOT EXISTS oidc_identities (
                id INT NOT NULL AUTO_INCREMENT,
                user_id INT NOT NULL,
                issuer VARBINARY(255) NOT NULL,
                subject VARBINARY(255) NOT NULL,
                linked_by ENUM('owner','email','created','unconfirmed') NOT NULL COMMENT 'unconfirmed: opens nothing until the owner links again',
                password_mark CHAR(64) DEFAULT NULL COMMENT 'digest of the password hash at the last sign-in through the link, or when the plugin was turned off',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_login_at DATETIME DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_oidc_identity (issuer, subject),
                UNIQUE KEY uq_oidc_user_issuer (user_id, issuer),
                CONSTRAINT fk_oidc_identities_user FOREIGN KEY (user_id) REFERENCES utenti (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'oidc_accounts' => "CREATE TABLE IF NOT EXISTS oidc_accounts (
                user_id INT NOT NULL,
                granted_role ENUM('standard','premium','staff','admin') DEFAULT NULL COMMENT 'user type given by a group of the provider',
                own_role ENUM('standard','premium','staff','admin') DEFAULT NULL COMMENT 'user type before that',
                own_ruolo_id INT DEFAULT NULL COMMENT 'custom role put aside while staff or administrator',
                own_digital TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'digital access put aside with it',
                unlinks INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'times the owner unlinked the account',
                PRIMARY KEY (user_id),
                CONSTRAINT fk_oidc_accounts_user FOREIGN KEY (user_id) REFERENCES utenti (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        $result = ['created' => [], 'failed' => []];
        foreach ($tables as $table => $sql) {
            try {
                $done = $this->db->query($sql) !== false;
            } catch (\Throwable $e) {
                SecureLogger::error('[OidcLogin] CREATE TABLE failed: ' . $e->getMessage());
                $done = false;
            }
            $result[$done ? 'created' : 'failed'][] = $table;
        }
        return $result;
    }

    /** @param array{created: list<string>, failed: list<string>} $result */
    private function requireSchema(array $result): void
    {
        if ($result['failed'] !== []) {
            throw new \RuntimeException('[OidcLogin] schema failed for: ' . implode(', ', $result['failed']));
        }
    }

    private function deleteHooks(int $pluginId): void
    {
        $stmt = $this->db->prepare('DELETE FROM plugin_hooks WHERE plugin_id = ?');
        $stmt->bind_param('i', $pluginId);
        $stmt->execute();
        $stmt->close();
    }

    private function setRevision(bool $active): void
    {
        $pluginId = $this->pluginId();
        $key = self::REVISION;
        $value = $active ? bin2hex(random_bytes(8)) : '';
        // Not through PluginManager: it encrypts, and activation must not need the key.
        $stmt = $this->db->prepare(
            'INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES (?, ?, ?, 0, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
        );
        $stmt->bind_param('iss', $pluginId, $key, $value);
        $stmt->execute();
        $stmt->close();
    }

    /** @param bool $lock keep it as it is until the end of the transaction */
    private function revision(bool $lock = false): string
    {
        $pluginId = $this->pluginId();
        $key = self::REVISION;
        $stmt = $this->db->prepare('SELECT setting_value FROM plugin_settings WHERE plugin_id = ? AND setting_key = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $stmt->bind_param('is', $pluginId, $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (string) ($row['setting_value'] ?? '');
    }

    /** The linker of a request that works with the settings of $revision. */
    public function linkerFor(string $revision): AccountLinker
    {
        return new AccountLinker($this->db, function () use ($revision): void {
            if ($revision === '' || $this->revision(true) !== $revision) {
                throw new OidcException(OidcException::STATE, 'the settings changed during the sign-in');
            }
        });
    }

    /** HookManager builds the plugin without setPluginId(): look the id up. */
    private function pluginId(): int
    {
        if ($this->pluginId === null) {
            $row = $this->db->query("SELECT id FROM plugins WHERE name = '" . self::NAME . "' LIMIT 1")->fetch_assoc();
            if (!is_array($row)) {
                throw new \RuntimeException('[OidcLogin] plugin not registered');
            }
            $this->pluginId = (int) $row['id'];
        }
        return $this->pluginId;
    }

    /**
     * Whether the plugin is on, and nobody turns it on or off or saves its
     * settings until the end of the transaction. All three take this row first.
     */
    private function lockActive(): bool
    {
        $row = $this->db->query('SELECT is_active FROM plugins WHERE id = ' . $this->pluginId() . ' FOR UPDATE')->fetch_assoc();
        return (int) ($row['is_active'] ?? 0) === 1;
    }

    /**
     * PluginManager writes the same after onActivate() and onDeactivate().
     * Here it is one act with the revision, the hooks and the user types: a
     * request that dies in between leaves the plugin on or off, not half way.
     */
    private function setActive(bool $active): void
    {
        $this->lockActive();
        $this->db->query('UPDATE plugins SET activated_at = ' . ($active ? 'IF(is_active = 1, activated_at, NOW())' : 'NULL') . ', is_active = ' . ($active ? '1' : '0') . ' WHERE id = ' . $this->pluginId());
    }

    // ─── Settings ───────────────────────────────────────────────────────────

    public function hasSettingsPage(): bool
    {
        return true;
    }

    public function getSettingsViewPath(): string
    {
        return __DIR__ . '/views/settings.php';
    }

    /** @return array<string, string> */
    public function getSettings(): array
    {
        $stored = (new PluginManager($this->db, $this->hookManager))->getSettings($this->pluginId());
        return array_map('strval', array_intersect_key($stored, self::DEFAULTS)) + self::DEFAULTS;
    }

    /**
     * Check and store what the settings form sent.
     *
     * @param array<string, mixed> $input
     * @return string|null the error to show, null when saved
     */
    public function saveSettings(array $input): ?string
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        // Before the settings, as in authorizationUrl().
        $seen = $this->revision();
        $old = $this->getSettings();

        $issuer = ProviderClient::issuerFromInput($text('issuer'));
        if ($issuer !== '' && (!UrlPolicy::allows($issuer, self::appIsLocal()) || str_contains($issuer, '?') || strlen($issuer) > 255)) {
            return __("L'indirizzo del provider non è valido: deve iniziare con https:// e non contenere credenziali o parametri.");
        }
        $clientId = $text('client_id');
        if (strlen($clientId) > 255 || preg_match('/^[\x21-\x7E]*$/D', $clientId) !== 1) {
            return __('Il client ID non è valido.');
        }
        $secret = $text('client_secret');
        if (strlen($secret) > 1024) {
            return __('Il client secret non è valido.');
        }
        if (!empty($input['client_secret_clear'])) {
            $secret = '';
        } elseif ($secret === '') {
            // The stored secret belongs to the provider it was given for: never
            // send it to another one.
            if ($old['client_secret'] !== '' && rtrim($issuer, '/') !== rtrim($old['issuer'], '/')) {
                return __("Hai cambiato l'indirizzo del provider: inserisci di nuovo il client secret, oppure rimuovilo.");
            }
            $secret = $old['client_secret'];
        }
        $scopes = array_values(array_unique(preg_split('/\s+/', $text('scopes'), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        if (!in_array('openid', $scopes, true)) {
            array_unshift($scopes, 'openid');
        }
        $scopes = implode(' ', $scopes);
        if (strlen($scopes) > 500 || preg_match('/^[\x20\x21\x23-\x5B\x5D-\x7E]+$/D', $scopes) !== 1) {
            return __('Gli scope non sono validi.');
        }
        $groupsClaim = $text('groups_claim') !== '' ? $text('groups_claim') : self::DEFAULTS['groups_claim'];
        if (preg_match('/^[A-Za-z0-9_.:\/-]{1,200}$/D', $groupsClaim) !== 1) {
            return __('Il nome del campo dei gruppi non è valido.');
        }

        $values = [
            'issuer' => $issuer,
            'client_id' => $clientId,
            'client_secret' => $secret,
            'button_label' => mb_substr($text('button_label'), 0, 60, 'UTF-8'),
            'scopes' => $scopes,
            'groups_claim' => $groupsClaim,
            'on_group_loss' => $text('on_group_loss') === 'keep' ? 'keep' : 'revert',
        ];
        foreach (['link_by_email', 'create_users', 'allow_admin', 'provider_logout'] as $switch) {
            $values[$switch] = empty($input[$switch]) ? '0' : '1';
        }
        foreach (['standard', 'premium', 'staff', 'admin'] as $role) {
            $groups = self::lines($text('groups_' . $role));
            $values['groups_' . $role] = implode("\n", $groups);
        }

        $manager = new PluginManager($this->db, $this->hookManager);
        if (!$manager->hasEncryptionKey()) {
            return __('Impostazioni non salvate: manca la chiave di cifratura. Imposta PLUGIN_ENCRYPTION_KEY nel file .env.');
        }
        // One act: were the new settings stored while the old types stayed, the
        // next save would find nothing changed and leave them for good.
        try {
            \App\Support\DbAtomic::run($this->db, function () use ($manager, $values, $issuer, $old, $seen): void {
                $active = $this->lockActive();
                // $old decides below which types go: it must be what is replaced.
                if ($this->revision(true) !== $seen) {
                    throw new OidcException(OidcException::STATE, 'the settings changed while these were being saved');
                }
                $this->setRevision($active);
                if (!$manager->setSettingsAtomic($this->pluginId(), $values)) {
                    throw new \RuntimeException('settings not stored');
                }
                if ($values['on_group_loss'] !== 'keep') {
                    (new AccountLinker($this->db))->withdrawExcept(
                        // While the plugin is off no group gives anything.
                        $active && rtrim($issuer, '/') === rtrim($old['issuer'], '/') ? self::givenTypes($values) : []
                    );
                }
            }, 'OidcLogin::saveSettings');
        } catch (\Throwable $e) {
            SecureLogger::error('[OidcLogin] settings not saved: ' . $e->getMessage());
            return $e instanceof OidcException
                ? __('Nel frattempo le impostazioni sono cambiate: ricontrollale e salva di nuovo.')
                : __('Errore nel salvataggio delle impostazioni.');
        }
        return null;
    }

    /**
     * The user types a group can give with these settings.
     *
     * @param array<string, string> $settings
     * @return list<string>
     */
    private static function givenTypes(array $settings): array
    {
        if (!self::isConfigured($settings)) {
            return [];
        }
        return array_values(array_filter(
            array_keys(self::groupMap($settings)),
            static fn (string $role): bool => $role !== 'admin' || $settings['allow_admin'] === '1'
        ));
    }

    /**
     * Ask the provider for its discovery document and its keys.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(): array
    {
        $settings = $this->getSettings();
        if (!self::isConfigured($settings)) {
            return ['ok' => false, 'message' => __("Indica prima l'indirizzo del provider e il client ID.")];
        }
        try {
            $client = self::client($settings);
            $discovery = $client->discovery(true);
            $client->keys(true);
        } catch (OidcException $e) {
            return ['ok' => false, 'message' => sprintf(__('Il provider non risponde come previsto: %s'), $e->getMessage())];
        }
        $algorithms = $discovery['id_token_signing_alg_values_supported'] ?? null;
        if (is_array($algorithms) && array_intersect($algorithms, IdTokenVerifier::supportedAlgorithms()) === []) {
            return ['ok' => false, 'message' => sprintf(
                __('Il provider non firma i token con un algoritmo accettato (%s).'),
                implode(', ', IdTokenVerifier::supportedAlgorithms())
            )];
        }
        return ['ok' => true, 'message' => __('Il provider risponde: documento di configurazione e chiavi letti correttamente.')];
    }

    public static function redirectUri(): string
    {
        return HtmlHelper::absoluteUrl(self::PATH_CALLBACK);
    }

    public static function postLogoutUri(): string
    {
        return HtmlHelper::absoluteUrl('/login');
    }

    /** @param array<string, string> $settings */
    private static function isConfigured(array $settings): bool
    {
        return $settings['issuer'] !== '' && $settings['client_id'] !== '';
    }

    private static function appIsLocal(): bool
    {
        return UrlPolicy::isLoopbackHost((string) parse_url(HtmlHelper::getBaseUrl(), PHP_URL_HOST));
    }

    /** @param array<string, string> $settings */
    private static function client(array $settings): ProviderClient
    {
        return new ProviderClient($settings['issuer'], $settings['client_id'], $settings['client_secret'], self::appIsLocal());
    }

    /** @return list<string> */
    private static function lines(string $value): array
    {
        $lines = array_map('trim', preg_split('/\R/', $value) ?: []);
        return array_values(array_unique(array_filter($lines, static fn (string $line): bool => $line !== '')));
    }

    /**
     * @param array<string, string> $settings
     * @return array<string, list<string>>
     */
    private static function groupMap(array $settings): array
    {
        return array_filter([
            'standard' => self::lines($settings['groups_standard']),
            'premium' => self::lines($settings['groups_premium']),
            'staff' => self::lines($settings['groups_staff']),
            'admin' => self::lines($settings['groups_admin']),
        ]);
    }

    // ─── Routes ─────────────────────────────────────────────────────────────

    public function registerRoutes(\Slim\App $app): void
    {
        // Not static, and $plugin instead of $this: Slim binds the closures to its container.
        $plugin = $this;
        $app->get(self::PATH_START, fn (Request $request, Response $response): Response => $plugin->start($request, $response))
            ->add(new RateLimitMiddleware(60, 300, 'oidc_start'));
        $app->get(self::PATH_CALLBACK, fn (Request $request, Response $response): Response => $plugin->callback($request, $response))
            ->add(new RateLimitMiddleware(60, 300, 'oidc_callback'));
        $app->post(self::PATH_LINK, fn (Request $request, Response $response): Response => $plugin->link($request, $response))
            ->add(new RateLimitMiddleware(10, 900, 'oidc_link'))
            ->add(new CsrfMiddleware())
            ->add(new AuthMiddleware(['admin', 'staff', 'standard', 'premium']));
        $app->post(self::PATH_UNLINK, fn (Request $request, Response $response): Response => $plugin->unlink($response))
            ->add(new CsrfMiddleware())
            ->add(new AuthMiddleware(['admin', 'staff', 'standard', 'premium']));
    }

    public function start(Request $request, Response $response): Response
    {
        $returnUrl = SafeRedirect::localPath($request->getQueryParams()['return_url'] ?? null);
        try {
            $url = $this->authorizationUrl(['mode' => 'login', 'return_url' => $returnUrl]);
        } catch (\Throwable $e) {
            return $this->refuse($response, $e, 'login');
        }
        return self::noStore($response->withHeader('Location', $url)->withStatus(302));
    }

    public function callback(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $mode = 'login';
        try {
            // Used up before anything else in the answer is looked at.
            $flow = FlowStore::take($query['state'] ?? null);
            $context = $flow['context'];
            $mode = (string) $context['mode'];
            // The settings the browser left with, not those found on its return.
            $revision = (string) ($context['revision'] ?? '');
            $linker = $this->linkerFor($revision);
            $settings = $this->getSettings();
            if ($revision !== $this->revision() || !self::isConfigured($settings) || !hash_equals((string) $context['provider'], self::fingerprint($settings))) {
                throw new OidcException(OidcException::STATE, 'the settings were changed after the sign-in began');
            }

            $client = self::client($settings);
            $discovery = $client->discovery();
            $issuer = (string) $discovery['issuer'];
            $this->checkAnswerIssuer($query, $discovery);
            if (isset($query['error'])) {
                $error = is_string($query['error']) ? substr((string) preg_replace('/[^a-z_]/', '', $query['error']), 0, 60) : '';
                throw new OidcException($error === 'access_denied' ? OidcException::DENIED : OidcException::PROVIDER, 'the provider answered: ' . $error);
            }
            $code = $query['code'] ?? null;
            if (!is_string($code) || $code === '' || strlen($code) > 4096) {
                throw new OidcException(OidcException::PROVIDER, 'the answer has no code');
            }

            $map = self::groupMap($settings);
            $groupsClaim = $mode === 'login' && $map !== [] ? $settings['groups_claim'] : '';
            $tokens = $client->exchange($code, $flow['verifier'], self::redirectUri());
            $claims = $client->claims($tokens, $flow['nonce'], $groupsClaim);

            return $mode === 'link'
                ? $this->finishLink($response, $linker, $issuer, $claims, (int) $context['user_id'], (int) $context['unlinks'])
                : $this->finishSignIn($request, $response, $linker, $settings, $issuer, $claims, $tokens['id_token'], $context['return_url'] ?? null);
        } catch (\Throwable $e) {
            return $this->refuse($response, $e, $mode);
        }
    }

    /**
     * Which provider answered (RFC 9207), when the answer says it or the
     * provider promises to say it.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $discovery
     */
    private function checkAnswerIssuer(array $query, array $discovery): void
    {
        $promised = ($discovery['authorization_response_iss_parameter_supported'] ?? false) === true;
        if ((isset($query['iss']) || $promised) && ($query['iss'] ?? null) !== $discovery['issuer']) {
            throw new OidcException(OidcException::STATE, 'the answer comes from another issuer');
        }
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, mixed> $claims
     */
    private function finishSignIn(Request $request, Response $response, AccountLinker $linker, array $settings, string $issuer, array $claims, string $idToken, ?string $returnUrl): Response
    {
        $found = $linker->resolve($issuer, $claims, $settings['link_by_email'] === '1', $settings['create_users'] === '1');
        $userId = $found['user_id'];
        $account = $this->account($userId);
        if ($found['how'] !== 'linked') {
            Log::security('login.oidc_' . ($found['how'] === 'created' ? 'account_created' : 'linked_by_email'), ['user_id' => $userId]);
        }
        if ($found['how'] === 'created') {
            $this->notifyNewAccount($account);
        } elseif ($found['how'] === 'email') {
            LinkNotice::defer($this->db, (string) $account['email']);
        }

        $refusal = AuthController::signInRefusal($account, (string) $account['email']);
        if ($refusal !== null) {
            return self::toLogin($response, $refusal);
        }
        if (!Hooks::apply('login.validate', true, [(string) $account['email'], $request, 'oidc'])) {
            throw new OidcException(OidcException::DENIED, 'refused by login.validate');
        }

        // With every list empty too: a type given earlier may still have to go.
        $map = self::groupMap($settings);
        $groups = [];
        if ($map !== []) {
            $groups = GroupRoles::fromClaims($claims, $settings['groups_claim']);
            if ($groups === null) {
                SecureLogger::warning('[OidcLogin] the provider sent no groups claim: read as "no groups"', ['claim' => $settings['groups_claim'], 'user_id' => $userId]);
            }
        }
        $linker->admit($userId, $found['identity'], $groups ?? [], $map, $settings['allow_admin'] === '1', $settings['on_group_loss'] !== 'keep');
        $account = $this->account($userId);

        $response = AuthController::completeSignIn($request, $response, $this->db, $account, false, SafeRedirect::localPath($returnUrl), 'oidc');
        FlowStore::clear();
        if ($settings['provider_logout'] === '1') {
            $_SESSION[self::SESSION_ID_TOKEN] = ['token' => $idToken, 'provider' => self::fingerprint($settings)];
        }
        return self::noStore($response);
    }

    /** @param array<string, mixed> $claims */
    private function finishLink(Response $response, AccountLinker $linker, string $issuer, array $claims, int $userId, int $unlinks): Response
    {
        if ($userId <= 0 || (int) ($_SESSION['user']['id'] ?? 0) !== $userId) {
            throw new OidcException(OidcException::STATE, 'another account is signed in now');
        }
        $linker->linkOwn($userId, $issuer, (string) $claims['sub'], $unlinks);
        LinkNotice::defer($this->db, (string) $this->account($userId)['email']);
        Log::security('login.oidc_linked_by_owner', ['user_id' => $userId]);
        return self::toProfile($response, true, 'linked');
    }

    /** Link the signed-in account: its password is asked again first. */
    public function link(Request $request, Response $response): Response
    {
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $password = $body['current_password'] ?? null;
        // Before the password is checked: "unlink" pressed elsewhere from here
        // on withdraws this request too.
        $unlinks = (new AccountLinker($this->db))->unlinkCount($userId);
        if (!is_string($password) || !password_verify($password, (string) $this->account($userId)['password'])) {
            Log::security('login.oidc_link_wrong_password', ['user_id' => $userId]);
            return self::toProfile($response, false, 'wrong_password');
        }
        try {
            $url = $this->authorizationUrl(['mode' => 'link', 'user_id' => $userId, 'unlinks' => $unlinks]);
        } catch (\Throwable $e) {
            return $this->refuse($response, $e, 'link');
        }
        return self::continueTo($response, $url);
    }

    public function unlink(Response $response): Response
    {
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        \App\Support\DbAtomic::run($this->db, function () use ($userId): void {
            // The setting stays as it is read until the type is settled.
            $this->lockActive();
            (new AccountLinker($this->db))->unlink($userId, $this->getSettings()['on_group_loss'] !== 'keep');
        }, 'OidcLogin::unlinkOwn');
        unset($_SESSION[self::SESSION_ID_TOKEN]);
        Log::security('login.oidc_unlinked', ['user_id' => $userId]);
        return self::toProfile($response, true, 'unlinked');
    }

    /** @param array<string, mixed> $context */
    private function authorizationUrl(array $context): string
    {
        // Before the settings: read after them, it could be newer than they are.
        $revision = $this->revision();
        $settings = $this->getSettings();
        if (!self::isConfigured($settings)) {
            throw new OidcException(OidcException::UNAVAILABLE, 'not configured');
        }
        $client = self::client($settings);
        $client->discovery(); // fails before a flow is opened
        $flow = FlowStore::open($context + ['provider' => self::fingerprint($settings), 'revision' => $revision]);
        return $client->authorizationUrl($flow, self::redirectUri(), $settings['scopes']);
    }

    /** @param array<string, string> $settings */
    private static function fingerprint(array $settings): string
    {
        return hash('sha256', $settings['issuer'] . "\0" . $settings['client_id']);
    }

    /** @return array<string, mixed> */
    private function account(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT id, email, password, tipo_utente, email_verificata, stato, nome, cognome, locale FROM utenti WHERE id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $account = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($account)) {
            throw new OidcException(OidcException::NOT_LINKED, 'the account is gone');
        }
        return $account;
    }

    /**
     * The notices of a registration, after the answer has gone out.
     *
     * @param array<string, mixed> $account
     */
    private function notifyNewAccount(array $account): void
    {
        $db = $this->db;
        AfterResponse::defer(static function () use ($db, $account): void {
            try {
                $userId = (int) $account['id'];
                $service = new \App\Support\NotificationService($db);
                if ($account['stato'] !== 'attivo') {
                    $service->sendUserRegistrationPending($userId);
                }
                $service->notifyNewUserRegistration($userId);
                $service->notifyNewUserInApp($userId, trim($account['nome'] . ' ' . $account['cognome']), (string) $account['email']);
            } catch (\Throwable $e) {
                SecureLogger::error('[OidcLogin] notices of a new account failed: ' . $e->getMessage());
            }
        });
    }

    // ─── Answers ────────────────────────────────────────────────────────────

    private function refuse(Response $response, \Throwable $e, string $mode): Response
    {
        if ($e instanceof OidcException) {
            $reason = $e->reason;
            Log::security('login.oidc_refused', ['reason' => $reason, 'detail' => $e->getMessage(), 'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
        } else {
            $reason = OidcException::PROVIDER;
            SecureLogger::error('[OidcLogin] sign-in failed: ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
        return $mode === 'link' && isset($_SESSION['user'])
            ? self::toProfile($response, false, $reason)
            : self::toLogin($response, 'oidc_' . $reason);
    }

    private static function toLogin(Response $response, string $error): Response
    {
        return self::noStore(AfterResponse::finalize(
            $response->withHeader('Location', RouteTranslator::route('login') . '?error=' . rawurlencode($error))->withStatus(302)
        ));
    }

    private static function toProfile(Response $response, bool $ok, string $code): Response
    {
        $_SESSION[self::SESSION_NOTICE] = ['ok' => $ok, 'code' => $code];
        return self::noStore(AfterResponse::finalize(
            $response->withHeader('Location', RouteTranslator::route('profile') . '#oidc-login')->withStatus(302)
        ));
    }

    /**
     * Go on to the provider after a form was sent. Not a redirect: the
     * policy form-action 'self' makes the browser refuse a redirect to another
     * site as the answer to a form.
     */
    private static function continueTo(Response $response, string $url): Response
    {
        $href = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        ob_start();
        require __DIR__ . '/views/continue.php';
        $response->getBody()->write((string) ob_get_clean());
        return self::noStore($response->withoutHeader('Location')->withStatus(200)->withHeader('Content-Type', 'text/html; charset=UTF-8'));
    }

    private static function noStore(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    // ─── Hooks ──────────────────────────────────────────────────────────────

    /** Hook login.form.after */
    public function renderLoginButton(?string $returnUrl): void
    {
        $settings = $this->getSettings();
        if (!self::isConfigured($settings)) {
            return;
        }
        $href = url(self::PATH_START) . ($returnUrl !== null ? '?return_url=' . rawurlencode($returnUrl) : '');
        $label = $settings['button_label'] !== '' ? $settings['button_label'] : __('Accedi con il tuo account esterno');
        require __DIR__ . '/views/login-button.php';
    }

    /** Hook login.error.message */
    public function loginErrorMessage(mixed $message, string $code): mixed
    {
        return str_starts_with($code, 'oidc_') ? self::message(substr($code, 5)) ?? $message : $message;
    }

    /**
     * Hook login.success: every sign-in, the password's included. The token of
     * an earlier sign-in in this browser belongs to somebody else.
     */
    public function forgetProviderSession(): void
    {
        unset($_SESSION[self::SESSION_ID_TOKEN]);
    }

    /**
     * Hook logout.response: the local sign-out is already done; go on to the
     * provider's when the session came from there and the setting is on.
     *
     * @param array<string, mixed> $endedSession
     */
    public function logoutResponse(Response $response, Request $request, array $endedSession): Response
    {
        $ended = $endedSession[self::SESSION_ID_TOKEN] ?? null;
        if (!is_array($ended)) {
            return $response;
        }
        $settings = $this->getSettings();
        // A provider set up since has no session to end, and must not see the
        // token of another.
        if ($settings['provider_logout'] !== '1' || !self::isConfigured($settings) || !hash_equals((string) $ended['provider'], self::fingerprint($settings))) {
            return $response;
        }
        try {
            $url = self::client($settings)->endSessionUrl(self::postLogoutUri(), (string) $ended['token']);
        } catch (OidcException $e) {
            SecureLogger::warning('[OidcLogin] signed out here only: ' . $e->getMessage());
            return $response;
        }
        return $url === null ? $response : self::continueTo($response, $url);
    }

    /**
     * Hook user.type.changed: another type is about to be saved in the user
     * form, in its transaction. The answer false stops the edit: the type and
     * what is recorded about it are written together or not at all.
     *
     * @param mixed $fields ruolo_id and accesso_digitale as the form will save them
     * @param bool $chosen the form had those two fields
     */
    public function typeChangedByHand(mixed $fields, int $userId, string $type, bool $byHolder, bool $chosen): mixed
    {
        $linker = new AccountLinker($this->db);
        try {
            if (!$byHolder) {
                $linker->forgetGrant($userId);
                return $fields;
            }
            $own = $linker->chosenByHolder($userId, $type);
        } catch (\Throwable $e) {
            SecureLogger::error('[OidcLogin] type change not recorded: ' . $e->getMessage());
            return false;
        }
        // Staff do not see the two fields. An administrator does, with what was
        // put aside already in them: what they send is what they want.
        return $own !== null && !$chosen ? $own : $fields;
    }

    /**
     * Hook user.form.permissions: a custom role and a digital access that wait
     * for the type of a reader are shown as such, not as if there were none.
     */
    public function showPutAside(mixed $fields, int $userId): mixed
    {
        return (new AccountLinker($this->db))->putAside($userId) ?? $fields;
    }

    /**
     * Hook user.permissions.waiting, in the transaction of the user form: the
     * form of an account that stays staff or administrator was sent with what
     * showPutAside() had put in it, perhaps changed. The answer false stops
     * the edit.
     *
     * @param array{ruolo_id: ?int, accesso_digitale: int} $fields
     */
    public function keepPutAside(mixed $kept, int $userId, array $fields): mixed
    {
        try {
            (new AccountLinker($this->db))->replaceAside($userId, $fields['ruolo_id'], $fields['accesso_digitale']);
        } catch (\Throwable $e) {
            SecureLogger::error('[OidcLogin] permissions put aside not saved: ' . $e->getMessage());
            return false;
        }
        return $kept;
    }

    /**
     * Hook password.reset.form: whoever recovers an account can close the external way in too.
     *
     * @param list<string> $askedToClose
     */
    public function renderResetOption(int $userId, array $askedToClose): void
    {
        if ((new AccountLinker($this->db))->linkState($userId, '') !== 'none') {
            $asked = in_array(self::NAME, $askedToClose, true);
            require __DIR__ . '/views/reset-option.php';
        }
    }

    /**
     * Hook password.reset, in the transaction that writes the new password.
     * Naming the plugin among the ways in that are closed lets the page say
     * "done"; without it the reset is undone. So it is with false: the account
     * has a link that the page, opened before, did not offer to remove.
     *
     * @param mixed $closed
     * @param list<string> $asked
     * @param list<string> $offered
     */
    public function unlinkOnReset(mixed $closed, int $userId, array $asked, array $offered): mixed
    {
        try {
            if (!in_array(self::NAME, $offered, true) && (new AccountLinker($this->db))->linkState($userId, '') !== 'none') {
                return false;
            }
        } catch (\Throwable $e) {
            SecureLogger::error('[OidcLogin] link not read during a password reset: ' . $e->getMessage());
            return false;
        }
        if (!is_array($closed) || !in_array(self::NAME, $asked, true)) {
            return $closed;
        }
        try {
            (new AccountLinker($this->db))->unlink($userId, $this->getSettings()['on_group_loss'] !== 'keep');
        } catch (\Throwable $e) {
            SecureLogger::error('[OidcLogin] not unlinked during a password reset: ' . $e->getMessage());
            return $closed;
        }
        Log::security('login.oidc_unlinked', ['user_id' => $userId, 'by' => 'password_reset']);
        return [...$closed, self::NAME];
    }

    /** Hook profile.security.sections */
    public function renderProfileCard(int $userId): void
    {
        $settings = $this->getSettings();
        $linkState = (new AccountLinker($this->db))->linkState($userId, $settings['issuer']);
        $linked = $linkState !== 'none';
        $needsLink = $linkState !== 'linked';
        $notice = $_SESSION[self::SESSION_NOTICE] ?? null;
        unset($_SESSION[self::SESSION_NOTICE]);
        $available = self::isConfigured($settings);
        if (!$available && !$linked) {
            return;
        }
        $noticeOk = is_array($notice) && $notice['ok'] === true;
        $noticeText = is_array($notice) ? self::message((string) $notice['code']) : null;
        $linkAction = url(self::PATH_LINK);
        $unlinkAction = url(self::PATH_UNLINK);
        require __DIR__ . '/views/profile-card.php';
    }

    private static function message(string $code): ?string
    {
        return match ($code) {
            OidcException::STATE => __("L'accesso esterno è scaduto o è già stato usato. Riprova dall'inizio."),
            OidcException::PROVIDER => __('Il servizio di accesso esterno non ha risposto come previsto. Riprova più tardi o accedi con la password.'),
            OidcException::DENIED => __("L'accesso esterno è stato annullato o rifiutato."),
            OidcException::TOKEN => __("La risposta del servizio di accesso esterno non è valida. Se il problema continua, contatta la biblioteca."),
            OidcException::EMAIL_UNVERIFIED => __('Il servizio di accesso esterno non conferma il tuo indirizzo email. Accedi con la password e collega il tuo account dal profilo.'),
            OidcException::NOT_LINKED => __('Nessun account della biblioteca è collegato a questa identità. Se hai già un account, accedi con la password e collegalo dal tuo profilo.'),
            OidcException::LINK_REQUIRED => __('Per questo account il collegamento va confermato: accedi con la password e collegalo di nuovo dal tuo profilo.'),
            OidcException::IDENTITY_TAKEN => __('Questa identità è già collegata a un altro account della biblioteca.'),
            OidcException::OTHER_IDENTITY => __("Il tuo account è già collegato a un'altra identità dello stesso provider: scollegala prima."),
            OidcException::UNAVAILABLE => __("L'accesso esterno non è configurato."),
            'linked' => __('Account collegato: da ora puoi accedere anche con il servizio esterno.'),
            'unlinked' => __('Account scollegato.'),
            'wrong_password' => __('La password attuale non è corretta.'),
            default => null,
        };
    }
}
