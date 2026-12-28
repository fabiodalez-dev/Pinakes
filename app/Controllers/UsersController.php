<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\Csrf;
use App\Support\Csv;
use App\Support\NotificationService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class UsersController
{
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }

        // Fetch pending users (suspended, awaiting approval). 'sospeso' is also
        // the state of an account the administrator suspended or deleted (kept
        // for its history), and those are not registrations to approve. There
        // is no column that tells them apart, so the box leaves out what was
        // certainly an active account once: one marked as deleted, one that has
        // signed in (never possible while waiting) and one that has loans.
        $pendingUsers = [];
        $result = $db->query("
            SELECT id, nome, cognome, email, telefono, created_at, codice_tessera
            FROM utenti
            WHERE stato = 'sospeso'" . \App\Support\Permissions::accountScopeSql() . "
              AND data_ultimo_accesso IS NULL
              AND (note_utente IS NULL OR note_utente NOT LIKE '%[ELIMINATO IL %')
              AND NOT EXISTS (SELECT 1 FROM prestiti p WHERE p.utente_id = utenti.id)
            ORDER BY created_at DESC
            LIMIT 10
        ");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $pendingUsers[] = $row;
            }
            $result->free();
        }

        ob_start();
        require __DIR__ . '/../Views/utenti/index.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function createForm(Request $request, Response $response, ?mysqli $db = null): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $roleChoices = $db !== null && ($_SESSION['user']['tipo_utente'] ?? '') === 'admin' ? (new \App\Models\CustomRoleRepository($db))->all() : [];
        $availableLocales = \App\Support\I18n::getAvailableLocales();
        $selectedLocale = $this->installationLocale();
        $patronTypes = $db !== null ? \App\Support\PatronTypeAssignment::choices($db) : [];
        $patronTypeId = null;
        $defaultPatronTypeId = $db !== null ? (new \App\Services\CirculationPolicy($db))->defaultTypeId() : null;
        ob_start();
        require __DIR__ . '/../Views/utenti/crea_utente.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function store(Request $request, Response $response, mysqli $db): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        $currentUserRole = (string) ($_SESSION['user']['tipo_utente'] ?? '');

        // CSRF validated by CsrfMiddleware

        $nome = trim(strip_tags((string) ($data['nome'] ?? '')));
        $cognome = trim(strip_tags((string) ($data['cognome'] ?? '')));
        $email = trim(strip_tags((string) ($data['email'] ?? '')));
        $telefono = trim(strip_tags((string) ($data['telefono'] ?? '')));
        $requestedRole = (string) ($data['tipo_utente'] ?? $data['ruolo'] ?? 'standard');
        $allowedRoles = ['standard', 'premium'];
        if ($currentUserRole === 'admin') {
            $allowedRoles = ['standard', 'premium', 'staff', 'admin'];
        } elseif ($currentUserRole === 'staff') {
            $allowedRoles = ['standard', 'premium', 'staff'];
        }
        if (!in_array($requestedRole, $allowedRoles, true)) {
            $requestedRole = 'standard';
        }
        $role = $requestedRole;
        $isAdmin = $role === 'admin';

        if ($nome === '' || $email === ''
            || ($cognome === '' && \App\Support\RegistrationFields::isRequired('cognome'))
        ) {
            return $response->withHeader('Location', url('/admin/users/create?error=missing_fields'))->withStatus(302);
        }

        // Validate input lengths
        if (mb_strlen($nome, 'UTF-8') > 100 || mb_strlen($cognome, 'UTF-8') > 100) {
            return $response->withHeader('Location', url('/admin/users/create?error=name_too_long'))->withStatus(302);
        }

        if (mb_strlen($email, 'UTF-8') > 255) {
            return $response->withHeader('Location', url('/admin/users/create?error=email_too_long'))->withStatus(302);
        }

        // Reject a duplicate email up front with a clear message instead of letting the
        // INSERT trip the UNIQUE(email) constraint. The SELECT is wrapped too: mysqli is in
        // exception mode, so even a read failure here would otherwise throw and 500.
        try {
            $dupStmt = $db->prepare("SELECT id FROM utenti WHERE email = ? LIMIT 1");
            $dupStmt->bind_param('s', $email);
            $dupStmt->execute();
            $emailTaken = $dupStmt->get_result()->num_rows > 0;
            $dupStmt->close();
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('[Users] email lookup failed (errno ' . (int) $e->getCode() . ')');
            return $response->withHeader('Location', url('/admin/users/create?error=db_error'))->withStatus(302);
        }
        if ($emailTaken) {
            return $response->withHeader('Location', url('/admin/users/create?error=email_exists'))->withStatus(302);
        }

        if (mb_strlen($telefono, 'UTF-8') > 20) {
            return $response->withHeader('Location', url('/admin/users/create?error=phone_too_long'))->withStatus(302);
        }

        if (!$isAdmin && $telefono === '' && \App\Support\RegistrationFields::isRequired('telefono')) {
            return $response->withHeader('Location', url('/admin/users/create?error=missing_fields'))->withStatus(302);
        }

        $indirizzo = trim(strip_tags((string) ($data['indirizzo'] ?? '')));
        $indirizzo = $indirizzo !== '' ? $indirizzo : null;
        if (!$isAdmin && $indirizzo === null && \App\Support\RegistrationFields::isRequired('indirizzo')) {
            return $response->withHeader('Location', url('/admin/users/create?error=missing_fields'))->withStatus(302);
        }

        $cod_fiscale = strtoupper(trim((string) ($data['cod_fiscale'] ?? '')));
        $cod_fiscale = $cod_fiscale !== '' ? $cod_fiscale : null;

        $dataNascita = trim((string) ($data['data_nascita'] ?? ''));
        $dataNascita = $dataNascita !== '' ? $dataNascita : null;

        $sesso = trim((string) ($data['sesso'] ?? ''));
        $sesso = $sesso !== '' ? $sesso : null;
        if ($sesso !== null && !\in_array($sesso, ['M', 'F', 'Altro'], true)) {
            $sesso = null; // Invalid value, set to null
        }
        // Fields the admin has hidden are not collected for new accounts.
        if (!\App\Support\RegistrationFields::isVisible('sesso')) {
            $sesso = null;
        }
        if (!\App\Support\RegistrationFields::isVisible('cod_fiscale')) {
            $cod_fiscale = null;
        }

        $note = trim(strip_tags((string) ($data['note_utente'] ?? '')));
        $note = $note !== '' ? $note : null;
        // New accounts start from the installation language unless the admin
        // explicitly selects another active interface language.
        $locale = $this->localeFromInput($data['locale'] ?? null, $this->installationLocale());

        $codiceTesseraInput = trim((string) ($data['codice_tessera'] ?? ''));
        $dataScadenzaInput = trim((string) ($data['data_scadenza_tessera'] ?? ''));

        if ($isAdmin) {
            $codiceTessera = $this->generateAdminCode($db);
            $dataScadenzaTessera = null;
        } else {
            $codiceTessera = $codiceTesseraInput !== '' ? $codiceTesseraInput : $this->generateTessera($db);
            $dataScadenzaTessera = $dataScadenzaInput !== '' ? $dataScadenzaInput : null;
        }
        // Patron type (circulation rules) and, when asked, the card expiry it
        // implies (today + the type's card duration). The checkbox is ticked
        // by default on this form, so it fills an empty date only: a date the
        // librarian typed wins. (The edit form opts in explicitly and
        // recomputes, see update().)
        $patronTypeId = \App\Support\PatronTypeAssignment::fromSubmission($db, $data);
        // The form pre-fills a 5-year date as a suggestion and flags it
        // (card_expiry_prefilled=1) until the librarian edits the field: that
        // date is not "typed", the type's card duration replaces it, and it
        // stays when the type has no card duration.
        $expiryTyped = $dataScadenzaInput !== '' && (string) ($data['card_expiry_prefilled'] ?? '0') !== '1';
        if (!$isAdmin && in_array($role, ['standard', 'premium'], true) && !empty($data['card_auto']) && !$expiryTyped) {
            $dataScadenzaTessera = \App\Support\PatronTypeAssignment::automaticCardExpiry($db, $patronTypeId) ?? $dataScadenzaTessera;
        }

        $fieldError = self::accountFieldsError($nome, $cognome, $email, true, $telefono, $indirizzo, $cod_fiscale, $dataNascita, $dataScadenzaInput);
        if ($fieldError !== null) {
            return $response->withHeader('Location', url('/admin/users/create?error=' . $fieldError))->withStatus(302);
        }

        $stato = (string) ($data['stato'] ?? ($isAdmin ? 'attivo' : 'attivo'));
        if (!in_array($stato, ['attivo', 'sospeso', 'scaduto'], true)) {
            $stato = 'attivo';
        }

        $rawPassword = (string) ($data['password'] ?? '');
        // The same rule the edit form, the profile and the registration apply.
        // An administrator's typed password is not used (they set their own
        // through the invitation), so it is not judged either.
        if ($rawPassword !== '' && !$isAdmin) {
            $passwordError = self::passwordPolicyError($rawPassword);
            if ($passwordError !== null) {
                return $response->withHeader('Location', url('/admin/users/create?error=' . $passwordError))->withStatus(302);
            }
        }
        $passwordHash = $rawPassword !== '' ? password_hash($rawPassword, PASSWORD_DEFAULT) : null;

        $sendSetupEmail = false;
        if ($passwordHash === null || $isAdmin) {
            $passwordHash = password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);
            $sendSetupEmail = true;
        }

        // The token is NOT written here. It is issued by PasswordSetupToken
        // after the row exists, which is the only place that knows the whole
        // contract: hash stored, original mailed, expiry in the future. This
        // INSERT used to write the token in clear with the current instant
        // beside it, and the recovery page looks up a hash and demands a future
        // expiry — so every invitation was refused the moment it was followed.
        $tokenReset = null;
        $dataTokenReset = null;

        $telefono = $telefono !== '' ? $telefono : null;
        $emailVerificata = $isAdmin ? 1 : 1; // l'admin crea utenti già verificati

        $types = str_repeat('s', 15) . 'i' . str_repeat('s', 2) . 'ii';

        // Exception mode: a failed INSERT throws. prepare()/bind_param() can throw too under
        // MYSQLI_REPORT_STRICT, so they're inside the try — map a UNIQUE violation (1062) to
        // the precise field that collided (email / codice_tessera / cod_fiscale); the admin can
        // input all three; everything else is a generic db_error, never a 500.
        $stmt = null;
        try {
            [$customRoleId, $digitalAccess] = \App\Support\UserRoleAssignment::fromSubmission($data, null, $db);
            // Administrator and Staff accounts hold every permission: a custom role or digital
            // grant left on them would silently come back if the account were ever demoted.
            if (in_array($role, ['admin', 'staff'], true)) {
                [$customRoleId, $digitalAccess] = [null, 0];
            }
            $stmt = $db->prepare("INSERT INTO utenti (
                nome, cognome, email, telefono, password, indirizzo, cod_fiscale, data_nascita, sesso,
                codice_tessera, data_scadenza_tessera, stato, tipo_utente, note_utente, locale,
                email_verificata, token_reset_password, data_token_reset, ruolo_id, accesso_digitale
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param(
                $types,
                $nome,
                $cognome,
                $email,
                $telefono,
                $passwordHash,
                $indirizzo,
                $cod_fiscale,
                $dataNascita,
                $sesso,
                $codiceTessera,
                $dataScadenzaTessera,
                $stato,
                $role,
                $note,
                $locale,
                $emailVerificata,
                $tokenReset,
                $dataTokenReset,
                $customRoleId,
                $digitalAccess
            );
            // The type may have been removed since form validation. Account
            // creation and assignment must succeed together; otherwise a
            // reported failure would still leave a newly created account.
            \App\Support\DbAtomic::run($db, static function () use ($stmt, $db, $patronTypeId, &$userId): void {
                $stmt->execute();
                $userId = (int) $stmt->insert_id;
                \App\Support\PatronTypeAssignment::save($db, $userId, $patronTypeId);
            }, 'Users.create');
        } catch (\Throwable $e) {
            $code = ($e instanceof \mysqli_sql_exception) ? \App\Support\UniqueViolation::errorCode($e) : 'db_error';
            if ($code === 'db_error') {
                \App\Support\SecureLogger::error('[Users] create INSERT failed (errno ' . (int) $e->getCode() . ')');
            }
            return $response->withHeader('Location', url('/admin/users/create?error=' . $code))->withStatus(302);
        } finally {
            // $stmt stays null if prepare() itself threw — guard the close().
            if ($stmt instanceof \mysqli_stmt) {
                $stmt->close();
            }
        }

        $notifier = new NotificationService($db);

        // One token per invitation, minted now and carried to the email as the
        // original. issue() returns null when it could not be stored, and the
        // notifier then declines to send a link that could not work.
        $setupToken = $sendSetupEmail ? \App\Support\PasswordSetupToken::issue($db, $userId) : null;

        // Whether the invitation actually left. The notifier returns false when
        // it has no trustworthy address to build the link from, or when the
        // mail itself fails — and an account created with a setup link that was
        // never sent looks identical to one that works: the operator is told
        // "created", nobody arrives, and the reason is only in a log.
        $inviteSent = true;

        if ($isAdmin) {
            if ($sendSetupEmail) {
                $inviteSent = $notifier->sendAdminInvitation($userId, $setupToken);
            }
        } else {
            // Audit logging for user creation
            \App\Support\SecureLogger::info('New user created', [
                'user_id' => $userId,
                'name' => $nome . ' ' . $cognome,
                'email' => $email,
                'role' => $role,
                'created_by' => $_SESSION['user']['id'] ?? 'unknown',
                'created_by_role' => $_SESSION['user']['tipo_utente'] ?? 'unknown'
            ]);

            if ($sendSetupEmail) {
                $inviteSent = $notifier->sendUserPasswordSetup($userId, $setupToken);
            }
            if ($stato === 'attivo') {
                $notifier->sendUserAccountApproved($userId);
            }
        }

        $createdUrl = url('/admin/users?created=1') . ($inviteSent ? '' : '&invite=failed');

        return $response->withHeader('Location', $createdUrl)->withStatus(302);
    }

    public function editForm(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $stmt = $db->prepare("SELECT * FROM utenti WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 0) {
            return $response->withStatus(404);
        }
        $utente = $result->fetch_assoc();
        $stmt->close();
        if (!\App\Support\UserRoleAssignment::canEdit($utente)) { return $response->withStatus(403); }

        $roleChoices = ($_SESSION['user']['tipo_utente'] ?? '') === 'admin' ? (new \App\Models\CustomRoleRepository($db))->all() : [];
        $shownPermissions = \App\Support\Hooks::apply('user.form.permissions', ['ruolo_id' => $utente['ruolo_id'], 'accesso_digitale' => $utente['accesso_digitale']], [$id]);
        if (is_array($shownPermissions)) {
            $utente['ruolo_id'] = $shownPermissions['ruolo_id'] ?? null;
            $utente['accesso_digitale'] = $shownPermissions['accesso_digitale'] ?? 0;
        }
        $availableLocales = \App\Support\I18n::getAvailableLocales();
        $selectedLocale = $this->localeFromInput(
            $utente['locale'] ?? null,
            $this->installationLocale()
        );

        // Custom registration field values (issue #255) — shown read-only so the
        // admin can see community handles (e.g. Telegram) alongside the account.
        $customFieldValues = \App\Support\RegistrationFields::labelledValuesForUser($db, $id);

        $patronTypeId = isset($utente['tipologia_id']) ? (int) $utente['tipologia_id'] : null;
        $patronTypes = \App\Support\PatronTypeAssignment::choices($db, $patronTypeId);
        $defaultPatronTypeId = (new \App\Services\CirculationPolicy($db))->defaultTypeId();

        ob_start();
        require __DIR__ . '/../Views/utenti/modifica_utente.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function update(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $data = (array) $request->getParsedBody();
        $currentUserRole = (string) ($_SESSION['user']['tipo_utente'] ?? '');
        $currentUserId = (int) ($_SESSION['user']['id'] ?? 0);

        // CSRF validated by CsrfMiddleware

        // IDOR Protection: Staff can only edit themselves, admins can edit anyone
        if ($currentUserRole === 'staff' && $currentUserId !== $id) {
            return $response->withStatus(403);
        }

        $stmt = $db->prepare("SELECT * FROM utenti WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $original = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$original) {
            return $response->withStatus(404);
        }
        if (!\App\Support\UserRoleAssignment::canEdit($original)) { return $response->withStatus(403); }

        // Replacing one's OWN password here must prove the current one, exactly as
        // the profile's change-password form does: an unattended or hijacked operator
        // session must not be able to lock the owner out of the account.
        $passwordChanged = !empty($data['password']);
        if ($passwordChanged && $currentUserId === $id) {
            $currentPassword = (string) ($data['current_password'] ?? '');
            $storedHash = (string) ($original['password'] ?? '');
            if ($currentPassword === '' || $storedHash === '' || !password_verify($currentPassword, $storedHash)) {
                $_SESSION['error_message'] = __('Per cambiare la tua password inserisci la password attuale, oppure usa la pagina del tuo profilo.');
                return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=wrong_current_password'))->withStatus(302);
            }
        }

        $nome = trim(strip_tags((string) ($data['nome'] ?? '')));
        $cognome = trim(strip_tags((string) ($data['cognome'] ?? '')));
        $email = trim(strip_tags((string) ($data['email'] ?? '')));
        $telefono = trim(strip_tags((string) ($data['telefono'] ?? '')));
        $requestedRole = (string) ($data['tipo_utente'] ?? $data['ruolo'] ?? ($original['tipo_utente'] ?? 'standard'));
        $allowedRoles = ['standard', 'premium'];
        if ($currentUserRole === 'admin') {
            $allowedRoles = ['standard', 'premium', 'staff', 'admin'];
        } elseif ($currentUserRole === 'staff') {
            $allowedRoles = ['standard', 'premium', 'staff'];
        }
        if (!in_array($requestedRole, $allowedRoles, true)) {
            $requestedRole = (string) ($original['tipo_utente'] ?? 'standard');
        }
        $role = $requestedRole;
        $isAdmin = $role === 'admin';

        if ($nome === '' || $email === ''
            || ($cognome === '' && \App\Support\RegistrationFields::isRequired('cognome'))
        ) {
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=missing_fields'))->withStatus(302);
        }

        if (!$isAdmin && $telefono === '' && \App\Support\RegistrationFields::isRequired('telefono')) {
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=missing_fields'))->withStatus(302);
        }

        // Reject an email already used by ANOTHER user with a clear message, rather than
        // letting the UPDATE trip UNIQUE(email). The SELECT is wrapped: mysqli exception mode
        // would otherwise turn a read failure here into a 500.
        try {
            $dupStmt = $db->prepare("SELECT id FROM utenti WHERE email = ? AND id != ? LIMIT 1");
            $dupStmt->bind_param('si', $email, $id);
            $dupStmt->execute();
            $emailTaken = $dupStmt->get_result()->num_rows > 0;
            $dupStmt->close();
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('[Users] email lookup failed for user ' . $id . ' (errno ' . (int) $e->getCode() . ')');
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=db_error'))->withStatus(302);
        }
        if ($emailTaken) {
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=email_exists'))->withStatus(302);
        }

        $indirizzo = trim(strip_tags((string) ($data['indirizzo'] ?? '')));
        $indirizzo = $indirizzo !== '' ? $indirizzo : null;
        if (!$isAdmin && $indirizzo === null && \App\Support\RegistrationFields::isRequired('indirizzo')) {
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=missing_fields'))->withStatus(302);
        }

        $cod_fiscale = strtoupper(trim((string) ($data['cod_fiscale'] ?? '')));
        $cod_fiscale = $cod_fiscale !== '' ? $cod_fiscale : null;

        $dataNascita = trim((string) ($data['data_nascita'] ?? ''));
        $dataNascita = $dataNascita !== '' ? $dataNascita : null;

        $sesso = trim((string) ($data['sesso'] ?? ''));
        $sesso = $sesso !== '' ? $sesso : null;
        if ($sesso !== null && !\in_array($sesso, ['M', 'F', 'Altro'], true)) {
            $sesso = null; // Invalid value, set to null
        }
        // Fields the admin has hidden are not on the edit form: keep whatever
        // is stored instead of wiping it with the absent (empty) input.
        if (!\App\Support\RegistrationFields::isVisible('sesso')) {
            $sesso = isset($original['sesso']) ? (string) $original['sesso'] : null;
        }
        if (!\App\Support\RegistrationFields::isVisible('cod_fiscale')) {
            $cod_fiscale = isset($original['cod_fiscale']) ? (string) $original['cod_fiscale'] : null;
        }

        $codiceTesseraInput = trim((string) ($data['codice_tessera'] ?? ''));
        $dataScadenzaInput = trim((string) ($data['data_scadenza_tessera'] ?? ''));

        if ($isAdmin) {
            if (($original['tipo_utente'] ?? '') === 'admin' && !empty($original['codice_tessera'])) {
                $codiceTessera = $original['codice_tessera'];
            } else {
                $codiceTessera = $this->generateAdminCode($db);
            }
            $dataScadenzaTessera = null;
        } else {
            if ($codiceTesseraInput !== '') {
                $codiceTessera = $codiceTesseraInput;
            } elseif (!empty($original['codice_tessera'])) {
                $codiceTessera = $original['codice_tessera'];
            } else {
                $codiceTessera = $this->generateTessera($db);
            }

            // Se l'utente cambia da admin/staff a standard/premium, assegna scadenza tessera (1 anno)
            $originalRole = $original['tipo_utente'] ?? '';
            if (in_array($originalRole, ['admin', 'staff'], true) && in_array($role, ['standard', 'premium'], true)) {
                // Cambio da admin/staff a utente normale - assegna scadenza tessera
                $dataScadenzaTessera = date('Y-m-d', strtotime('+1 year'));
            } else {
                $dataScadenzaTessera = $dataScadenzaInput !== '' ? $dataScadenzaInput : null;
            }
        }
        $originalPatronType = isset($original['tipologia_id']) ? (int) $original['tipologia_id'] : null;
        $patronTypeId = \App\Support\PatronTypeAssignment::fromSubmission($db, $data, $originalPatronType);
        if (!$isAdmin && in_array($role, ['standard', 'premium'], true) && !empty($data['card_auto'])) {
            $dataScadenzaTessera = \App\Support\PatronTypeAssignment::automaticCardExpiry($db, $patronTypeId) ?? $dataScadenzaTessera;
        }

        // The address format is judged only when the address changes: a record
        // imported long ago with an odd address must stay editable.
        $emailChanged = strtolower(trim((string) ($original['email'] ?? ''))) !== strtolower($email);
        $fieldError = self::accountFieldsError($nome, $cognome, $email, $emailChanged, $telefono, $indirizzo, $cod_fiscale, $dataNascita, $dataScadenzaInput);
        if ($fieldError !== null) {
            $_SESSION['error_message'] = self::fieldErrorMessage($fieldError);
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=' . $fieldError))->withStatus(302);
        }

        $stato = (string) ($data['stato'] ?? ($original['stato'] ?? 'attivo'));
        if (!in_array($stato, ['attivo', 'sospeso', 'scaduto'], true)) {
            $stato = $original['stato'] ?? 'attivo';
        }

        $note = trim(strip_tags((string) ($data['note_utente'] ?? '')));
        $note = $note !== '' ? $note : null;
        // Locale is a per-user preference. Invalid or omitted input preserves
        // the user's current value instead of resetting it to the site default.
        $locale = $this->localeFromInput($data['locale'] ?? null, (string) ($original['locale'] ?? ''));

        $telefono = $telefono !== '' ? $telefono : null;

        $emailVerificata = (int) ($original['email_verificata'] ?? 0);
        if ($stato === 'attivo') {
            $emailVerificata = 1;
        }

        $passwordHash = (string) ($original['password'] ?? '');
        $tokenReset = $original['token_reset_password'] ?? null;
        $dataTokenReset = $original['data_token_reset'] ?? null;

        $sendSetupEmail = false;
        if ($passwordChanged) {
            $newPassword = (string) $data['password'];

            // Validate password complexity (max 72 — bcrypt silently truncates beyond)
            if (mb_strlen($newPassword, 'UTF-8') < 8) {
                $_SESSION['error_message'] = __('La password deve essere lunga almeno 8 caratteri.');
                return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=password_too_short'))->withStatus(302);
            }

            // bcrypt truncates at 72 BYTES, so this limit is deliberately byte-based.
            if (strlen($newPassword) > 72) {
                $_SESSION['error_message'] = __('La password non può superare i 72 byte: le lettere accentate e alcuni simboli ne occupano più di uno.');
                return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=password_too_long'))->withStatus(302);
            }

            if (!preg_match('/[A-Z]/', $newPassword) || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
                $_SESSION['error_message'] = __('La password deve contenere almeno una lettera maiuscola, una minuscola e un numero.');
                return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=password_needs_upper_lower_number'))->withStatus(302);
            }

            $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $tokenReset = null;
            $dataTokenReset = null;
        }

        // An outstanding password-reset link was mailed to the PREVIOUS
        // address and stays valid for up to 2 hours: once the administrator
        // moves the account to another mailbox, that link must stop working.
        if (strtolower(trim((string) ($original['email'] ?? ''))) !== strtolower(trim((string) $email))) {
            $tokenReset = null;
            $dataTokenReset = null;
        }

        // An account leaving 'attivo' (suspended, expired) loses what would let it
        // straight back in the day it is reactivated: the pending reset link here,
        // and its devices, app tokens and calendar feed in the transaction below.
        $deactivated = ($original['stato'] ?? '') === 'attivo' && $stato !== 'attivo';
        if ($deactivated) {
            $tokenReset = null;
            $dataTokenReset = null;
        }
        // The installation must keep an administrator who can sign in: checked
        // under lock, in the transaction below, when this edit takes an active
        // administrator out of that set (demotion, suspension, expiry).
        // "Can sign in" is the login form's own rule (AuthController::canSignIn):
        // an administrator who cannot sign in today is not part of that set,
        // so changing it is never held back. (Saved as 'attivo', the account
        // is also marked verified, a few lines above.)
        // Decided inside the transaction on the row as it is under lock: the
        // read above can be stale (a concurrent edit may have promoted this
        // account and demoted the other administrator since).
        $leavesAdminsSet = $role !== 'admin' || $stato !== 'attivo';

        $types = str_repeat('s', 15) . 'i' . str_repeat('s', 2) . 'iii';

        // Exception mode: a failed UPDATE throws. prepare()/bind_param() can throw too under
        // MYSQLI_REPORT_STRICT, so they're inside the try — map a UNIQUE violation (1062) to the
        // precise field (email / codice_tessera / cod_fiscale); everything else is a generic db_error.
        $stmt = null;
        try {
            [$customRoleId, $digitalAccess] = \App\Support\UserRoleAssignment::fromSubmission($data, $original, $db);
            // Administrator and Staff accounts hold every permission: a custom role or digital
            // grant left on them would silently come back if the account were ever demoted.
            // What the form shows for them may be waiting in a plugin: it is
            // the one to keep what was changed there.
            $permissionsChosen = \App\Support\UserRoleAssignment::isSubmitted($data);
            $waiting = null;
            if (in_array($role, ['admin', 'staff'], true)) {
                $waiting = $permissionsChosen ? ['ruolo_id' => $customRoleId === null ? null : (int) $customRoleId, 'accesso_digitale' => $digitalAccess] : null;
                [$customRoleId, $digitalAccess] = [null, 0];
            }
            $stmt = $db->prepare("UPDATE utenti SET
                nome = ?, cognome = ?, email = ?, telefono = ?, password = ?, indirizzo = ?, cod_fiscale = ?,
                data_nascita = ?, sesso = ?, codice_tessera = ?, data_scadenza_tessera = ?,
                stato = ?, tipo_utente = ?, note_utente = ?, locale = ?, email_verificata = ?,
                token_reset_password = ?, data_token_reset = ?, ruolo_id = ?, accesso_digitale = ?
                WHERE id = ?");
            $stmt->bind_param(
                $types,
                $nome,
                $cognome,
                $email,
                $telefono,
                $passwordHash,
                $indirizzo,
                $cod_fiscale,
                $dataNascita,
                $sesso,
                $codiceTessera,
                $dataScadenzaTessera,
                $stato,
                $role,
                $note,
                $locale,
                $emailVerificata,
                $tokenReset,
                $dataTokenReset,
                $customRoleId,
                $digitalAccess,
                $id
            );
            // A failed type assignment must also undo the account fields,
            // password and privileges saved by this same form.
            // A new password ends every persistent credential the old one
            // authorised (remember-me sessions, Mobile API tokens, calendar feed),
            // in the same unit as the hash write, like the profile change and the
            // email reset do (CredentialRevoker). Only the browser of an operator
            // editing their own account keeps its session.
            $selfEdit = $currentUserId === $id;
            $typeChosen = ($original['tipo_utente'] ?? '') !== $role;
            \App\Support\DbAtomic::run($db, static function () use ($stmt, $db, $id, $role, $patronTypeId, $originalPatronType, $passwordChanged, $selfEdit, $stato, $leavesAdminsSet, $typeChosen, $permissionsChosen, $waiting, &$customRoleId, &$digitalAccess): void {
                // Before the row of the account, as whoever turns a plugin on
                // takes them in this order; not asked when the type stays.
                $pluginsHeld = $typeChosen ? \App\Support\PluginManager::holdsAllFor($db, 'user.type.changed') : null;
                // The row as it is now, under lock: the read at the start of
                // the request can be stale (another request may have promoted,
                // demoted, reactivated or suspended the account since). Both
                // decisions below are taken on this row.
                $lock = $db->prepare('SELECT tipo_utente, stato, email_verificata FROM utenti WHERE id = ? FOR UPDATE');
                $lock->bind_param('i', $id);
                $lock->execute();
                $current = $lock->get_result()->fetch_assoc();
                $lock->close();
                if ($leavesAdminsSet && is_array($current) && ($current['tipo_utente'] ?? '') === 'admin' && AuthController::canSignIn($current)
                    && !self::anotherActiveAdminExists($db, $id)) {
                    throw new \DomainException(self::LAST_ADMIN);
                }
                // This write takes an active account out of 'attivo' when the
                // LOCKED row is active, whatever the account looked like when
                // the form was read.
                $deactivatedNow = is_array($current) && ($current['stato'] ?? '') === 'attivo' && $stato !== 'attivo';
                // Before the write: a plugin that gives types on its own (oidc-login)
                // must know this one was chosen by a person, and whether by
                // the holder of the account. It may give back the custom role
                // and the digital access it had put aside. HookManager swallows
                // what a plugin throws: false stops the edit, and so does a
                // transaction that a deadlock has already undone.
                if (is_array($current) && ($current['tipo_utente'] ?? '') !== $role) {
                    // Not held yet only when the account got another type after
                    // the form was read: a deadlock here undoes the edit.
                    if (!($pluginsHeld ?? \App\Support\PluginManager::holdsAllFor($db, 'user.type.changed'))) {
                        throw new \RuntimeException('a plugin that records changes of type was turned on in the meantime');
                    }
                    $fields = \App\Support\Hooks::apply('user.type.changed', ['ruolo_id' => $customRoleId, 'accesso_digitale' => $digitalAccess], [$id, $role, $selfEdit, $permissionsChosen]);
                    if (!is_array($fields) || !\App\Support\DbAtomic::inTransaction($db)) {
                        throw new \RuntimeException('a plugin could not record the change of type');
                    }
                    if (!$selfEdit) {
                        \App\Support\UserRoleAssignment::forgetGivenType($db, $id);
                    }
                    // Bound by reference to $stmt.
                    $customRoleId = ($fields['ruolo_id'] ?? null) === null ? null : (int) $fields['ruolo_id'];
                    $digitalAccess = empty($fields['accesso_digitale']) ? 0 : 1;
                }
                if ($waiting !== null && (\App\Support\Hooks::apply('user.permissions.waiting', true, [$id, $waiting]) !== true
                    || !\App\Support\DbAtomic::inTransaction($db))) {
                    throw new \RuntimeException('a plugin could not keep the permissions that wait');
                }
                $stmt->execute();
                if ($patronTypeId !== $originalPatronType) {
                    \App\Support\PatronTypeAssignment::save($db, $id, $patronTypeId);
                }
                if ($stato !== 'attivo') {
                    // A pending email-verification link must not re-activate
                    // an account saved in a non-active state (companion to
                    // the token-bound write in RegistrationController::
                    // verifyEmail). In this transaction: it is part of the
                    // edit, and the edit is undone if it cannot be done.
                    $clearVerify = $db->prepare('UPDATE utenti SET token_verifica_email = NULL, data_token_verifica = NULL WHERE id = ?');
                    $clearVerify->bind_param('i', $id);
                    $clearVerify->execute();
                    $clearVerify->close();
                }
                if ($deactivatedNow) {
                    // The pending reset link goes with the rest: the values
                    // bound above were decided on the stale read.
                    $clearReset = $db->prepare('UPDATE utenti SET token_reset_password = NULL, data_token_reset = NULL WHERE id = ?');
                    $clearReset->bind_param('i', $id);
                    $clearReset->execute();
                    $clearReset->close();
                    // Nothing is kept, the operator's own browser included: a
                    // deactivated account has no session to stay in.
                    \App\Support\CredentialRevoker::revokeAll($db, $id, false);
                } elseif ($passwordChanged) {
                    \App\Support\CredentialRevoker::revokeAll($db, $id, $selfEdit);
                }
            }, 'Users.update');
        } catch (\Throwable $e) {
            // $stmt stays null if prepare() itself threw — guard the close().
            if ($stmt instanceof \mysqli_stmt) {
                $stmt->close();
            }
            if ($e instanceof \DomainException && $e->getMessage() === self::LAST_ADMIN) {
                $_SESSION['error_message'] = __('Operazione non consentita: deve restare almeno un amministratore attivo.');
                return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=last_admin'))->withStatus(302);
            }
            $code = ($e instanceof \mysqli_sql_exception) ? \App\Support\UniqueViolation::errorCode($e) : 'db_error';
            if ($code === 'db_error') {
                \App\Support\SecureLogger::error('[Users] update failed for user ' . $id . ' (errno ' . (int) $e->getCode() . ')');
            }
            return $response->withHeader('Location', url('/admin/users/edit/' . $id . '?error=' . $code))->withStatus(302);
        }
        $stmt->close();

        // Public review DTOs include the reviewer's display name. Invalidate
        // only when that rendered identity actually changed.
        if ((string) ($original['nome'] ?? '') !== $nome
            || (string) ($original['cognome'] ?? '') !== $cognome) {
            \App\Support\ContentCache::deferReviewsChanged();
        }

        // Keep the current browser session coherent when an administrator edits
        // their own account; other users pick up the persisted locale at login.
        if ($currentUserId === $id) {
            $_SESSION['locale'] = $locale;
            $_SESSION['user']['locale'] = $locale;
            \App\Support\I18n::setLocale($locale);
        }

        // Audit logging for critical actions
        if (($original['tipo_utente'] ?? '') !== $role) {
            \App\Support\SecureLogger::info('User role changed', [
                'user_id' => $id,
                'old_role' => $original['tipo_utente'] ?? 'unknown',
                'new_role' => $role,
                'changed_by' => $_SESSION['user']['id'] ?? 'unknown',
                'changed_by_role' => $_SESSION['user']['tipo_utente'] ?? 'unknown'
            ]);
        }

        // Check if the current user's role is being changed - if so, regenerate session to prevent session fixation
        $currentUserId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($currentUserId === $id && ($original['tipo_utente'] ?? '') !== $role) {
            // Regenerate session ID and update session data
            session_regenerate_id(true);
            $_SESSION['user']['tipo_utente'] = $role;
            // Also regenerate CSRF token
            \App\Support\Csrf::regenerate();
        }

        $notifier = new NotificationService($db);
        if (($original['stato'] ?? '') !== 'attivo' && $stato === 'attivo') {
            $notifier->sendUserAccountApproved($id);
        }

        // Same rule as creation: a promotion whose invitation never left leaves
        // an administrator who cannot set a password, and saying "updated" hides
        // it. The account keeps the new role either way — that part did happen.
        $inviteSent = true;
        if ($isAdmin && ($original['tipo_utente'] ?? '') !== 'admin' && empty($data['password'])) {
            $inviteSent = $notifier->sendAdminInvitation($id, \App\Support\PasswordSetupToken::issue($db, $id));
        }

        $updatedUrl = url('/admin/users?updated=1') . ($inviteSent ? '' : '&invite=failed');

        return $response->withHeader('Location', $updatedUrl)->withStatus(302);
    }

    public function delete(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $currentUserRole = (string) ($_SESSION['user']['tipo_utente'] ?? '');
        $currentUserId = (int) ($_SESSION['user']['id'] ?? 0);

        // CSRF validated by CsrfMiddleware

        // IDOR Protection: Staff cannot delete any user, only admins can delete
        // (Staff shouldn't even delete themselves to preserve audit trail)
        // A custom role with users.manage maintains reader records but does not erase
        // them: deletion, and above all removing another administrator, stays with admins.
        if ($currentUserRole !== 'admin') {
            return $response->withStatus(403);
        }

        // Get user details for audit logging before deletion
        $stmt = $db->prepare("SELECT * FROM utenti WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        $userToDelete = $result->fetch_assoc();
        $stmt->close();
        if (!$userToDelete) { return $response->withStatus(404); }
        if (!\App\Support\UserRoleAssignment::canEdit($userToDelete)) { return $response->withStatus(403); }

        // The list's fetch() call asks for JSON so it can tell the operator what
        // really happened (erased, suspended, failed); a plain form keeps the
        // redirect and the session flash.
        $wantsJson = str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json');
        $answer = static function (int $status, array $payload, string $location) use ($response, $wantsJson): Response {
            if ($wantsJson) {
                $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
            }
            if (isset($payload['error'])) {
                $_SESSION['error_message'] = $payload['error'];
            } else {
                $_SESSION['success_message'] = $payload['message'];
                if (isset($payload['warning'])) {
                    $_SESSION['error_message'] = $payload['warning'];
                }
            }
            return $response->withHeader('Location', $location)->withStatus(302);
        };

        // Deleting the account one is signed in with ends the session in the
        // middle of the request and, for the only administrator, the access to
        // the installation: it is refused outright.
        if ($id === $currentUserId) {
            return $answer(400, ['success' => false, 'error' => __('Non puoi eliminare il tuo account.')], url('/admin/users'));
        }

        // Check for any history to preserve. Loans are history; ledger rows
        // (payments, charges) are history too: a reader with movements is
        // suspended like one with loans, never erased with the ledger. So is
        // every row that forbids the DELETE (reservations, feedback, donations):
        // erasing such a reader can only fail. The check and the delete run
        // under the user row lock that ledger writes and loan limits take too,
        // so a payment committed in between cannot be erased by the cascade.
        $db->begin_transaction();
        try {
            $lockUser = $db->prepare('SELECT tipo_utente, stato, email_verificata FROM utenti WHERE id = ? FOR UPDATE');
            $lockUser->bind_param('i', $id);
            $lockUser->execute();
            $lockedUser = $lockUser->get_result()->fetch_assoc();
            $lockUser->close();
            if (!is_array($lockedUser)) {
                // Erased by another request since the read above.
                $db->rollback();
                return $response->withStatus(404);
            }
            // Either outcome below (erased, or suspended for its history) takes
            // an active administrator out of the set that can sign in: at least
            // one other must remain. Checked under lock, in this transaction,
            // on the row as it is NOW: $userToDelete was read before it and a
            // concurrent request may have promoted this account and demoted
            // the other administrator since.
            if (($lockedUser['tipo_utente'] ?? '') === 'admin' && AuthController::canSignIn($lockedUser)
                && !self::anotherActiveAdminExists($db, $id)) {
                $db->rollback();
                return $answer(409, [
                    'success' => false,
                    'error' => __('Operazione non consentita: deve restare almeno un amministratore attivo.'),
                ], url('/admin/users'));
            }
            // Before the 0.9.0 migration there is no ledger to count. A failed
            // probe throws (rollback below) instead of skipping the ledger
            // rows and letting the cascade erase them.
            $loanCheck = \App\Services\PatronLedger::schemaReadyOrFail($db)
                ? $db->prepare("SELECT (SELECT COUNT(*) FROM prestiti WHERE utente_id = ?) + (SELECT COUNT(*) FROM movimenti_lettore WHERE utente_id = ?) AS count")
                : $db->prepare("SELECT (SELECT COUNT(*) FROM prestiti WHERE utente_id = ?) + 0 * ? AS count");
            $loanCheck->bind_param("ii", $id, $id);
            $loanCheck->execute();
            $loanResult = $loanCheck->get_result()->fetch_assoc();
            $loanCheck->close();
            $restrictedBy = (int) $loanResult['count'] > 0 ? [] : $this->tablesForbiddingUserDelete($db, $id);

            if ($loanResult['count'] > 0 || $restrictedBy !== []) {
                // Cannot delete user with history - mark as suspended instead
                // The pending email-verification token goes too, as in
                // update(): a stale verification link must not be able to
                // re-activate an account the administrator has "deleted".
                // The pending password-reset link goes too, and with it every
                // device, app token and calendar feed of the account, in this
                // same transaction: none of them works while the account is
                // suspended, but all of them would come back if it were ever
                // reactivated, for an account the administrator "deleted".
                $updateStmt = $db->prepare("UPDATE utenti SET stato = 'sospeso', token_verifica_email = NULL, data_token_verifica = NULL, token_reset_password = NULL, data_token_reset = NULL, note_utente = CONCAT(IFNULL(note_utente, ''), '\n[ELIMINATO IL ', NOW(), ']') WHERE id = ?");
                $updateStmt->bind_param("i", $id);
                $updateStmt->execute();
                $updateStmt->close();
                \App\Support\CredentialRevoker::revokeAll($db, $id, false);
                $db->commit();

                // The photo is personal data and goes with the account even when
                // the record itself is kept for the loan history. delete() unlinks
                // the file and clears the reference; its failures are logged, never
                // thrown, so the request completes either way and says so.
                $photoRemoved = \App\Support\PatronPhoto::delete($db, $id);

                // Audit logging
                \App\Support\SecureLogger::info('User marked as deleted (has history)', [
                    'user_id' => $id,
                    'user_name' => full_name($userToDelete['nome'] ?? '', $userToDelete['cognome'] ?? ''),
                    'user_email' => $userToDelete['email'],
                    'loan_count' => $loanResult['count'],
                    'referenced_by' => $restrictedBy,
                    'deleted_by' => $_SESSION['user']['id'] ?? 'unknown'
                ]);

                $suspended = [
                    'success' => true,
                    'outcome' => 'suspended',
                    'message' => __('L\'utente ha uno storico (prestiti, prenotazioni o altri dati collegati) e non può essere eliminato: è stato sospeso.'),
                ];
                if (!$photoRemoved) {
                    $suspended['warning'] = __('La foto del lettore non è stata rimossa: eliminala dalla scheda del lettore.');
                }
                return $answer(200, $suspended, url('/admin/users'));
            }

            // No history - safe to delete. The row and its photo (personal data)
            // go together: the DELETE runs first and the file is removed before
            // the commit. A DELETE that fails leaves the photo untouched, and a
            // file that cannot be removed rolls the DELETE back instead of
            // being orphaned. The row is already locked above.
            $stmt = $db->prepare("SELECT foto_profilo_url FROM utenti WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $photo = $stmt->get_result()->fetch_assoc()['foto_profilo_url'] ?? null;
            $stmt->close();

            $stmt = $db->prepare("DELETE FROM utenti WHERE id = ?");
            $stmt->bind_param("i", $id);
            $success = $stmt->execute();
            $error = $stmt->error;
            $stmt->close();
            if (!$success) {
                throw new \RuntimeException($error);
            }
            if (!\App\Support\PatronPhoto::deleteFile(is_string($photo) ? $photo : null)) {
                $db->rollback();
                return $answer(500, [
                    'success' => false,
                    'error' => __('Utente non eliminato: la sua foto non può essere rimossa dal disco. Riprova o controlla i permessi della cartella storage.'),
                ], url('/admin/users'));
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('User deletion failed', [
                'user_id' => $id,
                'mysqli_error' => $e->getMessage(),
            ]);
            return $answer(500, ['success' => false, 'error' => __('Errore durante l\'eliminazione')], url('/admin/users?error=db_error'));
        }
        // Leftovers of earlier photos whose unlink failed go with the account.
        \App\Support\PatronPhoto::sweepOrphans($id, null);

        // The account's approved reviews (and the reviewer name they print)
        // are gone with it: drop the cached public reviews block instead of
        // letting it show the name until the TTL runs out.
        \App\Support\ContentCache::reviewsChanged();

        // Audit logging for user deletion
        \App\Support\SecureLogger::info('User deleted', [
            'deleted_user_id' => $id,
            'deleted_user_name' => full_name($userToDelete['nome'] ?? '', $userToDelete['cognome'] ?? ''),
            'deleted_user_email' => $userToDelete['email'],
            'deleted_user_role' => $userToDelete['tipo_utente'],
            'deleted_by' => $_SESSION['user']['id'] ?? 'unknown',
            'deleted_by_role' => $_SESSION['user']['tipo_utente'] ?? 'unknown'
        ]);

        return $answer(200, ['success' => true, 'outcome' => 'deleted', 'message' => __('Utente eliminato con successo.')], url('/admin/users'));
    }

    /**
     * The tables holding a row that forbids erasing this reader: a foreign key
     * to utenti with ON DELETE RESTRICT (or NO ACTION) and at least one row
     * for the reader. Read from the schema, not from a list kept here, so a
     * table added by a migration or a plugin is covered the day it exists.
     *
     * @return list<string>
     */
    private function tablesForbiddingUserDelete(mysqli $db, int $userId): array
    {
        $refs = $db->prepare("
            SELECT k.TABLE_NAME AS tbl, k.COLUMN_NAME AS col
            FROM information_schema.REFERENTIAL_CONSTRAINTS r
            JOIN information_schema.KEY_COLUMN_USAGE k
              ON k.CONSTRAINT_SCHEMA = r.CONSTRAINT_SCHEMA
             AND k.CONSTRAINT_NAME = r.CONSTRAINT_NAME
             AND k.TABLE_NAME = r.TABLE_NAME
            WHERE r.CONSTRAINT_SCHEMA = DATABASE()
              AND r.REFERENCED_TABLE_NAME = 'utenti'
              AND k.REFERENCED_TABLE_NAME = 'utenti'
              AND r.DELETE_RULE IN ('RESTRICT', 'NO ACTION')
            ORDER BY k.TABLE_NAME, k.COLUMN_NAME
        ");
        if ($refs === false) {
            throw new \RuntimeException($db->error);
        }
        $refs->execute();
        $references = $refs->get_result()->fetch_all(MYSQLI_ASSOC);
        $refs->close();

        $blocking = [];
        foreach ($references as $reference) {
            $table = str_replace('`', '``', (string) $reference['tbl']);
            $column = str_replace('`', '``', (string) $reference['col']);
            $probe = $db->prepare("SELECT 1 FROM `{$table}` WHERE `{$column}` = ? LIMIT 1");
            if ($probe === false) {
                throw new \RuntimeException($db->error);
            }
            $probe->bind_param('i', $userId);
            $probe->execute();
            if ($probe->get_result()->fetch_row() !== null) {
                $blocking[] = (string) $reference['tbl'];
            }
            $probe->close();
        }
        return array_values(array_unique($blocking));
    }

    public function details(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $stmt = $db->prepare("SELECT * FROM utenti WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 0) {
            return $response->withStatus(404);
        }
        $utente = $result->fetch_assoc();
        $stmt->close();
        // Reading a record is not editing it: Staff has always consulted every reader's
        // record and loan history. A custom users manager sees only the accounts it may edit.
        if (!in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true)
            && !\App\Support\UserRoleAssignment::canEdit($utente)) { return $response->withStatus(403); }
        // The approval forms are shown only to someone the handlers will accept.
        $canChangeAccountState = self::canChangeAccountState($utente);

        $customFieldValues = \App\Support\RegistrationFields::labelledValuesForUser($db, $id);

        // Fetch user's loan history
        $loanStmt = $db->prepare("
            SELECT p.id, p.data_prestito, p.data_scadenza, p.data_restituzione, p.stato, l.titolo as libro_titolo
            FROM prestiti p
            JOIN libri l ON p.libro_id = l.id AND l.deleted_at IS NULL
            WHERE p.utente_id = ?
            ORDER BY p.data_prestito DESC
        ");
        $loanStmt->bind_param("i", $id);
        $loanStmt->execute();
        $loanResult = $loanStmt->get_result();
        $prestiti = [];
        while ($row = $loanResult->fetch_assoc()) {
            $prestiti[] = $row;
        }
        $loanStmt->close();

        // Effective circulation rules of this patron (patron type → globals).
        $circulation = new \App\Services\CirculationPolicy($db);
        $patronPolicy = $circulation->forType($circulation->patronTypeOf($id));
        $cardRenewalPreview = \App\Support\PatronTypeAssignment::renewalDate(
            $patronPolicy->user->cardDurationDays ?? \App\Support\PatronTypeAssignment::DEFAULT_RENEWAL_DAYS,
            $utente['data_scadenza_tessera'],
            (string) (new \App\Models\SettingsRepository($db))->get('loans', 'card_renewal_base', 'today')
        );
        $patronTypeName = $patronPolicy->user->patronTypeName;
        $patronTypeIsOwn = isset($utente['tipologia_id']);
        // "Movimenti" section (plan §7): balance, ledger rows, fines accruing on
        // open overdue loans (shown, not written), and who may act on them.
        $ledger = \App\Services\PatronLedger::forDb($db);
        $ledgerBalanceCents = $ledger->balanceCents($id);
        // 200 rows per page, newest first; ?ledger_page=N reaches older ones.
        // The page links carry ?ledger_upto (the newest row on the first
        // load): a movement recorded meanwhile does not shift the pages.
        $ledgerPerPage = 200;
        $ledgerQuery = $request->getQueryParams();
        $ledgerUpTo = is_scalar($ledgerQuery['ledger_upto'] ?? null) && ctype_digit((string) $ledgerQuery['ledger_upto'])
            ? (int) $ledgerQuery['ledger_upto']
            : $ledger->latestMovementId($id);
        $ledgerTotal = $ledger->movementCount($id, $ledgerUpTo);
        $ledgerPages = max(1, (int) ceil($ledgerTotal / $ledgerPerPage));
        $ledgerPage = min($ledgerPages, max(1, (int) ($ledgerQuery['ledger_page'] ?? 1)));
        $ledgerMovements = $ledger->movements($id, $ledgerPerPage, ($ledgerPage - 1) * $ledgerPerPage, $ledgerUpTo);
        $ledgerAccrued = $ledger->accruedFines($id);
        $ledgerParams = \App\Services\FineParameters::forUser($db, $id);
        $ledgerCanManage = \App\Support\Permissions::can('loans.manage');
        // Fines module off (Settings -> Loans): no Movimenti section.
        $ledgerEnabled = \App\Services\PatronLedger::active($db);

        ob_start();
        require __DIR__ . '/../Views/utenti/dettagli_utente.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    private function generateAdminCode(mysqli $db): string
    {
        do {
            $code = 'ADMIN-' . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $db->prepare("SELECT id FROM utenti WHERE codice_tessera = ? LIMIT 1");
            $stmt->bind_param('s', $code);
            $stmt->execute();
            $exists = $stmt->get_result()->num_rows > 0;
            $stmt->close();
        } while ($exists);

        return $code;
    }

    private function installationLocale(): string
    {
        $locale = \App\Support\I18n::normalizeLocaleCode(
            \App\Support\I18n::getInstallationLocale()
        );

        return \App\Support\I18n::isValidLocaleCode($locale) ? $locale : 'it_IT';
    }

    private function localeFromInput(mixed $input, string $fallback): string
    {
        $availableLocales = \App\Support\I18n::getAvailableLocales();
        $requested = \App\Support\I18n::normalizeLocaleCode(is_string($input) ? trim($input) : '');
        if ($requested !== '' && isset($availableLocales[$requested])) {
            return $requested;
        }

        $current = \App\Support\I18n::normalizeLocaleCode($fallback);
        if ($current !== '' && isset($availableLocales[$current])) {
            return $current;
        }

        return $this->installationLocale();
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
     * Approva utente e invia email di attivazione con link di verifica
     * L'utente dovrà cliccare il link per verificare la email e completare l'attivazione
     */
    public function approveAndSendActivation(Request $request, Response $response, mysqli $db, array $args): Response
    {
        // Validate CSRF
        // CSRF validated by CsrfMiddleware

        $userId = (int) $args['id'];

        // Verifica che l'utente esista e sia in stato sospeso
        $stmt = $db->prepare("SELECT * FROM utenti WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        if (!$user) {
            return $response->withHeader('Location', url('/admin/users?error=user_not_found'))->withStatus(302);
        }

        if (!self::canChangeAccountState($user)) { return $response->withStatus(403); }
        $detailsUrl = url("/admin/users/details/{$userId}");
        if ($user['stato'] !== 'sospeso') {
            return $response->withHeader('Location', $detailsUrl . '?error=not_suspended')->withStatus(302);
        }

        // The activation email carries a token link, which may only be built on
        // a host the operator configured (TrustedLink). Without one the email
        // would be suppressed after the account had already left 'sospeso',
        // leaving a reader who can neither verify nor be activated directly.
        // So refuse before touching the account: it stays 'sospeso' and
        // "Attiva utente" remains available.
        if (\App\Support\TrustedLink::build('/') === null) {
            return $response->withHeader('Location', url("/admin/users/details/{$userId}?error=no_trusted_host"))->withStatus(302);
        }

        // Genera nuovo token di verifica (valido 7 giorni)
        $token = bin2hex(random_bytes(24)); // 48 caratteri hex
        $db->query("SET SESSION time_zone = '+00:00'");
        $tokenExpiry = gmdate('Y-m-d H:i:s', time() + (7 * 24 * 60 * 60)); // 7 giorni

        $previousToken = $user['token_verifica_email'];
        $previousExpiry = $user['data_token_verifica'];
        $previousVerified = $user['email_verificata'];
        $previousRole = $user['tipo_utente'];
        // canChangeAccountState() also decided on ruolo_id and accesso_digitale.
        $previousStaffRole = $user['ruolo_id'] === null ? null : (int) $user['ruolo_id'];
        $previousDigital = (int) ($user['accesso_digitale'] ?? 0);
        // Claim this approval only while the account still matches what was read.
        $stmt = $db->prepare("
            UPDATE utenti
            SET stato = 'attivo',
                token_verifica_email = ?,
                data_token_verifica = ?,
                updated_at = NOW()
            WHERE id = ? AND stato = 'sospeso' AND tipo_utente <=> ?
                AND ruolo_id <=> ? AND accesso_digitale = ?
                AND email_verificata <=> ? AND token_verifica_email <=> ? AND data_token_verifica <=> ?
        ");
        $stmt->bind_param('ssisiiiss', $token, $tokenExpiry, $userId, $previousRole, $previousStaffRole, $previousDigital, $previousVerified, $previousToken, $previousExpiry);

        $saved = $stmt->execute();
        $claimed = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$saved || !$claimed) {
            // The row was read as suspended a moment ago; a claim that matches
            // nothing means another request changed it in between.
            return $response->withHeader('Location', $detailsUrl . ($saved ? '?error=state_changed' : '?error=db_error'))->withStatus(302);
        }

        // Invia email di attivazione con link di verifica
        $notifier = new NotificationService($db);
        $emailSent = $notifier->sendUserActivationWithVerification($userId, $token);

        if (!$emailSent) {
            // Restore any earlier verification link. Only undo the change
            // while this attempt still owns the token and verification state.
            $rollbackState = (int) $previousVerified === 0 ? 'sospeso' : 'attivo';
            try {
                $revert = $db->prepare("
                    UPDATE utenti
                    SET stato = ?,
                        token_verifica_email = ?,
                        data_token_verifica = ?,
                        updated_at = NOW()
                    WHERE id = ? AND stato = 'attivo' AND email_verificata <=> ?
                        AND token_verifica_email = ?
                ");
                $revert->bind_param('sssiis', $rollbackState, $previousToken, $previousExpiry, $userId, $previousVerified, $token);
                $restored = $revert->execute();
                $stillOwned = $revert->affected_rows === 1;
                $revert->close();
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error('[Users] could not restore the previous activation state', [
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
                $restored = false;
                $stillOwned = false;
            }
            if (!$restored && $rollbackState === 'sospeso') {
                // The undo itself failed: the account is left active with an
                // unverified address and a link that was never mailed. Neither
                // approval action can be retried from here (both require
                // 'sospeso'), so the admin must be told exactly that.
                \App\Support\SecureLogger::error('[Users] approval left active and unverified: the verification email failed and the approval could not be undone', [
                    'user_id' => $userId,
                ]);
                return $response->withHeader('Location', $detailsUrl . '?error=approval_rollback_failed')->withStatus(302);
            }
            if (!$restored || !$stillOwned) {
                // Zero rows matched: another request changed the account while
                // the email was being sent. It is neither "not suspended" nor an
                // approval of ours, so card validity is left alone too.
                return $response->withHeader('Location', $detailsUrl . ($restored ? '?error=state_changed' : '?error=db_error'))->withStatus(302);
            }
            if ($rollbackState === 'sospeso') {
                return $response->withHeader('Location', $detailsUrl . '?error=approval_email_failed')->withStatus(302);
            }
        }

        // Only a completed approval changes the patron's card validity.
        \App\Support\PatronTypeAssignment::applyCardDurationOnApproval($db, $userId);
        return $response->withHeader('Location', $detailsUrl . ($emailSent ? '?success=approved_email_sent' : '?success=approved_email_not_sent'))->withStatus(302);
    }

    /**
     * Attiva direttamente l'utente senza richiedere verifica email
     * L'utente può fare login immediatamente
     */
    public function activateDirectly(Request $request, Response $response, mysqli $db, array $args): Response
    {
        // Validate CSRF
        // CSRF validated by CsrfMiddleware

        $userId = (int) $args['id'];

        // Verifica che l'utente esista e sia in stato sospeso
        $stmt = $db->prepare("SELECT * FROM utenti WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        if (!$user) {
            return $response->withHeader('Location', url('/admin/users?error=user_not_found'))->withStatus(302);
        }

        if (!self::canChangeAccountState($user)) { return $response->withStatus(403); }
        $detailsUrl = url("/admin/users/details/{$userId}");
        if ($user['stato'] !== 'sospeso') {
            return $response->withHeader('Location', $detailsUrl . '?error=not_suspended')->withStatus(302);
        }

        // Attiva direttamente: stato = attivo, email_verificata = 1, rimuovi token.
        // Only while the account is still the suspended one read above (same
        // compare-and-set as approveAndSendActivation): a concurrent approval or
        // role change in between must not be overwritten.
        $previousRole = $user['tipo_utente'];
        $previousStaffRole = $user['ruolo_id'] === null ? null : (int) $user['ruolo_id'];
        $previousDigital = (int) ($user['accesso_digitale'] ?? 0);
        $stmt = $db->prepare("
            UPDATE utenti
            SET stato = 'attivo',
                email_verificata = 1,
                token_verifica_email = NULL,
                data_token_verifica = NULL,
                updated_at = NOW()
            WHERE id = ? AND stato = 'sospeso' AND tipo_utente <=> ?
                AND ruolo_id <=> ? AND accesso_digitale = ?
        ");
        $stmt->bind_param('isii', $userId, $previousRole, $previousStaffRole, $previousDigital);

        $saved = $stmt->execute();
        $claimed = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$saved || !$claimed) {
            return $response->withHeader('Location', $detailsUrl . ($saved ? '?error=state_changed' : '?error=db_error'))->withStatus(302);
        }

        // Card validity from the patron type, when it sets one.
        \App\Support\PatronTypeAssignment::applyCardDurationOnApproval($db, $userId);

        // Invia email di benvenuto
        $notifier = new NotificationService($db);
        $notifier->sendUserAccountApproved($userId);

        // Redirect con messaggio di successo
        return $response->withHeader('Location', $detailsUrl . '?success=activated_directly')->withStatus(302);
    }

    /**
     * "Rinnova tessera": new expiry = today + the patron type's card duration
     * (365 days when the type sets none); an expired account is reactivated.
     */
    public function renewCard(Request $request, Response $response, mysqli $db, int $id): Response
    {
        if ($guard = $this->guardAdminStaff($response)) {
            return $guard;
        }
        $stmt = $db->prepare('SELECT * FROM utenti WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$user) {
            return $response->withHeader('Location', url('/admin/users?error=user_not_found'))->withStatus(302);
        }
        // An operator account (admin, staff) holds no library card: there is
        // nothing to renew and nothing is written, so every caller gets the same
        // "not renewable" answer (the Mobile API maps it to 409 card_not_renewable).
        if (!in_array((string) ($user['tipo_utente'] ?? ''), ['standard', 'premium'], true)) {
            $_SESSION['error_message'] = __('Impossibile rinnovare la tessera di questo account.');
            return $response->withHeader('Location', url('/admin/users/details/' . $id))->withStatus(302);
        }
        if (!self::canChangeAccountState($user)) {
            return $response->withStatus(403);
        }
        try {
            $expiry = \App\Support\PatronTypeAssignment::renewCard($db, $id, self::canChangeAccountState(...));
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('[Users] card renewal failed for user ' . $id, ['error' => $e->getMessage()]);
            $expiry = null;
        }
        if ($expiry === null) {
            $_SESSION['error_message'] = __('Impossibile rinnovare la tessera di questo account.');
        } else {
            $_SESSION['success_message'] = sprintf(__('Tessera rinnovata fino al %s.'), format_date($expiry, false, '/'));
        }
        return $response->withHeader('Location', url('/admin/users/details/' . $id))->withStatus(302);
    }

    /**
     * Export utenti to CSV format
     */
    public function exportCsv(Request $request, Response $response, mysqli $db): Response
    {
        // Every account, operators included: a custom users manager may not read
        // those records one by one (UserRoleAssignment::canEdit), so not in bulk either.
        if (!in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true)) {
            return $response->withStatus(403);
        }

        // Get filters from query parameters
        $params = $request->getQueryParams();
        $searchText = $params['search_text'] ?? '';
        $roleFilter = $params['role_filter'] ?? '';
        $statusFilter = $params['status_filter'] ?? '';
        $createdFrom = $params['created_from'] ?? '';

        // Build WHERE clause based on filters
        $whereClauses = [];
        $bindTypes = '';
        $bindValues = [];

        // Search text filter (nome, cognome, email)
        // Quoted value = exact spelling, accents included (#501), as in the list.
        $search = !empty($searchText)
            ? \App\Support\ExactSearch::filterCondition(['nome', 'cognome', 'email', 'telefono', 'codice_tessera', "CONCAT(nome, ' ', cognome)", "CONCAT(cognome, ' ', nome)"], (string) $searchText)
            : null;
        if ($search !== null) {
            $whereClauses[] = $search['sql'];
            $bindTypes .= $search['types'];
            array_push($bindValues, ...$search['params']);
        }

        // Role filter
        if (!empty($roleFilter)) {
            $whereClauses[] = "tipo_utente = ?";
            $bindTypes .= 's';
            $bindValues[] = $roleFilter;
        }

        // Status filter
        if (!empty($statusFilter)) {
            $whereClauses[] = "stato = ?";
            $bindTypes .= 's';
            $bindValues[] = $statusFilter;
        }

        // Created from filter
        if (!empty($createdFrom)) {
            $whereClauses[] = "DATE(created_at) >= ?";
            $bindTypes .= 's';
            $bindValues[] = $createdFrom;
        }

        // Patron type filter (users without a type belong to the default one)
        $patronType = \App\Support\PatronTypeAssignment::filterCondition($db, $params['patron_type_filter'] ?? '');
        if ($patronType !== null) {
            $whereClauses[] = $patronType['sql'];
            $bindTypes .= $patronType['types'];
            array_push($bindValues, ...$patronType['params']);
        }
        // Same rule as the import: no patron type column while the module is off.
        $patronTypeColumn = (new \App\Services\CirculationPolicy($db))->rulesActive() ? ', tipologia_id' : '';

        // Build the query - export ALL fields except sensitive ones (password, tokens)
        $query = "SELECT
            id, codice_tessera, nome, cognome, email, telefono, indirizzo,
            data_nascita, sesso, data_registrazione, data_scadenza_tessera,
            stato, tipo_utente, cod_fiscale, note_utente, email_verificata,
            data_ultimo_accesso, created_at, updated_at{$patronTypeColumn}
        FROM utenti";

        if (!empty($whereClauses)) {
            $query .= " WHERE " . implode(' AND ', $whereClauses);
        }

        $query .= " ORDER BY id DESC";

        // Execute query with prepared statement if filters are applied
        if (!empty($bindValues)) {
            $stmt = $db->prepare($query);
            $refs = [];
            foreach ($bindValues as $key => $value) {
                $refs[$key] = &$bindValues[$key];
            }
            array_unshift($refs, $bindTypes);
            call_user_func_array([$stmt, 'bind_param'], $refs);
            $stmt->execute();
            $result = $stmt->get_result();
        } else {
            $result = $db->query($query);
        }

        $utenti = [];
        while ($row = $result->fetch_assoc()) {
            $utenti[] = $row;
        }

        if (isset($stmt)) {
            $stmt->close();
        }

        // Generate CSV with ALL available fields
        $headers = [
            __('ID'),
            __('Codice Tessera'),
            __('Nome'),
            __('Cognome'),
            __('Email'),
            __('Telefono'),
            __('Indirizzo'),
            __('Data Nascita'),
            __('Sesso'),
            __('Data Registrazione'),
            __('Data Scadenza Tessera'),
            __('Stato'),
            __('Tipo Utente'),
            __('Tipologia lettore'),
            __('Codice tipologia lettore'),
            __('Codice Fiscale'),
            __('Note Utente'),
            __('Email Verificata'),
            __('Data Ultimo Accesso'),
            __('Created At'),
            __('Updated At'),
        ];

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\xEF\xBB\xBF"); // UTF-8 BOM

        // formulaPrefix "'" neutralizes CSV injection on user-controlled fields
        // (nome, email, note) that start with = + - @.
        $writer = Csv::writerToStream($stream, ';', "'");
        $writer->insertOne($headers);
        // One policy for the whole file: the patron types are read once.
        $exportPolicy = new \App\Services\CirculationPolicy($db);

        foreach ($utenti as $utente) {
            $row = [
                $utente['id'] ?? '',
                $utente['codice_tessera'] ?? '',
                $utente['nome'] ?? '',
                $utente['cognome'] ?? '',
                $utente['email'] ?? '',
                $utente['telefono'] ?? '',
                $utente['indirizzo'] ?? '',
                isset($utente['data_nascita']) ? format_date($utente['data_nascita'], false, '/') : '',
                $utente['sesso'] ?? '',
                isset($utente['data_registrazione']) ? format_date($utente['data_registrazione'], true, '/') : '',
                isset($utente['data_scadenza_tessera']) ? format_date($utente['data_scadenza_tessera'], false, '/') : '',
                $utente['stato'] ?? '',
                $utente['tipo_utente'] ?? '',
                \App\Support\PatronTypeAssignment::nameOf($db, $utente['tipologia_id'] ?? null, $exportPolicy),
                // The code beside the name: the import resolves by code first,
                // so this file re-imports exactly where the same types exist.
                \App\Support\PatronTypeAssignment::codeOf($db, $utente['tipologia_id'] ?? null, $exportPolicy),
                $utente['cod_fiscale'] ?? '',
                $utente['note_utente'] ?? '',
                ($utente['email_verificata'] ?? 0) == 1 ? 'Sì' : 'No',
                isset($utente['data_ultimo_accesso']) ? format_date($utente['data_ultimo_accesso'], true, '/') : '',
                isset($utente['created_at']) ? format_date($utente['created_at'], true, '/') : '',
                isset($utente['updated_at']) ? format_date($utente['updated_at'], true, '/') : ''
            ];

            $writer->insertOne($row);
        }

        rewind($stream);

        $filename = 'utenti_export_' . date('Y-m-d_His') . '.csv';

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Expires', '0')
            ->withBody(new \Slim\Psr7\Stream($stream));
    }

    /**
     * May the current user change the activation state of $target — approve it,
     * activate it, renew its card?
     *
     * Administrators may act on any account. Everyone else who reaches these
     * handlers (Staff, and custom roles holding users.manage) may act only on
     * reader accounts. An operator account in 'sospeso' is usually an
     * administrator's lockout, and lifting it would hand the account back to
     * whoever holds its password; update() and delete() already reserve every
     * other change to an operator account to administrators.
     *
     * "Operator" is UserRoleAssignment::canEdit()'s definition: a standard or
     * premium account an administrator gave a custom role (ruolo_id) or
     * digital access is an operator too, so Staff may not lift its suspension
     * either.
     */
    private static function canChangeAccountState(array $target): bool
    {
        $callerRole = (string) ($_SESSION['user']['tipo_utente'] ?? '');
        if ($callerRole === 'admin') {
            return true;
        }
        if (!in_array($target['tipo_utente'] ?? '', ['standard', 'premium'], true)) {
            return false;
        }
        if ($callerRole === 'staff') {
            return empty($target['ruolo_id']) && empty($target['accesso_digitale']);
        }
        return \App\Support\UserRoleAssignment::canEdit($target);
    }

    /**
     * Why the submitted account fields cannot be saved, as the error key the
     * forms word, or null when they can. Lengths and dates used to be left to
     * the database, which answered with one generic "db error" for all of them.
     *
     * @param bool $checkEmailFormat false keeps a stored address that was never valid editable
     */
    private static function accountFieldsError(
        string $nome,
        string $cognome,
        string $email,
        bool $checkEmailFormat,
        string $telefono,
        ?string $indirizzo,
        ?string $codFiscale,
        ?string $dataNascita,
        string $cardExpiry
    ): ?string {
        if (mb_strlen($nome, 'UTF-8') > 100 || mb_strlen($cognome, 'UTF-8') > 100) {
            return 'name_too_long';
        }
        if (mb_strlen($email, 'UTF-8') > 255) {
            return 'email_too_long';
        }
        if ($checkEmailFormat && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'invalid_email';
        }
        if (mb_strlen($telefono, 'UTF-8') > 20) {
            return 'phone_too_long';
        }
        foreach ([$dataNascita, $cardExpiry !== '' ? $cardExpiry : null] as $date) {
            if ($date !== null && (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1
                || (int) $m[1] < 1000 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                return 'invalid_date';
            }
        }
        // Whatever is left (encoding, tax code and address size): the rule the
        // public registration applies to the same columns.
        if (!RegistrationController::registrationFieldsStorable($nome, $cognome, $email, $telefono, (string) $indirizzo, $codFiscale, $dataNascita)) {
            return 'invalid_field';
        }
        return null;
    }

    /** The text of an accountFieldsError() / passwordPolicyError() key. */
    private static function fieldErrorMessage(string $key): string
    {
        return match ($key) {
            'name_too_long' => __('Nome o cognome troppo lungo (massimo 100 caratteri)'),
            'email_too_long' => __('Email troppo lunga (massimo 255 caratteri)'),
            'invalid_email' => __('Indirizzo email non valido.'),
            'phone_too_long' => __('Numero di telefono troppo lungo'),
            'invalid_date' => __('Data non valida.'),
            'password_too_short' => __('La password deve essere lunga almeno 8 caratteri.'),
            'password_too_long' => __('La password non può superare i 72 byte: le lettere accentate e alcuni simboli ne occupano più di uno.'),
            'password_needs_upper_lower_number' => __('La password deve contenere almeno una lettera maiuscola, una minuscola e un numero.'),
            default => __('Controlla i dati inseriti: un valore non è valido o è troppo lungo.'),
        };
    }

    /** The password rule of update(), the profile and the registration, as an error key or null. */
    private static function passwordPolicyError(string $password): ?string
    {
        if (mb_strlen($password, 'UTF-8') < 8) {
            return 'password_too_short';
        }
        // bcrypt truncates at 72 BYTES, so this limit is deliberately byte-based.
        if (strlen($password) > 72) {
            return 'password_too_long';
        }
        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return 'password_needs_upper_lower_number';
        }
        return null;
    }

    /** Marker of the "last active administrator" refusal raised inside update()'s transaction. */
    private const LAST_ADMIN = 'last_admin';

    /**
     * Whether an administrator other than $exceptId exists who can sign in. Call it
     * inside the transaction that removes, suspends or demotes $exceptId: the
     * locking read holds the other administrators' rows until commit, so two
     * administrators removing each other at the same moment cannot both pass
     * (one of the two waits, then sees the other gone, or deadlocks and fails).
     */
    public static function anotherActiveAdminExists(mysqli $db, int $exceptId): bool
    {
        // Counted with the login form's own condition: an administrator that is
        // 'attivo' but whose address was never verified (imported, legacy)
        // cannot sign in, and is not somebody the installation can be left to.
        $stmt = $db->prepare("SELECT id FROM utenti WHERE tipo_utente = 'admin' AND " . AuthController::CAN_SIGN_IN_SQL . " AND id <> ? ORDER BY id FOR UPDATE");
        $stmt->bind_param('i', $exceptId);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();

        return $found;
    }

    private function guardAdminStaff(Response $response): ?Response
    {
        $role = $_SESSION['user']['tipo_utente'] ?? '';
        if (!\App\Support\Permissions::can('users.manage')) {
            return $response->withStatus(403);
        }
        return null;
    }
}
