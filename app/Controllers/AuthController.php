<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\Csrf;
use App\Support\Log;
use App\Support\RateLimiter;
use App\Support\RememberMeService;
use App\Support\RouteTranslator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AuthController
{
    public function loginForm(Request $request, Response $response): Response
    {
        // Simple session-based CSRF token
        $token = Csrf::ensureToken();
        $params = $request->getQueryParams();
        $returnUrl = $this->sanitizeReturnUrl($params['return_url'] ?? null);

        // Plugin hook: Before login form render
        \App\Support\Hooks::do('login.form.render.before', [$request]);

        // Render login page standalone (without admin layout)
        ob_start();
        $csrf_token = $token;
        $return_url = $returnUrl;
        require __DIR__ . '/../Views/auth/login.php';
        $html = ob_get_clean();

        // Plugin hook: Modify login form HTML
        $html = \App\Support\Hooks::apply('login.form.html', $html, [$request]);

        $response->getBody()->write($html);

        // Double-submit cookie for CSRF on the login form. Mirrors the session
        // CSRF token so a login submitted after the server-side session has
        // expired can still be validated by CsrfMiddleware (the cookie persists
        // when the session data does not). HttpOnly + SameSite=Lax keep it out
        // of cross-site forged login POSTs.
        //
        // HTTPS detection honours X-Forwarded-Proto / X-Forwarded-Ssl so the
        // Secure flag is still set behind a TLS-terminating reverse proxy
        // (where $_SERVER['HTTPS'] is unset). Max-Age bounds the cookie's
        // lifetime (2h) so it does not linger as a session cookie that
        // survives a browser/tab restore.
        //
        // Over HTTPS the cookie is named `__Host-csrf_login`: the browser then
        // only accepts it from this exact host (Secure, Path=/, no Domain), so
        // a sibling subdomain cannot plant a matching value. CsrfMiddleware
        // reads the name that matches the request's scheme.
        $secure = \App\Middleware\CsrfMiddleware::isHttpsRequest($_SERVER);
        $cookieName = \App\Middleware\CsrfMiddleware::loginCookieName($_SERVER);
        $cookie = $cookieName . '=' . $token . '; Path=/; Max-Age=7200; SameSite=Lax; HttpOnly' . ($secure ? '; Secure' : '');
        $response = $response->withAddedHeader('Set-Cookie', $cookie);

        return $response;
    }

    public function login(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);
        $email = trim($data['email'] ?? '');
        $password = $data['password'] ?? '';
        // The login form posts this checkbox as `remember_me` (see
        // app/Views/auth/login.php). Accept the legacy `remember` name too so a
        // stale cached form still works, but `remember_me` is the real field —
        // reading only `remember` meant the box was silently ignored, no token
        // cookie was ever created, and every session expired despite the tick.
        $remember = !empty($data['remember_me']) || !empty($data['remember']);
        $returnUrl = $this->sanitizeReturnUrl($data['return_url'] ?? null);

        // CSRF validated by CsrfMiddleware

        // Per account + address limit (see the constants). Checked before the
        // account is even looked up, and keyed on the submitted address, so an
        // email that has no account is answered exactly like one that has.
        $clientIp = \App\Middleware\RateLimitMiddleware::clientIp($request);
        $accountKey = RateLimiter::accountKey((string) $email, $db);
        $pairKey = self::loginPairKey($accountKey, $clientIp);
        if ($email !== '' && RateLimiter::isLimited($pairKey, self::PAIR_MAX_FAILURES, self::PAIR_WINDOW_SECONDS, false)) {
            Log::security('login.pair_rate_limited', ['ip' => $clientIp]);
            return \App\Middleware\RateLimitMiddleware::limitedResponse($request, self::PAIR_WINDOW_SECONDS, \App\Middleware\RateLimitMiddleware::SAME_PAGE);
        }

        $row = null;
        if ($email !== '' && $password !== '') {
            $stmt = $db->prepare("SELECT id, email, password, tipo_utente, email_verificata, stato, nome, cognome, locale FROM utenti WHERE LOWER(email) = LOWER(?) LIMIT 1");
            if ($stmt === false) {
                Log::security('login.db_prepare_failed', [
                    'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                    'db_error' => $db->error,
                ]);
                return $response->withHeader('Location', RouteTranslator::route('login') . '?error=server')->withStatus(302);
            }
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();

            // Constant-time password verification to prevent timing attacks.
            // SECURITY NOTE: This dummy hash is NOT a leaked credential - it's an intentional
            // security measure. By always running password_verify() even for non-existent users,
            // attackers cannot enumerate valid emails by measuring response times.
            // See OWASP: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
            //
            // The dummy MUST use the SAME algorithm+cost as real passwords
            // (PASSWORD_DEFAULT), otherwise password_verify() against it takes a
            // measurably different time than against a real hash and leaks
            // account existence via timing (CWE-208). Computed once per process.
            static $dummyHash = null;
            if ($dummyHash === null) {
                $dummyHash = password_hash('', PASSWORD_DEFAULT);
            }
            $hashToCheck = (string) ($row['password'] ?? $dummyHash);

            // Plugin hook: Custom login validation (e.g., reCAPTCHA, 2FA)
            $customValidation = \App\Support\Hooks::apply('login.validate', true, [$email, $request, 'web']);

            if (password_verify($password, $hashToCheck) && $row && $customValidation) {
                $refusal = self::signInRefusal($row, (string) $email);
                if ($refusal !== null) {
                    return $response->withHeader('Location', RouteTranslator::route('login') . '?error=' . $refusal)->withStatus(302);
                }
                // The right password from this address: its failures are forgiven.
                RateLimiter::reset($pairKey);

                return self::completeSignIn($request, $response, $db, $row, $remember, $returnUrl);
            }
            // NOTE: exactly ONE password_verify() runs above on every path — the
            // real hash on a hit, $dummyHash on a miss — so both paths do
            // identical work. Do NOT add a second password_verify() here: it
            // would make the miss/wrong-password path slower than a valid-hash
            // check and reintroduce the timing oracle (CWE-208).
        }

        // Failed: redirect back with invalid credentials error
        Log::security('login.invalid_credentials', [
            'email' => $email,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown'
        ]);

        // Plugin hook: After failed login
        \App\Support\Hooks::do('login.failed', [$email, $request]);

        if ($email !== '' && $password !== '') {
            $this->countFailure($db, $pairKey, $accountKey, $clientIp, is_array($row) ? $row : null);
        }

        // countFailure() (or a login.failed listener) may have queued work
        // with AfterResponse::defer(): under mod_php/CGI the redirect needs
        // Content-Length + Connection: close, or the browser waits for the
        // mail. Unchanged when nothing is queued.
        return \App\Support\AfterResponse::finalize(
            $response->withHeader('Location', RouteTranslator::route('login') . '?error=invalid_credentials')->withStatus(302)
        );
    }

    /**
     * Why this account may not be signed in although whoever asks has proved to
     * be its owner, as the `error` code of the login page, or null when it may.
     * The refusal is logged here.
     *
     * Shared by every way in through the browser: login() after the password,
     * and a sign-in plugin after its own proof (see completeSignIn()).
     *
     * @param array<string, mixed> $row the utenti row
     */
    public static function signInRefusal(array $row, string $email): ?string
    {
        // Allow login only if email verified and stato attivo. Keep
        // self::canSignIn() / CAN_SIGN_IN_SQL in step with these checks.
        if (((int) ($row['email_verificata'] ?? 0)) !== 1) {
            Log::security('login.email_not_verified', [
                'email' => $email,
                'user_id' => $row['id'] ?? null,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
            ]);
            return 'email_not_verified';
        }
        if (($row['stato'] ?? 'sospeso') === 'sospeso') {
            Log::security('login.account_suspended', [
                'email' => $email,
                'user_id' => $row['id'] ?? null,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
            ]);
            return 'account_suspended';
        }
        if (($row['stato'] ?? '') !== 'attivo') {
            // The only state left is 'scaduto' (expired card). It used
            // to be answered "waiting for approval", which it is not.
            // The log tag is the historical one: the security log page
            // filters and labels entries by it.
            Log::security('login.account_pending', [
                'email' => $email,
                'user_id' => $row['id'] ?? null,
                'stato' => $row['stato'] ?? 'unknown',
                'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
            ]);
            return 'account_expired';
        }

        return null;
    }

    /**
     * Open the session of an account whose owner has proved who they are and
     * that signInRefusal() lets in, and answer with the redirect.
     *
     * The one sequence for every way in through the browser, so that a sign-in
     * plugin cannot forget a step of it.
     *
     * @param array<string, mixed> $row id, email, password, tipo_utente, nome, cognome, locale of the account
     * @param string|null $returnUrl a local path already checked by SafeRedirect::localPath()
     * @param string $channel 'web' for the password form; named in the log otherwise
     */
    public static function completeSignIn(
        Request $request,
        Response $response,
        mysqli $db,
        array $row,
        bool $remember,
        ?string $returnUrl,
        string $channel = 'web'
    ): Response {
        // Regenerate session ID to prevent session fixation attacks
        session_regenerate_id(true);

        // Regenerate CSRF token after login
        Csrf::regenerate();

        $_SESSION['user'] = [
            'id' => $row['id'],
            'email' => $row['email'],
            'tipo_utente' => $row['tipo_utente'],
            'name' => trim(\App\Support\HtmlHelper::decode((string) ($row['nome'] ?? '')) . ' ' . \App\Support\HtmlHelper::decode((string) ($row['cognome'] ?? ''))),
        ];

        // Apply the per-user preference on every login. NULL, empty or
        // obsolete values inherit the current installation default,
        // preventing a previous anonymous/user session locale leaking in.
        $requestedLocale = \App\Support\I18n::resolveUserLocale($row['locale'] ?? null);
        \App\Support\I18n::setLocale($requestedLocale);
        $_SESSION['locale'] = $requestedLocale;
        $_SESSION['user']['locale'] = $requestedLocale;

        // Handle "Remember Me" functionality with database-backed tokens.
        // Either way the sign-in gets a row in user_sessions and this
        // session is bound to it: createToken() does that as part of
        // issuing the cookie, and bindPlainSession() does it for a
        // sign-in that asked for no cookie at all. That row is what
        // revoking the account's credentials acts on, so a password
        // reset now reaches an ordinary browser session and not only
        // the ones that chose to be remembered.
        $rememberMeService = new RememberMeService($db);

        // Retire whatever remember-me cookie this browser was already
        // carrying, before issuing anything new. On a shared terminal —
        // a reading-room machine is the obvious one — the previous
        // person may have signed in with "remember me" and walked away:
        // session_regenerate_id() above replaces the PHP session but
        // not their cookie, so once this session lapsed the middleware
        // would find that cookie and sign the browser back in as THEM,
        // with no login and no trace. Revoking the row it points at
        // costs its owner only this device, which is the one being
        // handed over.
        $rememberMeService->revokeCurrentToken();
        // session_regenerate_id() keeps the session data, so a row id from an
        // earlier sign-in in this browser (possibly another account) would
        // survive: if binding this sign-in then failed, pinIfUnbound() would
        // see that stale id and skip the pin, and revocation would target the
        // wrong row. Start this sign-in unbound.
        unset($_SESSION[RememberMeService::SESSION_ROW_KEY]);

        if ($remember) {
            $rememberMeService->createToken((int) $row['id']);
        } else {
            $rememberMeService->bindPlainSession((int) $row['id']);
        }
        // If neither could write its row, a later credential revocation
        // has nothing to revoke for this browser: pin it to the password
        // instead (see RememberMeService::UNBOUND_CREDENTIAL_KEY).
        RememberMeService::pinIfUnbound((string) ($row['password'] ?? ''));
        RememberMeService::recordAccess($db, (int) $row['id']);

        // Log successful login
        Log::security('login.success', [
            'email' => $row['email'],
            'user_id' => $row['id'],
            'tipo_utente' => $row['tipo_utente'],
            'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown'
        ] + ($channel === 'web' ? [] : ['channel' => $channel]));

        // Plugin hook: After successful login
        \App\Support\Hooks::do('login.success', [$row['id'], $_SESSION['user'], $request]);

        \App\Support\SessionRoleRevalidator::reset();
        \App\Support\SessionRoleRevalidator::resolve($db);

        // Redirect based on user role (respect safe return URL if provided)
        if ($returnUrl !== null) {
            $redirectUrl = $returnUrl;
        } elseif (\App\Support\Permissions::can('backend.access')) {
            $redirectUrl = '/admin/dashboard';
        } else {
            // The dashboard in the reader's language, set just above from their
            // profile (/utente/bacheca for an Italian reader), not the English
            // path, which also answers but is not canonical there.
            $redirectUrl = RouteTranslator::route('user_dashboard');
        }

        // A login.success listener may have deferred work too.
        return \App\Support\AfterResponse::finalize($response->withHeader('Location', $redirectUrl)->withStatus(302));
    }

    public function logout(Request $request, Response $response, mysqli $db): Response
    {
        // Revoke database-backed remember token if present
        $rememberMeService = new RememberMeService($db);
        $rememberMeService->revokeCurrentToken();

        // Regenerate CSRF before destroying session
        Csrf::regenerate();

        $endedSession = $_SESSION;
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        $response = $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);

        // Plugin hook: the answer to a sign-out already done (e.g. to go on to
        // the sign-out page of an identity provider). $endedSession is what the
        // session held; the filter cannot keep it open.
        $filtered = \App\Support\Hooks::apply('logout.response', $response, [$request, $endedSession]);
        return $filtered instanceof Response ? $filtered : $response;
    }

    /**
     * Failed sign-ins allowed to one account from one client address (IPv6: one
     * /64) before that pair is refused for the rest of the window. Only the
     * pair is refused: the same account stays reachable from any other
     * address, so nobody can lock an owner out by guessing. Starting value.
     */
    public const PAIR_MAX_FAILURES = 5;
    /** Window of the pair counter, in seconds (15 minutes). Starting value. */
    public const PAIR_WINDOW_SECONDS = 900;
    /**
     * Distinct client addresses failing on one existing account within the
     * alert window before its holder is mailed and the security log gets a
     * line. An alarm, never a lock. Starting value.
     */
    public const ALERT_DISTINCT_ADDRESSES = 5;
    /** Window of the alert, in seconds (1 hour): also at most one alert per window. Starting value. */
    public const ALERT_WINDOW_SECONDS = 3600;

    /**
     * Count one failed sign-in: on the account + address pair, and, the first
     * time this address fails on this account in the alert window, on the
     * account's distinct-address counter. The same counters move whether the
     * account exists or not; only the alert itself needs a real account, and
     * it is sent after the answer has gone out.
     *
     * Shared with the app's sign-in (mobile-api AuthController::login()), so
     * both channels move the same counters.
     *
     * @param array<string, mixed>|null $account the row of the account, null when the email has none
     */
    public static function countFailure(mysqli $db, string $pairKey, string $accountKey, string $clientIp, ?array $account): void
    {
        RateLimiter::isLimited($pairKey, self::PAIR_MAX_FAILURES, self::PAIR_WINDOW_SECONDS);

        $addressKey = 'login_alert_ip:' . $accountKey . ':' . RateLimiter::clientKey($clientIp);
        if (RateLimiter::isLimited($addressKey, 1, self::ALERT_WINDOW_SECONDS)) {
            return; // this address was already counted in the window
        }
        if (!RateLimiter::isLimited('login_alert:' . $accountKey, self::ALERT_DISTINCT_ADDRESSES - 1, self::ALERT_WINDOW_SECONDS)) {
            return; // not enough distinct addresses yet
        }
        if (RateLimiter::isLimited('login_alert_sent:' . $accountKey, 1, self::ALERT_WINDOW_SECONDS)) {
            return; // one alert per window
        }
        if ($account === null) {
            return;
        }

        $accountId = (int) ($account['id'] ?? 0);
        $address = (string) ($account['email'] ?? '');
        \App\Support\AfterResponse::defer(static function () use ($db, $accountId, $address): void {
            \App\Support\SecureLogger::warning('[Auth] failed login attempts from several addresses on one account; the holder was notified, the account is not locked', [
                'account_id' => $accountId,
                'distinct_addresses' => self::ALERT_DISTINCT_ADDRESSES,
                'window_seconds' => self::ALERT_WINDOW_SECONDS,
            ]);
            \App\Support\LoginAlertNotice::send($db, $address);
        });
    }

    /**
     * The condition an account row must meet to be signed in, as SQL on the
     * utenti columns (no alias). The one definition shared by everything that
     * needs to know "can this account sign in" without going through login():
     * today the last-administrator guard of UsersController. login() spells the
     * same conditions out one by one because each has its own message; the
     * three are held together by a test (flows-d1-sessions-credentials, A5.18),
     * so a condition added to the form and not here turns that test red.
     */
    /**
     * Key of the per account + address failure counter. $accountKey is
     * RateLimiter::accountKey($email, $db). The web form and the app's sign-in
     * use the same key, so changing channel gives no fresh budget.
     */
    public static function loginPairKey(string $accountKey, string $clientIp): string
    {
        return 'login_pair:' . $accountKey . ':' . RateLimiter::clientKey($clientIp);
    }

    public const CAN_SIGN_IN_SQL = "stato = 'attivo' AND email_verificata = 1";

    /**
     * The same condition on a fetched row (see CAN_SIGN_IN_SQL).
     *
     * @param array<string, mixed> $account
     */
    public static function canSignIn(array $account): bool
    {
        return ($account['stato'] ?? '') === 'attivo' && (int) ($account['email_verificata'] ?? 0) === 1;
    }

    private function sanitizeReturnUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        // Single choke point for the post-login redirect (both loginForm() and
        // login() route return_url through here). SafeRedirect refuses
        // protocol-relative ('//'), backslash ('/\') and control-character
        // ('/<TAB>/host') forms that a browser turns into a cross-origin
        // redirect (CWE-601). Query params are already URL-decoded here, so
        // '%5C' or '%09' payloads arrive as the raw byte and are caught too.
        return \App\Support\SafeRedirect::localPath(trim($url));
    }
}
