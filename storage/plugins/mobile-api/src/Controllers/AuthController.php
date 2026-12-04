<?php

declare(strict_types=1);

namespace App\Plugins\MobileApi\Controllers;

use App\Controllers\AuthController as WebAuthController;
use App\Plugins\MobileApi\Support\Input;
use App\Plugins\MobileApi\Support\AppAuthMiddleware;
use App\Plugins\MobileApi\Support\JsonBody;
use App\Plugins\MobileApi\Support\ResponseEnvelope;
use App\Plugins\MobileApi\Support\TokenService;
use App\Support\AfterResponse;
use App\Support\ConfigStore;
use App\Support\EmailService;
use App\Support\Mailer;
use App\Support\NotificationService;
use App\Support\RateLimiter;
use App\Support\RegistrationAttemptNotice;
use App\Support\RegistrationFields;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use mysqli;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Auth endpoints for the Mobile API.
 *
 * Public:
 *   POST /auth/login            — validate against utenti (SAME hashing as web),
 *                                 issue a 256-bit token (store only sha256 hash),
 *                                 return plaintext once + user payload. Throttled.
 *   POST /auth/register         — only if instance registration enabled; reuses
 *                                 the exact web INSERT + email-verification flow.
 *                                 Same 201 for a new and a registered address
 *                                 (no member enumeration).
 *   POST /auth/forgot-password  — reuses the web reset-token + email flow.
 *
 * Authenticated (AppAuthMiddleware):
 *   POST   /auth/logout         — revoke the current device token.
 *   GET    /me/devices          — list this user's active devices.
 *   DELETE /me/devices/{id}     — revoke one of THIS user's devices (own only).
 *
 * Reuses RateLimitMiddleware/RateLimiter for the login throttle; identity is
 * only ever derived from the bearer token, never from client-supplied ids.
 */
final class AuthController
{
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    // ─── POST /auth/login ───────────────────────────────────────────────────

