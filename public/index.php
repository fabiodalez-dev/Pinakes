<?php
declare(strict_types=1);

// Check if application is installed BEFORE loading anything
$envFile = __DIR__ . '/../.env';
$installerLockFile = __DIR__ . '/../.installed';

// If .env doesn't exist AND installer hasn't been completed, redirect to installer
if (!file_exists($envFile) && !file_exists($installerLockFile)) {
    $installerBasePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
    if ($installerBasePath === '.' || $installerBasePath === DIRECTORY_SEPARATOR) $installerBasePath = '';
    header('Location: ' . $installerBasePath . '/installer/', true, 302);
    exit;
}

// Check if composer dependencies are installed
$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($vendorAutoload)) {
    http_response_code(500);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dipendenze PHP Mancanti</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f7fafc; margin: 0; padding: 20px; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
        .container { background: white; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); max-width: 600px; padding: 40px; }
        h1 { color: #dc2626; margin-top: 0; }
        pre { background: #1f2937; color: #fff; padding: 15px; border-radius: 5px; overflow-x: auto; }
        .warning { background: #fef3c7; border-left: 4px solid #f59e0b; padding: 15px; margin: 20px 0; border-radius: 4px; }
        .info { color: #4b5563; line-height: 1.6; }
        code { background: #e5e7eb; padding: 2px 6px; border-radius: 3px; font-family: monospace; }
    </style>
</head>
<body>
    <div class="container">
        <h1>⚠️ Dipendenze PHP Mancanti</h1>
        <p class="info">
            L\'applicazione non può avviarsi perché mancano le librerie PHP necessarie.
        </p>

        <div class="warning">
            <strong>Azione richiesta:</strong> Devi installare le dipendenze con Composer.
        </div>

        <h2>Cosa fare:</h2>
        <ol class="info">
            <li>Collegati al server via SSH</li>
            <li>Vai nella directory dell\'applicazione:
                <pre>cd ' . htmlspecialchars(dirname(__DIR__), ENT_QUOTES, 'UTF-8') . '</pre>
            </li>
            <li>Installa le dipendenze:
                <pre>composer install --no-dev --optimize-autoloader</pre>
            </li>
            <li>Verifica che la cartella <code>vendor/</code> sia stata creata</li>
            <li>Ricarica questa pagina</li>
        </ol>

        <h2>Non hai Composer installato?</h2>
        <p class="info">
            Scarica Composer da <a href="https://getcomposer.org/" target="_blank">getcomposer.org</a>
            oppure usa:
        </p>
        <pre>curl -sS https://getcomposer.org/installer | php
php composer.phar install --no-dev --optimize-autoloader</pre>

        <p class="info" style="margin-top: 30px; font-size: 14px; color: #6b7280;">
            Se hai bisogno di assistenza, contatta il tuo provider di hosting.
        </p>
    </div>
</body>
</html>';
    exit;
}

// PHP version floor — MUST run BEFORE require'ing the Composer autoloader.
// vendor/composer/platform_check.php fatally exits ("Composer detected
// platform requirements…") below the pinned floor with a bare PHP error.
// A host still running an old (pre-0.7.16) in-app updater has no 8.2 preflight,
// so it can install a 0.7.16 ZIP onto PHP 8.1 and then white-screen on the
// very next request. Catch that here and render a clear, actionable page
// instead of a fatal — regardless of how old the updater that installed us was.
if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Versione PHP non supportata</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f7fafc; margin: 0; padding: 20px; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
        .container { background: white; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); max-width: 600px; padding: 40px; }
        h1 { color: #dc2626; margin-top: 0; }
        .warning { background: #fef3c7; border-left: 4px solid #f59e0b; padding: 15px; margin: 20px 0; border-radius: 4px; }
        .info { color: #4b5563; line-height: 1.6; }
        code { background: #e5e7eb; padding: 2px 6px; border-radius: 3px; font-family: monospace; }
    </style>
</head>
<body>
    <div class="container">
        <h1>⚠️ Versione PHP non supportata</h1>
        <p class="info">Questa versione dell\'applicazione richiede <strong>PHP 8.2 o superiore</strong>.</p>
        <div class="warning">
            <p style="margin:0">Versione PHP attiva: <code>' . htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8') . '</code> &mdash; richiesta: <code>8.2.0+</code></p>
        </div>
        <p class="info">Aggiorna PHP a 8.2+ dal pannello del tuo hosting (o nella configurazione del server) e ricarica la pagina. Se hai appena eseguito un aggiornamento, ripristina il backup creato prima dell\'aggiornamento finché PHP non sarà aggiornato.</p>
    </div>
</body>
</html>';
    exit;
}

require $vendorAutoload;

// Load environment variables from .env file
// Loaded early: base path detection (maintenance mode) and HTTPS/host checks need env vars
use Dotenv\Dotenv;
$dotenv = Dotenv::createImmutable(__DIR__ . '/../');
try {
    $dotenv->load();
} catch (\Throwable $e) {
    error_log("Error loading .env file: " . $e->getMessage());
    // If .env failed to load and installer exists, redirect there
    if (is_dir(__DIR__ . '/../installer') && !file_exists($installerLockFile)) {
        $installerBasePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
        if ($installerBasePath === '.' || $installerBasePath === DIRECTORY_SEPARATOR) $installerBasePath = '';
        header('Location: ' . $installerBasePath . '/installer/', true, 302);
        exit;
    }
}

// Check for maintenance mode (created during updates)
$maintenanceFile = __DIR__ . '/../storage/.maintenance';
if (file_exists($maintenanceFile)) {
    $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
    // Strip base path for subfolder installations (consistent with Slim app)
    $maintenanceBasePath = \App\Support\HtmlHelper::getBasePath();
    // A failed update rolled back by a release that did not restore this file
    // leaves it next to an older app/ without MaintenanceGate: the narrow rule
    // below then keeps the update page reachable instead of a fatal error.
    $hasMaintenanceGate = class_exists(\App\Support\MaintenanceGate::class);
    if ($hasMaintenanceGate) {
        $requestUri = \App\Support\MaintenanceGate::stripBasePath($requestUri, $maintenanceBasePath);
    } elseif ($maintenanceBasePath !== '' && str_starts_with($requestUri, $maintenanceBasePath . '/')) {
        $requestUri = substr($requestUri, strlen($maintenanceBasePath));
    }
    // Allow update endpoints and static assets during maintenance, plus the
    // login/logout routes so an admin can ALWAYS authenticate while the site is
    // locked and reach the recovery UI. Without this the update lock locks out
    // the very account needed to clear it (the emergency clear-maintenance
    // endpoint is admin-only). The localised slugs are added on top of the
    // defaults so it works whatever install locale is active.
    $maintenanceAuthRoutes = [];
    try {
        $maintenanceAuthRoutes[] = \App\Support\RouteTranslator::route('login');
        $maintenanceAuthRoutes[] = \App\Support\RouteTranslator::route('logout');
    } catch (\Throwable) {
        // The gate's own defaults (/login, /logout) cover the fallback case.
    }
    if ($hasMaintenanceGate) {
        $isAllowed = \App\Support\MaintenanceGate::allows($requestUri, $maintenanceAuthRoutes);
    } else {
        $maintenancePath = rawurldecode((string) parse_url($requestUri, PHP_URL_PATH));
        $isAllowed = preg_match('#^/[^/]+/[^/]+/\d+/?$#', $maintenancePath) !== 1
            && (preg_match('#^/(admin/updates(/|$)|assets/)#', $maintenancePath) === 1
                || in_array(rtrim($maintenancePath, '/'), ['/favicon.ico', '/login', '/logout', ...$maintenanceAuthRoutes], true));
    }

    if (!$isAllowed) {
        $maintenanceData = json_decode(file_get_contents($maintenanceFile), true);
        $message = $maintenanceData['message'] ?? 'Il sito è in manutenzione. Riprova tra qualche minuto.';

        // Check if maintenance is stale (older than 30 minutes - safety net).
        // A restore marks the flag 'sticky' and is exempt: past its first DROP
        // TABLE the database may be part old and part new, so reopening the
        // site on a timer would serve a catalogue that is neither version.
        // Only an operator — or the restore itself, on the way out — clears it.
        $maintenanceTime = $maintenanceData['time'] ?? 0;
        $maintenanceSticky = !empty($maintenanceData['sticky']);
        // The 30-minute timer is a safety net for an updater that died, not a
        // deadline for one still working: a long update never refreshes
        // 'time'. While the updater holds storage/cache/update.lock (an
        // exclusive flock, released by the kernel if the process dies) the
        // flag stays, so SchemaRepair cannot start next to its migrations.
        $maintenanceUpdateRunning = false;
        if (!$maintenanceSticky && time() - $maintenanceTime > 1800) {
            $updateLockFile = __DIR__ . '/../storage/cache/update.lock';
            $updateLockHandle = is_file($updateLockFile) ? @fopen($updateLockFile, 'r') : false;
            if ($updateLockHandle !== false) {
                if (flock($updateLockHandle, LOCK_SH | LOCK_NB)) {
                    flock($updateLockHandle, LOCK_UN);
                } else {
                    $maintenanceUpdateRunning = true;
                }
                fclose($updateLockHandle);
            }
        }
        if (!$maintenanceSticky && !$maintenanceUpdateRunning && time() - $maintenanceTime > 1800) {
            // Stale maintenance file, remove it and continue
            unlink($maintenanceFile);
        } else {
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
            header('Retry-After: 300');
            // Asset base for subfolder installs; /assets/ is allow-listed above
            // so the self-hosted brand fonts still load during maintenance. If
            // they don't (assets mid-swap during an update), the system-font
            // fallbacks keep the page legible.
            $assetBase = htmlspecialchars($maintenanceBasePath, ENT_QUOTES, 'UTF-8');

            // Honour the operator's configured name and logo — the same branding
            // the header uses — so the maintenance page isn't a stranger. This
            // runs on every request while locked and an update may be touching
            // the settings table, so read defensively and fall back to a neutral
            // wordmark. A local logo is embedded as a data URI: a plain <img src>
            // would trigger a second request that this very gate answers with the
            // 503, so inlining is the only way it renders during maintenance.
            $brandName = 'Pinakes';
            $brandMarkup = '';
            try {
                $configuredName = trim((string) \App\Support\ConfigStore::get('app.name', ''));
                if ($configuredName !== '') {
                    $brandName = $configuredName;
                }
                $logoRel = \App\Support\Branding::logo();
                if ($logoRel !== '' && preg_match('#^https?://#i', $logoRel)) {
                    $brandMarkup = '<img class="logo" src="' . htmlspecialchars($logoRel, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8') . '">';
                } elseif ($logoRel !== '') {
                    $publicDir = realpath(__DIR__);
                    $logoFile = realpath(__DIR__ . '/' . ltrim((string) (parse_url($logoRel, PHP_URL_PATH) ?: $logoRel), '/'));
                    if ($publicDir !== false && $logoFile !== false && str_starts_with($logoFile, $publicDir . DIRECTORY_SEPARATOR) && is_file($logoFile) && filesize($logoFile) <= 524288) {
                        $mime = [
                            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                            'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'webp' => 'image/webp',
                        ][strtolower(pathinfo($logoFile, PATHINFO_EXTENSION))] ?? '';
                        $bytes = @file_get_contents($logoFile);
                        if ($mime !== '' && $bytes !== false) {
                            $brandMarkup = '<img class="logo" src="data:' . $mime . ';base64,' . base64_encode($bytes) . '" alt="' . htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8') . '">';
                        }
                    }
                }
            } catch (\Throwable) {
                // Keep the neutral wordmark fallback.
            }
            if ($brandMarkup === '') {
                $brandMarkup = '<div class="brand">' . htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8') . '</div>';
            }
            echo '<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#d70161">
    <title>Manutenzione in corso &middot; ' . htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8') . '</title>
    <style>
        @import url("' . $assetBase . '/assets/fonts/fonts.css");
        :root {
            --brand: #d70161;
            --ink: #0f172a;
            --muted: #64748b;
            --paper: #f8f9fa;
            --card: #ffffff;
            --line: rgba(15, 23, 42, 0.08);
            --serif: "Fraunces", Georgia, "Times New Roman", serif;
            --sans: "Instrument Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        * { box-sizing: border-box; }
        body { font-family: var(--sans); background: var(--paper); color: var(--ink); margin: 0; padding: 24px; display: flex; align-items: center; justify-content: center; min-height: 100vh; -webkit-font-smoothing: antialiased; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 18px; box-shadow: 0 1px 2px rgba(15,23,42,0.04), 0 20px 48px rgba(15,23,42,0.08); max-width: 480px; width: 100%; padding: 48px 44px; text-align: center; }
        .rule { display: block; width: 40px; height: 3px; border-radius: 2px; background: var(--brand); margin: 0 auto 22px; }
        .brand { font-family: var(--serif); font-weight: 600; font-size: 15px; letter-spacing: 0.14em; text-transform: uppercase; color: var(--brand); margin: 0 0 28px 0; }
        .logo { display: block; width: auto; max-width: 200px; max-height: 48px; margin: 0 auto 26px; }
        h1 { font-family: var(--serif); font-weight: 600; color: var(--ink); margin: 0 0 14px 0; font-size: 30px; line-height: 1.2; letter-spacing: -0.01em; }
        p { color: var(--muted); line-height: 1.65; margin: 0 auto; font-size: 16px; max-width: 34ch; }
        .status { margin-top: 34px; display: inline-flex; align-items: center; gap: 10px; padding: 11px 18px; background: color-mix(in srgb, var(--brand) 8%, var(--card)); border: 1px solid color-mix(in srgb, var(--brand) 18%, transparent); border-radius: 999px; font-size: 14px; font-weight: 500; color: var(--brand); }
        .spinner { width: 15px; height: 15px; border: 2px solid color-mix(in srgb, var(--brand) 25%, transparent); border-top-color: var(--brand); border-radius: 50%; animation: spin 0.8s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
        @media (prefers-color-scheme: dark) {
            :root { --ink: #e2e8f0; --muted: #94a3b8; --paper: #0f172a; --card: #1e293b; --line: rgba(226, 232, 240, 0.10); --brand: #ff5a9d; }
        }
        @media (max-width: 480px) { .card { padding: 40px 26px; } h1 { font-size: 26px; } }
    </style>
</head>
<body>
    <div class="card">
        <span class="rule"></span>
        ' . $brandMarkup . '
        <h1>Manutenzione in corso</h1>
        <p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>
        <div class="status">
            <span class="spinner" aria-hidden="true"></span>
            Aggiornamento del sistema in corso
        </div>
    </div>
</body>
</html>';
            exit;
        }
    }
}

use DI\ContainerBuilder;
use Slim\Factory\AppFactory;

$httpsDetected = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on');

// Scheme used for decisions that end up in SHARED responses. $httpsDetected
// above keeps honouring X-Forwarded-* from any peer (it only drives per-request
// choices — session cookie Secure flag, HTTPS/canonical redirects — and a proxy
// install without TRUSTED_PROXIES relies on it to avoid redirect loops). The
// CSP header, however, is copied into the LiteSpeed edge cache: there a client
// spoofing X-Forwarded-Proto on an HTTP-only install would poison the cached
// page with upgrade-insecure-requests for every visitor. So the forwarded
// headers count here only from a TRUSTED_PROXIES peer, or when the operator's
// own APP_CANONICAL_URL already says the site is https.
$httpsForSharedHeaders = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
if (!$httpsForSharedHeaders && \App\Support\HtmlHelper::isRemoteAddrTrustedProxy()) {
    $httpsForSharedHeaders = (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https')
        || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on');
}
if (!$httpsForSharedHeaders && $httpsDetected) {
    $canonicalForScheme = getenv('APP_CANONICAL_URL') ?: ($_ENV['APP_CANONICAL_URL'] ?? '');
    $httpsForSharedHeaders = is_string($canonicalForScheme) && stripos(trim($canonicalForScheme), 'https://') === 0;
}

// Secure session configuration. The ini parameters below are ALWAYS applied
// (even when no session is started for this request) so that any session
// started later in the request — e.g. the lazy GET /csrf-token endpoint or
// the /language/{locale} switch — inherits the exact same hardened cookie
// settings instead of PHP's defaults.
if (session_status() !== PHP_SESSION_ACTIVE) {
    // Use application-local session storage to avoid /tmp cleanup issues.
    // Create the directory if missing: otherwise PHP silently falls back to the
    // system /tmp, which on cPanel/shared hosts is purged by an aggressive cron
    // (often every ~24 min), evicting still-active admin sessions long before the
    // configured inactivity timeout — i.e. "logged out for no reason".
    $sessionPath = dirname(__DIR__) . '/storage/sessions';
    if (!is_dir($sessionPath)) {
        @mkdir($sessionPath, 0770, true);
    }
    if (is_dir($sessionPath) && is_writable($sessionPath)) {
        ini_set('session.save_path', $sessionPath);
    }

    // Configure secure session parameters
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_secure', $httpsDetected ? '1' : '0');
    // SameSite=Lax (not Strict): Strict drops the session cookie on top-level
    // cross-site navigations (following a link to the app from email/another
    // tab, or after some redirects), which surfaced as "logged out for no
    // reason". Lax still blocks cross-site POST/subresource requests, and the
    // app has its own CSRF-token defense, so this does not weaken CSRF
    // protection in practice.
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1'); // Previene session fixation
    ini_set('session.cookie_lifetime', '0'); // Session cookies only
    // Session inactivity timeout — admin-configurable (Settings > Advanced, issue #142).
    // Stored in minutes; default 180 (3h). Clamped to [5 min, 24h] so a bad value
    // can never disable the timeout entirely or make it uselessly short. Read from
    // ConfigStore (self-contained DB read with a safe default if the DB isn't ready
    // yet, e.g. during install).
    $sessionLifetimeMin = (int) \App\Support\ConfigStore::get('advanced.session_lifetime', 180);
    $sessionLifetimeMin = max(5, min(1440, $sessionLifetimeMin));
    ini_set('session.gc_maxlifetime', (string) ($sessionLifetimeMin * 60));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');

    // Step 6 of the caching overhaul (issue #387): audited public GET/HEAD
    // routes can be served without a session when no auth-flow cookie exists,
    // allowing a later shared full-page cache to reuse the response. Unknown,
    // plugin and state-changing routes fail safe by retaining the pre-existing
    // session behavior. See SessionPolicy for the deliberately narrow list.
    $sessionUriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $needsSession = !is_string($sessionUriPath) || \App\Support\SessionPolicy::requiresEarlySession(
        (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
        $_COOKIE
    );

    if ($needsSession) {
        \App\Support\SessionRuntime::start();
    }
}

// Enforce HTTPS in production environments (only if server supports HTTPS)
$isCli = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
if (!$isCli && !$httpsDetected) {
    // Check settings from database (ConfigStore) or fallback to ENV
    $forceHttpsFromDb = \App\Support\ConfigStore::get('advanced.force_https', false);
    $forceHttpsFromEnv = getenv('FORCE_HTTPS') === 'true';
    $forceHttps = $forceHttpsFromDb || (getenv('APP_ENV') === 'production' && $forceHttpsFromEnv);

    if ($forceHttps) {
        // Build the redirect target ONLY from an operator-configured trusted
        // host (APP_CANONICAL_URL, else APP_TRUSTED_HOSTS) — never the raw Host
        // header, which an attacker controls on a catch-all vhost. The installer
        // always writes APP_CANONICAL_URL, so real installs hit the redirect path.
        $target = \App\Support\HtmlHelper::forceHttpsRedirectTarget();
        if ($target !== null) {
            header('Location: ' . $target, true, 301);
            exit;
        }
        // No trusted host configured: refuse to build a redirect from the
        // attacker-controllable Host header. Fail safe — skip the HTTPS upgrade
        // (serve over HTTP this request) and tell the operator how to enforce it.
        error_log('[Pinakes] force_https is enabled but no trusted host is configured '
            . '(set APP_CANONICAL_URL or APP_TRUSTED_HOSTS); skipping the HTTPS redirect '
            . 'to avoid an open redirect via the Host header.');
    }
}

// HSTS is opt-in (Settings > Advanced > "Abilita HSTS", off by default) and
// only ever sent on HTTPS. The scheme check uses $httpsForSharedHeaders, which
// honours X-Forwarded-* only from a TRUSTED_PROXIES peer: a spoofed header on a
// plain-HTTP install must not get HSTS stored in a shared (edge) cache.
if (!$isCli) {
    $hstsValue = \App\Support\Hsts::headerValue(
        \App\Support\ConfigStore::get('advanced.enable_hsts', false),
        $httpsForSharedHeaders
    );
    if ($hstsValue !== null) {
        header('Strict-Transport-Security: ' . $hstsValue);
    }
}

// Enforce canonical host if configured
if (!$isCli) {
    $canonicalUrl = getenv('APP_CANONICAL_URL') ?: ($_ENV['APP_CANONICAL_URL'] ?? '');
    if ($canonicalUrl !== '' && isset($_SERVER['HTTP_HOST'])) {
        $canonicalParts = parse_url($canonicalUrl);
        if ($canonicalParts !== false && isset($canonicalParts['host'])) {
            $canonicalScheme = strtolower($canonicalParts['scheme'] ?? ($httpsDetected ? 'https' : 'http'));
            $canonicalHostOriginal = $canonicalParts['host'];
            $canonicalHost = strtolower($canonicalHostOriginal);
            $canonicalPort = isset($canonicalParts['port']) ? (int)$canonicalParts['port'] : null;

            $requestHostRaw = strtolower((string)$_SERVER['HTTP_HOST']);
            $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
            $requestScheme = $httpsDetected ? 'https' : (isset($_SERVER['REQUEST_SCHEME']) ? strtolower((string)$_SERVER['REQUEST_SCHEME']) : 'http');

            $requestHost = $requestHostRaw;
            $requestPort = null;
            if (str_contains($requestHostRaw, ':')) {
                [$requestHost, $portPart] = explode(':', $requestHostRaw, 2);
                $requestHost = strtolower($requestHost);
                $requestPort = is_numeric($portPart) ? (int)$portPart : null;
            } elseif (isset($_SERVER['SERVER_PORT']) && is_numeric((string)$_SERVER['SERVER_PORT'])) {
                $requestPort = (int)$_SERVER['SERVER_PORT'];
            }

            // Skip canonical redirect for API endpoints (needed for interoperability)
            $isApiRequest = strpos($requestUri, '/api/') === 0;

            $needsRedirect = false;
            if (!$isApiRequest && $requestHost !== $canonicalHost) {
                $needsRedirect = true;
            }

            if (!$isApiRequest && !$needsRedirect && $canonicalPort !== null && $requestPort !== $canonicalPort) {
                $needsRedirect = true;
            }

            // Only redirect for scheme mismatch if canonical is HTTPS and request is HTTP
            // Do NOT redirect if canonical is HTTP but request is HTTPS (server is forcing HTTPS)
            // This prevents redirect loops when server auto-upgrades to HTTPS
            if (
                !$isApiRequest
                && !$needsRedirect
                && $canonicalScheme !== ''
                && $requestScheme !== ''
                && $canonicalScheme !== $requestScheme
                && $canonicalScheme === 'https' // Only redirect TO https, never FROM https
            ) {
                $needsRedirect = true;
            }

            if ($needsRedirect) {
                $defaultPorts = ['http' => 80, 'https' => 443];
                $targetHost = $canonicalHostOriginal;

                // Use canonical scheme for redirect (already validated above)
                // Note: Scheme mismatch redirect only triggers when canonicalScheme === 'https'
                $targetScheme = $canonicalScheme;

                if ($canonicalPort !== null) {
                    $defaultPort = $defaultPorts[$targetScheme] ?? null;
                    if ($defaultPort === null || $canonicalPort !== $defaultPort) {
                        $targetHost .= ':' . $canonicalPort;
                    }
                } elseif ($requestPort !== null) {
                    // Preserve non-standard port from request when canonical URL doesn't specify a port
                    // This is useful for development environments (e.g., localhost:8080)
                    // In production, canonical URL should be complete (including port if non-standard)
                    $defaultPort = $defaultPorts[$targetScheme] ?? null;
                    if ($defaultPort !== null && $requestPort !== $defaultPort) {
                        $targetHost .= ':' . $requestPort;
                    }
                }

                $targetUrl = $targetScheme . '://' . $targetHost . $requestUri;
                header('Location: ' . $targetUrl, true, 301);
                exit;
            }
        }
    }
}

// Container
$containerBuilder = new ContainerBuilder();
// Settings & services
require __DIR__ . '/../config/settings.php';
require __DIR__ . '/../config/container.php';
$containerBuilder->addDefinitions($containerDefinitions ?? []);
$container = $containerBuilder->build();
AppFactory::setContainer($container);

// Load available languages from database and restore session locale
if (!$isCli) {
    try {
        $db = $container->get('db');
        \App\Support\I18n::loadFromDatabase($db);
    } catch (\Throwable $e) {
        // Fallback to hardcoded locales if database query fails
        // This prevents errors during installation or if languages table doesn't exist yet
        error_log("Failed to load languages from database: " . $e->getMessage());
    }

    $localeRestoredFromSession = false;
    if (!empty($_SESSION['locale'])) {
        $sessionLocale = (string)$_SESSION['locale'];
        $localeRestoredFromSession = \App\Support\I18n::setLocale($sessionLocale);
        if (!$localeRestoredFromSession) {
            unset($_SESSION['locale']);
        }
    }

    if (!$localeRestoredFromSession) {
        // The cookie also covers a newly opened session (for example one
        // created because remember_token/csrf_login is present) that does not
        // yet contain a locale. A valid session locale always wins. setLocale
        // validates the normalized cookie against the available locales.
        $cookieLocale = $_COOKIE['pinakes_locale'] ?? '';
        if (is_string($cookieLocale) && $cookieLocale !== '') {
            \App\Support\I18n::setLocale(\App\Support\I18n::normalizeLocaleCode($cookieLocale));
        }
    }
}

// Once per version: add any table or column of schema.sql the database
// lacks. The update that installs a release runs the previous release's
// updater, so this is where a newer repair first runs. Not while an update
// holds maintenance mode: its migrations may still be running.
// Not during a fresh install either: runOncePerVersion() skips while the
// installer holds its install-in-progress claim, since an anonymous request
// would race the installer's own CREATE TABLE steps. An install with .env
// but no .installed (treated as installed above) is still repaired.
if (!$isCli && !file_exists($maintenanceFile)) {
    try {
        \App\Support\SchemaRepair::runOncePerVersion($container->get('db'));
    } catch (\Throwable $e) {
        error_log('Schema repair failed: ' . $e->getMessage());
    }
}

// Initialize Hook System
\App\Support\Hooks::init($container->get('hookManager'));

// Make HookManager globally accessible for helper functions (do_action, apply_filters)
$GLOBALS['hookManager'] = $container->get('hookManager');

// Load active plugins
$container->get('pluginManager')->loadActivePlugins();

// Register maintenance hook for admin login (fallback for cron)
\App\Support\Hooks::add('login.success', [\App\Support\MaintenanceService::class, 'onAdminLogin'], 100);

// App
$app = AppFactory::create();

// Set base path for subfolder installations (e.g. /pinakes)
$basePath = \App\Support\HtmlHelper::getBasePath();
if ($basePath !== '') {
    $app->setBasePath($basePath);
}

// Registered before RoutingMiddleware so Slim executes it after routing and
// the middleware can distinguish the audited canonical book pattern from an
// unknown/plugin route with a similar-looking path.
$app->add(new \App\Middleware\BackendPermissionsMiddleware());
$app->add(new \App\Middleware\RoutedSessionMiddleware());
$app->addRoutingMiddleware();

// Error middleware (dev-friendly by default; tune in settings)
$displayErrorDetails = $container->get('settings')['displayErrorDetails'] ?? false;
$errorMiddleware = $app->addErrorMiddleware($displayErrorDetails, true, true);

// A path that matches no route is not an error worth a stack trace: it is
// what any visitor gets from a mistyped or stale link, and the site's own 404
// (inside the public layout) is the right answer in every mode. Slim's
// detailed page in development mode exposes server paths and the full stack,
// and on an install left in debug it reached the public with no header or
// footer. Real exceptions below still get Slim's detailed page in debug.
if ($displayErrorDetails) {
    $errorMiddleware->setErrorHandler(
        \Slim\Exception\HttpNotFoundException::class,
        function (\Psr\Http\Message\ServerRequestInterface $request) use ($app): \Psr\Http\Message\ResponseInterface {
            $slashless = \App\Support\TrailingSlash::redirectTarget($request);
            if ($slashless !== null) {
                return $app->getResponseFactory()->createResponse(301)->withHeader('Location', $slashless);
            }
            $response = $app->getResponseFactory()->createResponse(404);
            try {
                ob_start();
                $requestedPath = $request->getUri()->getPath();
                require __DIR__ . '/../app/Views/errors/404.php';
                $response->getBody()->write((string) ob_get_clean());
            } catch (\Throwable $e) {
                if (ob_get_level() > 0) {
                    ob_end_clean();
                }
                error_log('[NotFoundHandler] Error rendering 404 page: ' . $e->getMessage());
                $response->getBody()->write('<h1>404 Not Found</h1><p>The requested page could not be found.</p>');
            }
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        }
    );
}

// Custom error handler for production mode only (handles both 404 and 500 errors)
// In development mode (displayErrorDetails=true), use Slim's default detailed error pages
if (!$displayErrorDetails) {
    $customErrorHandler = function (
        \Psr\Http\Message\ServerRequestInterface $request,
        \Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ) use ($app): \Psr\Http\Message\ResponseInterface {
        // Check if it's a 404 error
        $is404 = $exception instanceof \Slim\Exception\HttpNotFoundException
            || $exception instanceof \Slim\Exception\HttpMethodNotAllowedException
            || $exception->getCode() === 404;

        // Log real errors only. A path that matches no route is what any bot or
        // stale link asks for: a stack trace for each filled the error log of a
        // public site and buried the errors worth reading. Only the router's own
        // "no route" is routine: any other exception carrying code 404 (a client
        // wrapper, a plugin) is still a failure worth a trace.
        $routineNotFound = $exception instanceof \Slim\Exception\HttpNotFoundException;
        if ($logErrors && !$routineNotFound) {
            error_log(sprintf(
                "[ERROR] %s in %s:%d\nStack trace:\n%s",
                $exception->getMessage(),
                $exception->getFile(),
                $exception->getLine(),
                $exception->getTraceAsString()
            ));
        }

        // Create response
        $response = $app->getResponseFactory()->createResponse();

        $slashless = $routineNotFound ? \App\Support\TrailingSlash::redirectTarget($request) : null;
        if ($slashless !== null) {
            return $response->withStatus(301)->withHeader('Location', $slashless);
        }

        try {
            if ($is404) {
                // Render custom 404 page
                ob_start();
                $requestedPath = $request->getUri()->getPath();
                require __DIR__ . '/../app/Views/errors/404.php';
                $html = ob_get_clean();
                $response->getBody()->write($html);
                return $response->withStatus(404);
            } else {
                // Render custom 500 page for all other errors
                ob_start();
                require __DIR__ . '/../app/Views/errors/500.php';
                $html = ob_get_clean();
                $response->getBody()->write($html);
                return $response->withStatus(500);
            }
        } catch (\Throwable $e) {
            // Fallback to simple error page if rendering fails
            error_log('[CustomErrorHandler] Error rendering custom error page: ' . $e->getMessage());
            $statusCode = $is404 ? 404 : 500;
            $message = $is404
                ? '<h1>404 Not Found</h1><p>The requested page could not be found.</p>'
                : '<h1>500 Internal Server Error</h1><p>An unexpected error occurred.</p>';
            $response->getBody()->write($message);
            return $response->withStatus($statusCode);
        }
    };

    $errorMiddleware->setDefaultErrorHandler($customErrorHandler);
}

// Global security headers. Slim executes middleware in reverse registration
// order, so this MUST be added after ErrorMiddleware: otherwise exceptions and
// 404/405 responses are rendered outside this layer and leave the application
// without CSP precisely on attacker-controlled paths.
$app->add(function ($request, $handler) use ($httpsForSharedHeaders) {
    // The nonce is generated BEFORE the request is handled so the templates
    // can stamp it on their own <script>/<style> elements through
    // csp_nonce_attr(). The response body is deliberately NOT rewritten:
    // stamping every <script> of the finished page would also bless any tag
    // smuggled in through stored content, which is exactly what the nonce
    // is meant to keep out.
    $cspNonce = \App\Support\ContentSecurityPolicy::beginRequest();
    $response = $handler->handle($request);

    $csp = \App\Support\ContentSecurityPolicy::header(
        $cspNonce,
        getenv('APP_ENV') === 'production' && $httpsForSharedHeaders
    );

    $response = $response->withHeader('X-Frame-Options', 'SAMEORIGIN')
        ->withHeader('Content-Security-Policy', $csp)
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withHeader('X-XSS-Protection', '1; mode=block')
        ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        // See ContentSecurityPolicy::permissionsPolicy(): camera for the
        // same origin only (barcode scanner, patron photo), nothing else.
        ->withHeader('Permissions-Policy', \App\Support\ContentSecurityPolicy::permissionsPolicy());

    // Strict-Transport-Security is NOT added here: it is opt-in and emitted
    // once, above, from the advanced.enable_hsts setting (App\Support\Hsts).

    return $response;
});

// CSRF: for now use simple session token (see App\Support\Csrf)

// Private mode (issue #158): when enabled, restrict the whole public site to
// authenticated users. Added BEFORE RememberMe so it runs AFTER it in the stack
// and sees a token-based auto-login. No-op when disabled (default).
$app->add(new \App\Middleware\PrivateModeMiddleware());

// Remember Me middleware (auto-login via persistent token)
// Must run before AuthMiddleware to populate $_SESSION['user']
$app->add(new \App\Middleware\RememberMeMiddleware($container->get('db')));

// Load plugins
// Note: Plugins can be loaded via PluginManager (database) or directly
// Plugins installed via PluginManager are loaded automatically from database

// BasePathMiddleware: rewrites Location headers for subfolder installs
$app->add(new \App\Middleware\BasePathMiddleware());

// Outermost response policy: applies LiteSpeed headers only to controller-
// marked anonymous HTML and emits tag purges after write transactions commit.
$app->add(new \App\Middleware\LiteSpeedCacheMiddleware());

// Routes
(require __DIR__ . '/../app/Routes/web.php')($app);

$app->run();
