<?php
declare(strict_types=1);

/**
 * Contacts page — the map waits for consent, and the form cannot be abused or
 * left dead.
 *
 *   A. Map before consent. The page printed the stored <iframe src="…"> and
 *      hid it with CSS until the visitor accepted analytics cookies. Hidden is
 *      not "not requested": the address of Google/OpenStreetMap sits in the
 *      markup and whether the browser fetches it is the browser's call (lazy
 *      loading is off without JavaScript). The served HTML must carry no
 *      iframe pointing at a map provider; the validated URL travels in a data
 *      attribute and the frame is created by script after consent.
 *   B. MapEmbed::buildDeferredPlaceholder() only emits a slot for a URL the
 *      provider allow-list accepts.
 *   C. The submit route had no rate limit: only the CSRF middleware.
 *   D. An array-valued field (nome[]=x) reached trim() — a TypeError, HTTP 500.
 *   E. No length limits, against VARCHAR(100/255/50/500) columns.
 *   F. The stored address was the raw REMOTE_ADDR: behind a trusted proxy
 *      every message carried the proxy's address.
 *   H. The mobile API posts through the same controller: the new "too long"
 *      outcome must reach the app as a 422 it can show, not as a 500.
 *   I. A browser form over the limit is redirected: the target must be a page
 *      that exists (the contacts page, which words the error), not the
 *      POST-only submit path; an XHR caller keeps its JSON 429.
 *   G. With reCAPTCHA configured, the submit handler disabled the button and
 *      then called grecaptcha with no guard: if api.js is blocked, or the
 *      token request fails, the button stays disabled for good. The inline
 *      script the page really serves is run here in Node against DOM stubs.
 *
 * Everything drives the real application (web.php, middlewares included) in
 * process: the page is the one the contact route renders.
 *
 * Run: php tests/flows-d4-contact-page.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\MapEmbed;
use App\Support\RateLimiter;
use App\Support\RouteTranslator;

$db = D4::db();
$run = bin2hex(random_bytes(4));
$prefix = "zzd4c{$run}";
$mapRow = D4::settingRow($db, 'contacts', 'google_maps_embed');
$siteKeyRow = D4::settingRow($db, 'contacts', 'recaptcha_site_key');
$secretRow = D4::settingRow($db, 'contacts', 'recaptcha_secret_key');
$trustedBefore = $_ENV['TRUSTED_PROXIES'] ?? null;
$limiterKeys = [];
$contact = RouteTranslator::route('contact');
$submit = RouteTranslator::route('contact_submit');

$messages = static function () use ($db, $prefix): array {
    $like = $prefix . '%';
    $stmt = $db->prepare('SELECT nome, cognome, ip_address, user_agent, privacy_accepted FROM contact_messages WHERE cognome LIKE ? ORDER BY id');
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
};
$post = static function (array $body, string $ip, array $headers = [], string $remote = '') use ($db, $submit, &$limiterKeys): array {
    $_SESSION['csrf_token'] = 'flows-d4-contact';
    $_SESSION['csrf_token_time'] = time();
    $remote = $remote !== '' ? $remote : $ip;
    // The controller used to read the superglobal; keep both in step so the
    // "before" behaviour is the application's, not an artefact of the CLI.
    $_SERVER['REMOTE_ADDR'] = $remote;
    $_SERVER['HTTP_USER_AGENT'] = 'flows-d4-suite';
    $limiterKeys[RateLimiter::clientKey($ip) . ':contact_submit'] = true;
    $limiterKeys[RateLimiter::clientKey($ip) . ':' . $submit] = true;
    try {
        $response = D4::request(
            $db,
            'POST',
            $submit,
            [],
            $body + ['csrf_token' => 'flows-d4-contact'],
            $headers + ['User-Agent' => 'flows-d4-suite'],
            ['REMOTE_ADDR' => $remote]
        );
        return ['status' => $response->getStatusCode(), 'location' => $response->getHeaderLine('Location'), 'error' => ''];
    } catch (\Throwable $e) {
        return ['status' => 500, 'location' => '', 'error' => get_class($e) . ': ' . $e->getMessage()];
    }
};
$valid = static fn (string $tag): array => [
    'nome' => 'Mario',
    'cognome' => $prefix . ' ' . $tag,
    'email' => $prefix . '@example.invalid',
    'telefono' => '',
    'indirizzo' => '',
    'messaggio' => 'Messaggio di prova',
    'privacy' => '1',
];

try {
    // -----------------------------------------------------------------------
    D4::section('A. The served page holds no map iframe before consent');
    // -----------------------------------------------------------------------
    // Every shape an installation may hold today: the iframe MapEmbed builds
    // on save, a provider snippet pasted whole by an older version (its own
    // attributes, entity-encoded query), a bare URL, and a host the current
    // allow-list no longer accepts but an older release stored and showed.
    $embeds = [
        'rebuilt google' => [MapEmbed::buildIframe('https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d2969.6', 'google'), 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d2969.6'],
        'rebuilt osm' => [MapEmbed::buildIframe('https://www.openstreetmap.org/export/embed.html?bbox=12.4,41.8,12.5,41.9&layer=mapnik', 'openstreetmap'), 'https://www.openstreetmap.org/export/embed.html?bbox=12.4,41.8,12.5,41.9&layer=mapnik'],
        'pasted google snippet' => ['<iframe src="https://www.google.com/maps/embed?pb=!1m14!1m8!1m3!1d11880.1!2d12.49!3d41.89" width="600" height="450" style="border:0;" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>', 'https://www.google.com/maps/embed?pb=!1m14!1m8!1m3!1d11880.1!2d12.49!3d41.89'],
        'pasted osm snippet' => ['<iframe width="425" height="350" src="https://www.openstreetmap.org/export/embed.html?bbox=9.18%2C45.46%2C9.19%2C45.47&amp;layer=mapnik&amp;marker=45.4642%2C9.19" style="border: 1px solid black"></iframe><br/><small><a href="https://www.openstreetmap.org/?mlat=45.4642&amp;mlon=9.19#map=17/45.4642/9.19">Mappa più grande</a></small>', 'https://www.openstreetmap.org/export/embed.html?bbox=9.18%2C45.46%2C9.19%2C45.47&layer=mapnik&marker=45.4642%2C9.19'],
        'bare google url' => ['https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d5000.5', 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d5000.5'],
        'bare osm url' => ['https://www.openstreetmap.org/export/embed?bbox=11.2,43.7,11.3,43.8&layer=mapnik', 'https://www.openstreetmap.org/export/embed?bbox=11.2,43.7,11.3,43.8&layer=mapnik'],
        'legacy maps.google.com' => ['<iframe src="https://maps.google.com/maps?q=Biblioteca&amp;output=embed" width="100%" height="400" frameborder="0"></iframe>', 'https://maps.google.com/maps?q=Biblioteca&output=embed'],
    ];
    foreach ($embeds as $shape => [$stored, $url]) {
        D4::setSetting($db, 'contacts', 'google_maps_embed', $stored);
        $page = D4::get($db, $contact);
        D4::check($page['status'] === 200, "[{$shape}] the contacts page opens", 'status ' . $page['status'] . ' ' . $page['error']);
        $frames = preg_match_all('/<iframe\b/i', $page['body']);
        D4::check($frames === 0, "[{$shape}] no <iframe> in the HTML before consent", 'found ' . $frames);
        D4::check(
            str_contains($page['body'], 'data-map-src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"'),
            "[{$shape}] the stored map is kept: its URL waits in a data attribute"
        );
        D4::check(str_contains($page['body'], 'map-blocked-placeholder'), "[{$shape}] the consent placeholder is still there");
    }
    // The script that mounts the frame after consent is the page's own: run it.
    $page = D4::get($db, $contact);
    $mountScript = null;
    if (preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $page['body'], $m)) {
        foreach ($m[1] as $candidate) {
            if (str_contains($candidate, 'external-content-wrapper') && str_contains($candidate, 'getCategoryConsent')) {
                $mountScript = $candidate;
            }
        }
    }
    D4::check($mountScript !== null, 'the page serves the consent script');
    if ($mountScript !== null) {
        $tmp = sys_get_temp_dir() . '/flows-d4-map-' . $run;
        mkdir($tmp, 0700);
        file_put_contents($tmp . '/consent.js', $mountScript);
        file_put_contents($tmp . '/run.js', <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');
const SRC = process.argv[3];

function world(consent) {
  const frames = [];
  const slot = {
    children: [],
    getAttribute(n) { return n === 'data-map-src' ? SRC : (n === 'data-map-provider' ? 'google' : null); },
    querySelector(sel) { return sel.includes('iframe') ? (this.children[0] || null) : null; },
    querySelectorAll(sel) { return sel.includes('iframe') ? this.children.slice() : []; },
    appendChild(node) { this.children.push(node); node.parent = this; frames.push(node); },
  };
  const classes = new Set();
  const wrapper = {
    classList: { add(c) { classes.add(c); }, remove(c) { classes.delete(c); }, contains(c) { return classes.has(c); } },
    getAttribute(n) { return n === 'data-consent-required' ? 'analytics' : null; },
    querySelectorAll(sel) { return sel.includes('map-embed-slot') ? [slot] : (sel.includes('iframe') ? slot.children.slice() : []); },
  };
  const state = { consent };
  const listeners = {};
  const document = {
    readyState: 'complete',
    addEventListener() {},
    querySelectorAll(sel) { return sel.includes('external-content-wrapper') ? [wrapper] : []; },
    createElement(tag) {
      const node = { tagName: tag.toUpperCase(), attrs: {}, style: {}, setAttribute(k, v) { this.attrs[k] = v; }, remove() { const i = slot.children.indexOf(this); if (i >= 0) slot.children.splice(i, 1); } };
      return node;
    },
  };
  const window = {
    PinakesActions: { register() {} },
    CookieControl: { open() {}, getCategoryConsent() { return state.consent; } },
    addEventListener(type, fn) { listeners[type] = fn; },
  };
  const timers = [];
  const sandbox = { window, document, console, setTimeout(fn) { timers.push(fn); return timers.length; }, setInterval() { return 0; }, clearInterval() {} };
  vm.createContext(sandbox);
  vm.runInContext(code, sandbox);
  const flush = () => { while (timers.length) timers.shift()(); };
  flush();
  return { slot, classes, state, listeners, flush };
}

const out = {};
let w = world(false);
out.refusedFrames = w.slot.children.length;
w.state.consent = true;
w.listeners.silktideConsentChanged && w.listeners.silktideConsentChanged({});
w.flush();
const frame = w.slot.children[0] || {};
out.grantedFrames = w.slot.children.length;
out.grantedSrc = frame.src || (frame.attrs && frame.attrs.src) || null;
out.grantedClass = w.classes.has('consent-granted');
w.listeners.silktideConsentChanged({});
w.flush();
out.afterSecondCheck = w.slot.children.length;
w.state.consent = false;
w.listeners.silktideConsentChanged({});
w.flush();
out.revokedFrames = w.slot.children.length;
w = world(true);
out.returningVisitorFrames = w.slot.children.length;
process.stdout.write(JSON.stringify(out));
JS);
        $src = 'https://www.google.com/maps/embed?pb=!1m18&x=1';
        $raw = (string) shell_exec('node ' . escapeshellarg($tmp . '/run.js') . ' ' . escapeshellarg($tmp . '/consent.js') . ' ' . escapeshellarg($src) . ' 2>&1');
        @unlink($tmp . '/consent.js');
        @unlink($tmp . '/run.js');
        @rmdir($tmp);
        $out = json_decode($raw, true);
        D4::check(is_array($out), 'the consent script runs under Node', substr($raw, 0, 400));
        if (is_array($out)) {
            D4::check($out['refusedFrames'] === 0, 'without consent no frame is created', json_encode($out));
            D4::check($out['grantedFrames'] === 1 && $out['grantedSrc'] === $src && $out['grantedClass'] === true, 'on consent one frame is created with the stored URL', json_encode($out));
            D4::check($out['afterSecondCheck'] === 1, 'a second check does not add a second frame', json_encode($out));
            D4::check($out['revokedFrames'] === 0, 'withdrawing consent removes the frame', json_encode($out));
            D4::check($out['returningVisitorFrames'] === 1, 'a visitor who already consented gets the map on arrival', json_encode($out));
        }
    }

    // -----------------------------------------------------------------------
    D4::section('B. The deferred slot is only built for an allow-listed map URL');
    // -----------------------------------------------------------------------
    if (!method_exists(MapEmbed::class, 'buildDeferredPlaceholder')) {
        D4::check(false, 'MapEmbed::buildDeferredPlaceholder() exists');
    } else {
        $slot = MapEmbed::buildDeferredPlaceholder(MapEmbed::buildIframe('https://www.openstreetmap.org/export/embed.html?bbox=12.4,41.8,12.5,41.9&layer=mapnik', 'openstreetmap'));
        D4::check(!str_contains($slot, '<iframe') && str_contains($slot, 'data-map-src="https://www.openstreetmap.org/export/embed.html?bbox=12.4,41.8,12.5,41.9&amp;layer=mapnik"') && str_contains($slot, 'data-map-provider="openstreetmap"'), 'a stored iframe becomes a slot with the URL escaped once and its provider');
        D4::check(MapEmbed::buildDeferredPlaceholder('<iframe src="javascript:alert(1)"></iframe>') === '', 'a javascript: URL yields nothing');
        D4::check(MapEmbed::buildDeferredPlaceholder('<iframe src="http://www.google.com/maps/embed?pb=1"></iframe>') === '', 'a plain-http URL yields nothing');
        D4::check(MapEmbed::buildDeferredPlaceholder('<iframe src="https://user:pw@www.google.com/maps/embed"></iframe>') === '', 'a URL with credentials yields nothing');
        D4::check(MapEmbed::buildDeferredPlaceholder('') === '', 'an empty setting yields nothing');
        D4::check(MapEmbed::buildDeferredPlaceholder('<p>not a map</p>') === '', 'text that is not a URL yields nothing');
        $quoted = MapEmbed::buildDeferredPlaceholder('https://www.google.com/maps/embed?pb="><script>x</script>');
        D4::check(!str_contains($quoted, '<script'), 'markup in the query string cannot leave the attribute');
    }

    // The form checks need reCAPTCHA off: its verdict is Google's, not ours.
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', '');

    // -----------------------------------------------------------------------
    D4::section('D. An array-valued field is a validation error, not a crash');
    // -----------------------------------------------------------------------
    foreach (['nome', 'cognome', 'email', 'telefono', 'indirizzo', 'messaggio'] as $n => $field) {
        $body = $valid('array');
        $body[$field] = ['x'];
        $r = $post($body, '198.51.100.' . (10 + $n));
        D4::check($r['status'] === 302, "{$field}[]=x is answered with a redirect", $r['error'] !== '' ? $r['error'] : 'status ' . $r['status']);
    }
    $stored = array_filter($messages(), static fn (array $m): bool => $m['nome'] === 'Array' || str_contains($m['cognome'], 'Array'));
    D4::check($stored === [], 'nothing was stored with the literal "Array"');

    // -----------------------------------------------------------------------
    D4::section('E. Fields longer than their column are refused');
    // -----------------------------------------------------------------------
    $limits = ['nome' => 100, 'cognome' => 100, 'email' => 255, 'telefono' => 50, 'indirizzo' => 500, 'messaggio' => 10000];
    $n = 0;
    foreach ($limits as $field => $max) {
        $body = $valid('long ' . $field);
        $body[$field] = $field === 'email'
            ? str_repeat('a', $max - 15) . '@example.invalid'   // one character too many, still an address
            : ($field === 'cognome' ? $prefix . str_repeat('x', $max) : str_repeat('x', $max + 1));
        $before = count($messages());
        $r = $post($body, '198.51.100.' . (40 + $n++));
        D4::check(
            $r['status'] === 302 && str_contains($r['location'], 'error=length') && count($messages()) === $before,
            "{$field} over {$max} characters: error=length, nothing stored",
            $r['error'] !== '' ? $r['error'] : $r['location']
        );
    }
    $body = $valid('exact');
    $body['nome'] = str_repeat('è', 100);
    $r = $post($body, '198.51.100.60');
    $rows = array_values(array_filter($messages(), static fn (array $m): bool => str_ends_with($m['cognome'], ' exact')));
    D4::check(str_contains($r['location'], 'success=1') && count($rows) === 1 && $rows[0]['nome'] === str_repeat('è', 100), 'exactly 100 multibyte characters are accepted and stored whole', $r['location'] . $r['error']);

    // -----------------------------------------------------------------------
    D4::section('F. The stored address is the client, not the trusted proxy');
    // -----------------------------------------------------------------------
    $_ENV['TRUSTED_PROXIES'] = '10.9.8.7';
    $r = $post($valid('proxied'), '203.0.113.77', ['X-Forwarded-For' => '203.0.113.77'], '10.9.8.7');
    $rows = array_values(array_filter($messages(), static fn (array $m): bool => str_ends_with($m['cognome'], ' proxied')));
    D4::check(count($rows) === 1 && $rows[0]['ip_address'] === '203.0.113.77', 'behind a trusted proxy the forwarded client address is stored', json_encode($rows) . $r['error']);
    unset($_ENV['TRUSTED_PROXIES']);
    $r = $post($valid('direct'), '203.0.113.78', ['X-Forwarded-For' => '192.0.2.200']);
    $rows = array_values(array_filter($messages(), static fn (array $m): bool => str_ends_with($m['cognome'], ' direct')));
    D4::check(count($rows) === 1 && $rows[0]['ip_address'] === '203.0.113.78', 'without a trusted proxy a forged X-Forwarded-For is ignored', json_encode($rows) . $r['error']);
    D4::check(count($rows) === 1 && (int) $rows[0]['privacy_accepted'] === 1 && $rows[0]['user_agent'] === 'flows-d4-suite', 'consent and user agent are stored as before');

    // -----------------------------------------------------------------------
    D4::section('C. The submit route is rate limited per client');
    // -----------------------------------------------------------------------
    $statuses = [];
    for ($i = 0; $i < 12; $i++) {
        // Incomplete on purpose: a refused form still counts as an attempt.
        $statuses[] = $post(['nome' => 'x'], '203.0.113.90')['status'];
    }
    D4::check($statuses[0] === 302, 'the first attempt is processed', implode(',', $statuses));
    D4::check(in_array(429, $statuses, true), 'repeated attempts from one address end in 429', implode(',', $statuses));
    $other = $post(['nome' => 'x'], '203.0.113.91');
    D4::check($other['status'] === 302, 'another address is not affected', 'status ' . $other['status']);
    foreach (array_unique([RouteTranslator::getRouteForLocale('contact_submit', 'en_US'), '/contatti/submit', '/contact/invia']) as $n => $path) {
        if ($path === $submit) {
            continue;
        }
        $seen = [];
        for ($i = 0; $i < 12; $i++) {
            $_SESSION['csrf_token'] = 'flows-d4-contact';
            $_SESSION['csrf_token_time'] = time();
            $ip = '203.0.113.' . (100 + $n);
            $limiterKeys[RateLimiter::clientKey($ip) . ':contact_submit'] = true;
            $limiterKeys[RateLimiter::clientKey($ip) . ':' . $path] = true;
            try {
                $seen[] = D4::request($db, 'POST', $path, [], ['nome' => 'x', 'csrf_token' => 'flows-d4-contact'], [], ['REMOTE_ADDR' => $ip])->getStatusCode();
            } catch (\Slim\Exception\HttpNotFoundException) {
                $seen[] = 404;
                break;
            }
        }
        D4::check($seen === [404] || in_array(429, $seen, true), "the variant {$path} is limited too", implode(',', $seen));
    }

    // -----------------------------------------------------------------------
    D4::section('G. A reCAPTCHA that cannot answer leaves the form usable');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'contacts', 'recaptcha_site_key', 'flows-d4-site-key');
    $page = D4::get($db, $contact);
    $script = null;
    if (preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $page['body'], $m)) {
        foreach ($m[1] as $candidate) {
            if (str_contains($candidate, 'recaptcha_token') && str_contains($candidate, 'contact-form')) {
                $script = $candidate;
            }
        }
    }
    D4::check($script !== null, 'the page serves the reCAPTCHA submit handler');
    D4::check(!preg_match('/\balert\s*\(/', (string) $script), 'the handler does not use a native alert()');
    if ($script !== null) {
        $tmp = sys_get_temp_dir() . '/flows-d4-contact-' . $run;
        mkdir($tmp, 0700);
        file_put_contents($tmp . '/handler.js', $script);
        file_put_contents($tmp . '/run.js', <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');
// A rejection nobody handles is exactly the dead button: keep running so the
// state it leaves behind is what gets reported.
process.on('unhandledRejection', () => {});

async function scenario(makeGrecaptcha) {
  const state = { submitted: false, shown: 0, token: null, threw: null };
  let listener = null;
  const button = { disabled: false, innerHTML: 'ORIGINAL' };
  const tokenInput = { set value(v) { state.token = v; }, get value() { return state.token; } };
  const form = {
    addEventListener(type, fn) { if (type === 'submit') listener = fn; },
    querySelector(sel) { return sel === '.btn-submit' ? button : null; },
    submit() { state.submitted = true; },
    parentNode: { insertBefore() { state.shown++; } },
    insertAdjacentElement() { state.shown++; },
    prepend() { state.shown++; },
    before() { state.shown++; },
  };
  const errorNode = { hidden: true, remove() {}, scrollIntoView() {}, focus() {}, setAttribute() {}, removeAttribute() {}, classList: { add() {}, remove() { state.shown++; } } };
  const template = { content: { cloneNode() { return errorNode; }, firstElementChild: errorNode } };
  const document = {
    getElementById(id) {
      if (id === 'contact-form') return form;
      if (id === 'recaptcha_token') return tokenInput;
      if (id === 'contact-recaptcha-error') return template;
      return null;
    },
    querySelector() { return null; },
    importNode(n) { return n; },
  };
  const sandbox = { document, console, Promise, setTimeout, clearTimeout, window: {} };
  sandbox.window.document = document;
  const g = makeGrecaptcha();
  if (g !== undefined) { sandbox.grecaptcha = g; sandbox.window.grecaptcha = g; }
  vm.createContext(sandbox);
  vm.runInContext(code, sandbox);
  try {
    listener.call(form, { preventDefault() {} });
  } catch (e) {
    state.threw = String(e && e.message || e);
  }
  await new Promise((r) => setTimeout(r, 30));
  return { ...state, disabled: button.disabled, label: button.innerHTML };
}

(async () => {
  const out = {};
  out.blocked = await scenario(() => undefined);
  out.rejected = await scenario(() => ({ ready(cb) { cb(); }, execute() { return Promise.reject(new Error('nope')); } }));
  out.throwing = await scenario(() => ({ ready(cb) { cb(); }, execute() { throw new Error('bad key'); } }));
  out.ok = await scenario(() => ({ ready(cb) { cb(); }, execute() { return Promise.resolve('TOKEN-1'); } }));
  process.stdout.write(JSON.stringify(out));
})();
JS);
        $raw = (string) shell_exec('node ' . escapeshellarg($tmp . '/run.js') . ' ' . escapeshellarg($tmp . '/handler.js') . ' 2>&1');
        @unlink($tmp . '/handler.js');
        @unlink($tmp . '/run.js');
        @rmdir($tmp);
        $out = json_decode($raw, true);
        D4::check(is_array($out), 'the handler runs under Node', substr($raw, 0, 300));
        if (is_array($out)) {
            foreach (['blocked' => 'api.js blocked (grecaptcha undefined)', 'rejected' => 'token request rejected', 'throwing' => 'execute() throws'] as $key => $label) {
                $s = $out[$key];
                D4::check(
                    $s['disabled'] === false && $s['label'] === 'ORIGINAL' && $s['submitted'] === false && $s['shown'] >= 1,
                    "{$label}: button restored, form not sent, message shown in the page",
                    json_encode($s)
                );
            }
            D4::check($out['ok']['submitted'] === true && $out['ok']['token'] === 'TOKEN-1', 'a working reCAPTCHA still submits with its token', json_encode($out['ok']));
        }
    }

    // -----------------------------------------------------------------------
    D4::section('H. The mobile API reports a too-long field as a client error');
    // -----------------------------------------------------------------------
    // The app sends its messages through the same controller; an outcome it
    // does not know is answered 500 "message_failed".
    require_once D4::$root . '/storage/plugins/mobile-api/wrapper.php';
    $actions = new ReflectionClass(\App\Plugins\MobileApi\Controllers\ActionsController::class);
    $map = $actions->getMethod('mapMessageError');
    $mapped = $map->invoke($actions->newInstanceWithoutConstructor(), new \Slim\Psr7\Response(), 'length');
    $payload = json_decode((string) $mapped->getBody(), true);
    D4::check($mapped->getStatusCode() === 422, 'error=length is a 422, not a 500', 'status ' . $mapped->getStatusCode());
    D4::check(str_contains((string) json_encode($payload), 'field_too_long'), 'with its own error code', (string) json_encode($payload));

    // -----------------------------------------------------------------------
    D4::section('I. Over the limit, a browser form lands on the contacts page');
    // -----------------------------------------------------------------------
    // The middleware sends an HTML form back to the path it was posted to.
    // The submit routes are POST-only: that path is a 404/405 for the GET the
    // browser makes next. They must name the contacts page instead.
    $variants = array_values(array_unique(array_merge(
        array_map(static fn (string $l): string => RouteTranslator::getRouteForLocale('contact_submit', $l), ['it_IT', 'en_US', 'de_DE', 'fr_FR', 'da_DK']),
        ['/contatti/submit', '/contact/invia']
    )));
    $rateMessage = __('Troppi tentativi. Attendi qualche minuto prima di riprovare');
    foreach ($variants as $n => $path) {
        $ip = '203.0.113.' . (150 + $n);
        $limiterKeys[RateLimiter::clientKey($ip) . ':contact_submit'] = true;
        $limited = null;
        for ($i = 0; $i < 14 && $limited === null; $i++) {
            $_SESSION['csrf_token'] = 'flows-d4-contact';
            $_SESSION['csrf_token_time'] = time();
            try {
                $r = D4::request($db, 'POST', $path, [], ['nome' => 'x', 'csrf_token' => 'flows-d4-contact'],
                    ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'], ['REMOTE_ADDR' => $ip]);
            } catch (\Slim\Exception\HttpNotFoundException) {
                break;
            }
            if ($r->hasHeader('Retry-After')) {
                $limited = $r;
            }
        }
        if ($limited === null) {
            D4::check(false, "[{$path}] the route exists and gets limited");
            continue;
        }
        $location = $limited->getHeaderLine('Location');
        D4::check(in_array($limited->getStatusCode(), [302, 303], true) && $location !== '', "[{$path}] a form over the limit is redirected", 'status ' . $limited->getStatusCode());
        $target = (string) parse_url($location, PHP_URL_PATH);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $targetQuery);
        $_GET = $targetQuery;
        $landing = D4::get($db, $target, $targetQuery);
        $_GET = [];
        D4::check($landing['status'] === 200, "[{$path}] the Location ({$location}) answers 200 to a GET", 'status ' . $landing['status'] . ' ' . $landing['error']);
        D4::check(str_contains(html_entity_decode($landing['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $rateMessage), "[{$path}] and the page says there were too many attempts");

        $_SESSION['csrf_token'] = 'flows-d4-contact';
        $_SESSION['csrf_token_time'] = time();
        $xhr = D4::request($db, 'POST', $path, [], ['nome' => 'x', 'csrf_token' => 'flows-d4-contact'],
            ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'], ['REMOTE_ADDR' => $ip]);
        D4::check($xhr->getStatusCode() === 429 && is_array(json_decode((string) $xhr->getBody(), true)), "[{$path}] an XHR/JSON caller still gets a JSON 429", 'status ' . $xhr->getStatusCode());
    }
} finally {
    $_SESSION = [];
    $_GET = [];
    if ($trustedBefore === null) {
        unset($_ENV['TRUSTED_PROXIES']);
    } else {
        $_ENV['TRUSTED_PROXIES'] = $trustedBefore;
    }
    foreach (array_keys($limiterKeys) as $key) {
        RateLimiter::reset($key);
    }
    $like = $prefix . '%';
    $stmt = $db->prepare("DELETE n FROM admin_notifications n JOIN contact_messages m ON m.id = n.related_id AND n.type = 'new_message' WHERE m.cognome LIKE ?");
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $stmt->close();
    $stmt = $db->prepare('DELETE FROM contact_messages WHERE cognome LIKE ?');
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $stmt->close();
    D4::restoreSetting($db, 'contacts', 'google_maps_embed', $mapRow);
    D4::restoreSetting($db, 'contacts', 'recaptcha_site_key', $siteKeyRow);
    D4::restoreSetting($db, 'contacts', 'recaptcha_secret_key', $secretRow);
    $db->close();
}

D4::finish();
