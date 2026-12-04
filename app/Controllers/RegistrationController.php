<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\AfterResponse;
use App\Support\Csrf;
use App\Support\Mailer;
use App\Support\ConfigStore;
use App\Support\NotificationService;
use App\Support\RegistrationAttemptNotice;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class RegistrationController
{
    public function form(Request $request, Response $response, mysqli $db): Response
    {
        Csrf::ensureToken();
        // Admin-configurable field requirements + custom fields (issue #255),
        // consumed by the view for labels/required attributes and rendering.
        $registrationRequired = [
            'cognome'   => \App\Support\RegistrationFields::isRequired('cognome'),
            'telefono'  => \App\Support\RegistrationFields::isRequired('telefono'),
            'indirizzo' => \App\Support\RegistrationFields::isRequired('indirizzo'),
        ];
        // Always-optional fields the admin may hide entirely.
        $registrationVisible = [
            'sesso'       => \App\Support\RegistrationFields::isVisible('sesso'),
            'cod_fiscale' => \App\Support\RegistrationFields::isVisible('cod_fiscale'),
        ];
        $customFields = \App\Support\RegistrationFields::definitions($db);
        ob_start();
        require __DIR__ . '/../Views/auth/register.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Expires', '0');
    }

    public function register(Request $request, Response $response, mysqli $db): Response
    {
        // Ensure data_token_verifica column exists (migration for existing installations)
        $this->ensureTokenVerificaColumn($db);

        $data = (array) ($request->getParsedBody() ?? []);

        // CSRF validated by CsrfMiddleware
        $nome = \App\Support\HtmlHelper::decode(trim((string) ($data['nome'] ?? '')));
        $cognome = \App\Support\HtmlHelper::decode(trim((string) ($data['cognome'] ?? '')));
        $email = trim((string) ($data['email'] ?? ''));
        $telefono = trim((string) ($data['telefono'] ?? ''));
        $indirizzo = \App\Support\HtmlHelper::decode(trim((string) ($data['indirizzo'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $password2 = (string) ($data['password_confirm'] ?? '');

        // Optional fields
        $dataNascita = trim((string) ($data['data_nascita'] ?? ''));
        $dataNascita = $dataNascita !== '' ? $dataNascita : null;

        $sesso = trim((string) ($data['sesso'] ?? ''));
        $sesso = $sesso !== '' ? $sesso : null;
        if ($sesso !== null && !in_array($sesso, ['M', 'F', 'Altro'], true)) {
            $sesso = null;
        }
        // A field the admin has hidden is never collected, even if a crafted
        // POST still carries it.
        if (!\App\Support\RegistrationFields::isVisible('sesso')) {
            $sesso = null;
        }

        $privacyAccepted = !empty($data['privacy_acceptance']);

        $cod_fiscale = strtoupper(trim((string) ($data['cod_fiscale'] ?? '')));
        $cod_fiscale = $cod_fiscale !== '' ? $cod_fiscale : null;
        if (!\App\Support\RegistrationFields::isVisible('cod_fiscale')) {
            $cod_fiscale = null;
        }

        // Require privacy acceptance server-side (in addition to client-side required)
        if (!$privacyAccepted) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=privacy_required')->withStatus(302);
        }

        // Validate required fields. Surname/phone/address are admin-configurable
        // (issue #255, Settings → Registration); defaults keep them required so
        // existing installs behave exactly as before until the admin opts out.
        if ($nome === '' || $email === '' || $password === '' || $password !== $password2) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=missing_fields')->withStatus(302);
        }
        if (($cognome === '' && \App\Support\RegistrationFields::isRequired('cognome'))
            || ($telefono === '' && \App\Support\RegistrationFields::isRequired('telefono'))
            || ($indirizzo === '' && \App\Support\RegistrationFields::isRequired('indirizzo'))
        ) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=missing_fields')->withStatus(302);
        }

        // Admin-defined custom fields (issue #255): validate before any write.
        // Required IS enforced at signup (the field's contract); a format error
        // gets a distinct code so the user isn't told to "fill" a field they did.
        $customDefinitions = \App\Support\RegistrationFields::definitions($db);
        $customValidation = \App\Support\RegistrationFields::validate($customDefinitions, $data);
        if ($customValidation['error'] !== null) {
            $customError = $customValidation['error_reason'] === 'format' ? 'custom_field_invalid' : 'missing_fields';
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=' . $customError)->withStatus(302);
        }

        // Validate input lengths
        if (strlen($nome) > 100 || strlen($cognome) > 100) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=name_too_long')->withStatus(302);
        }

        if (strlen($email) > 255) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=email_too_long')->withStatus(302);
        }

        if (strlen($password) > 72) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=password_too_long')->withStatus(302);
        }

        // Fields that would otherwise reach the INSERT unchecked: refuse what
        // the columns cannot store (one code for all of them) instead of
        // leaving it to the database. Checked before anything looks at the
        // address, so a known and an unknown address get the same answer.
        if (!self::registrationFieldsStorable($nome, $cognome, $email, $telefono, $indirizzo, $cod_fiscale, $dataNascita)) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=invalid_field')->withStatus(302);
        }

        // Validate password complexity
        if (strlen($password) < 8) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=password_too_short')->withStatus(302);
        }

        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=password_needs_upper_lower_number')->withStatus(302);
        }
        // Hashed before anything touches the database: the bcrypt work is the
        // slowest step of this request and a known and an unknown address pay
        // it alike.
        $hash = password_hash($password, PASSWORD_DEFAULT);

        // There is no lookup of the address here. A known and an unknown
        // address go through the same preparation, the same tax code check and
        // the same INSERT; for a known address the INSERT fails on the email
        // key AFTER the column checks an unknown address goes through, so an
        // invalid value gets the same error for both, and the duplicate is
        // answered like a success (see the catch below and
        // answerExistingAccount()). An anonymous visitor can tell members from
        // non-members neither from the answer nor from the work done.

        $codice_tessera = $this->generateTessera($db);
        $token = bin2hex(random_bytes(24));

        // Default stato: sospeso (richiede approvazione admin). Email da verificare
        $stato = 'sospeso';
        $ruolo = 'standard';
        // #360: the registrant picks their language on the form (the select is
        // rendered only on multi-language installs). Validate against the
        // locales this installation actually ships; anything missing or
        // invalid falls back to the installation locale — the historical
        // behaviour. The stored value drives the user's UI language and the
        // language of every email the app sends them.
        $locale = '';
        if (isset($data['locale']) && is_scalar($data['locale'])) {
            $locale = \App\Support\I18n::normalizeLocaleCode(trim((string) $data['locale']));
        }
        if ($locale === '' || !isset(\App\Support\I18n::getAvailableLocales()[$locale])) {
            $locale = \App\Support\I18n::normalizeLocaleCode(
                \App\Support\I18n::getInstallationLocale()
            );
        }
        if (!\App\Support\I18n::isValidLocaleCode($locale)) {
            $locale = 'it_IT';
        }

        // Ensure timezone consistency BEFORE generating dates
        $db->query("SET SESSION time_zone = '+00:00'");

        // Card validity: the default patron type's card duration when it sets
        // one (circulation policy), otherwise the historical 5 years.
        $data_scadenza_tessera = \App\Support\PatronTypeAssignment::automaticCardExpiry($db, null)
            ?? gmdate('Y-m-d', strtotime('+5 years')); // Scadenza tessera tra 5 anni in UTC
        $data_scadenza_token = gmdate('Y-m-d H:i:s', time() + 24 * 60 * 60); // Token scade tra 24 ore in UTC

        // GDPR: Record privacy acceptance timestamp
        $data_accettazione_privacy = gmdate('Y-m-d H:i:s');
        $privacy_policy_version = '1.0';

        // Build dynamic INSERT to handle NULL values properly for ENUM fields.
        // cognome stays in the base list: the column is NOT NULL by design (70+
        // display paths CONCAT nome+cognome and a NULL would blank the whole
        // name), so an optional surname is stored as an empty string.
        $columns = 'nome, cognome, email, password, codice_tessera, stato, tipo_utente, locale, email_verificata, token_verifica_email, data_token_verifica, data_scadenza_tessera, privacy_accettata, data_accettazione_privacy, privacy_policy_version';
        $placeholders = '?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1, ?, ?';
        $types = 'sssssssssssss';
        $values = [
            $nome,
            $cognome,
            $email,
            $hash,
            $codice_tessera,
            $stato,
            $ruolo,
            $locale,
            $token,
            $data_scadenza_token,
            $data_scadenza_tessera,
            $data_accettazione_privacy,
            $privacy_policy_version
        ];

        // Nullable contact fields: store NULL (not '') when the admin made them
        // optional and the user left them blank.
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

        // Add optional fields only if they have values (to avoid ENUM truncation errors)
        if ($dataNascita !== null) {
            $columns .= ', data_nascita';
            $placeholders .= ', ?';
            $types .= 's';
            $values[] = $dataNascita;
        }

        if ($sesso !== null) {
            $columns .= ', sesso';
            $placeholders .= ', ?';
            $types .= 's';
            $values[] = $sesso;
        }

        if ($cod_fiscale !== null) {
            $columns .= ', cod_fiscale';
            $placeholders .= ', ?';
            $types .= 's';
            $values[] = $cod_fiscale;
        }

        // A tax code that is already on an account is refused before the
        // INSERT, for a known and an unknown address alike. Left to the INSERT,
        // a known address could hit the duplicate on its email first and get
        // the success page where an unknown one gets "already registered" for
        // the same tax code, which would tell whether the address has an account.
        if ($cod_fiscale !== null) {
            try {
                $stmt = $db->prepare('SELECT 1 FROM utenti WHERE cod_fiscale = ? LIMIT 1');
                $stmt->bind_param('s', $cod_fiscale);
                $stmt->execute();
                $taxCodeTaken = $stmt->get_result()->num_rows > 0;
                $stmt->close();
            } catch (\Throwable $e) {
                SecureLogger::error('[Registration] tax code lookup failed (errno ' . (int) $e->getCode() . ')');
                return $response->withHeader('Location', RouteTranslator::route('register') . '?error=db')->withStatus(302);
            }
            if ($taxCodeTaken) {
                return $response->withHeader('Location', RouteTranslator::route('register') . '?error=already_registered')->withStatus(302);
            }
        }

        // mysqli runs in exception mode (ConfigStore), so a failed INSERT throws instead of
        // returning false — an unguarded execute() surfaces as a 500. A UNIQUE violation
        // (1062) can be on email, cod_fiscale or the card code; see the catch below.
        // prepare()/bind_param() are inside the try too: under MYSQLI_REPORT_STRICT they can
        // throw as well, and must route to ?error=db, not bubble up as a 500.
        $stmt = null;
        try {
            // Account row + custom field values land atomically: a failed custom
            // value write must not leave a half-registered account behind.
            $db->begin_transaction();
            $stmt = $db->prepare("
                INSERT INTO utenti ({$columns}) VALUES ({$placeholders})
            ");
            $stmt->bind_param($types, ...$values);
            $stmt->execute();
            $userId = (int) $stmt->insert_id;
            \App\Support\RegistrationFields::saveValues($db, $userId, $customValidation['values']);
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // best-effort — never mask the original error below
            }
            // A duplicate key on the INSERT:
            // - the email is registered (the normal path for an address that
            //   already has an account, or a concurrent signup with the same
            //   address that won the race): answered like a success and the
            //   holder is notified. Nothing was written: the custom field
            //   values and the consent row follow a successful INSERT only;
            // - otherwise the duplicate is on cod_fiscale or the card code and the
            //   email has no account. No account can be created, and nothing is
            //   sent to that address (it belongs to no member). The answer stays
            //   the GENERIC already_registered, which never names the field.
            // Only a genuine non-duplicate DB error falls through to the generic
            // 'db' message + errno-only log.
            if ($e instanceof \mysqli_sql_exception && $e->getCode() === 1062) {
                try {
                    $emailOnAccount = RegistrationAttemptNotice::emailRegistered($db, $email);
                } catch (\Throwable $lookup) {
                    SecureLogger::error('[Registration] email lookup after a duplicate key failed (errno ' . (int) $lookup->getCode() . ')');
                    return $response->withHeader('Location', RouteTranslator::route('register') . '?error=db')->withStatus(302);
                }
                if ($emailOnAccount) {
                    return $this->answerExistingAccount($response, $db, $email);
                }
                $errCode = 'already_registered';
            } else {
                SecureLogger::error('[Registration] user INSERT failed (errno ' . (int) $e->getCode() . ')');
                $errCode = 'db';
            }
            return $response->withHeader('Location', RouteTranslator::route('register') . '?error=' . $errCode)->withStatus(302);
        } finally {
            // $stmt stays null if prepare() itself threw — guard the close().
            if ($stmt instanceof \mysqli_stmt) {
                $stmt->close();
            }
        }

        // The account is now created. Everything below is a best-effort side-effect
        // (audit log, welcome/admin emails, in-app notice): a failure here — an SMTP
        // outage, a missing consent_log table on an old install — must NOT turn a
        // successful registration into a 500. Log it and still land the user on success.
        try {
            // GDPR: Log consent in audit trail (Article 7 compliance). Stays in the request.
            $this->logConsent($db, $userId, 'privacy_policy', true, $privacy_policy_version, $request);
        } catch (\Throwable $e) {
            SecureLogger::error('[Registration] consent log failed (account ' . $userId . ' was created): ' . $e->getMessage());
        }

        // Mails and the in-app notice run after the answer has gone out (where
        // the SAPI allows it), so a new signup takes as long as an address that
        // already has an account, whose notice is deferred the same way.
        AfterResponse::defer(static function () use ($db, $userId, $nome, $cognome, $email): void {
            try {
                $notificationService = new NotificationService($db);
                // Send welcome email to user
                $notificationService->sendUserRegistrationPending($userId);
                // Notify admins of new registration (email)
                $notificationService->notifyNewUserRegistration($userId);
                // Create in-app notification for admins
                $notificationService->notifyNewUserInApp($userId, trim($nome . ' ' . $cognome), $email);
            } catch (\Throwable $e) {
                SecureLogger::error('[Registration] post-registration side-effect failed (account ' . $userId . ' was created): ' . $e->getMessage());
            }
        });

        return $this->successRedirect($response);
    }

    /**
     * The address already has an account: the same redirect and page as a new
     * signup, and the holder is told by mail (after the answer has gone out)
     * that someone tried to register with it. Nothing is created or changed.
     */
    private function answerExistingAccount(Response $response, mysqli $db, string $email): Response
    {
        AfterResponse::defer(static function () use ($db, $email): void {
            RegistrationAttemptNotice::send($db, $email, 'Registration');
        });

        return $this->successRedirect($response);
    }

    /**
     * The success redirect, shared by a new signup and an address that already
     * has an account so the two answers stay byte-identical. Called after the
     * side effects are queued: AfterResponse::finalize() adds the headers that
     * let mod_php end the response before the queued mail work runs.
     */
    private function successRedirect(Response $response): Response
    {
        return AfterResponse::finalize(
            $response->withHeader('Location', RouteTranslator::route('register_success'))->withStatus(302)
        );
    }

    /**
     * Whether the submitted values fit the utenti columns they go to
     * (installer/database/schema.sql): valid UTF-8, telefono VARCHAR(20),
     * cod_fiscale VARCHAR(16), indirizzo TEXT (65535 bytes), data_nascita a
     * real calendar date in Y-m-d. Lengths of VARCHAR columns are counted in
     * characters, as the column does. nome, cognome and email lengths have
     * their own, more specific checks. Public: the backend user forms and the
     * reader's profile apply the same rule to the same columns.
     */
    public static function registrationFieldsStorable(
        string $nome,
        string $cognome,
        string $email,
        string $telefono,
        string $indirizzo,
        ?string $codFiscale,
        ?string $dataNascita
    ): bool {
        foreach ([$nome, $cognome, $email, $telefono, $indirizzo, (string) $codFiscale] as $value) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                return false;
            }
        }
        if (mb_strlen($telefono, 'UTF-8') > 20 || strlen($indirizzo) > 65535) {
            return false;
        }
        if ($codFiscale !== null && mb_strlen($codFiscale, 'UTF-8') > 16) {
            return false;
        }
        if ($dataNascita !== null) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dataNascita, $m) !== 1) {
                return false;
            }
            $year = (int) $m[1];
            if ($year < 1000 || !checkdate((int) $m[2], (int) $m[3], $year)) {
                return false;
            }
        }
        return true;
    }

    public function success(Request $request, Response $response): Response
    {
        // The page announces an administrator's approval only when one is
        // actually required (Settings -> Registration).
        $requireApproval = (bool) ConfigStore::get('registration.require_admin_approval', true);
        ob_start();
        require __DIR__ . '/../Views/auth/register_success.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function verifyEmail(Request $request, Response $response, mysqli $db): Response
    {
        $token = (string) ($request->getQueryParams()['token'] ?? '');
        // Sanitize token to prevent HTTP response splitting
        $token = str_replace(["\r", "\n"], '', $token);
        if ($token === '') {
            return $response->withHeader('Location', RouteTranslator::route('login') . '?error=invalid_token')->withStatus(302);
        }

        // mysqli runs in exception mode (ConfigStore), so prepare()/execute()
        // throw on failure. Wrap the whole verification so a DB error becomes a
        // handled redirect instead of a 500 on the verify link.
        try {
            // Ensure timezone consistency
            $db->query("SET SESSION time_zone = '+00:00'");

            // Check token: must exist, not be null, and not be expired
            $stmt = $db->prepare("SELECT id, stato FROM utenti WHERE token_verifica_email = ? AND data_token_verifica IS NOT NULL AND data_token_verifica > NOW() LIMIT 1");
            $stmt->bind_param('s', $token);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $uid = (int) $row['id'];
                $stmt->close();

                // Whether new self-registrations still need an administrator to
                // approve them AFTER they verify their email. Default true (the
                // historical behaviour). When false, verifying the email is enough
                // to activate the account.
                $requireApproval = (bool) ConfigStore::get('registration.require_admin_approval', true);

                // Both writes are bound to the token just read, still valid:
                // an administrator who suspends or deletes the account in
                // between clears it, and the link must then do nothing.
                if ($requireApproval) {
                    $stmt = $db->prepare("UPDATE utenti SET email_verificata = 1, token_verifica_email = NULL, data_token_verifica = NULL WHERE id = ? AND token_verifica_email = ? AND data_token_verifica > NOW()");
                } else {
                    // No admin approval required: activate on email verification, but
                    // ONLY for a genuinely fresh, never-verified registration
                    // (email_verificata = 0). 'sospeso' is ALSO the state an admin
                    // sets to suspend an already-verified user, whose old
                    // verification token is not cleared on suspend — without the
                    // email_verificata = 0 gate a stale link would silently
                    // un-suspend them (auth bypass). The stato CASE is listed
                    // BEFORE email_verificata = 1 on purpose: MySQL evaluates SET
                    // assignments left-to-right, so the CASE reads the OLD (0)
                    // value; reversing the order would make it always see 1.
                    $stmt = $db->prepare("UPDATE utenti SET stato = CASE WHEN stato = 'sospeso' AND email_verificata = 0 THEN 'attivo' ELSE stato END, email_verificata = 1, token_verifica_email = NULL, data_token_verifica = NULL WHERE id = ? AND token_verifica_email = ? AND data_token_verifica > NOW()");
                }
                $stmt->bind_param('is', $uid, $token);
                $stmt->execute();
                $verified = $stmt->affected_rows === 1;
                $stmt->close();
                if (!$verified) {
                    // The token was cleared or replaced since it was read.
                    return $response->withHeader('Location', RouteTranslator::route('login') . '?error=token_expired')->withStatus(302);
                }

                // Pending-approval accounts get the "await approval" notice; the
                // ones that can sign in are told so. That is decided by the
                // account, not by the setting: with approval required, an account
                // the administrator has already activated ("approve and send the
                // activation email") is active when its holder follows the link.
                $stateStmt = $db->prepare('SELECT stato FROM utenti WHERE id = ?');
                $stateStmt->bind_param('i', $uid);
                $stateStmt->execute();
                $stateNow = (string) ($stateStmt->get_result()->fetch_row()[0] ?? '');
                $stateStmt->close();
                $verifiedQuery = $stateNow === 'attivo' ? '?verified=1&activated=1' : '?verified=1';
                return $response->withHeader('Location', RouteTranslator::route('login') . $verifiedQuery)->withStatus(302);
            }
            $stmt->close();
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('[registration] email verification failed', ['error' => $e->getMessage()]);
            return $response->withHeader('Location', RouteTranslator::route('login') . '?error=server')->withStatus(302);
        }

        // Token is expired or invalid
        return $response->withHeader('Location', RouteTranslator::route('login') . '?error=token_expired')->withStatus(302);
    }

    private function generateTessera(mysqli $db): string
    {
        do {
            $random = strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
            $tessera = 'T' . $random;
            $stmt = $db->prepare("SELECT id FROM utenti WHERE codice_tessera = ?");
            $stmt->bind_param("s", $tessera);
            $stmt->execute();
            $exists = $stmt->get_result()->num_rows > 0;
            $stmt->close();
        } while ($exists);
        return $tessera;
    }

    /**
     * Ensure data_token_verifica column exists (migration for existing installations)
     */
    private function ensureTokenVerificaColumn(mysqli $db): void
    {
        try {
            $result = $db->query("SHOW COLUMNS FROM utenti LIKE 'data_token_verifica'");
            if ($result && $result->num_rows === 0) {
                // Column doesn't exist, add it
                $db->query("ALTER TABLE utenti ADD COLUMN data_token_verifica datetime DEFAULT NULL AFTER token_verifica_email");
            }
        } catch (\Throwable $e) {
            // Log but don't fail - column might already exist or this is a new installation
            error_log("Migration check for data_token_verifica: " . $e->getMessage());
        }
    }

    /**
     * Log consent to audit trail (GDPR Article 7 compliance)
     */
    private function logConsent(mysqli $db, int $userId, string $consentType, bool $consentGiven, ?string $version, Request $request): void
    {
        try {
            // Check if consent_log table exists (graceful degradation for upgrades)
            $result = $db->query("SHOW TABLES LIKE 'consent_log'");
            if (!$result || $result->num_rows === 0) {
                return;
            }

            $serverParams = $request->getServerParams();
            $ipAddress = $serverParams['REMOTE_ADDR'] ?? null;
            $userAgent = $serverParams['HTTP_USER_AGENT'] ?? null;
            $consentGivenInt = $consentGiven ? 1 : 0;

            $stmt = $db->prepare("
                INSERT INTO consent_log (utente_id, consent_type, consent_given, consent_version, ip_address, user_agent)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param('isisss', $userId, $consentType, $consentGivenInt, $version, $ipAddress, $userAgent);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            // Log but don't fail registration if consent logging fails
            error_log("Failed to log consent: " . $e->getMessage());
        }
    }
}
