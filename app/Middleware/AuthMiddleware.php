<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Support\RouteTranslator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Requires a logged-in, ACTIVE account holding one of the given roles.
 *
 * The role and state are re-read from the database on every request through
 * SessionRoleRevalidator, never taken from the login-time session snapshot.
 * Until this re-check existed the gate below compared the snapshot directly,
 * so an account demoted from admin, suspended or deleted kept its old access
 * for as long as its session lived (CWE-613) — including on the nine
 * admin-only routes that use this middleware with ['admin'] (the eight
 * maintenance actions and increase-copies), and
 * on the routes that pass every role and then branch on the role inline
 * (the borrower PII on /admin/books/{id}, the activity feed on the
 * dashboard). The re-check also writes the fresh role back into the session,
 * which is what makes those inline branches trustworthy.
 *
 * `stato = 'attivo'` is required because the login form and the remember-me
 * cookie already require it: a session must not outlast the permission to
 * open one.
 */
class AuthMiddleware implements MiddlewareInterface
{
    /** @var string[] */
    private array $roles;

    private ?\mysqli $db;

    /**
     * @param string[] $roles Allowed roles; empty = deny everyone (see process()).
     * @param \mysqli|null $db Optional handle; routes pass none and the
     *   revalidator opens one from the app's own configuration.
     */
    public function __construct(array $roles = [], ?\mysqli $db = null)
    {
        $this->roles = $roles;
        $this->db = $db;
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $user = $_SESSION['user'] ?? null;

        // Utente non autenticato
        if (!$user) {
            return $this->requireLogin($request);
        }

        // FIX: Array vuoto = nessun ruolo permesso = DENY
        if ($this->roles === []) {
            return $this->denyAccess($request, false);
        }

        $verdict = \App\Support\SessionRoleRevalidator::resolve($this->db);

        // The database could not answer: fail CLOSED. Nothing is known about
        // the account, and admitting it on the strength of the snapshot is
        // exactly the stale-role trust this check exists to remove.
        if ($verdict['status'] === \App\Support\SessionRoleRevalidator::ERROR
            || $verdict['status'] === \App\Support\SessionRoleRevalidator::NO_SESSION) {
            return $this->denyAccess($request, false);
        }

        // The account is gone or no longer active. The session is no longer
        // entitled to exist, so it is ended rather than merely refused: a 403
        // would leave a zombie login that every later request trips over.
        if ($verdict['status'] === \App\Support\SessionRoleRevalidator::ABSENT
            || $verdict['stato'] !== 'attivo') {
            unset($_SESSION['user']);
            return $this->requireLogin($request);
        }

        if (!in_array($verdict['role'], $this->roles, true)
            && !($this->roles !== ['admin'] && \App\Support\Permissions::allowsPath($request->getUri()->getPath(), null, $request->getMethod()))) {
            return $this->denyAccess($request);
        }

        return $handler->handle($request);
    }

    /**
     * Whether the caller reads the answer with code rather than with a browser
     * window: an /api/ route, an XHR call, or a fetch() asking for JSON. Same
     * rule as AdminAuthMiddleware, so a refusal reaches JavaScript as JSON it
     * can report instead of a redirect to an HTML page it cannot.
     *
     * The path is compared without the install's base path: on a subfolder
     * install the request path is /pinakes/api/…, which never starts with /api/.
     */
    private function wantsJson(Request $request): bool
    {
        $path = $request->getUri()->getPath();
        $base = rtrim(\App\Support\HtmlHelper::getBasePath(), '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }

        return str_starts_with($path, '/api/')
            || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest'
            || str_contains($request->getHeaderLine('Accept'), 'application/json');
    }

    /** Nobody is signed in (any more): JSON 401 for code, the login page for a browser. */
    private function requireLogin(Request $request): Response
    {
        if ($this->wantsJson($request)) {
            $res = new SlimResponse(401);
            $res->getBody()->write((string) json_encode([
                'error' => true,
                'message' => __('Autenticazione richiesta.'),
                'code' => 'UNAUTHENTICATED',
            ], JSON_UNESCAPED_UNICODE));
            return $res->withHeader('Content-Type', 'application/json');
        }

        $loginUrl = RouteTranslator::route('login') . '?error=auth_required';
        return (new SlimResponse(302))->withHeader('Location', $loginUrl);
    }

    /**
     * Signed in, but not allowed here. A browser is sent to its own profile
     * page (as AdminAuthMiddleware does), never to a page that does not exist.
     * $accountKnown is false when the database could not say who this is: the
     * profile page would refuse the same way and redirect back to itself, so
     * that case gets a plain 403 instead.
     */
    private function denyAccess(Request $request, bool $accountKnown = true): Response
    {
        if ($this->wantsJson($request)) {
            $res = new SlimResponse(403);
            $res->getBody()->write((string) json_encode([
                'error' => __('Insufficient privileges'),
                'code' => 'FORBIDDEN'
            ], JSON_UNESCAPED_UNICODE));
            return $res->withHeader('Content-Type', 'application/json');
        }

        if (!$accountKnown) {
            $res = new SlimResponse(403);
            $res->getBody()->write(__('Accesso negato. Permessi insufficienti.'));
            return $res->withHeader('Cache-Control', 'no-store');
        }

        return (new SlimResponse(302))->withHeader('Location', RouteTranslator::route('profile'));
    }
}