    public function login(Request $request, ResponseInterface $response): ResponseInterface
    {
        // App-access gate FIRST, before touching any credential: with
        // mobile_api.enabled off, login must not mint tokens that every
        // authenticated route would then reject via AppAuthMiddleware.
        // Same error code literal as the middleware (app_access_disabled).
        if (!$this->appAccessEnabled()) {
            return ResponseEnvelope::error($response, 'app_access_disabled', __('L\'accesso da app non è abilitato su questa istanza.'), 403);
        }

        $body     = JsonBody::parse($request);
        $email    = trim(Input::str($body['email'] ?? ''));
        $password = Input::str($body['password'] ?? '');

        // Constant-time password verification (mirrors web AuthController): always
        // run password_verify() even for unknown emails to prevent enumeration.
        // The "dummy" hash is generated per-request from random bytes — it is NOT
        // a credential, just a non-matching bcrypt input that keeps the timing of
        // the no-such-user path indistinguishable from the wrong-password path.
        $dummyHash = self::dummyHash();

        if ($email === '' || $password === '') {
            password_verify($password, $dummyHash);
            return ResponseEnvelope::error($response, 'invalid_credentials', __('Email o password non validi.'), 401);
        }

        // The web login's per account + address limit, on the same counter
        // (WebAuthController::loginPairKey): failures on the form and in the
        // app add up. Checked before the account is looked up, keyed on the
        // submitted address, so an email without an account is answered
        // exactly like one with an account.
        $clientIp   = \App\Middleware\RateLimitMiddleware::clientIp($request);
        $accountKey = RateLimiter::accountKey($email, $this->db);
        $pairKey    = WebAuthController::loginPairKey($accountKey, $clientIp);
        if (RateLimiter::isLimited($pairKey, WebAuthController::PAIR_MAX_FAILURES, WebAuthController::PAIR_WINDOW_SECONDS, false)) {
            SecureLogger::warning('[MobileApi] login.pair_rate_limited');
            return ResponseEnvelope::error($response, 'rate_limited', __('Troppe richieste. Riprova più tardi.'), 429)
                ->withHeader('Retry-After', (string) WebAuthController::PAIR_WINDOW_SECONDS);
        }

        try {
            $stmt = $this->db->prepare(
                'SELECT id, email, password, tipo_utente, email_verificata, stato, nome, cognome, locale
                   FROM utenti
                  WHERE LOWER(email) = LOWER(?)
                  LIMIT 1'
            );
            if ($stmt === false) {
                return ResponseEnvelope::error($response, 'internal_error', __('Errore del server.'), 500);
            }
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();

            $hashToCheck = (string) ($row['password'] ?? $dummyHash);
            $passwordOk  = password_verify($password, $hashToCheck);

            // Same plugin hook as the web login (core AuthController): a
            // plugin-provided check (2FA, reCAPTCHA, ...) must not be
            // bypassable by logging in through the app instead. A refusal
            // reads as a credentials failure, exactly as on the web form.
            $customValidation = \App\Support\Hooks::apply('login.validate', true, [$email, $request, 'mobile']);

            if (!$passwordOk || $row === null || !$customValidation) {
                SecureLogger::warning('[MobileApi] login.invalid_credentials');
                // Same counters as the web form: the pair, and the
                // distinct-address alarm that mails the holder (after the answer).
                WebAuthController::countFailure($this->db, $pairKey, $accountKey, $clientIp, is_array($row) ? $row : null);
                // The holder's notice may now be queued (AfterResponse::defer()):
                // under mod_php/CGI the 401 must end by length, or the app
                // waits for the mail. Unchanged when nothing is queued.
                return AfterResponse::finalize(ResponseEnvelope::error($response, 'invalid_credentials', __('Email o password non validi.'), 401));
            }

            if (((int) ($row['email_verificata'] ?? 0)) !== 1) {
                return ResponseEnvelope::error($response, 'email_not_verified', __('Devi confermare la tua email prima di accedere.'), 403);
            }
            if (($row['stato'] ?? '') !== 'attivo') {
                return ResponseEnvelope::error($response, 'account_not_active', __('Il tuo account non è ancora attivo.'), 403);
            }

            $deviceName = isset($body['device_name']) ? Input::str($body['device_name']) : null;
            $deviceId   = isset($body['device_id']) ? Input::str($body['device_id']) : null;
            $platform   = isset($body['platform']) ? Input::str($body['platform']) : null;

            $service = new TokenService($this->db);
            $issued  = $service->issue((int) $row['id'], $deviceName, $deviceId, $platform);
            if ($issued === null) {
                return ResponseEnvelope::error($response, 'internal_error', __('Errore del server.'), 500);
            }

            // As on the web: the right password from this address forgives its
            // failures, and the sign-in is recorded (data_ultimo_accesso).
            RateLimiter::reset($pairKey);
            \App\Support\RememberMeService::recordAccess($this->db, (int) $row['id']);

            SecureLogger::info('[MobileApi] login.success user_id=' . (int) $row['id']);

            $data = [
                'token' => $issued['token'], // plaintext, returned exactly once
                'user'  => [
                    'id'          => (int) $row['id'],
                    'email'       => (string) $row['email'],
                    'nome'        => (string) ($row['nome'] ?? ''),
                    'cognome'     => (string) ($row['cognome'] ?? ''),
                    'tipo_utente' => (string) $row['tipo_utente'],
                    'locale'      => $row['locale'] !== null ? (string) $row['locale'] : null,
                ],
            ];

            $data['user'] += \App\Support\Permissions::describe(\App\Support\Permissions::viewer((int) $row['id'], $this->db));

            // No internal token_id in the envelope — the opaque token in $data is
            // all the client needs; exposing the DB id leaks issuance volume.
            return ResponseEnvelope::success($response, $data, [], 200);
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] login failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Errore del server.'), 500);
        }
    }

    // ─── POST /auth/register ────────────────────────────────────────────────

    public function register(Request $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->appAccessEnabled()) {
            return ResponseEnvelope::error($response, 'app_access_disabled', __('L\'accesso da app non è abilitato su questa istanza.'), 403);
        }
        if (!$this->registrationEnabled()) {
            return ResponseEnvelope::error($response, 'registration_disabled', __('La registrazione non è abilitata su questa istanza.'), 403);
        }

        $body = JsonBody::parse($request);

        $nome      = \App\Support\HtmlHelper::decode(trim(Input::str($body['nome'] ?? '')));
        $cognome   = \App\Support\HtmlHelper::decode(trim(Input::str($body['cognome'] ?? '')));
        $email     = trim(Input::str($body['email'] ?? ''));
        $telefono  = trim(Input::str($body['telefono'] ?? ''));
        $indirizzo = \App\Support\HtmlHelper::decode(trim(Input::str($body['indirizzo'] ?? '')));
        $password  = Input::str($body['password'] ?? '');
        $password2 = Input::str($body['password_confirm'] ?? '');
        $privacy   = !empty($body['privacy_acceptance']);
        $customFields = $body['custom_fields'] ?? [];
        if (!is_array($customFields)) {
            return ResponseEnvelope::error(
                $response,
                'custom_field_invalid',
                __('Controlla i campi personalizzati: un valore inserito non è valido.'),
                422
            );
        }

        // Same validation rules as the web RegistrationController.
        if (!$privacy) {
            return ResponseEnvelope::error($response, 'privacy_required', __('Devi accettare la privacy policy.'), 422);
        }
        if ($nome === '' || $email === '' || $password === '' || $password !== $password2) {
            return ResponseEnvelope::error($response, 'missing_fields', __('Compila tutti i campi obbligatori.'), 422);
        }
        if (($cognome === '' && RegistrationFields::isRequired('cognome'))
            || ($telefono === '' && RegistrationFields::isRequired('telefono'))
            || ($indirizzo === '' && RegistrationFields::isRequired('indirizzo'))
        ) {
            return ResponseEnvelope::error($response, 'missing_fields', __('Compila tutti i campi obbligatori.'), 422);
        }
        $customDefinitions = RegistrationFields::definitions($this->db);
        $customValidation = RegistrationFields::validate(
            $customDefinitions,
            ['custom_field' => $customFields]
        );
        if ($customValidation['error'] !== null) {
            $code = $customValidation['error_reason'] === 'format'
                ? 'custom_field_invalid'
                : 'missing_fields';
            $message = $code === 'custom_field_invalid'
                ? __('Controlla i campi personalizzati: un valore inserito non è valido.')
                : __('Compila tutti i campi obbligatori.');
            return ResponseEnvelope::error($response, $code, $message, 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            return ResponseEnvelope::error($response, 'invalid_email', __('Indirizzo email non valido.'), 422);
        }
        if (strlen($nome) > 100 || strlen($cognome) > 100) {
            return ResponseEnvelope::error($response, 'name_too_long', __('Nome o cognome troppo lunghi.'), 422);
        }
        // Values the utenti columns cannot store (invalid UTF-8, telefono
        // VARCHAR(20), indirizzo TEXT) are refused here with one code, before
        // anything looks at the address, instead of failing in the database.
        if (!mb_check_encoding($nome, 'UTF-8') || !mb_check_encoding($cognome, 'UTF-8')
            || !mb_check_encoding($email, 'UTF-8') || !mb_check_encoding($telefono, 'UTF-8')
            || !mb_check_encoding($indirizzo, 'UTF-8')
            || mb_strlen($telefono, 'UTF-8') > 20 || strlen($indirizzo) > 65535
        ) {
            return ResponseEnvelope::error($response, 'invalid_field', __('Controlla i dati inseriti: un valore non è valido o è troppo lungo.'), 422);
        }
        if (strlen($password) > 72 || strlen($password) < 8) {
            return ResponseEnvelope::error($response, 'invalid_password', __('La password deve avere tra 8 e 72 caratteri.'), 422);
        }
        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return ResponseEnvelope::error($response, 'weak_password', __('La password deve contenere maiuscole, minuscole e numeri.'), 422);
        }

        // One answer for a new address and for one that already has an account:
        // an anonymous caller must not be able to tell members from non-members
        // (same rule as the web form, which never says which field is taken).
        // No user_id in the payload either: it could not be given for an
        // existing account without leaking it or standing out.
        $accepted = static fn (): ResponseInterface => ResponseEnvelope::success(
            $response,
            [
                'email_verification' => true,
                'requires_approval'  => (bool) ConfigStore::get('registration.require_admin_approval', true),
            ],
            ['message' => __('Registrazione completata. Controlla la tua email per confermare l\'account.')],
            201
        );

        // An address that already has an account gets the same answer, and its
        // holder a notice (core RegistrationAttemptNotice, shared with the web
        // form: same text, same per-address budget). The notice is sent after
        // the answer has gone out, like the mails of a new signup, so the two
        // paths take the same time.
        $db = $this->db;
        $noticeAndAccept = static function () use ($db, $email, $accepted): ResponseInterface {
            AfterResponse::defer(static function () use ($db, $email): void {
                RegistrationAttemptNotice::send($db, $email, 'MobileApi');
            });
            // Same call as the new-signup path, so the headers match too.
            return AfterResponse::finalize($accepted());
        };

        try {
            // Hashed before anything touches the database, so both paths pay
            // the same cost.
            $hash = password_hash($password, PASSWORD_DEFAULT);

            // No lookup of the address: a known and an unknown address go
            // through the same preparation and the same INSERT. For a known
            // address the INSERT fails on the email key after the same column
            // checks, and the duplicate is answered like a success below.
            $codiceTessera = $this->generateTessera();
            $token         = bin2hex(random_bytes(24));

            $this->db->query("SET SESSION time_zone = '+00:00'");
            // Card validity: the default patron type's card duration when it sets
            // one (circulation policy), otherwise the historical 5 years — the same
            // expression as the web RegistrationController.
            $scadenzaTessera = \App\Support\PatronTypeAssignment::automaticCardExpiry($this->db, null)
                ?? gmdate('Y-m-d', (int) strtotime('+5 years'));
            $scadenzaToken   = gmdate('Y-m-d H:i:s', time() + 24 * 60 * 60);
            $accettazione    = gmdate('Y-m-d H:i:s');
            $privacyVersion  = '1.0';
            $stato           = 'sospeso';   // requires admin approval (same as web)
            $ruolo           = 'standard';
            $locale          = \App\Support\I18n::normalizeLocaleCode(
                \App\Support\I18n::getInstallationLocale()
            );
            if (!\App\Support\I18n::isValidLocaleCode($locale)) {
                $locale = 'it_IT';
            }

            $columns = 'nome, cognome, email, password, codice_tessera, stato, tipo_utente, locale, email_verificata, token_verifica_email, data_token_verifica, data_scadenza_tessera, privacy_accettata, data_accettazione_privacy, privacy_policy_version';
            $placeholders = '?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1, ?, ?';
            $types  = 'sssssssssssss';
            $values = [
                $nome, $cognome, $email, $hash, $codiceTessera, $stato, $ruolo,
                $locale, $token, $scadenzaToken, $scadenzaTessera, $accettazione, $privacyVersion,
            ];
            if ($telefono !== '') {
                $columns .= ', telefono';
                $placeholders .= ', ?';
                $types .= 's';
                $values[] = $telefono;
            }
            if ($indirizzo !== '') {
                $columns .= ', indirizzo';
                $placeholders .= ', ?';
                $types .= 's';
                $values[] = $indirizzo;
            }

            $stmt = null;
            try {
                $this->db->begin_transaction();
                $stmt = $this->db->prepare("INSERT INTO utenti ({$columns}) VALUES ({$placeholders})");
                if ($stmt === false) {
                    throw new \RuntimeException('Unable to prepare registration insert');
                }
                $stmt->bind_param($types, ...$values);
                $stmt->execute();
                $userId = (int) $stmt->insert_id;
                RegistrationFields::saveValues($this->db, $userId, $customValidation['values']);
                $this->db->commit();
            } catch (\Throwable $e) {
                try {
                    $this->db->rollback();
                } catch (\Throwable) {
                    // best-effort — preserve the original failure
                }
                // A duplicate key on the email (an address that already has an
                // account, or a concurrent signup with the same address) gets
                // the same 201 and a notice to the holder; nothing was written,
                // custom values and consent follow a successful INSERT only. A
                // duplicate on another column (the card code) stays a generic
                // server error.
                if ($e instanceof \mysqli_sql_exception && $e->getCode() === 1062
                    && RegistrationAttemptNotice::emailRegistered($this->db, $email)) {
                    return $noticeAndAccept();
                }
                throw $e;
            } finally {
                if ($stmt instanceof \mysqli_stmt) {
                    $stmt->close();
                }
            }

            // GDPR Art. 7 audit row, as the web flow writes. Independently
            // guarded and before the mails, so an SMTP failure cannot skip it
            // and a consent_log failure cannot fail the registration.
            $this->logPrivacyConsent($userId, $privacyVersion, $request);

            // Registration already committed: notification failures must not
            // turn a successfully-created account into an API 500. The mails
            // and the in-app notice run after the answer has gone out.
            AfterResponse::defer(static function () use ($db, $userId, $nome, $cognome, $email): void {
                try {
                    $notifications = new NotificationService($db);
                    $notifications->sendUserRegistrationPending($userId);
                    $notifications->notifyNewUserRegistration($userId);
                    $notifications->notifyNewUserInApp($userId, trim($nome . ' ' . $cognome), $email);
                } catch (\Throwable $e) {
                    SecureLogger::error('[MobileApi] registration side-effect failed for user ' . $userId . ': ' . $e->getMessage());
                }
            });

            return AfterResponse::finalize($accepted());
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] register failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Errore durante la registrazione.'), 500);
        }
    }

    // ─── GET /auth/registration-fields ──────────────────────────────────────

    /**
     * Public registration discovery (issue #255).
     *
     * Advertises whether self-registration is enabled and which fields the
     * signup form should render: the always-required core fields, the
     * config-driven built-in toggles, and the admin-defined custom fields.
     * No token — it only reveals field labels/required flags the registration
     * form shows anyway and leaks no user data. Gated on the same app-access
     * flag as the other public auth endpoints; the registration toggle is
     * surfaced as `registration_enabled` in the payload (not a 403) so the
     * client can distinguish "app disabled" from "registration closed" and
     * still learn the field shape.
     *
     * Relationship to GET /health: `/health` also carries a lightweight
     * `registration` summary (require_cognome/telefono/indirizzo + custom_fields)
     * for a quick liveness/config peek. This endpoint is the CANONICAL,
     * form-render contract (per-field {required, configurable} shape + the
     * always-required core fields). Both derive from the same
     * App\Support\RegistrationFields source, so their values cannot drift — the
     * two are intentional views, not two sources of truth. A client rendering
     * the signup form should read THIS endpoint.
     */
    public function registrationFields(Request $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->appAccessEnabled()) {
            return ResponseEnvelope::error($response, 'app_access_disabled', __('L\'accesso da app non è abilitato su questa istanza.'), 403);
        }

        try {
            // The always-required core fields register() enforces unconditionally
            // (see register(): empty nome/email/password -> 422). They carry
            // configurable:false so a client rendering purely from this contract
            // knows they are mandatory and cannot be toggled off — closing the
            // gap where a contract-driven form could omit `nome` (which is not
            // one of the configurable toggles below). `password_confirm` is a
            // client-side echo of `password`, not advertised as its own field.
            $builtin = [
                'nome'     => ['required' => true, 'configurable' => false],
                'email'    => ['required' => true, 'configurable' => false],
                'password' => ['required' => true, 'configurable' => false],
            ];

            // The three config-driven built-in toggles (BUILTIN_TOGGLES).
            // data_nascita/cod_fiscale/sesso are profile-only fields:
            // register() never reads them and isRequired() returns a hardcoded
            // true for them (they are absent from BUILTIN_TOGGLES), so they must
            // NOT leak into the signup contract — they are always optional at
            // registration and editable only through GET/PATCH /me.
            foreach (array_keys(RegistrationFields::BUILTIN_TOGGLES) as $field) {
                $builtin[$field] = [
                    'required'     => RegistrationFields::isRequired($field),
                    'configurable' => true,
                ];
            }

            // Profile-only fields (edited through GET/PATCH /me, never part of
            // the signup contract above). `visible` tells the client whether to
            // render the field at all: the administrator can hide sesso and
            // cod_fiscale entirely (Settings -> Registration). data_nascita is
            // always shown, hence configurable:false.
            $profileFields = [
                'data_nascita' => ['visible' => true, 'configurable' => false],
            ];
            foreach (array_keys(RegistrationFields::BUILTIN_VISIBILITY) as $field) {
                $profileFields[$field] = [
                    'visible'      => RegistrationFields::isVisible($field),
                    'configurable' => true,
                ];
            }

            $data = [
                'registration_enabled' => $this->registrationEnabled(),
                'builtin_fields'       => $builtin,
                'profile_fields'       => $profileFields,
                // apiDefinitions() already returns the public-safe
                // {id,label,type,required} shape (active only, ordered by
                // ordine/id), hiding attivo/ordine. Do not re-query.
                'custom_fields'        => RegistrationFields::apiDefinitions($this->db),
            ];

            return ResponseEnvelope::success($response, $data, [], 200);
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] registration-fields failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Errore del server.'), 500);
        }
    }

    // ─── POST /auth/forgot-password ─────────────────────────────────────────

    public function forgotPassword(Request $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->appAccessEnabled()) {
            return ResponseEnvelope::error($response, 'app_access_disabled', __('L\'accesso da app non è abilitato su questa istanza.'), 403);
        }

        $body  = JsonBody::parse($request);
        $email = trim(Input::str($body['email'] ?? ''));

        // Always answer the same way (no account enumeration). Validation failures
        // and unknown emails alike produce the generic "if it exists, we sent it".
        $generic = ResponseEnvelope::success(
            $response,
            null,
            ['message' => __('Se l\'indirizzo è registrato, riceverai un\'email con le istruzioni.')],
            200
        );

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $generic;
        }

        // Reuse the web reset throttle key so app + web share the same budget.
        if (RateLimiter::isLimited('forgot_password:' . strtolower($email))) {
            return ResponseEnvelope::error($response, 'rate_limited', __('Troppe richieste. Riprova più tardi.'), 429)
                ->withHeader('Retry-After', '900');
        }

        try {
            $this->db->query("SET SESSION time_zone = '+00:00'");

            $stmt = $this->db->prepare('SELECT id, nome, cognome FROM utenti WHERE LOWER(email) = LOWER(?) LIMIT 1');
            if ($stmt === false) {
                return $generic;
            }
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();

            if ($row !== null) {
                $resetToken = bin2hex(random_bytes(32));
                $tokenHash  = hash('sha256', $resetToken);
                $expiresAt  = gmdate('Y-m-d H:i:s', time() + 2 * 60 * 60); // 2h, same as web

                $upd = $this->db->prepare('UPDATE utenti SET token_reset_password = ?, data_token_reset = ? WHERE id = ?');
                if ($upd !== false) {
                    $userId = (int) $row['id'];
                    $upd->bind_param('ssi', $tokenHash, $expiresAt, $userId);
                    $upd->execute();
                    $upd->close();

                    $this->sendResetEmail($email, trim((string) ($row['nome'] ?? '') . ' ' . (string) ($row['cognome'] ?? '')), $resetToken);
                }
            }
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] forgot-password failed: ' . $e->getMessage());
            // Still answer generically — never leak whether the email existed.
        }

        return $generic;
    }

    // ─── POST /auth/logout ──────────────────────────────────────────────────

    public function logout(Request $request, ResponseInterface $response): ResponseInterface
    {
        $user    = $this->currentUser($request);
        $tokenId = $request->getAttribute(AppAuthMiddleware::ATTR_TOKEN_ID);
        if ($user === null || !is_int($tokenId)) {
            return ResponseEnvelope::error($response, 'unauthorized', __('Non autenticato.'), 401);
        }

        (new TokenService($this->db))->revokeOwn($tokenId, $user['id']);

        return ResponseEnvelope::success($response, null, ['message' => __('Disconnesso.')], 200);
    }

    // ─── GET /me/devices ────────────────────────────────────────────────────

    public function listDevices(Request $request, ResponseInterface $response): ResponseInterface
    {
        $user    = $this->currentUser($request);
        $tokenId = $request->getAttribute(AppAuthMiddleware::ATTR_TOKEN_ID);
        if ($user === null) {
            return ResponseEnvelope::error($response, 'unauthorized', __('Non autenticato.'), 401);
        }

        $devices = (new TokenService($this->db))->listDevices(
            $user['id'],
            is_int($tokenId) ? $tokenId : null
        );

        return ResponseEnvelope::success($response, $devices, ['count' => count($devices)], 200);
    }

    // ─── DELETE /me/devices/{id} ────────────────────────────────────────────

    public function revokeDevice(Request $request, ResponseInterface $response, int $deviceId): ResponseInterface
    {
        $user = $this->currentUser($request);
        if ($user === null) {
            return ResponseEnvelope::error($response, 'unauthorized', __('Non autenticato.'), 401);
        }

        // revokeOwn scopes by user_id → a user can only ever revoke their OWN
        // device (data isolation). A foreign / unknown id yields false → 404.
        $ok = (new TokenService($this->db))->revokeOwn($deviceId, $user['id']);
        if (!$ok) {
            return ResponseEnvelope::error($response, 'not_found', __('Dispositivo non trovato.'), 404);
        }

        return ResponseEnvelope::success($response, null, ['message' => __('Dispositivo revocato.')], 200);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /**
     * @return array{id:int, email:string, tipo_utente:string, nome:string, cognome:string, locale:?string, stato:string}|null
     */
    private function currentUser(Request $request): ?array
    {
        $user = $request->getAttribute(AppAuthMiddleware::ATTR_USER);

        return is_array($user) && isset($user['id']) ? $user : null;
    }

    /**
     * Registration discovery flag — mirrors HealthController: a dedicated
     * `registration.enabled` setting if present, else "open unless private mode".
     */
    /**
     * Same gate AppAuthMiddleware enforces on the authenticated surface
     * (system_settings mobile_api.enabled), re-read per request here because
     * the public auth endpoints run without that middleware.
     */
    private function appAccessEnabled(): bool
    {
        // Read system_settings directly: ConfigStore only surfaces a hardcoded
        // whitelist of core categories, so ConfigStore::get('mobile_api.enabled')
        // would ALWAYS return the default '0' and 403 every login (the same trap
        // MobileApiPlugin::isAppAccessEnabled() documents — same query as
        // book-club's MobileModule::appAccessEnabled()).
        try {
            $stmt = $this->db->prepare(
                "SELECT setting_value FROM system_settings WHERE category = 'mobile_api' AND setting_key = 'enabled' LIMIT 1"
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            return $row !== null && (string) $row['setting_value'] === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    private function registrationEnabled(): bool
    {
        $setting = ConfigStore::get('registration.enabled', null);
        if ($setting !== null) {
            return (string) $setting === '1';
        }
        $privateMode = (string) ConfigStore::get('advanced.private_mode', '0') === '1';

        return !$privateMode;
    }

    /**
     * consent_log row for the privacy acceptance of an app signup, mirroring
     * the web RegistrationController::logConsent(). Best effort: a missing
     * table (installs older than 0.4.0) or any failure is logged, never thrown.
     */
    private function logPrivacyConsent(int $userId, string $version, Request $request): void
    {
        try {
            $tables = $this->db->query("SHOW TABLES LIKE 'consent_log'");
            if (!$tables instanceof \mysqli_result || $tables->num_rows === 0) {
                return;
            }

            $server    = $request->getServerParams();
            $ipAddress = isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR']) && $server['REMOTE_ADDR'] !== ''
                ? substr($server['REMOTE_ADDR'], 0, 45)
                : null;
            $userAgent = isset($server['HTTP_USER_AGENT']) && is_string($server['HTTP_USER_AGENT']) && $server['HTTP_USER_AGENT'] !== ''
                ? $server['HTTP_USER_AGENT']
                : null;

            $stmt = $this->db->prepare(
                "INSERT INTO consent_log (utente_id, consent_type, consent_given, consent_version, ip_address, user_agent)
                 VALUES (?, 'privacy_policy', 1, ?, ?, ?)"
            );
            if ($stmt === false) {
                throw new \RuntimeException('Unable to prepare the consent_log insert');
            }
            try {
                $stmt->bind_param('isss', $userId, $version, $ipAddress, $userAgent);
                $stmt->execute();
            } finally {
                $stmt->close();
            }
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] consent log failed for user ' . $userId . ' (errno ' . (int) $e->getCode() . ')');
        }
    }

    private function sendResetEmail(string $email, string $name, string $resetToken): void
    {
        // Same rule as the web recovery page (PasswordController::forgot), and
        // for the same reason: this link carries the token, so the host it
        // points at cannot come from the request. On a catch-all virtual host
        // the Host header is attacker-supplied, and absoluteUrl() accepts it
        // whenever APP_TRUSTED_HOSTS is unset — which is how the mobile
        // endpoint could mail a recovery link to somebody else's domain while
        // the web page, given the identical request, refused to send at all.
        $resetUrl = \App\Support\TrustedLink::build(
            RouteTranslator::route('reset_password') . '?token=' . urlencode($resetToken)
        );

        if ($resetUrl === null) {
            // Fail closed. The caller already answers the same way whether or
            // not an account exists, so suppressing the mail here does not
            // disclose anything; sending a token to an unverified host would.
            SecureLogger::error(
                '[MobileApi] Password reset email suppressed: neither APP_CANONICAL_URL nor APP_TRUSTED_HOSTS is '
                . 'configured; refusing to build the reset link from the request Host header'
            );
            return;
        }

        $safeName = htmlspecialchars($name !== '' ? $name : $email, ENT_QUOTES, 'UTF-8');
        $safeUrl  = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

        $subject = __('Recupera la tua password');
        $html = '<h2>' . __('Recupera la tua password') . '</h2>' .
            '<p>' . __('Ciao') . ' ' . $safeName . ',</p>' .
            '<p>' . __('Abbiamo ricevuto una richiesta di reset della password per il tuo account.') . '</p>' .
            '<p style="margin: 20px 0;"><a href="' . $safeUrl . '" style="background-color: #111827; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px;">' . __('Resetta Password') . '</a></p>' .
            '<p><code style="background-color: #f3f4f6; padding: 10px; display: block; word-break: break-all;">' . $safeUrl . '</code></p>' .
            '<p><strong>' . __('Nota:') . '</strong> ' . __('Questo link scadrà tra 2 ore.') . '</p>' .
            '<p>' . __('Se non hai richiesto il reset della password, puoi ignorare questa email. Il tuo account rimane sicuro.') . '</p>';

        try {
            (new EmailService($this->db))->sendEmail($email, $subject, $html, $name);
        } catch (\Throwable $e) {
            SecureLogger::warning('[MobileApi] reset email via EmailService failed, falling back: ' . $e->getMessage());
            Mailer::send($email, $subject, $html);
        }
    }

    /**
     * Produce a throwaway bcrypt hash of random bytes for constant-time
     * verification on the no-such-user path. Never persisted, never a credential.
     */
    /** Process-cached dummy bcrypt hash (computed once, see dummyHash()). */
    private static ?string $dummyHash = null;

    private static function dummyHash(): string
    {
        // A valid, non-matching bcrypt hash used to keep the no-such-user path's
        // timing close to the wrong-password path. Computed ONCE per process and
        // cached — not a fresh password_hash() per call — so a flood of
        // unknown-email logins can't force a bcrypt computation on every request
        // (CPU-exhaustion vector). It is still a real bcrypt hash, so
        // password_verify() does the full work (constant-time) and always fails.
        return self::$dummyHash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
    }

    private function generateTessera(): string
    {
        // Unique card code, retrying on the (unique) collision — same shape as the
        // web generator (BIB + year + random) but self-contained for the plugin.
        for ($i = 0; $i < 10; $i++) {
            $candidate = 'BIB' . date('Y') . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $stmt = $this->db->prepare('SELECT 1 FROM utenti WHERE codice_tessera = ? LIMIT 1');
            if ($stmt === false) {
                return $candidate;
            }
            $stmt->bind_param('s', $candidate);
            $stmt->execute();
            $res   = $stmt->get_result();
            $taken = $res instanceof \mysqli_result && $res->num_rows > 0;
            $stmt->close();
            if (!$taken) {
                return $candidate;
            }
        }

        return 'BIB' . date('Y') . bin2hex(random_bytes(4));
    }
}
