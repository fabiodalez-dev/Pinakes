<?php
declare(strict_types=1);

/**
 * CMS, cookie banner, reviews, llms.txt, genre archive, shelf search, events:
 * the smaller findings of the flows review, one section each.
 *
 *   A. CmsController::updateHome() accepted any string filter_var() calls a URL
 *      as a button link — `javascript://x/%0aalert(1)` included — and stored it
 *      for the public home page.
 *   B. Cookie banner: with the banner switched off, the consent manager was
 *      loaded only for the contacts map. Analytics/marketing scripts wait for
 *      a consent nobody could ever give, so they silently never ran; and a
 *      marketing script with its category switched off had no category at all.
 *      Texts never customised were served in Italian whatever the language.
 *   C. Reviews: canUserReview() answered yes for a soft-deleted book;
 *      countPendingReviews() counted reviews the admin list (which joins the
 *      live books) never shows; approve/reject/delete reported success for an
 *      id that does not exist.
 *   D. llms.txt listed the events page while the events page is switched off.
 *   E. The genre archive matched libri.genere_id only: a book filed under a
 *      genre through sottogenere_id was missing from that genre's own page.
 *   F. /api/search/collocazione (shelf codes, used only by the staff book
 *      list) answered anyone.
 *   G. Events: validation errors were joined with a literal <br> the view then
 *      escaped; the public 404 was a bare Italian line; the book page
 *      formatted dates as it-IT in every language.
 *
 * Drives the real application (web.php) and the real classes in process.
 *
 * Run: php tests/flows-d4-cms-reviews-misc.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Controllers\CmsController;
use App\Repositories\RecensioniRepository;
use App\Support\I18n;
use App\Support\RouteTranslator;
use App\Support\SessionRoleRevalidator;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$db = D4::db();
$run = bin2hex(random_bytes(4));
$prefix = "zzd4m{$run}";
$ids = ['libri' => [], 'utenti' => [], 'generi' => [], 'events' => [], 'ruoli' => [], 'recensioni' => []];
$settings = [];
foreach ([['privacy', 'cookie_banner_enabled'], ['contacts', 'google_maps_embed'], ['advanced', 'custom_js_analytics'],
    ['advanced', 'custom_js_marketing'], ['cookie_banner', 'show_marketing'], ['cookie_banner', 'show_analytics'],
    ['seo', 'llms_txt_enabled'], ['cms', 'events_page_enabled'], ['cookie_banner', 'accept_all_text']] as [$category, $key]) {
    $settings[] = [$category, $key, D4::settingRow($db, $category, $key)];
}
$installLocale = 'it_IT';

$mkUser = static function (string $tag, string $tipo = 'standard', ?int $role = null) use ($db, $prefix, $run, &$ids): int {
    $email = "{$prefix}-{$tag}@example.invalid";
    $card = strtoupper(substr("D4M{$run}{$tag}", 0, 20));
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata, ruolo_id) VALUES (?, 'Misc', ?, ?, 'x', 'attivo', ?, 1, ?)");
    $stmt->bind_param('ssssi', $card, $prefix, $email, $tipo, $role);
    $stmt->execute();
    $stmt->close();
    $ids['utenti'][] = (int) $db->insert_id;
    return (int) $db->insert_id;
};
$mkBook = static function (string $tag, array $extra = []) use ($db, $prefix, &$ids): int {
    $title = "{$prefix} libro {$tag}";
    $stmt = $db->prepare("INSERT INTO libri (titolo, stato, copie_totali, copie_disponibili) VALUES (?, 'disponibile', 1, 1)");
    $stmt->bind_param('s', $title);
    $stmt->execute();
    $stmt->close();
    $id = (int) $db->insert_id;
    $ids['libri'][] = $id;
    foreach ($extra as $column => $value) {
        $db->query("UPDATE libri SET `{$column}` = " . ($value === null ? 'NULL' : (int) $value) . " WHERE id = {$id}");
    }
    return $id;
};
$as = static function (int $userId, string $tipo): void {
    $_SESSION = [
        'user' => ['id' => $userId, 'tipo_utente' => $tipo, 'stato' => 'attivo', 'name' => 'Misc'],
        'csrf_token' => 'flows-d4-misc',
        'csrf_token_time' => time(),
    ];
    SessionRoleRevalidator::reset();
};
$renderBanner = static function (): string {
    ob_start();
    include D4::$root . '/app/Views/partials/cookie-banner.php';
    return (string) ob_get_clean();
};

try {
    D4::app($db);
    $installLocale = I18n::getInstallationLocale();
    $admin = $mkUser('admin', 'admin');

    // -----------------------------------------------------------------------
    D4::section('A. Home button links: http(s) or a local path, nothing else');
    // -----------------------------------------------------------------------
    $saveCta = static function (string $link) use ($db): ?string {
        // Rolled back: the shared home content is never really changed.
        $db->begin_transaction();
        try {
            $_SESSION['error_message'] = $_SESSION['success_message'] = null;
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/cms/home')
                ->withParsedBody(['cta' => ['title' => 'Titolo', 'subtitle' => '', 'button_text' => 'Vai', 'button_link' => $link, 'is_active' => '1']]);
            (new CmsController())->updateHome($request, new Response(), $db, []);
            $row = $db->query("SELECT button_link FROM home_content WHERE section_key = 'cta'")->fetch_row();
            return $row[0] ?? null;
        } finally {
            $db->rollback();
        }
    };
    foreach (['javascript://x/%0aalert(1)', 'javascript://example.com/%0Aalert(document.cookie)', 'data://text/html,x', 'ftp://example.com/file', 'vbscript://x/y'] as $bad) {
        D4::check($saveCta($bad) !== $bad, "refused: {$bad}");
    }
    foreach (['https://example.com/pagina?a=1', 'http://example.com/', '/catalogo', '/catalogo?sort=newest'] as $good) {
        D4::check($saveCta($good) === $good, "kept: {$good}");
    }
    // A button that writes to the library or calls it is a normal home link;
    // the script schemes stay out however they are spelled.
    foreach (['mailto:biblioteca@comune.example', 'MAILTO:Biblioteca@Comune.example?subject=Prestito', 'tel:+39 06 1234567', 'tel:0612345678'] as $good) {
        D4::check($saveCta($good) === $good, "kept: {$good}");
    }
    foreach (['JavaScript:alert(1)', ' javascript:alert(1)', "java\tscript:alert(1)", "java\nscript:alert(1)", 'javascript&#58;alert(1)',
        'javascript&colon;alert(1)', '&#106;avascript:alert(1)', 'javascript%3Aalert(1)', 'data:text/html,<script>alert(1)</script>',
        'DATA:text/html;base64,PHNjcmlwdD4=', 'vbscript:msgbox(1)', 'tel:javascript:alert(1)', 'mailto:', 'tel:'] as $bad) {
        D4::check($saveCta($bad) !== $bad, 'refused: ' . json_encode($bad));
    }
    // What the visitor gets: the link as written, not a path of this site.
    $renderSection = static function (string $view, array $section): string {
        $homeContent = [];
        $heroCovers = [];
        ob_start();
        include D4::$root . '/app/Views/frontend/home-sections/' . $view . '.php';
        return (string) ob_get_clean();
    };
    $cta = $renderSection('cta', ['title' => 'Scrivici', 'button_text' => 'Scrivi', 'button_link' => 'mailto:biblioteca@comune.example']);
    D4::check(str_contains($cta, 'href="mailto:biblioteca@comune.example"'), 'CTA button: href="mailto:..." on the page', (string) (preg_match('/href="[^"]*mailto[^"]*"/', $cta, $m) ? $m[0] : 'no mailto href'));
    $hero = $renderSection('hero', ['title' => 'Biblioteca', 'button_text' => 'Chiama', 'button_link' => 'tel:+39 06 1234567']);
    D4::check(str_contains($hero, 'href="tel:+39 06 1234567"'), 'hero button: href="tel:..." on the page', (string) (preg_match('/href="[^"]*tel:[^"]*"/', $hero, $m) ? $m[0] : 'no tel href'));
    $hero = $renderSection('hero', ['title' => 'Biblioteca', 'button_text' => 'Catalogo', 'button_link' => '/catalogo']);
    D4::check(str_contains($hero, 'href="' . htmlspecialchars(url('/catalogo'), ENT_QUOTES, 'UTF-8') . '"'), 'a local path still goes through url()');
    $_SESSION = [];

    // -----------------------------------------------------------------------
    D4::section('B. Cookie banner off: the consent manager still serves what needs consent');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'privacy', 'cookie_banner_enabled', '0');
    D4::setSetting($db, 'contacts', 'google_maps_embed', '');
    D4::setSetting($db, 'advanced', 'custom_js_analytics', '');
    D4::setSetting($db, 'advanced', 'custom_js_marketing', '');
    D4::check(trim($renderBanner()) === '', 'nothing to consent to: no manager, as asked');

    D4::setSetting($db, 'advanced', 'custom_js_analytics', 'window.zzAnalytics = 1;');
    $out = $renderBanner();
    D4::check(str_contains($out, 'updateCookieBannerConfig'), 'an analytics script brings the manager in');
    D4::check(str_contains($out, "id: 'analytics'"), 'and its category can be accepted');

    D4::setSetting($db, 'advanced', 'custom_js_analytics', '');
    D4::setSetting($db, 'advanced', 'custom_js_marketing', 'window.zzMarketing = 1;');
    D4::setSetting($db, 'cookie_banner', 'show_marketing', '0');
    $out = $renderBanner();
    D4::check(str_contains($out, 'updateCookieBannerConfig'), 'a marketing script brings the manager in');
    D4::check(str_contains($out, "id: 'marketing'"), 'and its category exists even when the marketing switch is off');

    D4::setSetting($db, 'advanced', 'custom_js_marketing', '');
    D4::setSetting($db, 'cookie_banner', 'show_marketing', '1');
    D4::setSetting($db, 'privacy', 'cookie_banner_enabled', '1');
    I18n::setLocale($installLocale);
    $own = $renderBanner();
    D4::check(str_contains($own, 'updateCookieBannerConfig'), 'banner on: the manager is configured');
    $stored = (string) \App\Support\ConfigStore::get('cookie_banner.accept_all_text', '');
    if ($stored === 'Accetta tutti') {
        I18n::setLocale('en_US');
        $en = $renderBanner();
        D4::check(str_contains($en, json_encode('Accept All')) && !str_contains($en, json_encode('Accetta tutti')), '[en_US] a text never customised is served translated');
        I18n::setLocale($installLocale);
    } else {
        echo "  --   accept_all_text is customised on this database ({$stored}): default-translation check not applicable\n";
    }
    D4::setSetting($db, 'cookie_banner', 'accept_all_text', 'Va bene così ' . $run);
    I18n::setLocale('en_US');
    D4::check(str_contains($renderBanner(), 'Va bene cos'), '[en_US] a customised text is served as written');
    I18n::setLocale($installLocale);
    // accept_all_text is in $settings: put back as found (row absent stays absent).
    foreach ($settings as [$category, $key, $row]) {
        D4::restoreSetting($db, $category, $key, $row);
    }

    // -----------------------------------------------------------------------
    D4::section('C. Reviews follow the live catalogue and report what they did');
    // -----------------------------------------------------------------------
    $reader = $mkUser('reader');
    $other = $mkUser('other');
    $liveBook = $mkBook('vivo');
    $goneBook = $mkBook('archiviato');
    foreach ([$liveBook, $goneBook] as $book) {
        $db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, data_restituzione, stato, attivo) VALUES ({$book}, {$reader}, '2026-01-10', '2026-01-24', '2026-01-20', 'restituito', 0)");
    }
    $repo = new RecensioniRepository($db);
    $pendingBefore = $repo->countPendingReviews();
    $db->query("INSERT INTO recensioni (libro_id, utente_id, stelle, titolo, descrizione, stato) VALUES ({$liveBook}, {$other}, 4, 'Viva', 'x', 'pendente')");
    $liveReview = (int) $db->insert_id;
    $db->query("INSERT INTO recensioni (libro_id, utente_id, stelle, titolo, descrizione, stato) VALUES ({$goneBook}, {$other}, 4, 'Archiviata', 'x', 'pendente')");
    $goneReview = (int) $db->insert_id;
    $db->query("UPDATE libri SET deleted_at = NOW() WHERE id = {$goneBook}");

    D4::check($repo->canUserReview($reader, $liveBook) === true, 'a reader who borrowed a live book may review it');
    D4::check($repo->canUserReview($reader, $goneBook) === false, 'a soft-deleted book cannot be reviewed');
    $listed = count(array_filter($repo->getAllReviews('pendente'), static fn (array $r): bool => in_array((int) $r['id'], [$liveReview, $goneReview], true)));
    D4::check($listed === 1, 'the admin list shows the one pending review of a live book', (string) $listed);
    D4::check($repo->countPendingReviews() === $pendingBefore + 1, 'the pending counter agrees with the list', ($repo->countPendingReviews() - $pendingBefore) . ' counted');

    $ghost = (int) $db->query('SELECT COALESCE(MAX(id), 0) + 100000 FROM recensioni')->fetch_row()[0];
    D4::check($repo->approveReview($ghost, $admin) === false, 'approving a review that does not exist is not a success');
    D4::check($repo->rejectReview($ghost, $admin) === false, 'rejecting a review that does not exist is not a success');
    D4::check($repo->deleteReview($ghost) === false, 'deleting a review that does not exist is not a success');
    D4::check($repo->approveReview($liveReview, $admin) === true && $db->query("SELECT stato FROM recensioni WHERE id = {$liveReview}")->fetch_row()[0] === 'approvata', 'approving a real review works');
    D4::check($repo->approveReview($liveReview, $admin) === true, 'approving it again is still a success (same second, nothing changes)');
    D4::check($repo->rejectReview($liveReview, $admin) === true && $db->query("SELECT stato FROM recensioni WHERE id = {$liveReview}")->fetch_row()[0] === 'rifiutata', 'rejecting a real review works');
    D4::check($repo->deleteReview($liveReview) === true && $db->query("SELECT COUNT(*) FROM recensioni WHERE id = {$liveReview}")->fetch_row()[0] === '0', 'deleting a real review works');

    // -----------------------------------------------------------------------
    D4::section('D. llms.txt does not advertise a page that is switched off');
    // -----------------------------------------------------------------------
    $slug = "{$prefix}-evento";
    $db->query("INSERT INTO events (title, slug, content, event_date, is_active) VALUES ('{$prefix} evento', '{$slug}', '<p>x</p>', DATE_ADD(CURDATE(), INTERVAL 30 DAY), 1)");
    $ids['events'][] = (int) $db->insert_id;
    $eventsRoute = RouteTranslator::route('events');
    D4::setSetting($db, 'seo', 'llms_txt_enabled', '1');
    D4::setSetting($db, 'cms', 'events_page_enabled', '1');
    $llms = D4::get($db, '/llms.txt');
    D4::check($llms['status'] === 200 && str_contains($llms['body'], $eventsRoute . ')'), 'events page on: llms.txt lists it', 'status ' . $llms['status'] . ' ' . $llms['error']);
    D4::setSetting($db, 'cms', 'events_page_enabled', '0');
    $llms = D4::get($db, '/llms.txt');
    D4::check($llms['status'] === 200 && !str_contains($llms['body'], $eventsRoute . ')'), 'events page off: llms.txt does not list it');

    // -----------------------------------------------------------------------
    D4::section('G1. A missing or disabled event is the site 404');
    // -----------------------------------------------------------------------
    $gone = D4::get($db, $eventsRoute . '/' . $slug);
    D4::check($gone['status'] === 404 && str_contains($gone['body'], '<html') && trim($gone['body']) !== 'Pagina non trovata', 'events page off: an event URL is the site 404 page', 'status ' . $gone['status'] . ' ' . substr($gone['body'], 0, 60));
    D4::setSetting($db, 'cms', 'events_page_enabled', '1');
    $missing = D4::get($db, $eventsRoute . '/' . $prefix . '-non-esiste');
    D4::check($missing['status'] === 404 && str_contains($missing['body'], '<html') && trim($missing['body']) !== 'Evento non trovato', 'an unknown event is the site 404 page', 'status ' . $missing['status'] . ' ' . substr($missing['body'], 0, 60));
    $real = D4::get($db, $eventsRoute . '/' . $slug);
    D4::check($real['status'] === 200 && str_contains($real['body'], "{$prefix} evento"), 'a real event still opens', 'status ' . $real['status'] . ' ' . $real['error']);
    foreach ($settings as [$category, $key, $row]) {
        D4::restoreSetting($db, $category, $key, $row);
    }

    // -----------------------------------------------------------------------
    D4::section('E. A genre page lists the books filed under it as sub-genre');
    // -----------------------------------------------------------------------
    $db->query("INSERT INTO generi (nome) VALUES ('{$prefix} Radice')");
    $root = (int) $db->insert_id;
    $db->query("INSERT INTO generi (nome, parent_id) VALUES ('{$prefix} Genere', {$root})");
    $genre = (int) $db->insert_id;
    $db->query("INSERT INTO generi (nome, parent_id) VALUES ('{$prefix} Sotto', {$genre})");
    $sub = (int) $db->insert_id;
    $ids['generi'] = [$sub, $genre, $root];
    $direct = $mkBook('diretto', ['genere_id' => $sub]);
    $viaSub = $mkBook('sottogenere', ['genere_id' => $genre, 'sottogenere_id' => $sub]);
    $unrelated = $mkBook('estraneo', ['genere_id' => $root]);
    $hidden = $mkBook('cancellato', ['genere_id' => $genre, 'sottogenere_id' => $sub]);
    $db->query("UPDATE libri SET deleted_at = NOW() WHERE id = {$hidden}");
    $page = D4::get($db, RouteTranslator::route('genre') . '/' . rawurlencode("{$prefix} Sotto"));
    D4::check($page['status'] === 200, 'the sub-genre page opens', 'status ' . $page['status'] . ' ' . $page['error']);
    D4::check(str_contains($page['body'], "{$prefix} libro diretto"), 'it lists the book whose genere_id is the genre');
    D4::check(str_contains($page['body'], "{$prefix} libro sottogenere"), 'it lists the book filed there through sottogenere_id');
    D4::check(!str_contains($page['body'], "{$prefix} libro estraneo"), 'it does not list a book of the parent genre');
    D4::check(!str_contains($page['body'], "{$prefix} libro cancellato"), 'it does not list a soft-deleted book');
    $page = D4::get($db, RouteTranslator::route('genre') . '/' . rawurlencode("{$prefix} Genere"));
    D4::check(str_contains($page['body'], "{$prefix} libro diretto") && str_contains($page['body'], "{$prefix} libro sottogenere"), 'the parent genre page lists both, each once', 'status ' . $page['status']);
    D4::check(substr_count($page['body'], "{$prefix} libro sottogenere") === substr_count($page['body'], "{$prefix} libro diretto"), 'a book matching by both columns is not listed twice');

    // -----------------------------------------------------------------------
    D4::section('F. /api/search/collocazione is for cataloguers only');
    // -----------------------------------------------------------------------
    $_SESSION = [];
    SessionRoleRevalidator::reset();
    $anon = D4::get($db, '/api/search/collocazione', ['q' => 'a']);
    D4::check(in_array($anon['status'], [302, 401, 403], true), 'an anonymous caller is refused', 'status ' . $anon['status'] . ' ' . substr($anon['body'], 0, 80));
    $as($reader, 'standard');
    $patron = D4::get($db, '/api/search/collocazione', ['q' => 'a']);
    D4::check(in_array($patron['status'], [302, 401, 403], true), 'a reader is refused', 'status ' . $patron['status']);
    $as($admin, 'admin');
    $staff = D4::get($db, '/api/search/collocazione', ['q' => 'a']);
    D4::check($staff['status'] === 200 && is_array(json_decode($staff['body'], true)), 'an operator still gets the suggestions', 'status ' . $staff['status'] . ' ' . $staff['error']);
    $stmt = $db->prepare('INSERT INTO ruoli (nome, permessi) VALUES (?, ?)');
    $roleName = "{$prefix} catalogatore";
    $perms = json_encode(['backend.access', 'catalog.manage']);
    $stmt->bind_param('ss', $roleName, $perms);
    $stmt->execute();
    $stmt->close();
    $ids['ruoli'][] = (int) $db->insert_id;
    $cataloguer = $mkUser('cat', 'standard', (int) $db->insert_id);
    $as($cataloguer, 'standard');
    $custom = D4::get($db, '/api/search/collocazione', ['q' => 'a']);
    D4::check($custom['status'] === 200, 'a custom role that may catalogue keeps the book-list filter working', 'status ' . $custom['status'] . ' ' . $custom['error']);

    // -----------------------------------------------------------------------
    D4::section('G2. Event validation errors are readable');
    // -----------------------------------------------------------------------
    $as($admin, 'admin');
    $r = D4::request($db, 'POST', '/admin/cms/events', [], ['csrf_token' => 'flows-d4-misc', 'title' => '', 'event_date' => 'non-una-data', 'event_time' => '99']);
    D4::check($r->getStatusCode() === 302, 'an invalid event is sent back to the form', 'status ' . $r->getStatusCode());
    $message = (string) ($_SESSION['error_message'] ?? '');
    $form = D4::get($db, '/admin/cms/events/create');
    D4::check($form['status'] === 200, 'the form opens again', 'status ' . $form['status'] . ' ' . $form['error']);
    D4::check($message !== '' && !str_contains($form['body'], '&lt;br&gt;') && !str_contains($form['body'], '&lt;br'), 'the page shows no escaped <br> between the errors', $message);
    $parts = array_values(array_filter(array_map('trim', preg_split('/<br>| · /', $message) ?: [])));
    $shown = html_entity_decode($form['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    D4::check(count($parts) >= 2 && str_contains($shown, $parts[0]) && str_contains($shown, $parts[1]), 'both errors are on the page', json_encode($parts));

    // -----------------------------------------------------------------------
    D4::section('G3. The book page formats dates in the page language');
    // -----------------------------------------------------------------------
    $_SESSION = [];
    SessionRoleRevalidator::reset();
    $bookPath = book_path(['id' => $liveBook, 'titolo' => "{$prefix} libro vivo", 'autore_principale' => null]);
    I18n::setLocale('en_US');
    $page = D4::get($db, $bookPath);
    D4::check($page['status'] === 200, '[en_US] the book page opens', 'status ' . $page['status'] . ' ' . $page['error']);
    D4::check(!str_contains($page['body'], "DateTimeFormat('it-IT'"), '[en_US] no date formatter pinned to it-IT');
    D4::check(preg_match('/DateTimeFormat\((["\'])en-US\1/', $page['body']) === 1, '[en_US] the request-calendar dates use en-US');
    I18n::setLocale('it_IT');
    $page = D4::get($db, $bookPath);
    D4::check(preg_match('/DateTimeFormat\((["\'])it-IT\1/', $page['body']) === 1, '[it_IT] Italian pages keep it-IT');
} finally {
    $_SESSION = [];
    I18n::setLocale($installLocale);
    foreach ($settings as [$category, $key, $row]) {
        D4::restoreSetting($db, $category, $key, $row);
    }
    foreach ($ids['libri'] as $id) {
        $db->query("DELETE FROM recensioni WHERE libro_id = {$id}");
        $db->query("DELETE FROM prestiti WHERE libro_id = {$id}");
        $db->query("DELETE FROM libri WHERE id = {$id}");
    }
    foreach ($ids['events'] as $id) {
        $db->query("DELETE FROM events WHERE id = {$id}");
    }
    foreach ($ids['utenti'] as $id) {
        $db->query("DELETE FROM utenti WHERE id = {$id}");
    }
    foreach ($ids['ruoli'] as $id) {
        $db->query("DELETE FROM ruoli WHERE id = {$id}");
    }
    foreach ($ids['generi'] as $id) {
        $db->query("DELETE FROM generi WHERE id = {$id}");
    }
    $db->close();
}

D4::finish();
