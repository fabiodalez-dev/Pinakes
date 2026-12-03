<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\CmsHelper;
use App\Support\ContentSanitizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CmsController
{
    public function showPage(Request $request, Response $response, \mysqli $db, array $args): Response
    {
        // CRITICAL: Set UTF-8 charset to prevent corruption of Greek/Unicode characters
        $db->set_charset('utf8mb4');

        $slug = $args['slug'] ?? CmsHelper::getSlug('about');

        // Get current locale for CMS pages
        $currentLocale = \App\Support\I18n::getLocale();

        // Check if slug needs to be redirected to correct locale version
        $correctSlug = CmsHelper::getRedirectSlug($slug, $currentLocale);
        if ($correctSlug !== null) {
            // Redirect 301 to correct localized slug
            return $response
                ->withHeader('Location', url('/' . $correctSlug))
                ->withStatus(301);
        }

        // Recupera la pagina dal database (with locale support)
        $stmt = $db->prepare("
            SELECT id, slug, title, content, image, meta_description, locale
            FROM cms_pages
            WHERE slug = ? AND locale = ? AND is_active = 1
        ");
        $stmt->bind_param('ss', $slug, $currentLocale);
        $stmt->execute();
        $result = $stmt->get_result();
        $page = $result->fetch_assoc();
        $stmt->close();

        // Resilience fallback: some installs have the cms_pages row seeded with a
        // different slug variant than the current locale's canonical one (e.g. an
        // it_IT install seeded with 'about-us' instead of 'chi-siamo'). Retry by
        // matching ANY slug mapped to the same page identifier, in this locale,
        // so the page resolves regardless of which variant was stored.
        if (!$page) {
            $pageId = CmsHelper::getPageIdFromSlug($slug);
            $variants = $pageId !== null ? CmsHelper::getSlugsForPage($pageId) : [];
            if ($variants !== []) {
                $placeholders = implode(',', array_fill(0, count($variants), '?'));
                $types = str_repeat('s', count($variants) + 1);
                $params = $variants;
                $params[] = $currentLocale;
                $stmt = $db->prepare(
                    "SELECT id, slug, title, content, image, meta_description, locale
                     FROM cms_pages
                     WHERE slug IN ($placeholders) AND locale = ? AND is_active = 1
                     LIMIT 1"
                );
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $result = $stmt->get_result();
                $page = $result->fetch_assoc();
                $stmt->close();
            }
        }

        // The page is written once, in the library's own language. A visitor
        // who switched to a language it was never translated into gets that
        // text rather than a 404 for a page that exists.
        $installationLocale = \App\Support\I18n::getInstallationLocale();
        if (!$page && $installationLocale !== $currentLocale) {
            $pageId = CmsHelper::getPageIdFromSlug($slug);
            $variants = $pageId !== null ? CmsHelper::getSlugsForPage($pageId) : [$slug];
            $placeholders = implode(',', array_fill(0, count($variants), '?'));
            $types = str_repeat('s', count($variants) + 1);
            $params = $variants;
            $params[] = $installationLocale;
            $stmt = $db->prepare(
                "SELECT id, slug, title, content, image, meta_description, locale
                 FROM cms_pages
                 WHERE slug IN ($placeholders) AND locale = ? AND is_active = 1
                 LIMIT 1"
            );
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $page = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }

        if (!$page) {
            // The site's own 404 page, in the visitor's language.
            ob_start();
            $requestedPath = $request->getUri()->getPath();
            include __DIR__ . '/../Views/errors/404.php';
            $response->getBody()->write((string) ob_get_clean());
            return $response->withHeader('Content-Type', 'text/html; charset=UTF-8')->withStatus(404);
        }

        // Passa i dati alla view
        $title = $page['title'];
        $content = ContentSanitizer::normalizeExternalAssets($page['content'] ?? '');
        $image = $page['image'];
        // An image uploaded by an older version may sit outside the web root.
        \App\Support\CmsImageStorage::ensurePublic(is_string($image) ? $image : null);
        $seoDescription = $page['meta_description'] ?? '';

        ob_start();
        include __DIR__ . '/../Views/frontend/cms-page.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Index of everything the CMS manages (issue: /admin/cms answered 404).
     *
     * The three CMS entry points lived only as separate buttons inside the
     * settings page, so /admin/cms — the address anyone shortens the others to —
     * was a dead end, and a page that settings does not link (the privacy
     * policy, any page a locale added) could be reached only by typing its slug.
     * The list is read from the database rather than from a fixed menu, so a
     * page that exists is a page an administrator can find.
     */
    public function index(Request $request, Response $response, \mysqli $db, array $args = []): Response
    {
        $db->set_charset('utf8mb4');
        $currentLocale = \App\Support\I18n::getLocale();

        $pages = [];
        $stmt = $db->prepare(
            'SELECT slug, title, is_active, updated_at FROM cms_pages WHERE locale = ? ORDER BY title'
        );
        if ($stmt !== false) {
            $stmt->bind_param('s', $currentLocale);
            if ($stmt->execute()) {
                $result = $stmt->get_result();
                if ($result instanceof \mysqli_result) {
                    $pages = $result->fetch_all(MYSQLI_ASSOC);
                }
            }
            $stmt->close();
        }

        $title = __('Contenuti del sito');

        ob_start();
        include __DIR__ . '/../Views/cms/index.php';
        $content = ob_get_clean();

        ob_start();
        include __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function editHome(Request $request, Response $response, \mysqli $db, array $args): Response
    {
        // CRITICAL: Set UTF-8 charset to prevent corruption of Greek/Unicode characters
        $db->set_charset('utf8mb4');

        // Carica tutti i contenuti della home (inclusi campi SEO completi)
        $stmt = $db->prepare("
            SELECT id, section_key, title, subtitle, content, button_text, button_link,
                   seo_title, seo_description, seo_keywords, og_image,
                   og_title, og_description, og_type, og_url,
                   twitter_card, twitter_title, twitter_description, twitter_image,
                   is_active
            FROM home_content
            ORDER BY display_order ASC
        ");
        $stmt->execute();
        $result = $stmt->get_result();

        $sections = [];
        while ($row = $result->fetch_assoc()) {
            $sections[$row['section_key']] = $row;
        }
        $stmt->close();

        // Ensure 'events' section exists in DB (self-healing)
        if (!isset($sections['events'])) {
            $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, subtitle, is_active, display_order)
                VALUES ('events', 'Eventi in Programma', 'Partecipa ai nostri prossimi incontri', 1, 9)
            ");
            $stmt->execute();
            $newId = $stmt->insert_id;
            $stmt->close();

            // Add to current sections array
            $sections['events'] = [
                'id' => $newId,
                'section_key' => 'events',
                'title' => 'Eventi in Programma',
                'subtitle' => 'Partecipa ai nostri prossimi incontri',
                'is_active' => 1,
                'display_order' => 9
            ];
        }

        $title = 'Modifica Homepage - CMS';

        // Include the specific view first
        ob_start();
        // The hero's picked cover books, with their titles for the picker.
        $heroCoverConfig = \App\Controllers\FrontendController::heroCoverConfig($sections['hero']['content'] ?? null);
        $heroCoverBooks = [];
        if ($heroCoverConfig['books'] !== []) {
            $marks = implode(',', array_fill(0, count($heroCoverConfig['books']), '?'));
            $coverStmt = $db->prepare("SELECT id, titolo, copertina_url FROM libri WHERE deleted_at IS NULL AND id IN ($marks)");
            if ($coverStmt !== false) {
                $coverStmt->bind_param(str_repeat('i', count($heroCoverConfig['books'])), ...$heroCoverConfig['books']);
                $coverStmt->execute();
                $coverRows = [];
                foreach ($coverStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $coverRow) {
                    $coverRows[(int) $coverRow['id']] = $coverRow;
                }
                $coverStmt->close();
                foreach ($heroCoverConfig['books'] as $coverId) {
                    if (isset($coverRows[$coverId])) {
                        $heroCoverBooks[] = $coverRows[$coverId];
                    }
                }
            }
        }
        $contentLocale = (string) array_key_first(\App\Support\I18n::getContentLocales($request->getQueryParams()['content_locale'] ?? null));
        include __DIR__ . '/../Views/cms/edit-home.php';
        $content = ob_get_clean();

        // Then include layout which uses $content
        ob_start();
        include __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function updateHome(Request $request, Response $response, \mysqli $db, array $args): Response
    {
        $data = $request->getParsedBody();

        // CRITICAL: Set UTF-8 charset to prevent corruption of Greek/Unicode characters
        $db->set_charset('utf8mb4');

        // CSRF validated by CsrfMiddleware

        $errors = [];

        // SECURITY: Sanitize plain text fields (strip all HTML tags)
        $sanitizeText = function ($text): string {
            return trim(strip_tags($text ?? ''));
        };

        // SECURITY: Validate URL function
        $validateUrl = function ($url) {
            $url = trim($url);
            if (empty($url)) {
                return true; // Empty URLs are allowed
            }
            // No control characters: browsers drop tabs and newlines inside a
            // scheme, so `java\tscript:` would still run.
            if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
                return false;
            }
            // Allow only relative URLs starting with / or valid full URLs
            if (preg_match('/^\/[^\/]/', $url)) {
                return true; // Relative URL
            }
            // A button that writes to or calls the library. Allow-listed by
            // shape (an address, a phone number), so no other scheme and no
            // entity-encoded `javascript&#58;` can pass as one; the views
            // print these as they are instead of through url().
            if (preg_match('/^mailto:[^\s@<>"\'&]+@[^\s@<>"\'&?]+(\?[^\s<>"\']*)?$/i', $url)) {
                return true;
            }
            if (preg_match('/^tel:\+?[0-9][0-9 .\-()\/]{2,30}$/i', $url)) {
                return true;
            }
            // filter_var() alone calls `javascript://x/%0aalert(1)` a valid URL:
            // it has a scheme, a host and a path. The link is printed on the
            // public home page, so only the web schemes are accepted.
            if (filter_var($url, FILTER_VALIDATE_URL)) {
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                return $scheme === 'http' || $scheme === 'https';
            }
            return false;
        };

        // Hero section
        if (isset($data['hero'])) {
            $heroData = $data['hero'];

            // SECURITY: Sanitize all text inputs
            $heroData['title'] = $sanitizeText($heroData['title'] ?? '');
            $heroData['subtitle'] = $sanitizeText($heroData['subtitle'] ?? '');
            $heroData['button_text'] = $sanitizeText($heroData['button_text'] ?? '');
            // The hero title and its button cannot be blank on the page: an
            // emptied field goes back to "never set", so the form and the
            // site both show the default text again.
            foreach (['title', 'button_text'] as $required) {
                if ($heroData[$required] === '') {
                    $heroData[$required] = null;
                }
            }

            // SECURITY: Validate button URL
            $buttonLink = trim($heroData['button_link'] ?? '');
            if (!empty($buttonLink) && !$validateUrl($buttonLink)) {
                $errors[] = 'Il link del pulsante non è valido. Usa un URL relativo (es. /catalogo) o un URL completo valido.';
            }
            $heroData['button_link'] = $buttonLink;

            // The hero shows a fan of covers (2026 design): there is no
            // background photo setting any more. The legacy `background_image`
            // column is neither read nor written.

            if (empty($errors)) {
                // UPSERT: Insert if not exists, update if exists
                // SEO fields for hero (base)
                $seoTitle = $sanitizeText($heroData['seo_title'] ?? '');
                $seoDescription = $sanitizeText($heroData['seo_description'] ?? '');
                $seoKeywords = $sanitizeText($heroData['seo_keywords'] ?? '');
                $ogImage = $sanitizeText($heroData['og_image'] ?? '');

                // SEO fields for hero (Open Graph)
                $ogTitle = $sanitizeText($heroData['og_title'] ?? '');
                $ogDescription = $sanitizeText($heroData['og_description'] ?? '');
                $ogType = $sanitizeText($heroData['og_type'] ?? 'website');
                $ogUrl = $sanitizeText($heroData['og_url'] ?? '');

                // SEO fields for hero (Twitter)
                $twitterCard = $sanitizeText($heroData['twitter_card'] ?? 'summary_large_image');
                $twitterTitle = $sanitizeText($heroData['twitter_title'] ?? '');
                $twitterDescription = $sanitizeText($heroData['twitter_description'] ?? '');
                $twitterImage = $sanitizeText($heroData['twitter_image'] ?? '');

                $stmt = $db->prepare("
                    INSERT INTO home_content (
                        section_key, title, subtitle, button_text, button_link,
                        seo_title, seo_description, seo_keywords, og_image,
                        og_title, og_description, og_type, og_url,
                        twitter_card, twitter_title, twitter_description, twitter_image,
                        is_active, display_order
                    )
                    VALUES ('hero', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, -1)
                    ON DUPLICATE KEY UPDATE
                        title = VALUES(title),
                        subtitle = VALUES(subtitle),
                        button_text = VALUES(button_text),
                        button_link = VALUES(button_link),
                        seo_title = VALUES(seo_title),
                        seo_description = VALUES(seo_description),
                        seo_keywords = VALUES(seo_keywords),
                        og_image = VALUES(og_image),
                        og_title = VALUES(og_title),
                        og_description = VALUES(og_description),
                        og_type = VALUES(og_type),
                        og_url = VALUES(og_url),
                        twitter_card = VALUES(twitter_card),
                        twitter_title = VALUES(twitter_title),
                        twitter_description = VALUES(twitter_description),
                        twitter_image = VALUES(twitter_image)
                ");
                $stmt->bind_param(
                    'ssssssssssssssss',
                    $heroData['title'],
                    $heroData['subtitle'],
                    $heroData['button_text'],
                    $heroData['button_link'],
                    $seoTitle,
                    $seoDescription,
                    $seoKeywords,
                    $ogImage,
                    $ogTitle,
                    $ogDescription,
                    $ogType,
                    $ogUrl,
                    $twitterCard,
                    $twitterTitle,
                    $twitterDescription,
                    $twitterImage
                );
                $stmt->execute();
                $stmt->close();

                // Hero covers (2026 design): the latest catalogued covers, or up
                // to four books picked here, in the order picked. Stored as JSON
                // in the hero row's `content`, read by FrontendController::heroCovers().
                if (isset($heroData['cover_mode'])) {
                    $coverIds = [];
                    foreach ((array) ($heroData['cover_books'] ?? []) as $coverId) {
                        if (!is_int($coverId) && !is_string($coverId)) {
                            continue;
                        }
                        $coverId = filter_var($coverId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
                        if ($coverId !== false && !in_array($coverId, $coverIds, true) && count($coverIds) < 4) {
                            $coverIds[] = $coverId;
                        }
                    }
                    $coverConfig = json_encode([
                        'cover_mode' => $heroData['cover_mode'] === 'selected' ? 'selected' : 'latest',
                        'cover_books' => $coverIds,
                    ]);
                    $coverStmt = $db->prepare("UPDATE home_content SET content = ? WHERE section_key = 'hero'");
                    if ($coverStmt !== false && $coverConfig !== false) {
                        $coverStmt->bind_param('s', $coverConfig);
                        $coverStmt->execute();
                        $coverStmt->close();
                    }
                }
            }
        }

        // Features title
        if (isset($data['features_title']) && empty($errors)) {
            $featuresTitle = $data['features_title'];
            // SECURITY: Sanitize inputs
            $title = $sanitizeText($featuresTitle['title'] ?? '');
            $subtitle = $sanitizeText($featuresTitle['subtitle'] ?? '');
            $isActive = isset($featuresTitle['is_active']) ? 1 : 0;

            // UPSERT: Insert if not exists, update if exists
            $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, subtitle, is_active, display_order)
                VALUES ('features_title', ?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    subtitle = VALUES(subtitle),
                    is_active = VALUES(is_active)
            ");
            $stmt->bind_param('ssi', $title, $subtitle, $isActive);
            $stmt->execute();
            $stmt->close();
        }

        // Features 1-4
        for ($i = 1; $i <= 4; $i++) {
            $key = "feature_{$i}";
            if (isset($data[$key]) && empty($errors)) {
                $feature = $data[$key];
                // SECURITY: Sanitize inputs
                $title = $sanitizeText($feature['title'] ?? '');
                $subtitle = $sanitizeText($feature['subtitle'] ?? '');
                // Content contains FontAwesome class, sanitize to allow only valid classes
                $content = trim($feature['content'] ?? '');
                if (!preg_match('/^(fa[sbrldt]?\s+fa-[\w-]+(\s+fa-[\w-]+)*)$/i', $content)) {
                    $content = 'fas fa-star'; // Default fallback
                }

                // UPSERT: Insert if not exists, update if exists
                $stmt = $db->prepare("
                    INSERT INTO home_content (section_key, title, subtitle, content, is_active, display_order)
                    VALUES (?, ?, ?, ?, 1, ?)
                    ON DUPLICATE KEY UPDATE
                        title = VALUES(title),
                        subtitle = VALUES(subtitle),
                        content = VALUES(content)
                ");
                $stmt->bind_param('ssssi', $key, $title, $subtitle, $content, $i);
                $stmt->execute();
                $stmt->close();
            }
        }

        // Latest books title
        if (isset($data['latest_books_title']) && empty($errors)) {
            $latestBooks = $data['latest_books_title'];
            // SECURITY: Sanitize inputs
            $title = $sanitizeText($latestBooks['title'] ?? '');
            $subtitle = $sanitizeText($latestBooks['subtitle'] ?? '');
            $isActive = isset($latestBooks['is_active']) ? 1 : 0;
            // Whitelist-validate sort preference
            $sortOrder = $latestBooks['content'] ?? 'created_at';
            if (!in_array($sortOrder, ['created_at', 'updated_at'], true)) {
                $sortOrder = 'created_at';
            }

            // UPSERT: Insert if not exists, update if exists
            $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, subtitle, content, is_active, display_order)
                VALUES ('latest_books_title', ?, ?, ?, ?, 6)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    subtitle = VALUES(subtitle),
                    content = VALUES(content),
                    is_active = VALUES(is_active)
            ");
            $stmt->bind_param('sssi', $title, $subtitle, $sortOrder, $isActive);
            $stmt->execute();
            $stmt->close();
        }

        // Genre carousel section
        if (isset($data['genre_carousel']) && empty($errors)) {
            $genreCarousel = $data['genre_carousel'];
            $title = $sanitizeText($genreCarousel['title'] ?? '');
            $subtitle = $sanitizeText($genreCarousel['subtitle'] ?? '');
            $isActive = isset($genreCarousel['is_active']) ? 1 : 0;

            $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, subtitle, is_active, display_order)
                VALUES ('genre_carousel', ?, ?, ?, 7)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    subtitle = VALUES(subtitle),
                    is_active = VALUES(is_active)
            ");
            $stmt->bind_param('ssi', $title, $subtitle, $isActive);
            $stmt->execute();
            $stmt->close();
        }

        // Events section (the home's list of upcoming events)
        if (isset($data['events']) && empty($errors)) {
            $events = $data['events'];
            $title = $sanitizeText($events['title'] ?? '');
            $subtitle = $sanitizeText($events['subtitle'] ?? '');
            $isActive = isset($events['is_active']) ? 1 : 0;

            $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, subtitle, is_active, display_order)
                VALUES ('events', ?, ?, ?, 9)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    subtitle = VALUES(subtitle),
                    is_active = VALUES(is_active)
            ");
            $stmt->bind_param('ssi', $title, $subtitle, $isActive);
            $stmt->execute();
            $stmt->close();
        }

        // Text content section
        if (isset($data['text_content']) && empty($errors)) {
            $textContent = $data['text_content'];
            // SECURITY: Sanitize inputs
            $title = $sanitizeText($textContent['title'] ?? '');
            // SECURITY: Sanitize rich HTML content (TinyMCE) with whitelist
            $content = \App\Support\HtmlHelper::sanitizeHtml($textContent['content'] ?? '');
            $isActive = isset($textContent['is_active']) ? 1 : 0;

            // UPSERT: Insert if not exists, update if exists
            $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, content, is_active, display_order)
                VALUES ('text_content', ?, ?, ?, 5)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    content = VALUES(content),
                    is_active = VALUES(is_active)
            ");
            $stmt->bind_param('ssi', $title, $content, $isActive);
            $stmt->execute();
            $stmt->close();
        }

        // CTA section
        if (isset($data['cta']) && empty($errors)) {
            $cta = $data['cta'];
            // SECURITY: Sanitize inputs
            $title = $sanitizeText($cta['title'] ?? '');
            $subtitle = $sanitizeText($cta['subtitle'] ?? '');
            $buttonText = $sanitizeText($cta['button_text'] ?? '');
            if ($buttonText === '') {
                $buttonText = null; // a button needs a label: blank means the default one
            }
            $buttonLink = trim($cta['button_link'] ?? '');
            $isActive = isset($cta['is_active']) ? 1 : 0;

            // SECURITY: Validate CTA button URL
            if (!empty($buttonLink) && !$validateUrl($buttonLink)) {
                $errors[] = 'Il link del pulsante CTA non è valido.';
            } else {
                // UPSERT: Insert if not exists, update if exists
                $stmt = $db->prepare("
                INSERT INTO home_content (section_key, title, subtitle, button_text, button_link, is_active, display_order)
                VALUES ('cta', ?, ?, ?, ?, ?, 8)
                    ON DUPLICATE KEY UPDATE
                        title = VALUES(title),
                        subtitle = VALUES(subtitle),
                        button_text = VALUES(button_text),
                        button_link = VALUES(button_link),
                        is_active = VALUES(is_active)
                ");
                $stmt->bind_param('ssssi', $title, $subtitle, $buttonText, $buttonLink, $isActive);
                $stmt->execute();
                $stmt->close();
            }
        }

        // Plugin-owned sections persist their own fields from here and may add
        // errors. Filter contract: return the (possibly extended) $errors array,
        // and write only when the incoming array is empty — the same "one bad
        // field discards the whole submission" rule every core block above obeys.
        // HookManager::applyFilters() swallows a handler's throwable and keeps
        // the unfiltered value, so a handler that lets one escape would report a
        // successful save having written nothing: handlers catch their own.
        // The guards below keep a misbehaving handler (wrong type, non-string
        // entries) from breaking the page instead of just its own section.
        // Snapshotted BEFORE the filter runs, because the two kinds of error
        // that come out of it describe two different outcomes on disk, and the
        // message has to tell them apart. Core validation happens above, before
        // the first write; an error there really does mean nothing was saved.
        // A handler's error does not: by the time the filter is reached every
        // core section has already been written, so claiming otherwise sends
        // the operator back to re-enter edits that are in fact persisted, and —
        // worse — to disbelieve a visibility switch that did take effect.
        $errorsBeforeHandlers = $errors;

        $filtered = \App\Support\Hooks::apply('cms.home.save', $errors, [$data]);
        if (is_array($filtered)) {
            $errors = array_values(array_filter($filtered, 'is_string'));
        }

        if (!empty($errors)) {
            // Only a plugin handler failed: the core sections ARE on disk (see
            // the snapshot note above), so the cached home page is now stale
            // and must be invalidated exactly as on a clean save. Without this
            // the operator is told the main sections were saved while visitors
            // keep being served the previous version until the cache expires.
            if ($errorsBeforeHandlers === []) {
                \App\Support\ContentCache::homeContentChanged();
            }

            // Every core section above is written only `if (... && empty($errors))`,
            // so one invalid field discards the whole submission — including
            // edits to sections that have nothing to do with it. The message
            // used to name the offending field and stop there, which reads as
            // "that one field was ignored" while the visibility someone had just
            // switched off quietly came back. Say what actually happened.
            //
            // Plain text, escaped by the view: the previous version pre-escaped
            // each error and joined them with <br>, and the view escapes what it
            // is given, so a submission with two problems rendered them as
            // "first<br>second" with the tag visible in the middle.
            $_SESSION['error_message'] = ($errorsBeforeHandlers === []
                ? __('Le sezioni principali sono state salvate, ma una sezione aggiuntiva ha segnalato un problema:')
                : __('Nessuna modifica è stata salvata: correggi quanto segue e salva di nuovo.'))
                . ' ' . implode(' · ', $errors);
        } else {
            \App\Support\ContentCache::homeContentChanged();

            $_SESSION['success_message'] = __('Contenuti homepage aggiornati con successo!');
        }

        $contentLocale = (string) array_key_first(\App\Support\I18n::getContentLocales($data['content_locale'] ?? null));
        $siteLocale = (string) array_key_first(\App\Support\I18n::getContentLocales());
        $editUrl = '/admin/cms/home' . ($contentLocale !== $siteLocale ? '?content_locale=' . rawurlencode($contentLocale) . '#desiderata-editor' : '');
        return $response->withHeader('Location', url($editUrl))->withStatus(303);
    }

    /**
     * Reorder home sections via AJAX
     * Updates display_order for multiple sections at once
     */
    public function reorderHomeSections(Request $request, Response $response, \mysqli $db): Response
    {
        $db->set_charset('utf8mb4');

        $body = (string) $request->getBody();
        $data = json_decode($body, true);

        if (!isset($data['order']) || !is_array($data['order'])) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Invalid data format']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $db->begin_transaction();

        try {
            $stmt = $db->prepare("UPDATE home_content SET display_order = ? WHERE id = ?");

            foreach ($data['order'] as $item) {
                if (!isset($item['id']) || !isset($item['display_order'])) {
                    continue;
                }

                $displayOrder = (int) $item['display_order'];
                $sectionId = (int) $item['id'];

                $stmt->bind_param('ii', $displayOrder, $sectionId);
                $stmt->execute();
            }

            $stmt->close();
            $db->commit();
            \App\Support\ContentCache::homeContentChanged();

            $response->getBody()->write(json_encode(['success' => true, 'message' => 'Order updated successfully']));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('CmsController::reorderHomeSections error: ' . $e->getMessage());
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('Errore durante il riordinamento delle sezioni.')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Toggle section visibility via AJAX
     * Updates is_active field for a specific section
     */
    public function toggleSectionVisibility(Request $request, Response $response, \mysqli $db): Response
    {
        $db->set_charset('utf8mb4');

        $body = (string) $request->getBody();
        $data = json_decode($body, true);

        if (!isset($data['section_id']) || !isset($data['is_active'])) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Missing required fields']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $sectionId = (int) $data['section_id'];
        $isActive = (int) $data['is_active'];

        try {
            $stmt = $db->prepare("UPDATE home_content SET is_active = ? WHERE id = ?");
            $stmt->bind_param('ii', $isActive, $sectionId);
            $success = $stmt->execute();
            $stmt->close();

            if ($success) {
                \App\Support\ContentCache::homeContentChanged();
                $response->getBody()->write(json_encode(['success' => true, 'message' => 'Visibility updated']));
                return $response->withHeader('Content-Type', 'application/json');
            } else {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Update failed']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('CmsController::toggleSectionVisibility error: ' . $e->getMessage());
            $response->getBody()->write(json_encode(['success' => false, 'message' => __('Errore durante l\'aggiornamento della visibilità.')]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }
}
