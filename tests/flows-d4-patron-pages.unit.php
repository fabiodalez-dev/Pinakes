<?php
declare(strict_types=1);

/**
 * Patron area — the wishlist page goes through the response, the dashboard
 * greets the reader by name, and the page titles follow the reader's language.
 *
 *   A. UserWishlistController::page() ended with `require layout.php` outside
 *      any buffer: the page was echoed, the PSR-7 response stayed empty. The
 *      global middlewares of public/index.php put the Content-Security-Policy
 *      and the other security headers on that response object — but the body
 *      had already left, so (as soon as PHP's output buffer filled) the page
 *      went out without them.
 *        A1 in process: the response body holds the page and nothing is echoed.
 *        A2 over HTTP (the Apache vhost of this checkout, a real login): the
 *           page arrives with the CSP and the security headers, and every
 *           inline <script> carries the nonce the CSP allows — none is blocked.
 *   B. The dashboard read $_SESSION['user']['nome']; the session only ever
 *      holds 'name', so every reader was greeted as "Utente".
 *   C. The dashboard and the loans page set their <title> to a fixed Italian
 *      string.
 *
 * Run: php tests/flows-d4-patron-pages.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\I18n;
use App\Support\RouteTranslator;
use App\Support\SessionRoleRevalidator;

$db = D4::db();
$run = bin2hex(random_bytes(4));
$prefix = "zzd4p{$run}";
$password = 'Zz-d4-' . bin2hex(random_bytes(6)) . '!A1';
$email = "{$prefix}@example.invalid";
$firstName = 'Nome' . $run;
$userId = 0;
$jar = sys_get_temp_dir() . "/flows-d4-jar-{$run}.txt";
$installLocale = 'it_IT';

try {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $card = strtoupper(substr("D4P{$run}", 0, 20));
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES (?, ?, ?, ?, ?, 'attivo', 'standard', 1)");
    $stmt->bind_param('sssss', $card, $firstName, $prefix, $email, $hash);
    $stmt->execute();
    $stmt->close();
    $userId = (int) $db->insert_id;

    D4::app($db);
    $installLocale = I18n::getInstallationLocale();
    $signIn = static function () use ($userId, $firstName, $prefix, $email): void {
        // The shape AuthController::login() stores: 'name', never 'nome'.
        $_SESSION = ['user' => [
            'id' => $userId, 'email' => $email, 'tipo_utente' => 'standard', 'stato' => 'attivo',
            'name' => $firstName . ' ' . $prefix,
        ]];
        SessionRoleRevalidator::reset();
    };
    $wishlist = RouteTranslator::route('wishlist');
    $dashboard = RouteTranslator::route('user_dashboard');
    $loans = RouteTranslator::route('reservations');

    // -----------------------------------------------------------------------
    D4::section('A1. The wishlist page is written to the response');
    // -----------------------------------------------------------------------
    $signIn();
    ob_start();
    $page = D4::get($db, $wishlist);
    $echoed = (string) ob_get_clean();
    D4::check($page['status'] === 200, "GET {$wishlist} answers 200", 'status ' . $page['status'] . ' ' . $page['error']);
    D4::check($echoed === '', 'nothing is echoed past the response', strlen($echoed) . ' bytes echoed');
    D4::check(str_contains($page['body'], '<html') && str_contains($page['body'], '</html>'), 'the response body holds the whole page', strlen($page['body']) . ' bytes in the body');

    // -----------------------------------------------------------------------
    D4::section('B. The dashboard greets the reader by name');
    // -----------------------------------------------------------------------
    $signIn();
    $page = D4::get($db, $dashboard);
    D4::check($page['status'] === 200, "GET {$dashboard} answers 200", 'status ' . $page['status'] . ' ' . $page['error']);
    preg_match('#<h1 class="hero-title">(.*?)</h1>#s', $page['body'], $m);
    $greeting = $m[1] ?? '';
    D4::check(str_contains($greeting, $firstName), 'the greeting carries the reader\'s name', $greeting);
    D4::check(!str_contains($greeting, __('Utente') . '!'), 'the greeting is not the anonymous fallback', $greeting);

    // -----------------------------------------------------------------------
    D4::section('C. Page titles follow the reader\'s language');
    // -----------------------------------------------------------------------
    $title = static function (string $body): string {
        return preg_match('#<title>(.*?)</title>#s', $body, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    };
    I18n::setLocale('en_US');
    $signIn();
    $t = $title(D4::get($db, $loans)['body']);
    D4::check(str_contains($t, 'My Reservations') && !str_contains($t, 'Le Mie Prenotazioni'), '[en_US] the loans page title is translated', $t);
    $signIn();
    $t = $title(D4::get($db, $dashboard)['body']);
    D4::check(str_contains($t, 'Library') && !str_contains($t, 'Biblioteca'), '[en_US] the dashboard title is translated', $t);
    // The loans page is rendered once per process: its view declares a
    // helper function unguarded, as one request per process allows.
    I18n::setLocale('it_IT');
    $signIn();
    $t = $title(D4::get($db, $dashboard)['body']);
    D4::check(str_contains($t, 'Dashboard') && str_contains($t, 'Biblioteca'), '[it_IT] the dashboard title is unchanged', $t);
    I18n::setLocale($installLocale);
    $_SESSION = [];

    // -----------------------------------------------------------------------
    D4::section('A2. Over HTTP the wishlist arrives with the security headers');
    // -----------------------------------------------------------------------
    $login = RouteTranslator::route('login');
    $form = D4::http($login, [], null, $jar);
    preg_match('#name="csrf_token" value="([^"]+)"#', $form['body'], $m);
    D4::check($form['status'] === 200 && isset($m[1]), 'the login form is served', 'status ' . $form['status']);
    $auth = D4::http($login, [], ['csrf_token' => $m[1] ?? '', 'email' => $email, 'password' => $password], $jar);
    D4::check(in_array($auth['status'], [302, 303], true) && !str_contains($auth['headers']['location'] ?? '', 'error'), 'the test reader signs in', 'status ' . $auth['status'] . ' → ' . ($auth['headers']['location'] ?? ''));

    $control = D4::http($dashboard, [], null, $jar);
    $page = D4::http($wishlist, [], null, $jar);
    D4::check($page['status'] === 200 && str_contains($page['body'], '</html>'), "GET {$wishlist} answers 200 with the page", 'status ' . $page['status']);
    $csp = $page['headers']['content-security-policy'] ?? '';
    D4::check($csp !== '', 'the wishlist response carries a Content-Security-Policy', 'no CSP header');
    foreach (['x-frame-options', 'x-content-type-options', 'referrer-policy'] as $header) {
        if (isset($control['headers'][$header])) {
            D4::check(isset($page['headers'][$header]), "the wishlist response carries {$header}, as the dashboard does");
        }
    }
    preg_match("#'nonce-([^']+)'#", $csp, $n);
    $nonce = $n[1] ?? '';
    D4::check($nonce !== '', 'the policy names a nonce');
    preg_match_all('#<script\b([^>]*)>#i', $page['body'], $scripts);
    $blocked = [];
    foreach ($scripts[1] as $attributes) {
        // Data blocks (JSON-LD, templates) are not executed and need no nonce.
        if (preg_match('#type="(application/ld\+json|application/json|text/template)"#i', $attributes)) {
            continue;
        }
        if ($nonce === '' || !str_contains($attributes, 'nonce="' . $nonce . '"')) {
            $blocked[] = trim($attributes);
        }
    }
    D4::check(count($scripts[1]) > 0 && $blocked === [], 'every <script> of the page carries the nonce: none is blocked', count($blocked) . ' without nonce: ' . substr(implode(' | ', $blocked), 0, 200));
    D4::check(preg_match('#\son(click|change|submit|load|error)\s*=#i', $page['body']) === 0, 'the page has no inline event handler for the policy to block');
} finally {
    $_SESSION = [];
    I18n::setLocale($installLocale);
    @unlink($jar);
    if ($userId > 0) {
        foreach (['user_sessions', 'remember_tokens', 'wishlist'] as $table) {
            try {
                $db->query("DELETE FROM {$table} WHERE utente_id = {$userId}");
            } catch (\Throwable) {
                // The table does not exist on this schema: nothing to clean.
            }
        }
        $db->query("DELETE FROM utenti WHERE id = {$userId}");
    }
    $db->close();
}

D4::finish();
