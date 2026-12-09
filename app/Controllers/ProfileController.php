<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\RememberMeService;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ProfileController
{
    public function show(Request $request, Response $response, mysqli $db, mixed $container = null): Response
    {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0)
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);
        $stmt = $db->prepare("SELECT id, nome, cognome, email, codice_tessera, stato, tipo_utente, data_ultimo_accesso, data_nascita, telefono, sesso, indirizzo, cod_fiscale, data_scadenza_tessera, locale FROM utenti WHERE id = ? LIMIT 1");
        if (!$stmt) {
            SecureLogger::error('ProfileController: prepare failed for profile SELECT', [
                'user_id' => $uid,
                'db_error' => $db->error
            ]);
            // Don't redirect back to profile (would loop) — return 500
            return $response->withStatus(500);
        }
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        // Custom registration fields (issue #255): definitions + this user's values.
        $customFields = \App\Support\RegistrationFields::definitions($db);
        $customFieldValues = \App\Support\RegistrationFields::valuesForUser($db, $uid);
        ob_start();
        require __DIR__ . '/../Views/profile/index.php';
        $content = ob_get_clean();

        // Use frontend layout for normal users, admin layout for admin/staff
        $isAdminOrStaff = isset($_SESSION['user']['tipo_utente']) &&
            ($_SESSION['user']['tipo_utente'] === 'admin' || $_SESSION['user']['tipo_utente'] === 'staff');

        ob_start();
        $title = __('Profilo') . ' - ' . __('Biblioteca');
        if ($isAdminOrStaff) {
            require __DIR__ . '/../Views/layout.php';
        } else {
            require __DIR__ . '/../Views/frontend/layout.php';
        }
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function changePassword(Request $request, Response $response, mysqli $db): Response
    {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0)
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);
        $data = (array) ($request->getParsedBody() ?? []);

        // CSRF validated by CsrfMiddleware
        $currentPassword = (string) ($data['current_password'] ?? '');
        $p1 = (string) ($data['password'] ?? '');
        $p2 = (string) ($data['password_confirm'] ?? '');
        if ($p1 === '' || $p1 !== $p2) {
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=password_mismatch')->withStatus(302);
        }

        // Verify current password
        $stmt = $db->prepare("SELECT password FROM utenti WHERE id = ?");
        if (!$stmt) {
            SecureLogger::error('ProfileController: prepare failed for password SELECT', [
                'user_id' => $uid,
                'db_error' => $db->error
            ]);
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=server')->withStatus(302);
        }
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();
        if (!$user || !password_verify($currentPassword, $user['password'])) {
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=wrong_current_password')->withStatus(302);
        }

        // Validate password length (min 8, max 72 — bcrypt silently truncates at 72 bytes)
        if (strlen($p1) < 8) {
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=password_too_short')->withStatus(302);
        }
        if (strlen($p1) > 72) {
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=password_too_long')->withStatus(302);
        }

        if (!preg_match('/[A-Z]/', $p1) || !preg_match('/[a-z]/', $p1) || !preg_match('/[0-9]/', $p1)) {
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=password_needs_upper_lower_number')->withStatus(302);
        }

        $hash = password_hash($p1, PASSWORD_DEFAULT);

        // One act, not two. In autocommit the UPDATE lands by itself, so a
        // revocation that failed afterwards would leave the new password in
        // place with the old devices still signed in — and this page would say
        // they had been signed out.
        //
        // Changing the password signs out every other device — the remember-me
        // cookies and the Mobile API tokens the old password authorised — while
        // keeping the session this was typed in, which is the one the person is
        // looking at.
        $revoked = ['sessions' => 0, 'mobile' => 0, 'calendar' => 0];
        try {
            \App\Support\CredentialRevoker::atomically($db, static function () use ($db, $hash, $uid, &$revoked): void {
                $write = $db->prepare("UPDATE utenti SET password = ? WHERE id = ?");
                if ($write === false) {
                    throw new \RuntimeException($db->error);
                }
                $write->bind_param('si', $hash, $uid);
                $write->execute();
                $write->close();

                $revoked = \App\Support\CredentialRevoker::revokeAll($db, $uid, true);
            });
        } catch (\Throwable $e) {
            SecureLogger::error('ProfileController: password change rolled back, the other devices could not be signed out', [
                'user_id' => $uid,
                'error' => $e->getMessage(),
            ]);
            $profileUrl = RouteTranslator::route('profile');

            return $response->withHeader('Location', $profileUrl . '?error=server')->withStatus(302);
        }

        // The confirmation travels in the URL and the profile page words it.
        // A session flash is printed by the admin layout only: a reader never
        // saw it, and an operator met it pages later.
        $success = ($revoked['sessions'] + $revoked['mobile']) > 0 ? 'password_devices' : 'password';
        return $response->withHeader('Location', RouteTranslator::route('profile') . '?success=' . $success)->withStatus(302);
    }

    public function update(Request $request, Response $response, mysqli $db): Response
    {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0)
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);

        $data = (array) ($request->getParsedBody() ?? []);

        // CSRF validated by CsrfMiddleware

        // Extract and sanitize input
        $nome = trim(strip_tags((string) ($data['nome'] ?? '')));
        $cognome = trim(strip_tags((string) ($data['cognome'] ?? '')));
        $telefono = trim(strip_tags((string) ($data['telefono'] ?? '')));
        $data_nascita = trim(strip_tags((string) ($data['data_nascita'] ?? '')));
        $cod_fiscale = trim(strip_tags((string) ($data['cod_fiscale'] ?? '')));
        $sesso = trim(strip_tags((string) ($data['sesso'] ?? '')));
        $indirizzo = trim(strip_tags((string) ($data['indirizzo'] ?? '')));

        // Only process locale when the field was actually posted (single-locale installs omit it)
        $localeProvided = \array_key_exists('locale', $data);
        $locale = $localeProvided ? trim(strip_tags((string) $data['locale'])) : null;

        // Convert empty strings to null for optional fields
        $telefono = empty($telefono) ? null : $telefono;
        $data_nascita = empty($data_nascita) ? null : $data_nascita;
        $cod_fiscale = empty($cod_fiscale) ? null : $cod_fiscale;
        $indirizzo = empty($indirizzo) ? null : $indirizzo;

        // Validate sesso - only allow M, F, Altro, or empty (must match DB ENUM)
        $sesso = empty($sesso) ? null : $sesso;
        if ($sesso !== null && !\in_array($sesso, ['M', 'F', 'Altro'], true)) {
            $sesso = null; // Invalid value, set to null
        }

        // Validate locale. An empty value explicitly means "site default";
        // an unknown non-empty value is ignored instead of resetting the user.
        if ($localeProvided) {
            $availableLocales = \App\Support\I18n::getAvailableLocales();
            $locale = \App\Support\I18n::normalizeLocaleCode((string) $locale);
            if ($locale === '') {
                $locale = null;
            } elseif (!isset($availableLocales[$locale])) {
                $localeProvided = false;
                $locale = null;
            }
        }

        // Validate required fields. Surname/phone/address follow the admin
        // toggles (issue #255) so a member can't blank a field the library
        // requires. An optional surname is stored as '' — the column is NOT
        // NULL by design so display paths that CONCAT nome+cognome stay whole.
        if (empty($nome)
            || ($cognome === '' && \App\Support\RegistrationFields::isRequired('cognome'))
            || ($telefono === null && \App\Support\RegistrationFields::isRequired('telefono'))
            || ($indirizzo === null && \App\Support\RegistrationFields::isRequired('indirizzo'))
        ) {
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=required_fields')->withStatus(302);
        }

        // Lengths and the birth date used to be left to the database, which
        // answered every one of them with the generic "server error".
        if (mb_strlen($nome, 'UTF-8') > 100 || mb_strlen($cognome, 'UTF-8') > 100) {
            return $response->withHeader('Location', RouteTranslator::route('profile') . '?error=name_too_long')->withStatus(302);
        }
        if (!\App\Controllers\RegistrationController::registrationFieldsStorable($nome, $cognome, '', (string) $telefono, (string) $indirizzo, $cod_fiscale, $data_nascita)) {
            return $response->withHeader('Location', RouteTranslator::route('profile') . '?error=invalid_field')->withStatus(302);
        }

        // Custom registration fields (issue #255): validate before writing.
        // enforceRequired=false — a field marked obbligatorio AFTER this user
        // signed up must not wall them out of unrelated profile edits (they
        // never saw it). Format checks still apply to anything they typed.
        $customValues = null;
        $customFieldsSubmitted = array_key_exists('custom_fields_present', $data)
            || array_key_exists('custom_field', $data);
        if ($customFieldsSubmitted) {
            $customDefinitions = \App\Support\RegistrationFields::definitions($db);
            $customValidation = \App\Support\RegistrationFields::validate($customDefinitions, $data, false);
            if ($customValidation['error'] !== null) {
                // Name the actual problem instead of the generic "required fields"
                // banner (which is wrong when the user did fill the field).
                $customError = $customValidation['error_reason'] === 'format' ? 'custom_field_invalid' : 'required_fields';
                $profileUrl = RouteTranslator::route('profile');
                return $response->withHeader('Location', $profileUrl . '?error=' . $customError)->withStatus(302);
            }
            $customValues = $customValidation['values'];
        }

        // Fields the admin has hidden (sesso / codice fiscale) are not on the
        // form, so the request carries nothing for them: keep the stored value
        // instead of wiping it, and ignore anything a crafted request sends.
        if (!\App\Support\RegistrationFields::isVisible('sesso')
            || !\App\Support\RegistrationFields::isVisible('cod_fiscale')
        ) {
            $storedStmt = $db->prepare('SELECT sesso, cod_fiscale FROM utenti WHERE id = ? LIMIT 1');
            if (!$storedStmt) {
                SecureLogger::error('ProfileController: prepare failed for hidden-field lookup', [
                    'user_id' => $uid,
                    'db_error' => $db->error
                ]);
                $profileUrl = RouteTranslator::route('profile');
                return $response->withHeader('Location', $profileUrl . '?error=server')->withStatus(302);
            }
            $storedStmt->bind_param('i', $uid);
            $storedStmt->execute();
            $stored = $storedStmt->get_result()->fetch_assoc() ?: [];
            $storedStmt->close();
            if (!\App\Support\RegistrationFields::isVisible('sesso')) {
                $sesso = isset($stored['sesso']) ? (string) $stored['sesso'] : null;
            }
            if (!\App\Support\RegistrationFields::isVisible('cod_fiscale')) {
                $cod_fiscale = isset($stored['cod_fiscale']) ? (string) $stored['cod_fiscale'] : null;
            }
        }

        // Update user — only include locale in SQL when the field was posted
        if ($localeProvided) {
            $stmt = $db->prepare("UPDATE utenti SET nome = ?, cognome = ?, telefono = ?, data_nascita = ?, cod_fiscale = ?, sesso = ?, indirizzo = ?, locale = ? WHERE id = ?");
        } else {
            $stmt = $db->prepare("UPDATE utenti SET nome = ?, cognome = ?, telefono = ?, data_nascita = ?, cod_fiscale = ?, sesso = ?, indirizzo = ? WHERE id = ?");
        }
        if (!$stmt) {
            SecureLogger::error('ProfileController: prepare failed for profile update', [
                'user_id' => $uid,
                'db_error' => $db->error
            ]);
            $profileUrl = RouteTranslator::route('profile');
            return $response->withHeader('Location', $profileUrl . '?error=server')->withStatus(302);
        }
        if ($localeProvided) {
            $stmt->bind_param('ssssssssi', $nome, $cognome, $telefono, $data_nascita, $cod_fiscale, $sesso, $indirizzo, $locale, $uid);
        } else {
            $stmt->bind_param('sssssssi', $nome, $cognome, $telefono, $data_nascita, $cod_fiscale, $sesso, $indirizzo, $uid);
        }

        // Profile row + custom field values land atomically: a failed custom
        // value write rolls back the profile update too, so the user never
        // sees "saved" with half the form persisted.
        $updated = false;
        $previousDisplayName = null;
        try {
            $db->begin_transaction();

            // The session can be stale after an administrator or another
            // request edits this account. Capture and lock the real DB value in
            // the same transaction as the UPDATE so review-cache invalidation
            // compares against an authoritative before-value.
            $beforeStmt = $db->prepare('SELECT nome, cognome FROM utenti WHERE id = ? FOR UPDATE');
            if ($beforeStmt === false) {
                throw new \RuntimeException('unable to prepare profile before-value query: ' . $db->error);
            }
            try {
                $beforeStmt->bind_param('i', $uid);
                if (!$beforeStmt->execute()) {
                    throw new \RuntimeException('unable to read profile before-value: ' . $beforeStmt->error);
                }
                $beforeNome = null;
                $beforeCognome = null;
                $beforeStmt->bind_result($beforeNome, $beforeCognome);
                if (!$beforeStmt->fetch()) {
                    throw new \RuntimeException('profile row disappeared before update');
                }
                $previousDisplayName = trim((string) $beforeNome . ' ' . (string) $beforeCognome);
            } finally {
                $beforeStmt->close();
            }

            $updated = $stmt->execute();
            if ($updated) {
                if ($customValues !== null) {
                    \App\Support\RegistrationFields::saveValues($db, $uid, $customValues);
                }
                $db->commit();
            } else {
                $db->rollback();
            }
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // best-effort — never mask the original error
            }
            SecureLogger::error('ProfileController: profile/custom-field save failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
            $updated = false;
        }

        if ($updated) {
            // The cached reviews block (#387) stores the reviewer display name as
            // CONCAT(nome,' ',cognome). Only invalidate it when that name really
            // changed — a phone/locale/address-only edit must not churn the
            // public review caches. The before-value was read from the locked DB
            // row, not the potentially stale session.
            $newDisplayName = trim($nome . ' ' . $cognome);
            if ($newDisplayName !== $previousDisplayName) {
                \App\Support\ContentCache::deferReviewsChanged();
            }
            // Update session data
            $_SESSION['user']['name'] = $newDisplayName;
            // Apply locale change immediately (only when locale was in the form)
            if ($localeProvided) {
                $runtimeLocale = \App\Support\I18n::resolveUserLocale($locale);
                \App\Support\I18n::setLocale($runtimeLocale);
                $_SESSION['locale'] = $runtimeLocale;
                $_SESSION['user']['locale'] = $locale;
            }
        } else {
            SecureLogger::error('ProfileController: profile update failed', [
                'user_id' => $uid,
                'db_error' => $stmt->error
            ]);
        }

        $stmt->close();
        // Confirmation and failure travel in the URL, where the profile page
        // words them for every kind of account (see changePassword()).
        if (!$updated) {
            return $response->withHeader('Location', RouteTranslator::route('profile') . '?error=server')->withStatus(302);
        }
        $response = $response->withHeader('Location', RouteTranslator::route('profile') . '?success=profile')->withStatus(302);
        if ($localeProvided) {
            // Keep the cookie the login page reads once the session is gone in
            // step with the preference just saved (an empty choice means "site
            // default": the cookie then carries the language that resolves to).
            $response = $response->withAddedHeader(
                'Set-Cookie',
                \App\Controllers\LanguageController::localeCookie(\App\Support\I18n::resolveUserLocale($locale))
            );
        }
        return $response;
    }

    /**
     * Get active sessions for the current user (API endpoint).
     */
    public function getSessions(Request $request, Response $response, mysqli $db): Response
    {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0) {
            $response->getBody()->write(json_encode(['error' => __('Non autorizzato')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        try {
            $rememberMeService = new RememberMeService($db);
            $sessions = $rememberMeService->getActiveSessions($uid);

            $json = json_encode(['sessions' => $sessions]);
            if ($json === false) {
                throw new \RuntimeException('JSON encoding failed: ' . json_last_error_msg());
            }
            $response->getBody()->write($json);
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            SecureLogger::error('ProfileController: getSessions failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
            $response->getBody()->write(json_encode(['error' => __('Errore durante il recupero delle sessioni')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Revoke a specific session (API endpoint).
     */
    public function revokeSession(Request $request, Response $response, mysqli $db): Response
    {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0) {
            $response->getBody()->write(json_encode(['error' => __('Non autorizzato')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $data = (array) ($request->getParsedBody() ?? []);

        // CSRF validated by CsrfMiddleware

        $sessionId = (int) ($data['session_id'] ?? 0);

        if ($sessionId <= 0) {
            $response->getBody()->write(json_encode(['error' => __('ID sessione non valido')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        try {
            $rememberMeService = new RememberMeService($db);
            $success = $rememberMeService->revokeSession($sessionId, $uid);

            if ($success) {
                $json = json_encode(['success' => true, 'message' => __('Sessione revocata')]);
                if ($json === false) {
                    throw new \RuntimeException('JSON encoding failed: ' . json_last_error_msg());
                }
                $response->getBody()->write($json);
            } else {
                $response->getBody()->write(json_encode(['error' => __('Impossibile revocare la sessione')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            SecureLogger::error('ProfileController: revokeSession failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
            $response->getBody()->write(json_encode(['error' => __('Errore durante la revoca della sessione')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Revoke all sessions except the current one (API endpoint).
     */
    public function revokeAllSessions(Request $request, Response $response, mysqli $db): Response
    {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0) {
            $response->getBody()->write(json_encode(['error' => __('Non autorizzato')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        // CSRF validated by CsrfMiddleware

        try {
            $rememberMeService = new RememberMeService($db);
            // Note: revokeAllTokens() preserves the current session if possible
            $revoked = $rememberMeService->revokeAllTokens($uid);

            $json = json_encode([
                'success' => true,
                'message' => \sprintf(__('Revocate %d sessioni'), $revoked),
                'revoked' => $revoked
            ]);
            if ($json === false) {
                throw new \RuntimeException('JSON encoding failed: ' . json_last_error_msg());
            }
            $response->getBody()->write($json);
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            SecureLogger::error('ProfileController: revokeAllSessions failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
            $response->getBody()->write(json_encode(['error' => __('Errore durante la revoca delle sessioni')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }
}
