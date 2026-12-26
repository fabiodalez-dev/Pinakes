<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\GenereRepository;
use App\Repositories\RecensioniRepository;
use App\Support\Branding;
use App\Support\ConfigStore;
use App\Support\HtmlHelper;
use App\Support\QueryCache;
use App\Support\RouteTranslator;
use mysqli;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class FrontendController
{
    private ?ContainerInterface $container = null;

    public function __construct(?ContainerInterface $container = null)
    {
        $this->container = $container;
    }

    public function home(Request $request, Response $response, mysqli $db, ?ContainerInterface $container = null): Response
    {
        // Use provided container or fallback to instance container
        $container = $container ?? $this->container;

        // The whole home dataset (CMS sections, latest books, genre carousels,
        // events, hero counters) is identical for every visitor. Build it once
        // and cache it across requests; content mutations (books, CMS home,
        // events) clear the 'home_' prefix via ContentCache — which also
        // covers the home_api_count_* keys below — while the TTL covers
        // loan-driven availability drift.
        $homeData = \App\Support\QueryCache::remember('home_page_data_v2', function () use ($db) {
            return $this->buildHomePageData($db);
        }, 300);

        $homeContent = $homeData['homeContent'];
        $sectionsOrdered = $homeData['sectionsOrdered'];
        $latest_books = $homeData['latest_books'];
        $latestBooksTotal = $homeData['latestBooksTotal'];
        $genres_with_books = $homeData['genres_with_books'];
        $genreCarouselEnabled = $homeData['genreCarouselEnabled'];

        // Availability was stripped before the shared home cache was written;
        // re-read it live per request (a stale count is a double-loan risk),
        // exactly as the catalog does. On a read failure the rows are flagged
        // _availability_unknown and the grid shows the neutral badge.
        $latest_books = $this->mergeLiveAvailability($db, $latest_books);
        foreach ($genres_with_books as $gi => $gsection) {
            if (isset($gsection['books']) && is_array($gsection['books'])) {
                $genres_with_books[$gi]['books'] = $this->mergeLiveAvailability($db, $gsection['books']);
            }
        }
        $homeEvents = $homeData['homeEvents'];
        $heroTotalBooks = $homeData['totalBooks'];
        $heroCovers = $homeData['heroCovers'] ?? [];
        // The centred hero style shows no cover fan: drop the covers so the
        // page neither downloads them nor preloads the first one. Read per
        // request: the style belongs to the active theme, not to the shared
        // home cache.
        try {
            $heroStyle = (new \App\Support\ThemeManager($db))->getPublicStyle()['hero_style'];
            if ($heroStyle === 'centered') {
                $heroCovers = [];
            }
        } catch (\Throwable $e) {
            // Keep the covers: the fan is hidden by CSS anyway.
        }
        $heroAvailableBooks = $homeData['availableBooks'];
        $heroTotalGenres = $homeData['totalGenres'] ?? null;

        $homeEventsEnabled = $homeData['eventsFeatureEnabled'] && !empty($homeEvents);

        // Build dynamic SEO data from settings and CMS
        $hero = $homeContent['hero'] ?? [];

        // Fetch app settings for SEO fallbacks
        $appName = \App\Support\ConfigStore::get('app.name', 'Pinakes');
        $footerDescription = \App\Support\ConfigStore::get('app.footer_description', '');
        $appLogo = Branding::logo();

        // Build base URL (includes base path for subfolder installs)
        $baseUrl = rtrim(HtmlHelper::getBaseUrl(), '/');

        $seoCanonical = $baseUrl . '/';
        $brandLogoUrl = $appLogo !== '' ? HtmlHelper::absoluteUrl($appLogo) : '';
        $socialImage = Branding::socialImage();
        $defaultSocialImage = $socialImage !== '' ? HtmlHelper::absoluteUrl($socialImage) : '';

        // === Basic SEO Meta Tags ===

        // SEO Title (priority: custom SEO title > hero title > app name)
        $seoTitle = !empty($hero['seo_title']) ? $hero['seo_title'] :
                    (!empty($hero['title']) ? $hero['title'] . ' - ' . $appName : $appName);

        // SEO Description (priority: custom SEO description > hero subtitle > footer description > default)
        $seoDescription = !empty($hero['seo_description']) ? $hero['seo_description'] :
                         (!empty($hero['subtitle']) ? $hero['subtitle'] :
                          ($footerDescription ?: __('Esplora il nostro vasto catalogo di libri, prenota i tuoi titoli preferiti e scopri nuove letture')));

        // SEO Keywords (custom or defaults)
        $seoKeywords = !empty($hero['seo_keywords']) ? $hero['seo_keywords'] :
                       __('biblioteca, prestito libri, catalogo online, scopri libri, prenotazioni');

        // === Open Graph Meta Tags ===

        // OG Title (priority: custom og_title > seo_title > hero title > app name)
        $ogTitle = !empty($hero['og_title']) ? $hero['og_title'] :
                   (!empty($hero['seo_title']) ? $hero['seo_title'] :
                   (!empty($hero['title']) ? $hero['title'] : $appName));

        // OG Description (priority: custom og_description > seo_description > hero subtitle > footer description > default)
        $ogDescription = !empty($hero['og_description']) ? $hero['og_description'] :
                        (!empty($hero['seo_description']) ? $hero['seo_description'] :
                        (!empty($hero['subtitle']) ? $hero['subtitle'] :
                         ($footerDescription ?: __('Esplora il nostro vasto catalogo di libri, prenota i tuoi titoli preferiti e scopri nuove letture'))));

        // OG Type (priority: custom og_type > default 'website')
        $ogType = !empty($hero['og_type']) ? $hero['og_type'] : 'website';

        // OG URL (priority: custom og_url > canonical URL)
        $ogUrl = !empty($hero['og_url']) ? $hero['og_url'] : $seoCanonical;

        // OG Image (priority: custom og_image > app logo > default cover).
        // The retired hero background photo is no longer a fallback: it is
        // not shown on the page and the admin can no longer change it.
        $ogImage = $defaultSocialImage;
        if (!empty($hero['og_image'])) {
            $ogImage = HtmlHelper::absoluteUrl($hero['og_image']);
        } elseif ($brandLogoUrl !== '') {
            $ogImage = $brandLogoUrl;
        }

        // Keep $seoImage as alias for backward compatibility
        $seoImage = $ogImage;

        // === Twitter Card Meta Tags ===

        // Twitter Card Type (priority: custom twitter_card > default 'summary_large_image')
        $twitterCard = !empty($hero['twitter_card']) ? $hero['twitter_card'] : 'summary_large_image';

        // Twitter Title (priority: custom twitter_title > og_title > seo_title > hero title > app name)
        $twitterTitle = !empty($hero['twitter_title']) ? $hero['twitter_title'] :
                       (!empty($hero['og_title']) ? $hero['og_title'] :
                       (!empty($hero['seo_title']) ? $hero['seo_title'] :
                       (!empty($hero['title']) ? $hero['title'] : $appName)));

        // Twitter Description (priority: custom twitter_description > og_description > seo_description > hero subtitle > footer description > default)
        $twitterDescription = !empty($hero['twitter_description']) ? $hero['twitter_description'] :
                             (!empty($hero['og_description']) ? $hero['og_description'] :
                             (!empty($hero['seo_description']) ? $hero['seo_description'] :
                             (!empty($hero['subtitle']) ? $hero['subtitle'] :
                              ($footerDescription ?: __('Esplora il nostro vasto catalogo di libri, prenota i tuoi titoli preferiti e scopri nuove letture')))));

        // Twitter Image (priority: custom twitter_image > og_image > app logo > default cover)
        $twitterImage = $defaultSocialImage;
        if (!empty($hero['twitter_image'])) {
            $twitterImage = HtmlHelper::absoluteUrl($hero['twitter_image']);
        } elseif (!empty($hero['og_image'])) {
            $twitterImage = HtmlHelper::absoluteUrl($hero['og_image']);
        } elseif ($brandLogoUrl !== '') {
            $twitterImage = $brandLogoUrl;
        }

        // Social media links
        // Sanitize social URLs before they can enter the Organization schema's
        // sameAs array — an unsanitized javascript:/data: value would otherwise
        // leak into the emitted JSON-LD. sanitizePublicHttpUrl() returns '' for
        // anything that isn't a clean http(s) URL, so the guards below skip it.
        $socialFacebook = \App\Support\HtmlHelper::sanitizePublicHttpUrl((string) \App\Support\ConfigStore::get('app.social_facebook', ''));
        $socialTwitter = \App\Support\HtmlHelper::sanitizePublicHttpUrl((string) \App\Support\ConfigStore::get('app.social_twitter', ''));
        $socialInstagram = \App\Support\HtmlHelper::sanitizePublicHttpUrl((string) \App\Support\ConfigStore::get('app.social_instagram', ''));
        $socialLinkedin = \App\Support\HtmlHelper::sanitizePublicHttpUrl((string) \App\Support\ConfigStore::get('app.social_linkedin', ''));
        $socialBluesky = \App\Support\HtmlHelper::sanitizePublicHttpUrl((string) \App\Support\ConfigStore::get('app.social_bluesky', ''));
        $socialTelegram = \App\Support\HtmlHelper::sanitizePublicHttpUrl((string) \App\Support\ConfigStore::get('app.social_telegram', ''));

        // Build Schema.org structured data
        $schemaOrg = [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => $appName,
            'url' => $baseUrl,
            // Settings textareas keep the admin's line breaks; JSON-LD wants one line.
            'description' => trim((string) preg_replace('/\s+/u', ' ', (string) $seoDescription)),
        ];

        // Add search action if applicable
        $schemaOrg['potentialAction'] = [
            '@type' => 'SearchAction',
            'target' => [
                '@type' => 'EntryPoint',
                'urlTemplate' => $baseUrl . RouteTranslator::route('catalog') . '?q={search_term_string}'
            ],
            'query-input' => 'required name=search_term_string'
        ];

        // The library itself, always: name and URL alone already identify it,
        // and the contact details the admin entered (Settings → Contacts) are
        // what a search engine shows in a knowledge panel. Same entity type as
        // on the book pages.
        $orgSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'Library',
            '@id' => rtrim($baseUrl, '/') . '/#library',
            'name' => $appName,
            'url' => $baseUrl,
        ];
        if ($brandLogoUrl !== '') {
            $orgSchema['logo'] = $brandLogoUrl;
            $orgSchema['image'] = $brandLogoUrl;
        }
        $contactEmail = trim((string) \App\Support\ConfigStore::get('contacts.contact_email', ''));
        if ($contactEmail !== '' && filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            $orgSchema['email'] = $contactEmail;
        }
        $contactPhone = trim((string) \App\Support\ConfigStore::get('contacts.contact_phone', ''));
        if ($contactPhone !== '') {
            $orgSchema['telephone'] = $contactPhone;
        }
        $footerSummary = trim((string) preg_replace('/\s+/u', ' ', (string) $footerDescription));
        if ($footerSummary !== '') {
            $orgSchema['description'] = $footerSummary;
        }

        // Add social media profiles
        $sameAs = [];
        if ($socialFacebook) $sameAs[] = $socialFacebook;
        if ($socialTwitter) $sameAs[] = $socialTwitter;
        if ($socialInstagram) $sameAs[] = $socialInstagram;
        if ($socialLinkedin) $sameAs[] = $socialLinkedin;
        if ($socialBluesky) $sameAs[] = $socialBluesky;
        if ($socialTelegram) $sameAs[] = $socialTelegram;

        if (!empty($sameAs)) {
            $orgSchema['sameAs'] = $sameAs;
        }
        $schemaOrg['publisher'] = ['@id' => $orgSchema['@id']];

        // Combine schemas. JSON_HEX_TAG neutralises any </script> that could
        // reach the value (defence in depth on top of the strip_tags at save).
        $seoSchema = json_encode([$schemaOrg, $orgSchema], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG);

        // Render template
        $container = $container ?? $this->container;
        ob_start();
        include __DIR__ . '/../Views/frontend/home.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response
            ->withHeader('Content-Type', 'text/html')
            ->withHeader(\App\Support\LiteSpeedCache::MARKER_HEADER, 'home');
    }

    /** Public film shelves. All four use the same visibility rules as catalogue browsing. */
    public function films(Response $response, mysqli $db): Response
    {
        $author = $this->catalogAuthorSelect($db);
        $visible = \App\Support\BookVisibility::catalogue($db, 'l');
        $select = "SELECT l.*, e.nome AS editore, g.nome AS genere, {$author}";
        $from = "FROM libri l
                 LEFT JOIN editori e ON e.id = l.editore_id
                 LEFT JOIN generi g ON g.id = l.genere_id
                 WHERE l.deleted_at IS NULL AND {$visible} AND l.tipo_media = 'dvd'";
        $recent = 'ORDER BY l.created_at DESC, l.id DESC LIMIT 6';
        // The circulation index (libro_id, stato) counts actual loans of each eligible film.
        $loanCount = "(SELECT COUNT(*) FROM prestiti p WHERE p.libro_id = l.id
                       AND p.stato IN ('in_corso','in_ritardo','restituito','perso','danneggiato'))";
        // Genres and keywords are cataloguer-supplied in any supported language.
        $children = 'bambini|ragazzi|infanzia|children|kids|juvenile|young adult|enfants?|jeunesse|kinder(filme?)?|jugend(filme?)?|børn(efilm)?';
        $drama = 'dramas?|dramma(tic[oi])?|drames?|dramatiques?|filmdramen|dramaer|dramafilme?';
        // A film belongs to a themed shelf when its genre or subgenre is a
        // genre named for the theme or any genre below one, at any depth (the
        // catalogue's genre filter rule, GenreTree), or when a keyword names it.
        $themed = static function (string $words) use ($db): string {
            $pattern = "(^|[^[:alnum:]])($words)([^[:alnum:]]|$)";
            $family = [];
            $stmt = $db->prepare('SELECT id FROM generi WHERE nome REGEXP ?');
            if ($stmt !== false) {
                $stmt->bind_param('s', $pattern);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $genre) {
                    foreach (\App\Support\GenreTree::withDescendants($db, (int) $genre['id']) as $id) {
                        $family[$id] = $id;
                    }
                }
                $stmt->close();
            }
            $byKeyword = "l.parole_chiave REGEXP '$pattern'";
            if ($family === []) {
                return $byKeyword;
            }
            $ids = implode(',', array_map('intval', $family));
            return "(l.genere_id IN ($ids) OR l.sottogenere_id IN ($ids) OR $byKeyword)";
        };
        $queries = [
            'latest' => "$select $from $recent",
            'popular' => "$select, $loanCount AS loans $from HAVING loans > 0
                          ORDER BY loans DESC, l.created_at DESC, l.id DESC LIMIT 6",
            'children' => "$select $from AND {$themed($children)} $recent",
            'drama' => "$select $from AND {$themed($drama)} $recent",
        ];
        $shelves = [];
        foreach ($queries as $key => $query) {
            $shelves[$key] = $db->query($query)->fetch_all(MYSQLI_ASSOC);
        }

        $container = $this->container;
        ob_start();
        include __DIR__ . '/../Views/frontend/films.php';
        $response->getBody()->write((string) ob_get_clean());
        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * The public catalogue: filtered, paginated results under the header the
     * admin set for the visitor's language, or the translated default.
     */
    public function catalog(Request $request, Response $response, mysqli $db): Response
    {
        $params = $request->getQueryParams();
        $directory = $params['browse'] ?? null;
        if ($directory === 'paths') {
            $paths = new \App\Services\CuratedPaths($db);
            $id = (int) filter_var($params['path'] ?? 0, FILTER_VALIDATE_INT);
            $current = $id ? $paths->read($id) : null;
            if (isset($params['path']) && !$current) {
                return $response->withStatus(404)->withHeader('Cache-Control', 'no-store');
            }
            $all = $current ? [] : $paths->listing();
            $container = $this->container;
            ob_start();
            include __DIR__ . '/../Views/frontend/paths.php';
            $response->getBody()->write((string) ob_get_clean());
            return $response->withHeader('Content-Type', 'text/html; charset=UTF-8')->withHeader('Cache-Control', 'no-store');
        }
        if (is_string($directory) && isset(\App\Services\CatalogDirectory::labels()[$directory])) {
            $query = is_string($params['name'] ?? null) ? mb_substr(trim($params['name']), 0, 200) : '';
            $initial = is_string($params['initial'] ?? null) && preg_match('/^\p{L}$/uD', $params['initial']) ? $params['initial'] : '';
            $page = min(100000, max(1, (int) ($params['page'] ?? 1)));
            $items = \App\Services\CatalogDirectory::page($db, $directory, $query, $initial, $page);
            $container = $this->container;
            ob_start();
            include __DIR__ . '/../Views/frontend/directory.php';
            $response->getBody()->write((string) ob_get_clean());
            return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
        }

        // Parametri di paginazione
        $limit = 12;
        $page = max(1, (int)($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;

        // Filtri
        $filters = $this->getFilters($params);
        $where_conditions = $this->buildWhereConditions($filters, $db);
        $query_params = $where_conditions['params'];
        $param_types = $where_conditions['types'];

        // Extra results from plugins (e.g. archive units) when a search is active.
        $searchTerm = trim((string) ($filters['search'] ?? ''));
        /** @var array<int, array<string, mixed>> $archiveResults */
        // The archive lookup is four leading-wildcard LIKEs over every unit:
        // only from the third character, when the term can actually select.
        $archiveResults = mb_strlen($searchTerm) >= 3
            ? $this->collectArchiveResults($searchTerm)
            : [];

        // Federated-search hint: the catalogue search only reads
        // libri.search_index, so a term that lives in a plugin's own corpus
        // (periodicals, archives, …) would look like "no results" here. Plugins
        // answer the search.external_suggestions filter with a link to their
        // own search page; the core knows nothing about their tables.
        /** @var array<int, array{label: string, url: string}> $externalSearchSuggestions */
        $externalSearchSuggestions = $searchTerm !== ''
            ? $this->collectExternalSearchSuggestions($searchTerm)
            : [];

        // Asking for a title by name may reach a book the library WANTS and
        // does not own (badged in the grid); browsing may not — padding the
        // grid and every counter with wishes is a different feature. Without
        // the desiderata plugin the two predicates are the same string.
        $visibility = $searchTerm !== ''
            ? \App\Support\BookVisibility::discoverable($db, 'l')
            : \App\Support\BookVisibility::catalogue($db, 'l');

        // Query base without the many-to-many authors join, so one book stays
        // one row. g + gp are sufficient for filtering every supported genre
        // level; sottogenere matches directly on l.sottogenere_id.
        $base_query = "
            FROM libri l
            LEFT JOIN editori e ON l.editore_id = e.id
            LEFT JOIN generi g ON l.genere_id = g.id
            LEFT JOIN generi gp ON g.parent_id = gp.id
            WHERE l.deleted_at IS NULL AND " . $visibility . "
        ";

        if (!empty($where_conditions['conditions'])) {
            $base_query .= " AND " . implode(' AND ', $where_conditions['conditions']);
        }

        // Cached total is identical for every page of the same filter set.
        // Every join in base_query is many-to-one and filter-only relations use
        // EXISTS, so one libri row can never multiply: COUNT(*) avoids the
        // unnecessary DISTINCT aggregation. Short TTL; mutations invalidate it.
        $catalogCacheSuffix = md5(serialize($this->normalizeFiltersForCache($filters)));
        $count_query = "SELECT COUNT(*) as total " . $base_query;
        $countLoader = function () use ($db, $count_query, $param_types, $query_params) {
            $stmt_count = $db->prepare($count_query);
            if (!empty($query_params)) {
                $stmt_count->bind_param($param_types, ...$query_params);
            }
            $stmt_count->execute();
            $total_row = $stmt_count->get_result()->fetch_assoc();
            $stmt_count->close();
            return (int) ($total_row['total'] ?? 0);
        };
        $total_books = $this->rememberCatalogValue(
            $db,
            'catalog_count_' . $catalogCacheSuffix,
            $filters,
            $countLoader
        );
        $total_pages = ceil($total_books / $limit);

        // Query per i libri. Expose the principal author's surname as an
        // explicit column so buildOrderBy can reference an alias instead of
        // re-running the correlated subquery twice per row (once for the
        // NULLs-last predicate, once for the sort value).
        $books_query = "
            SELECT l.*,
                   " . $this->catalogAuthorSelect($db) . ",
                   e.nome AS editore,
                   g.nome AS genere
            " . $base_query . "
            " . $this->buildOrderBy($filters['sort']) . "
            LIMIT ? OFFSET ?
        ";

        // Listing rows: cached only for the bounded filter states (availability
        // fields stripped from the cached copy and merged back live per request).
        try {
            $mixed = (new \App\Services\UnifiedCatalogService($db))->page(
                $base_query, $this->catalogAuthorSelect($db), $param_types, $query_params,
                $filters, (int)$total_books, $limit, $offset
            );
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Unified catalogue unavailable', ['error' => $e->getMessage()]);
            $mixed = null;
        }
        $books = $mixed !== null ? $mixed['rows']
            : $this->loadCatalogPageRows($db, $books_query, $param_types, $query_params, $filters, $limit, $offset, $page);
        $total_articles = $mixed['articles'] ?? 0;
        $total_books = $mixed['total'] ?? $total_books;
        $total_pages = ceil($total_books / $limit);
        // A page past the last one has nothing to list: answering 200 with an
        // empty, self-canonical page is a soft 404 that search engines index.
        if ($page > 1 && $page > $total_pages) {
            return $this->render404($response);
        }

        if ($mixed !== null) {
            $articlePath = url(\App\Support\RouteTranslator::route('periodicals') . '/articoli');
            $externalSearchSuggestions = array_values(array_filter($externalSearchSuggestions,
                static fn(array $suggestion): bool => !str_starts_with($suggestion['url'], $articlePath . '?')));
        }

        // Ottieni le opzioni per i filtri
        $filter_options = $this->getFilterOptions($db, $filters);
        // "All" removes only the loan-availability facet and includes articles.
        // Keep this live, outside the cached book-facet projection.
        if (($params['with_stats'] ?? '') !== '1') {
            try {
                $filter_options['availability_stats']['total'] += (new \App\Services\UnifiedCatalogService($db))
                    ->countArticles(array_replace($filters, ['disponibilita' => '']));
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error('Article facet count unavailable', ['error' => $e->getMessage()]);
            }
        }

        // Get hierarchical genre display based on current selection
        $genre_display = $this->getDisplayGenres($db, $filter_options['generi'], (int)($filters['genere_id'] ?? 0));

        // Render template
        $container = $this->container;
        // The catalog view reads $current_page for the server-rendered pagination
        // nav and the initial JS pagination config; the controller tracks it as
        // $page. Without this the no-JS nav always marks page 1 active and never
        // links past page 5, so pages 6+ are not crawlable.
        $current_page = $page;
        // Title and subtitle of the header, editable per language in Settings → CMS.
        $catalogHeader = [
            'title' => __(\App\Support\CatalogHeader::DEFAULT_TITLE),
            'subtitle' => __(\App\Support\CatalogHeader::DEFAULT_SUBTITLE),
        ];
        try {
            $catalogHeader = \App\Support\CatalogHeader::forLocale(new \App\Models\SettingsRepository($db), \App\Support\I18n::getLocale());
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Catalog header texts unavailable', ['error' => $e->getMessage()]);
        }
        ob_start();
        // Rendi disponibili tutte le variabili necessarie nel template
        $hasPaths = \App\Support\SchemaInfo::hasTable($db, 'curated_paths') && $db->query('SELECT 1 FROM curated_paths WHERE published=1 LIMIT 1')->num_rows > 0;
        include __DIR__ . '/../Views/frontend/catalog.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        if ($mixed !== null) {
            // Publication can be revoked independently of book holdings.
            return $response->withHeader('Content-Type', 'text/html')
                ->withHeader('Cache-Control', 'private, no-store');
        }
        return $response
            ->withHeader('Content-Type', 'text/html')
            ->withHeader(\App\Support\LiteSpeedCache::MARKER_HEADER, 'catalog');
    }

    /** Public archive snippets, bounded and stripped of every non-display field. */
    private function collectArchiveResults(string $query): array
    {
        try { $results = \App\Support\Hooks::apply('frontend.catalog.archive_results', [], [mb_substr($query, 0, 200)]); }
        catch (\Throwable $e) { \App\Support\SecureLogger::error('Archive catalogue search failed: ' . $e->getMessage()); return []; }
        if (!is_array($results)) { return []; }
        return array_map(static fn(array $row): array => array_intersect_key($row, array_flip(['id', 'label', 'reference_code', 'url'])),
            array_slice(array_values(array_filter($results, 'is_array')), 0, 6));
    }

    public function catalogAPI(Request $request, Response $response, mysqli $db): Response
    {
        $params = $request->getQueryParams();

        // Parametri di paginazione
        $limit = 12;
        $page = max(1, (int)($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;

        // Filtri
        $filters = $this->getFilters($params);

        // The sidebar's "Search author…" box: the authors of the current
        // filters by name, without the page of books around them.
        if (($params['facet'] ?? '') === 'autori') {
            $name = $params['facet_q'] ?? '';
            $response->getBody()->write((string) json_encode(
                $this->authorFacet($db, $filters, is_string($name) ? trim($name) : ''),
                JSON_INVALID_UTF8_SUBSTITUTE
            ));
            return $response->withHeader('Content-Type', 'application/json')
                ->withHeader('Cache-Control', 'private, no-store');
        }

        $where_conditions = $this->buildWhereConditions($filters, $db);
        $query_params = $where_conditions['params'];
        $param_types = $where_conditions['types'];

        $searchTerm = trim((string) ($filters['search'] ?? ''));
        // Public projection only: the same snippets as the server-rendered catalogue.
        $archiveResults = mb_strlen($searchTerm) >= 3 ? $this->collectArchiveResults($searchTerm) : [];
        ob_start();
        include __DIR__ . '/../Views/frontend/partials/catalog-archive-results.php';
        $archiveHtml = (string) ob_get_clean();
        $visibility = $searchTerm !== ''
            ? \App\Support\BookVisibility::discoverable($db, 'l')
            : \App\Support\BookVisibility::catalogue($db, 'l');

        // Same one-row-per-book join shape as catalog(). g + gp cover the
        // hierarchy predicates; no unused grandparent/subgenre joins here.
        $base_query = "
            FROM libri l
            LEFT JOIN editori e ON l.editore_id = e.id
            LEFT JOIN generi g ON l.genere_id = g.id
            LEFT JOIN generi gp ON g.parent_id = gp.id
            WHERE l.deleted_at IS NULL AND " . $visibility . "
        ";

        if (!empty($where_conditions['conditions'])) {
            $base_query .= " AND " . implode(' AND ', $where_conditions['conditions']);
        }

        // The base joins are many-to-one, so COUNT(*) is exact without a
        // DISTINCT aggregation (same invariant as catalog()).
        $catalogCacheSuffix = md5(serialize($this->normalizeFiltersForCache($filters)));
        $count_query = "SELECT COUNT(*) as total " . $base_query;
        $countLoader = function () use ($db, $count_query, $param_types, $query_params) {
            $stmt_count = $db->prepare($count_query);
            if (!empty($query_params)) {
                $stmt_count->bind_param($param_types, ...$query_params);
            }
            $stmt_count->execute();
            $total_row = $stmt_count->get_result()->fetch_assoc();
            $stmt_count->close();
            return (int) ($total_row['total'] ?? 0);
        };
        $total_books = $this->rememberCatalogValue(
            $db,
            'catalog_count_' . $catalogCacheSuffix,
            $filters,
            $countLoader
        );
        $total_pages = ceil($total_books / $limit);

        // Query per i libri. Expose the principal author's surname as an
        // explicit column so buildOrderBy can reference an alias instead of
        // re-running the correlated subquery twice per row (once for the
        // NULLs-last predicate, once for the sort value).
        $books_query = "
            SELECT l.*,
                   " . $this->catalogAuthorSelect($db) . ",
                   e.nome AS editore,
                   g.nome AS genere
            " . $base_query . "
            " . $this->buildOrderBy($filters['sort']) . "
            LIMIT ? OFFSET ?
        ";

        // Listing rows: cached only for the bounded filter states (availability
        // fields stripped from the cached copy and merged back live per request).
        try {
            $mixed = (new \App\Services\UnifiedCatalogService($db))->page(
                $base_query, $this->catalogAuthorSelect($db), $param_types, $query_params,
                array_merge($filters, ['_books_only' => ($params['with_stats'] ?? '') === '1']), (int)$total_books, $limit, $offset
            );
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Unified catalogue unavailable', ['error' => $e->getMessage()]);
            $mixed = null;
        }
        $books = $mixed !== null ? $mixed['rows']
            : $this->loadCatalogPageRows($db, $books_query, $param_types, $query_params, $filters, $limit, $offset, $page);
        $total_articles = $mixed['articles'] ?? 0;
        $total_books = $mixed['total'] ?? $total_books;
        $total_pages = ceil($total_books / $limit);

        // Render only the books grid
        ob_start();
        include __DIR__ . '/../Views/frontend/catalog-grid.php';
        $html = ob_get_clean();

        // Get updated filter options based on current filters
        $filter_options = $this->getFilterOptions($db, $filters);
        // "All" removes only the loan-availability facet and includes articles.
        // Keep this live, outside the cached book-facet projection.
        if (($params['with_stats'] ?? '') !== '1') {
            try {
                $filter_options['availability_stats']['total'] += (new \App\Services\UnifiedCatalogService($db))
                    ->countArticles(array_replace($filters, ['disponibilita' => '']));
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error('Article facet count unavailable', ['error' => $e->getMessage()]);
            }
        }

        // Get hierarchical genre display for correct sidebar rendering
        $genre_display = $this->getDisplayGenres($db, $filter_options['generi'], (int)($filters['genere_id'] ?? 0));

        // Available-books count (same filter set, restricted to loanable copies)
        // so the home hero "Disponibili" stat can show a real number instead of
        // a placeholder emoji. Reuses the same bound params as the total count.
        //
        // FIX F001: this adds a sixth aggregate scan (5 LEFT JOINs) on top of the
        // total-count and books queries, yet ONLY the home hero consumes it (a
        // single loadStats() fetch). The live catalog search/filter path — which
        // hits this endpoint on every keystroke — used to pay for it and throw
        // the value away. Gate it behind an explicit `with_stats=1` flag so the
        // aggregate runs only when the caller actually needs the number.
        //
        // When the flag is absent the field stays null; home.php's JS falls back
        // to total_books, but only the search path (which never requests stats)
        // ever sees that fallback. When the flag IS passed, database failures are
        // logged and cached as 0 so the same failing aggregate is not retried on
        // every request until the short cache entry expires.
        $available_books = null;
        if (($params['with_stats'] ?? '') === '1') {
            $availabilityLoader = function () use ($db, $base_query, $param_types, $query_params) {
                $available_stmt = $db->prepare("SELECT COUNT(*) as total " . $base_query . " AND l.copie_disponibili > 0");
                if ($available_stmt === false) {
                    \App\Support\SecureLogger::error('Available-books count prepare failed', ['db_error' => $db->error]);
                    return 0;
                }
                $available_books = 0;
                if (!empty($query_params)) {
                    $available_stmt->bind_param($param_types, ...$query_params);
                }
                if (!$available_stmt->execute()) {
                    \App\Support\SecureLogger::error('Available-books count execute failed', ['db_error' => $available_stmt->error]);
                } else {
                    $available_result = $available_stmt->get_result();
                    if ($available_result === false) {
                        \App\Support\SecureLogger::error('Available-books count get_result failed', ['db_error' => $available_stmt->error]);
                    } else {
                        $available_row = $available_result->fetch_assoc();
                        $available_books = (int) ($available_row['total'] ?? 0);
                    }
                }
                $available_stmt->close();
                return $available_books;
            };
            $available_books = $this->rememberCatalogValue(
                $db,
                'catalog_avail_' . $catalogCacheSuffix,
                $filters,
                $availabilityLoader
            );
        }

        $data = [
            'html' => $html,
            'archive_html' => $archiveHtml,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $total_pages,
                'total_books' => $total_books,
                'total_articles' => $total_articles,
                'available_books' => $available_books,
                'start' => $offset + 1,
                'end' => min($offset + $limit, $total_books)
            ],
            'filter_options' => $filter_options,
            'genre_display' => $genre_display
        ];

        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Public, no-store batch endpoint used to hydrate availability fragments in
     * LiteSpeed-cached HTML. It exposes only the same counts/status already
     * visible on public catalog cards and caps input to prevent query abuse.
     */
    public function edgeAvailability(Request $request, Response $response, mysqli $db): Response
    {
        $raw = (string) ($request->getQueryParams()['ids'] ?? '');
        $withStats = (string) ($request->getQueryParams()['stats'] ?? '') === '1';
        if (($raw === '' && !$withStats) || ($raw !== '' && preg_match('/^\d+(?:,\d+){0,99}$/D', $raw) !== 1)) {
            $response->getBody()->write((string) json_encode(['success' => false, 'message' => 'invalid_ids']));
            return $response
                ->withStatus(400)
                ->withHeader('Content-Type', 'application/json; charset=UTF-8')
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-LiteSpeed-Cache-Control', 'no-cache');
        }

        $ids = $raw === '' ? [] : array_values(array_unique(array_map('intval', explode(',', $raw))));
        $live = $this->fetchLiveAvailability($db, $ids);
        if ($live === null) {
            $response->getBody()->write((string) json_encode(['success' => false, 'message' => 'availability_unavailable']));
            return $response
                ->withStatus(503)
                ->withHeader('Content-Type', 'application/json; charset=UTF-8')
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Retry-After', '30')
                ->withHeader('X-LiteSpeed-Cache-Control', 'no-cache');
        }

        // Owned copies and the reason some are not circulating, so the hydrated
        // counter says what the server-rendered one says (#426).
        $holdingsById = \App\Support\CopyHoldings::forBooks($db, array_map('intval', array_keys($live)));
        $books = [];
        foreach ($live as $id => $row) {
            $holdings = $holdingsById[(int) $id] ?? null;
            $publishedTotal = \App\Support\CopyHoldings::publishedTotal($holdings, (int) $row['copie_totali']);
            $available = $row['copie_disponibili'] > 0;
            $state = $available ? 'available' : match ((string) $row['stato']) {
                'prenotato' => 'reserved',
                'prestato' => 'borrowed',
                default => 'unavailable',
            };
            $label = match ($state) {
                'available' => __('Disponibile'),
                'reserved' => __('Prenotato'),
                'borrowed' => __('In prestito'),
                default => __('Non disponibile'),
            };
            $books[(string) $id] = [
                'available' => $available,
                'copies_available' => $row['copie_disponibili'],
                // copies_total keeps its meaning (copies in circulation, the
                // lending capacity); copies_owned is what the page publishes.
                'copies_total' => $row['copie_totali'],
                'copies_owned' => $publishedTotal,
                'copies_out_of_circulation' => $holdings['out'] ?? 0,
                'count_label' => $row['copie_disponibili'] . ' / ' . $publishedTotal,
                'count_note' => \App\Support\CopyHoldings::outOfCirculationNote($holdings) === ''
                    ? ''
                    : __('Copie non in circolazione') . ' — ' . \App\Support\CopyHoldings::outOfCirculationNote($holdings),
                'state' => $state,
                'label' => $label,
                'detail_label' => $available
                    ? ($publishedTotal > 1
                        ? $row['copie_disponibili'] . '/' . $publishedTotal . ' ' . __('Disponibili')
                        : __('Disponibile'))
                    : __('Non disponibile oggi'),
                'reservable' => !($publishedTotal > 0 && (int) $row['copie_totali'] === 0),
                'action_label' => $available
                    ? __('Richiedi Prestito')
                    : (($publishedTotal > 0 && (int) $row['copie_totali'] === 0)
                        ? __('Momentaneamente non prenotabile')
                        : __('Prenota Quando Disponibile')),
            ];
        }

        $payload = ['success' => true, 'books' => $books];
        if ($withStats) {
            try {
                // This endpoint is deliberately no-store at HTTP level, but the
                // aggregate itself may be shared briefly across workers. The
                // home_ namespace is bumped by availability/content write paths,
                // so changes invalidate it immediately instead of waiting for TTL.
                $stats = QueryCache::remember(
                    'home_edge_availability_stats',
                    static function () use ($db): array {
                        $statsResult = $db->query(
                            'SELECT COUNT(*) AS total_books, '
                            . 'COALESCE(SUM(copie_disponibili > 0), 0) AS available_books '
                            . 'FROM libri WHERE deleted_at IS NULL AND ' . \App\Support\BookVisibility::catalogue($db)
                        );
                        if ($statsResult === false) {
                            throw new \RuntimeException('availability stats query returned false: ' . $db->error);
                        }
                        $row = $statsResult->fetch_assoc() ?: [];
                        return [
                            'total_books' => (int) ($row['total_books'] ?? 0),
                            'available_books' => (int) ($row['available_books'] ?? 0),
                        ];
                    },
                    30
                );
                $payload['stats'] = [
                    'total_books' => (int) ($stats['total_books'] ?? 0),
                    'available_books' => (int) ($stats['available_books'] ?? 0),
                ];
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error('FrontendController: live availability stats failed', [
                    'error' => $e->getMessage(),
                ]);
                $response->getBody()->write((string) json_encode(['success' => false, 'message' => 'availability_unavailable']));
                return $response
                    ->withStatus(503)
                    ->withHeader('Content-Type', 'application/json; charset=UTF-8')
                    ->withHeader('Cache-Control', 'no-store, private')
                    ->withHeader('Retry-After', '30')
                    ->withHeader('X-LiteSpeed-Cache-Control', 'no-cache');
            }
        }

        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-LiteSpeed-Cache-Control', 'no-cache');
    }

    /**
     * The book as a RIS file (#412), from the same data as the Cite dialog.
     * Visibility is the detail page's: a soft-deleted or unknown book is a 404.
     */
    public function bookCitationRis(Request $request, Response $response, mysqli $db, int $bookId): Response
    {
        $live = $this->fetchLiveAvailability($db, [$bookId]);
        if (!is_array($live) || !isset($live[$bookId])) {
            return $response->withStatus(404);
        }
        // The same cached DTO as the book page (same key, same TTL): the link
        // sits on every public book page, so crawlers fetch it as often.
        $detail = \App\Support\QueryCache::remember(
            'book_detail_' . \App\Support\I18n::getLocale() . '_' . $bookId,
            fn(): ?array => $this->buildBookDetailStatic($db, $bookId),
            300
        );
        if (!is_array($detail) || !isset($detail['book'])) {
            return $response->withStatus(404);
        }
        $book = $detail['book'];
        $book['id'] = $bookId;
        $recordUrl = absoluteUrl(book_url([
            'id' => $bookId,
            'titolo' => $book['titolo'] ?? '',
            'autore_principale' => $book['autore_principale'] ?? '',
            'autori' => $book['autore_principale'] ?? '',
        ]));
        $citeInput = \App\Support\BookCitation::input($book, $detail['authors']);
        $body = \App\Support\BookCitation::ris($citeInput, $book, $recordUrl, (string) ConfigStore::get('app.name', 'Pinakes'));
        $response->getBody()->write($body);
        $filePrefix = ($citeInput['type'] ?? 'book') === 'film' ? 'film' : 'book';
        return $response
            ->withHeader('Content-Type', 'application/x-research-info-systems; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filePrefix . '-' . $bookId . '.ris"')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Render the public book-detail page, loading the book with its authors,
     * publishers (issue #143), series, reviews and related volumes.
     */
    public function bookDetail(Request $request, Response $response, mysqli $db): Response
    {
        $params = $request->getQueryParams();

        // Verifica che l'ID sia presente e valido
        if (!isset($params['id']) || !is_numeric($params['id'])) {
            return $this->render404($response);
        }

        $book_id = (int)$params['id'];

        // Static book-detail DTO (issue #387 step 4): the book row, its
        // authors, publishers, series and related volumes are identical for
        // every visitor and change only through admin write paths that all
        // funnel into ContentCache::booksChanged() → 'book_detail_' generation
        // bump. Live availability (copie_disponibili/copie_totali/stato) is
        // deliberately EXCLUDED from the cached payload and re-read from the
        // database on every request further below: a stale availability number
        // is a user-facing correctness bug (double-loan), a stale title is not.
        $locale = \App\Support\I18n::getLocale();

        // Live availability is read FIRST — it is also the soft-delete-aware proof
        // that the book exists. Reading it before remember() means an unknown id
        // never creates a cache entry (bounded, mirrors hasBoundedCatalogCacheKey);
        // a raw scan of nonexistent ids cannot grow storage/cache. Reused below.
        $liveBook = $this->fetchLiveAvailability($db, [$book_id]);
        if ($liveBook === null) {
            return $this->renderAvailabilityUnavailable($response);
        }
        if (!isset($liveBook[$book_id])) {
            return $this->render404($response);
        }

        $detail = \App\Support\QueryCache::remember(
            'book_detail_' . $locale . '_' . $book_id,
            function () use ($db, $book_id): ?array {
                return $this->buildBookDetailStatic($db, $book_id);
            },
            300
        );

        // Defence in depth: a soft-delete racing between the live read above and
        // the DTO build yields null (remember() treats null as a miss — never
        // negatively cached).
        if (!is_array($detail) || !isset($detail['book'])) {
            return $this->render404($response);
        }

        $book = $detail['book'];
        $authors = $detail['authors'];
        $seriesBooks = $detail['seriesBooks'];
        // A page cached by the previous version has no such key.
        $setBooks = $detail['setBooks'] ?? [];
        $related_books = $detail['related_books'];

        // Older cached entries carry only the primary series.
        $collana = trim((string) ($book['collana'] ?? ''));

        $specialist = \App\Support\MediaDetails::read($db, $book_id, true, $book['tipo_media'] ?? null);
        $journalAvailable = !empty($_SESSION['user']['id']) && \App\Support\SchemaInfo::hasTable($db, 'reader_journal');
        $seriesGroups = $detail['seriesGroups'] ?? ($seriesBooks ? [$collana => $seriesBooks] : []);

        // Ensure canonical URL structure (author slug + book slug + ID)
        $canonicalPath = book_url([
            'id' => $book_id,
            'titolo' => $book['titolo'] ?? '',
            'autore_principale' => $book['autore_principale'] ?? '',
            'autori' => $book['autore_principale'] ?? '',
        ]);
        $currentPath = '/' . ltrim($request->getUri()->getPath(), '/');
        if ($currentPath !== $canonicalPath) {
            $queryString = $request->getUri()->getQuery();
            if (!empty($queryString)) {
                $canonicalPath .= '?' . $queryString;
            }

            return $response->withHeader('Location', $canonicalPath)->withStatus(301);
        }

        // LIVE availability merge — NEVER served from cache. The book's own
        // availability was already read above ($liveBook); here we only refresh
        // the related volumes (one indexed primary-key lookup), reusing $liveBook
        // for the book itself rather than querying it twice.
        $relatedIds = array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $related_books);
        $liveRelated = $relatedIds !== [] ? $this->fetchLiveAvailability($db, $relatedIds) : [];
        $book = array_merge($book, $liveBook[$book_id]);
        if ($liveRelated === null) {
            // The main book's availability is known, so keep rendering the
            // page. Preserve static related-volume metadata, but do not invent
            // availability values for it while the second live query is down.
            $freshRelated = $related_books;
        } else {
            $freshRelated = [];
            foreach ($related_books as $row) {
                $rowId = (int) ($row['id'] ?? 0);
                if (!isset($liveRelated[$rowId])) {
                    continue; // soft-deleted since the DTO was cached
                }
                $freshRelated[] = array_merge($row, $liveRelated[$rowId]);
            }
        }
        $related_books = $freshRelated;

        // Approved reviews + statistics: cached per book ('book_reviews_'
        // namespace), invalidated on moderation (approve/reject/delete →
        // ContentCache::reviewsChanged()). New reviews are 'pendente' and
        // never publicly visible, so submission does not need to invalidate.
        $reviewsBlock = \App\Support\QueryCache::remember(
            'book_reviews_' . $locale . '_' . $book_id,
            static function () use ($db, $book_id): array {
                $recensioniRepo = new RecensioniRepository($db);
                return [
                    'reviews' => $recensioniRepo->getApprovedReviewsForBook($book_id),
                    'stats' => $recensioniRepo->getReviewStats($book_id),
                ];
            },
            300
        );
        $reviews = is_array($reviewsBlock['reviews'] ?? null) ? $reviewsBlock['reviews'] : [];
        $reviewStats = is_array($reviewsBlock['stats'] ?? null) ? $reviewsBlock['stats'] : [
            'total_reviews' => 0,
            'average_rating' => 0,
            'one_star' => 0,
            'two_star' => 0,
            'three_star' => 0,
            'four_star' => 0,
            'five_star' => 0,
        ];

        // Social sharing
        $sharingProviders = array_values(array_filter(array_map('trim', explode(',', (string) ConfigStore::get('sharing.enabled_providers', '')))));
        $shareUrl = absoluteUrl($canonicalPath);
        $shareTitle = $book['titolo'] ?? '';

        // Keep the public request calendar aligned with the server-side default
        // used when end_date is omitted. The reservation endpoint caps that
        // default to max_loan_duration_days, so expose the same effective value
        // to the view instead of hardcoding one calendar month in JavaScript.
        $loanSettings = new \App\Models\SettingsRepository($db);
        $circulation = new \App\Services\CirculationPolicy($db, $loanSettings);
        // The viewer's circulation rules for this title (default patron type
        // when anonymous): consultation-only material shows no request button,
        // a patron type without reservations no "reserve when available".
        $viewerPolicy = $circulation->forViewer(
            !empty($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null,
            $book_id
        );
        $consultationOnly = !$viewerPolicy->loanable;
        $viewerReservationsEnabled = $viewerPolicy->user->reservationsEnabled;
        $maxRequestDays = $viewerPolicy->maxRequestDays;
        $defaultRequestLoanDays = $viewerPolicy->requestDurationDays();
        // Days to collect a booked loan once it starts: the scheduled-loan
        // message names them instead of a vague "when the date approaches".
        $pickupExpiryDays = max(1, (int) ($loanSettings->get('loans', 'pickup_expiry_days', '3') ?? 3));
        // After a non-JS request the alert names the days of the loan just
        // booked: the pickup window never runs past the end of the loan, so a
        // short loan has fewer days than the setting (as in the emails).
        $scheduledPickupDays = $pickupExpiryDays;
        $requestedLoanRaw = $_GET['loan_id'] ?? '';
        $requestedLoanId = is_string($requestedLoanRaw) && preg_match('/^[1-9][0-9]{0,9}$/', $requestedLoanRaw) === 1 ? (int) $requestedLoanRaw : 0;
        $viewerId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($requestedLoanId > 0 && $viewerId > 0) {
            $loanStmt = $db->prepare('SELECT data_prestito, data_scadenza FROM prestiti WHERE id = ? AND utente_id = ? AND libro_id = ?');
            if ($loanStmt) {
                $loanStmt->bind_param('iii', $requestedLoanId, $viewerId, $book_id);
                $loanStmt->execute();
                $requestedLoan = $loanStmt->get_result()->fetch_assoc();
                $loanStmt->close();
                if ($requestedLoan && !empty($requestedLoan['data_prestito']) && !empty($requestedLoan['data_scadenza'])) {
                    try {
                        $loanDays = (int) (new \DateTimeImmutable(substr((string) $requestedLoan['data_prestito'], 0, 10)))
                            ->diff(new \DateTimeImmutable(substr((string) $requestedLoan['data_scadenza'], 0, 10)))->days;
                        $scheduledPickupDays = min($pickupExpiryDays, $loanDays);
                    } catch (\Throwable) {
                    }
                }
            }
        }

        // Check whether the BIBFRAME Linked Data plugin is active.
        // Done before template include so the view can use $bibframePluginActive.
        // Uses PluginManager::isActive() which caches per-process — the raw
        // `SELECT 1 FROM plugins ...` here used to run on every render of the
        // book-detail page (hottest catalog URL), including anonymous crawls.
        $bibframePluginActive = false;
        if ($this->container !== null && $this->container->has('pluginManager')) {
            try {
                /** @var \App\Support\PluginManager $pluginManager */
                $pluginManager = $this->container->get('pluginManager');
                $bibframePluginActive = $pluginManager->isActive('bibframe-linked-data');
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::warning('FrontendController: pluginManager lookup failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Render template
        $container = $this->container;
        // What the library owns, separate from what it can lend today (#426).
        $bookHoldings = \App\Support\CopyHoldings::forBook($db, (int) ($book['id'] ?? 0));
        ob_start();
        include __DIR__ . '/../Views/frontend/book-detail.php';
        $content = ob_get_clean();

        // FAIR Signposting (RFC 9264) — machine-discoverable link relations
        $bookArr  = $book;
        $tipoRes  = \App\Support\MediaLabels::resolveTipoMedia(
            isset($bookArr['formato'])    && is_string($bookArr['formato'])    ? $bookArr['formato']    : null,
            isset($bookArr['tipo_media']) && is_string($bookArr['tipo_media']) ? $bookArr['tipo_media'] : null
        );

        $signLinks = [
            '<https://schema.org/' . \App\Support\MediaLabels::schemaOrgType($tipoRes) . '>; rel="type"',
        ];
        if ($bibframePluginActive) {
            $bibframeBookPath = str_replace('{id}', (string) $book_id, RouteTranslator::route('bibframe.book'));
            array_unshift($signLinks, '<' . absoluteUrl($bibframeBookPath) . '>; rel="describedby"; type="application/ld+json"');
        }
        $primaryAuthor = $authors[0] ?? null;
        if (is_array($primaryAuthor)) {
            $viafUri = '';
            if (!empty($primaryAuthor['viaf_uri']) && is_string($primaryAuthor['viaf_uri'])) {
                $viafUri = $primaryAuthor['viaf_uri'];
            } elseif (!empty($primaryAuthor['viaf_id']) && is_string($primaryAuthor['viaf_id'])) {
                $viafUri = 'https://viaf.org/viaf/' . rawurlencode($primaryAuthor['viaf_id']);
            }
            if ($viafUri !== '' && filter_var($viafUri, FILTER_VALIDATE_URL) !== false
                && preg_match('/^https?:\/\//', $viafUri)
                && strpbrk($viafUri, "<>,\r\n") === false) {
                $signLinks[] = '<' . $viafUri . '>; rel="author"';
            }
        }

        $response->getBody()->write($content);
        return $response
            ->withHeader('Content-Type', 'text/html')
            ->withHeader('Link', implode(', ', $signLinks))
            ->withHeader(\App\Support\LiteSpeedCache::MARKER_HEADER, 'book:' . $book_id);
    }

    /**
     * Fields whose value depends on live circulation state. They are stripped
     * from every cached payload and re-read from the database at request time
     * (fetchLiveAvailability), so a warm cache can never serve a stale
     * availability number.
     */
    private const LIVE_AVAILABILITY_FIELDS = ['copie_disponibili', 'copie_totali', 'stato'];

    /**
     * Columns fetched by l.* that must never enter a shared public cache.
     * search_index is a potentially large denormalized MEDIUMTEXT used only by
     * SQL; the remaining LibraryThing fields are explicitly private in the
     * frontend and may contain patron identity or loan dates.
     */
    private const SHARED_CACHE_EXCLUDED_FIELDS = [
        'search_index',
        'private_comment',
        'lending_patron',
        'lending_status',
        'lending_start',
        'lending_end',
    ];

    /**
     * Highest catalog page number eligible for the page-rows cache. Together
     * with hasBoundedCatalogCacheKey() this keeps the cached key space finite
     * (locale × 4 availability states × 6 sorts × N pages); deeper pages are
     * request-controlled long-tail traffic and always hit the database.
     */
    private const CATALOG_PAGE_CACHE_MAX_PAGE = 10;

    /**
     * Build the visitor-independent portion of the book-detail page: the book
     * row (WITHOUT the live availability fields), its authors, publishers
     * (issue #143), same-series volumes and related volumes (also stripped of
     * availability). Returns null when the book does not exist or is
     * soft-deleted — callers must treat that as a 404.
     *
     * Cached by bookDetail() under the 'book_detail_' namespace; every book
     * metadata write path (create/edit/soft-delete, author/publisher/genre/
     * series mutations and imports) funnels into ContentCache::booksChanged(),
     * which bumps that generation. Availability-only recomputes use
     * availabilityChanged() and intentionally leave this static DTO warm.
     *
     * @return array{book: array<string, mixed>, authors: array<int, array<string, mixed>>,
     *               seriesBooks: array<int, array<string, mixed>>,
     *               seriesGroups?: array<array-key, array<int, array<string, mixed>>>,
     *               setBooks?: list<array<string, mixed>>,
     *               related_books: array<int, array<string, mixed>>}|null
     */
    private function buildBookDetailStatic(mysqli $db, int $book_id): ?array
    {
        // Query per recuperare i dettagli completi del libro con gerarchia generi.
        // The ORDER BY picks autore_principale, i.e. the author slug of the
        // canonical URL: first principal author in credit order, then by id.
        // It must match ResourceSyncPlugin::primaryAuthorSelect() and the
        // catalogue author projection, or their links get a 301.
        $query = "
            SELECT l.*,
                   a.nome AS autore_principale,
                   g.nome AS genere,
                   gp.id AS genere_parent_id_resolved,
                   gp.nome AS genere_parent,
                   gpp.id AS genere_grandparent_id,
                   gpp.nome AS genere_grandparent,
                   sg.nome AS sottogenere,
                   e.nome AS editore
            FROM libri l
            LEFT JOIN libri_autori la ON l.id = la.libro_id AND la.ruolo = 'principale'
            LEFT JOIN autori a ON la.autore_id = a.id
            LEFT JOIN generi g ON l.genere_id = g.id
            LEFT JOIN generi gp ON g.parent_id = gp.id
            LEFT JOIN generi gpp ON gp.parent_id = gpp.id
            LEFT JOIN generi sg ON l.sottogenere_id = sg.id
            LEFT JOIN editori e ON l.editore_id = e.id
            WHERE l.id = ? AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::discoverable($db, 'l') . "
            ORDER BY COALESCE(la.ordine_credito, 2147483647), la.autore_id
            LIMIT 1
        ";

        $stmt = $db->prepare($query);
        $stmt->bind_param("i", $book_id);
        $stmt->execute();
        $result = $stmt->get_result();

        if (!$result || $result->num_rows == 0) {
            $stmt->close();
            return null;
        }

        $book = $result->fetch_assoc();
        $stmt->close();

        // Query per ottenere tutti gli autori del libro
        $query_authors = "
            SELECT a.*, la.ruolo
            FROM autori a
            JOIN libri_autori la ON a.id = la.autore_id
            WHERE la.libro_id = ?
            ORDER BY
                CASE la.ruolo
                    WHEN 'principale' THEN 1
                    WHEN 'co-autore' THEN 2
                    WHEN 'traduttore' THEN 3
                    WHEN 'illustratore' THEN 4
                    WHEN 'curatore' THEN 5
                    WHEN 'colorista' THEN 6
                    ELSE 7
                END
        ";

        $stmt_authors = $db->prepare($query_authors);
        $stmt_authors->bind_param("i", $book_id);
        $stmt_authors->execute();
        $result_authors = $stmt_authors->get_result();

        $authors = [];
        while ($author = $result_authors->fetch_assoc()) {
            $authors[] = $author;
        }
        $stmt_authors->close();

        // Publishers (issue #143): full ordered list for multi-publisher books.
        // Falls back to the single primary publisher for pre-#143 data.
        $book['editori'] = [];
        $stmtPub = $db->prepare(
            'SELECT e.id, e.nome FROM libri_editori le JOIN editori e ON le.editore_id = e.id WHERE le.libro_id = ? ORDER BY le.ordine, e.nome'
        );
        if ($stmtPub) {
            $stmtPub->bind_param('i', $book_id);
            $stmtPub->execute();
            $resPub = $stmtPub->get_result();
            while ($pub = $resPub->fetch_assoc()) {
                $book['editori'][] = $pub;
            }
            $stmtPub->close();
        }
        if ($book['editori'] === [] && !empty($book['editore'])) {
            $book['editori'][] = ['id' => (int) ($book['editore_id'] ?? 0), 'nome' => (string) $book['editore']];
        }

        // Other volumes in the same series (collana)
        $seriesBooks = [];
        $collana = trim((string) ($book['collana'] ?? ''));
        $seriesGroups = [];
        $repo = new \App\Models\SeriesRepository($db);
        $names = array_column($repo->getBookMemberships($book_id), 'nome');
        if ($collana !== '') {
            array_unshift($names, $collana);
        }
        $names = array_values(array_unique($names));
        if ($names !== []) {
            // Unite legacy membership with the explicit links. Each group uses
            // its own volume number, even when the title belongs to two cycles.
            $marks = implode(',', array_fill(0, count($names), '?'));
            $source = "SELECT id AS libro_id, collana AS nome, numero_serie, 0 AS priority
                       FROM libri WHERE deleted_at IS NULL AND collana IN ($marks)";
            $args = $names;
            if ($repo->supportsMemberships()) {
                $source .= " UNION ALL SELECT lc.libro_id, c.nome, lc.numero_serie, 1
                            FROM libri_collane lc JOIN collane c ON c.id = lc.collana_id
                            WHERE c.nome IN ($marks)";
                $args = array_merge($args, $names);
            }
            $stmtSeries = $db->prepare("
                SELECT l.id, l.titolo, m.numero_serie, m.nome AS series_name, l.copertina_url,
                       (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                        WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore_principale,
                       (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                        WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore_principale_nome
                FROM libri l JOIN ($source) m ON m.libro_id = l.id
                WHERE l.id != ? AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                ORDER BY m.priority DESC, l.titolo, l.id
            ");
            if ($stmtSeries) {
                $args[] = $book_id;
                $stmtSeries->execute($args);
                $resSeries = $stmtSeries->get_result();
                while ($row = $resSeries->fetch_assoc()) {
                    $seriesGroups[$row['series_name']][$row['id']] ??= $row;
                }
                $stmtSeries->close();
                foreach ($seriesGroups as &$volumes) {
                    usort($volumes, static function (array $a, array $b): int {
                        $left = trim((string) $a['numero_serie']);
                        $right = trim((string) $b['numero_serie']);
                        return ($left === '') <=> ($right === '') ?: strnatcasecmp($left, $right) ?: strcasecmp($a['titolo'], $b['titolo']);
                    });
                    foreach ($volumes as $volume) {
                        $seriesBooks[$volume['id']] = $volume;
                    }
                }
                unset($volumes);
                $seriesBooks = array_values($seriesBooks);
            } else {
                \App\Support\SecureLogger::warning('FrontendController: series query prepare failed', ['db_error' => $db->error]);
            }
        }

        // Other volumes sold under the same ISBN (#427), without those the
        // series section already lists
        $inSeries = array_map('intval', array_column($seriesBooks, 'id'));
        $setBooks = array_values(array_filter(
            \App\Support\SharedIsbn::setOf($db, $book, true)['others'],
            static fn (array $row): bool => !in_array((int) $row['id'], $inSeries, true)
        ));

        // Get related books (pass seriesBooks to avoid duplicate collana query)
        $related_books = $this->getRelatedBooks($db, $book_id, $book, $authors, $seriesBooks);

        return [
            'book' => $this->stripSharedCacheFields($book),
            'authors' => $authors,
            'seriesBooks' => $seriesBooks,
            'seriesGroups' => $seriesGroups,
            'setBooks' => $setBooks,
            'related_books' => array_map(
                fn (array $row): array => $this->stripSharedCacheFields($row),
                $related_books
            ),
        ];
    }

    /**
     * Remove the live availability fields from a row destined for the cache.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function stripSharedCacheFields(array $row): array
    {
        foreach (self::LIVE_AVAILABILITY_FIELDS as $field) {
            unset($row[$field]);
        }
        foreach (self::SHARED_CACHE_EXCLUDED_FIELDS as $field) {
            unset($row[$field]);
        }

        return $row;
    }

    /**
     * Read the CURRENT availability of the given books straight from the
     * database (soft-delete aware). This is the only source of the
     * copie_disponibili/copie_totali/stato values the frontend renders — by
     * design it runs on every request and is never cached.
     *
     * is_desiderata travels with it for the same reason: DataIntegrity clears
     * the flag the moment a copy is created, and availabilityChanged() does
     * NOT bump the 'book_detail_' generation, so the cached DTO would keep
     * advertising a book as wanted after the donation arrived.
     *
     * @param array<int, int> $ids
     * @return array<int, array{copie_disponibili: int, copie_totali: int, stato: mixed, is_desiderata: int}>|null
     *         null means the live query failed; an empty array is a successful
     *         query that found no active books.
     */
    private function fetchLiveAvailability(mysqli $db, array $ids): ?array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = null;

        try {
            $wantedColumn = \App\Support\BookVisibility::hasDesiderata($db) ? 'is_desiderata' : '0';
            $stmt = $db->prepare(
                "SELECT id, copie_disponibili, copie_totali, stato, {$wantedColumn} AS is_desiderata FROM libri WHERE id IN ({$placeholders}) AND deleted_at IS NULL AND " . \App\Support\BookVisibility::discoverable($db) . ""
            );
            if ($stmt === false) {
                throw new \RuntimeException('mysqli::prepare returned false: ' . $db->error);
            }

            $types = str_repeat('i', count($ids));
            if (!$stmt->bind_param($types, ...$ids)) {
                throw new \RuntimeException('mysqli_stmt::bind_param returned false: ' . $stmt->error);
            }
            if (!$stmt->execute()) {
                throw new \RuntimeException('mysqli_stmt::execute returned false: ' . $stmt->error);
            }
            $result = $stmt->get_result();
            if ($result === false) {
                throw new \RuntimeException('mysqli_stmt::get_result returned false: ' . $stmt->error);
            }

            $live = [];
            while ($row = $result->fetch_assoc()) {
                $live[(int) $row['id']] = [
                    'copie_disponibili' => (int) $row['copie_disponibili'],
                    'copie_totali' => (int) $row['copie_totali'],
                    'stato' => $row['stato'],
                    'is_desiderata' => (int) ($row['is_desiderata'] ?? 0),
                ];
            }

            return $live;
        } catch (\Throwable $e) {
            // This query protects the correctness of every public availability
            // indicator. Keep a DB outage distinct from a successful no-row
            // result: detail returns a retryable 503, while catalog keeps its
            // cached rows instead of incorrectly rendering an empty grid.
            \App\Support\SecureLogger::error('FrontendController: live availability query failed', [
                'error' => $e->getMessage(),
            ]);
            return null;
        } finally {
            if ($stmt instanceof \mysqli_stmt) {
                $stmt->close();
            }
        }
    }

    /**
     * Merge fresh availability into cached listing rows, dropping rows whose
     * book was soft-deleted after the cache entry was written (defence in
     * depth on top of the booksChanged() generation bump).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function mergeLiveAvailability(mysqli $db, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $live = $this->fetchLiveAvailability($db, array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows));
        if ($live === null) {
            // The availability query failed. The cached rows have their
            // availability stripped, so returning them as-is would render every
            // book as "Non disponibile" (zero copies). Flag them instead so the
            // grid shows the neutral "Verifica disponibilità" badge, which the
            // client hydrates from the live batch endpoint.
            return array_map(static function (array $row): array {
                $row['_availability_unknown'] = true;
                return $row;
            }, $rows);
        }

        $fresh = [];
        foreach ($rows as $row) {
            $rowId = (int) ($row['id'] ?? 0);
            if (!isset($live[$rowId])) {
                continue;
            }
            $fresh[] = array_merge($row, $live[$rowId]);
        }

        return $fresh;
    }

    /**
     * Load one page of catalog listing rows. For the finite, high-traffic
     * bounded filter states (same bounding as the facets cache, plus a page
     * cap and the canonicalized sort) the rows are cached WITHOUT their live
     * availability fields, which are merged back fresh on every request.
     * Unbounded states (free text, ids, years, deep pages) always query.
     *
     * @param array<int, mixed> $query_params
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function loadCatalogPageRows(
        mysqli $db,
        string $books_query,
        string $param_types,
        array $query_params,
        array $filters,
        int $limit,
        int $offset,
        int $page
    ): array {
        $fetch = static function () use ($db, $books_query, $param_types, $query_params, $limit, $offset): array {
            $stmt_books = $db->prepare($books_query);
            $final_params = array_merge($query_params, [$limit, $offset]);
            $final_types = $param_types . 'ii';
            $stmt_books->bind_param($final_types, ...$final_params);
            $stmt_books->execute();
            $books_result = $stmt_books->get_result();

            $books = [];
            while ($book = $books_result->fetch_assoc()) {
                $books[] = $book;
            }
            $stmt_books->close();

            return $books;
        };

        if (!$this->hasBoundedCatalogCacheKey($filters) || $page < 1 || $page > self::CATALOG_PAGE_CACHE_MAX_PAGE) {
            return $fetch();
        }

        // Key: locale + bounded filter signature + canonical sort + page. The
        // sort goes through buildOrderBy() so arbitrary request strings
        // collapse onto the six real orderings instead of fragmenting keys.
        $cacheKey = 'catalog_page_' . \App\Support\I18n::getLocale() . '_' . md5(serialize([
            $this->normalizeFiltersForCache($filters),
            $this->buildOrderBy((string) ($filters['sort'] ?? 'newest')),
            $page,
            $limit,
        ]));

        $rows = \App\Support\QueryCache::remember($cacheKey, function () use ($fetch): array {
            // Live availability never enters the cache (hard rule): strip it
            // here, mergeLiveAvailability() re-reads it per request.
            return array_map(
                fn (array $row): array => $this->stripSharedCacheFields($row),
                $fetch()
            );
        }, 120);

        if (!is_array($rows)) {
            return $fetch();
        }

        return $this->mergeLiveAvailability($db, $rows);
    }

    private function renderAvailabilityUnavailable(Response $response): Response
    {
        ob_start();
        include __DIR__ . '/../Views/errors/500.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response
            ->withHeader('Content-Type', 'text/html')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Retry-After', '30')
            ->withStatus(503);
    }

    private function render404(Response $response): Response
    {
        ob_start();
        include __DIR__ . '/../Views/errors/404.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response->withHeader('Content-Type', 'text/html')->withStatus(404);
    }

    /**
     * Ask the plugins whether the searched term also exists in a corpus the
     * core catalogue cannot see, and return the (validated) links to show.
     *
     * CONTRACT — filter `search.external_suggestions`
     * ----------------------------------------------
     * Registration (plugin.json hook or Hooks::add):
     *     hook_name = 'search.external_suggestions'
     *     callback  = fn(array $suggestions, string $term): array
     *
     * The listener receives the suggestions collected so far (an empty array
     * for the first listener) plus the raw, trimmed search term, and MUST
     * return an array of the same shape — appending its own entries rather
     * than replacing the array. Each suggestion is:
     *
     *     'label' string  REQUIRED. Human-readable, already translated by the
     *                     plugin in the visitor's locale, e.g.
     *                     "Emeroteca (3 testate)". Plain text: the core
     *                     escapes it, HTML is not interpreted. Max 160 chars.
     *     'url'   string  REQUIRED. Same-origin path starting with "/", e.g.
     *                     "/emeroteca?q=rivista". Absolute URLs and any other
     *                     scheme (javascript:, data:, //host) are rejected.
     *     'items' array   OPTIONAL. The matches themselves, so the visitor
     *                     reads the answer instead of a second search to run:
     *                     each entry is ['label' => …, 'url' => …, 'meta' => …]
     *                     with label/url validated exactly like the two above
     *                     and 'meta' an optional plain-text detail line
     *                     (authors, dates, pages). At most 5 are kept.
     *     'total' int     OPTIONAL. How many matches exist in the plugin's
     *                     corpus, which is what makes "showing 5 of 23"
     *                     honest. Ignored when lower than the item count.
     *
     * A listener that returns only label+url keeps working unchanged: items
     * and total are additive, and a suggestion without items renders as the
     * plain section link it has always been.
     *
     * The listener MUST NOT return a suggestion when it has no match: the core
     * renders nothing when the array is empty, which is the whole point of the
     * hint (it appears both when the catalogue found nothing and when it found
     * something but the plugin also has matches).
     *
     * Robustness: a listener that throws or returns garbage never breaks the
     * catalogue page — the hint is simply not rendered. At most 5 suggestions
     * are displayed.
     *
     * @return array<int, array{label: string, url: string, items: array<int, array{label: string, url: string, meta: string}>, total: int}>
     */
    private function collectExternalSearchSuggestions(string $term): array
    {
        try {
            $raw = \App\Support\Hooks::apply('search.external_suggestions', [], [$term]);
        } catch (\Throwable $exception) {
            \App\Support\SecureLogger::warning(
                'FrontendController: search.external_suggestions filter failed: ' . $exception->getMessage()
            );
            return [];
        }

        if (!is_array($raw)) {
            return [];
        }

        $suggestions = [];
        foreach ($raw as $candidate) {
            if (count($suggestions) >= 5) {
                break;
            }
            if (!is_array($candidate)) {
                continue;
            }

            $label = $candidate['label'] ?? null;
            $url = $candidate['url'] ?? null;
            if (!is_string($label) || !is_string($url)) {
                continue;
            }

            $label = trim($label);
            $url = trim($url);
            if ($label === '' || $url === '') {
                continue;
            }
            if (mb_strlen($label) > 160) {
                $label = mb_substr($label, 0, 160);
            }

            if (!$this->isSameOriginPath($url)) {
                continue;
            }

            $items = $this->sanitizeExternalSuggestionItems($candidate['items'] ?? null);
            $total = $candidate['total'] ?? null;
            $total = is_int($total) || (is_string($total) && ctype_digit($total)) ? (int) $total : 0;

            $suggestions[] = [
                'label' => $label,
                'url' => $url,
                'items' => $items,
                // A total below the number of items on screen would print
                // "5 of 3": trust the items, which are the thing the visitor
                // can actually count.
                'total' => max($total, count($items)),
            ];
        }

        return $suggestions;
    }

    /**
     * The matches a listener attached to its suggestion, validated one by one
     * and capped at 5 — the block is a signpost, not a second results page.
     *
     * Each item is held to the same rules as the suggestion itself (plain-text
     * label, same-origin relative URL) because it is rendered by the same
     * partial; 'meta' is an optional one-line detail and is truncated, never
     * interpreted. A malformed item is dropped on its own: one bad row must
     * not cost the visitor the other four.
     *
     * @return array<int, array{label: string, url: string, meta: string}>
     */
    private function sanitizeExternalSuggestionItems(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $candidate) {
            if (count($items) >= 5) {
                break;
            }
            if (!is_array($candidate)) {
                continue;
            }
            $label = $candidate['label'] ?? null;
            $url = $candidate['url'] ?? null;
            if (!is_string($label) || !is_string($url)) {
                continue;
            }
            $label = trim($label);
            $url = trim($url);
            if ($label === '' || !$this->isSameOriginPath($url)) {
                continue;
            }
            $meta = $candidate['meta'] ?? '';
            $meta = is_string($meta) ? trim($meta) : '';

            $items[] = [
                'label' => mb_substr($label, 0, 160),
                'url' => $url,
                'meta' => mb_substr($meta, 0, 200),
            ];
        }

        return $items;
    }

    /**
     * Same-origin relative paths only: one leading slash NOT followed by a
     * second one, so "//evil.example" (a protocol-relative URL that browsers
     * resolve off-site) is rejected together with javascript:/data: URLs; the
     * character class keeps control characters and spaces out of the href.
     */
    private function isSameOriginPath(string $url): bool
    {
        return $url !== '' && preg_match('{^/(?!/)[\w/\-.~%?&=:;,@!$\'()*+\[\]#]*$}', $url) === 1;
    }

    private function getFilters(array $params): array
    {
        // Support both 'q' (header form) and 'search' (hero form) parameters.
        // Capped like 'autore' below: the catalogue is anonymous and the term
        // list is re-run in the count, page and every facet query.
        $rawSearch = $params['q'] ?? $params['search'] ?? '';
        $searchTerm = is_scalar($rawSearch) ? trim(mb_substr(trim((string) $rawSearch), 0, 200, 'UTF-8')) : '';
        $rawTipoMedia = $params['tipo_media'] ?? '';
        if (is_array($rawTipoMedia)) {
            $rawTipoMedia = $rawTipoMedia[0] ?? '';
        }

        // Every remaining filter is read as text or left empty. PHP builds an
        // array out of `sort[]=x`, and the catalogue is anonymous: an array
        // handed on from here is a TypeError in buildOrderBy(string) and an
        // "Array" literal in the SQL parameters — a 500 anyone can ask for.
        $scalar = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';
        $sort = $scalar($params['sort'] ?? '');

        return [
            'search' => $searchTerm,
            'genere_id' => (int) $scalar($params['genere_id'] ?? 0),
            'disponibilita' => $scalar($params['disponibilita'] ?? ''),
            'editore' => $scalar($params['editore'] ?? ''),
            'anno_min' => $scalar($params['anno_min'] ?? ''),
            'anno_max' => $scalar($params['anno_max'] ?? ''),
            'tipo_media' => trim((string) $rawTipoMedia),
            'autore_id' => (int) $scalar($params['autore_id'] ?? 0),
            'autore' => is_scalar($params['autore'] ?? '') ? mb_substr(trim((string)($params['autore'] ?? '')), 0, 200) : '',
            'sort' => $sort !== '' ? $sort : 'newest'
        ];
    }

    private function buildWhereConditions(array $filters, mysqli $db): array
    {
        $conditions = [];
        $params = [];
        $types = '';

        // Use defensive isset() and trim() for robustness against future changes
        // Strict comparison instead of empty() - empty("0") returns true which breaks searches for "0"
        $searchQuery = isset($filters['search']) ? trim((string)$filters['search']) : '';

        if ($searchQuery !== '') {
            // Denormalized FULLTEXT search: `search_index` folds title, subtitle,
            // author names, publisher name(s), ISBN/EAN and keywords per book, so
            // a single MATCH(l.search_index) AGAINST(...) replaces the former
            // OR-of-LIKE chain plus per-row author EXISTS subquery. Each word is
            // required (BOOLEAN MODE +word*); tokens shorter than the FULLTEXT
            // min token size fall back to LIKE on the same column.
            $searchCondition = \App\Support\SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', $searchQuery);
            if ($searchCondition !== null) {
                $conditions[] = $searchCondition['sql'];
                $params = array_merge($params, $searchCondition['params']);
                $types .= $searchCondition['types'];
            }
        }

        if (!empty($filters['genere_id'])) {
            // The genre and every genre below it, at any depth: the same rule
            // the articles on this page follow (UnifiedCatalogService).
            $family = \App\Support\GenreTree::withDescendants($db, (int) $filters['genere_id']);
            $marks = implode(',', array_fill(0, count($family), '?'));
            $conditions[] = "(l.genere_id IN ($marks) OR l.sottogenere_id IN ($marks))";
            foreach ([$family, $family] as $ids) {
                foreach ($ids as $id) {
                    $params[] = $id;
                }
            }
            $types .= str_repeat('i', 2 * count($family));
        }

        if (!empty($filters['editore'])) {
            // Match the publisher whether it is the book's primary (the joined
            // `e`) or a secondary one in the multi-publisher junction (issue
            // #143), so the catalog filter results agree with the publisher
            // facet count (which already counts secondaries). Gate the junction
            // subquery on table existence (pre-migration safety).
            // The name must match exactly, accents included (#501): the
            // collation alone would also return the books of "Häffner" for
            // the publisher "Haffner".
            $primary = \App\Support\ExactSearch::equalsCondition('e.nome', (string) $filters['editore']);
            if (\App\Support\SchemaInfo::hasLibriEditori($db)) {
                $secondary = \App\Support\ExactSearch::equalsCondition('e2.nome', (string) $filters['editore']);
                $conditions[] = "({$primary['sql']} OR EXISTS (SELECT 1 FROM libri_editori le2 JOIN editori e2 ON le2.editore_id = e2.id WHERE le2.libro_id = l.id AND {$secondary['sql']}))";
                array_push($params, ...$primary['params'], ...$secondary['params']);
                $types .= $primary['types'] . $secondary['types'];
            } else {
                $conditions[] = $primary['sql'];
                array_push($params, ...$primary['params']);
                $types .= $primary['types'];
            }
        }

        // Availability facets mirror the recomputed l.stato so the filter agrees
        // with the card badge and the book page by construction:
        //   - "available"  → copie_disponibili > 0 (canonical, drives the loan button)
        //   - "prenotato"  → reserved: physically present but held by a scheduled
        //                    loan / pending request / slot reservation (l.stato)
        //   - "prestato"   → on loan: a copy is actually checked out (l.stato)
        // Books with copies all out of circulation (l.stato = 'non_disponibile')
        // and empty records belong to none of the three — they show only under "All".
        // Read defensively, like every other filter above it: catalog() always
        // supplies this key, but the method is reachable from callers that
        // build their own filter array, and an unguarded read there is an
        // undefined-index warning rather than the "no availability filter" the
        // absent key plainly means.
        $availability = $filters['disponibilita'] ?? '';
        if ($availability === 'disponibile') {
            $conditions[] = "l.copie_disponibili > 0";
        } elseif ($availability === 'prenotato') {
            $conditions[] = "l.stato = 'prenotato'";
        } elseif ($availability === 'prestato') {
            $conditions[] = "l.stato = 'prestato'";
        }

        if (!empty($filters['anno_min'])) {
            $conditions[] = "l.anno_pubblicazione >= ?";
            $params[] = $filters['anno_min'];
            $types .= 'i';
        }

        if (!empty($filters['anno_max'])) {
            $conditions[] = "l.anno_pubblicazione <= ?";
            $params[] = $filters['anno_max'];
            $types .= 'i';
        }

        if (!empty($filters['tipo_media']) && $this->hasLibriColumn($db, 'tipo_media')) {
            $conditions[] = "l.tipo_media = ?";
            $params[] = $filters['tipo_media'];
            $types .= 's';
        }

        if (!empty($filters['autore'])) {
            $variants = \App\Services\UnifiedCatalogService::nameVariants((string)$filters['autore']);
            // Exact spelling, accents included (#501): "Haffner" must not
            // also list the books of "Häffner".
            $byName = \App\Support\ExactSearch::inCondition('TRIM(a_name.nome)', $variants);
            $byPseudonym = \App\Support\ExactSearch::inCondition('TRIM(a_name.pseudonimo)', $variants);
            if ($byName !== null && $byPseudonym !== null) {
                $conditions[] = "EXISTS (SELECT 1 FROM libri_autori la_name JOIN autori a_name ON a_name.id=la_name.autore_id
                    WHERE la_name.libro_id=l.id AND la_name.ruolo IN ('principale','co-autore')
                      AND ({$byName['sql']} OR {$byPseudonym['sql']}))";
                array_push($params, ...$byName['params'], ...$byPseudonym['params']);
                $types .= $byName['types'] . $byPseudonym['types'];
            }
        }

        if (!empty($filters['autore_id'])) {
            $conditions[] = "EXISTS (SELECT 1 FROM libri_autori la_f WHERE la_f.libro_id = l.id AND la_f.autore_id = ? AND la_f.ruolo IN ('principale', 'co-autore'))";
            $params[] = (int) $filters['autore_id'];
            $types .= 'i';
        }

        // Archive-only (never read from the query string by getFilters()): the
        // author page lists every book the person is credited on, in ANY role
        // (translator, illustrator, curator...), across all same-named identities.
        // The catalogue's autore_id filter above stays principale/co-autore.
        if (!empty($filters['autore_ids']) && is_array($filters['autore_ids'])) {
            $archiveAuthorIds = array_values(array_unique(array_filter(array_map('intval', $filters['autore_ids']), static fn(int $id): bool => $id > 0)));
            if ($archiveAuthorIds !== []) {
                $marks = implode(',', array_fill(0, count($archiveAuthorIds), '?'));
                $conditions[] = "EXISTS (SELECT 1 FROM libri_autori la_f WHERE la_f.libro_id = l.id AND la_f.autore_id IN ($marks))";
                array_push($params, ...$archiveAuthorIds);
                $types .= str_repeat('i', count($archiveAuthorIds));
            }
        }

        return [
            'conditions' => $conditions,
            'params' => $params,
            'types' => $types
        ];
    }

    private function hasLibriColumn(mysqli $db, string $column): bool
    {
        static $columnCache = [];

        if (!array_key_exists($column, $columnCache)) {
            $result = $db->query("SHOW COLUMNS FROM libri LIKE '" . $db->real_escape_string($column) . "'");
            $columnCache[$column] = $result !== false && $result->num_rows > 0;
        }

        return $columnCache[$column];
    }

    /**
     * Catalog author columns with a completeness-gated fallback.
     *
     * The write-maintained projection is read only when
     * CatalogAuthorProjection::isReadable() proves it is complete — the columns
     * exist AND no book is missing its backfilled sort key. That covers three
     * cases where the materialized values would otherwise be wrong: a fresh
     * install before the migration, the migration's ADD COLUMN → backfill
     * window (columns present but still NULL), and a failed runtime rebuild
     * (affected rows nulled). In all of them the legacy correlated subqueries
     * keep the public catalog correct until the projection is repaired.
     */
    private function catalogAuthorSelect(mysqli $db): string
    {
        if (\App\Support\CatalogAuthorProjection::isReadable($db)) {
            return 'l.catalog_author_display AS autore, '
                . 'l.catalog_author_name AS autore_principale_nome, '
                . 'l.catalog_author_sort AS autore_cognome';
        }

        return '(SELECT ' . \App\Support\AuthorName::displaySql('a')
            . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
               WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
               ORDER BY (la.ruolo = 'principale') DESC,
                        COALESCE(la.ordine_credito, 2147483647), la.autore_id LIMIT 1) AS autore, "
            . "(SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
               WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
               ORDER BY (la.ruolo = 'principale') DESC,
                        COALESCE(la.ordine_credito, 2147483647), la.autore_id LIMIT 1) AS autore_principale_nome, "
            . '(SELECT SUBSTRING_INDEX(' . \App\Support\AuthorName::preferredSql('a') . ", ' ', -1)
               FROM libri_autori la JOIN autori a ON la.autore_id = a.id
               WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
               ORDER BY (la.ruolo = 'principale') DESC,
                        COALESCE(la.ordine_credito, 2147483647), la.autore_id LIMIT 1) AS autore_cognome";
    }

    private function buildOrderBy(string $sort): string
    {
        switch ($sort) {
            case 'oldest':
                return 'ORDER BY l.created_at ASC';
            case 'title_asc':
                return 'ORDER BY l.titolo ASC';
            case 'title_desc':
                return 'ORDER BY l.titolo DESC';
            case 'author_asc':
                // References the `autore_cognome` column alias exposed by the
                // catalog SELECT. `IS NULL` returns 0 for present surnames and
                // 1 for absent, so NULL books always sort last regardless of
                // direction (MySQL's default would bubble them to the top of
                // ASC). The alias keeps the correlated subquery evaluated
                // once per row instead of twice.
                return 'ORDER BY autore_cognome IS NULL, autore_cognome ASC, l.id ASC';
            case 'author_desc':
                return 'ORDER BY autore_cognome IS NULL, autore_cognome DESC, l.id DESC';
            case 'newest':
            default:
                return 'ORDER BY l.created_at DESC';
        }
    }

private function getFilterOptions(mysqli $db, array $filters = []): array
{
    // The sidebar facets require ~6 aggregate scans; for a given filter set
    // (sort/page irrelevant) the result is deterministic, so cache it whole.
    // Locale is part of the key (media-type labels are translated).
    $cacheKey = 'catalog_facets_' . \App\Support\I18n::getLocale()
        . '_' . md5(serialize($this->normalizeFiltersForCache($filters)));

    $loader = function () use ($db, $filters) {
        return $this->computeFilterOptions($db, $filters);
    };

    return $this->rememberCatalogValue($db, $cacheKey, $filters, $loader);
}

/**
 * Drop cache-irrelevant keys (sort order does not change counts or facets)
 * and normalize scalars so equivalent filter sets share one cache entry.
 */
private function normalizeFiltersForCache(array $filters): array
{
    unset($filters['sort']);
    ksort($filters);
    return array_map(static fn($v) => is_scalar($v) || $v === null ? (string) $v : serialize($v), $filters);
}

/**
 * Cache only the finite, high-traffic catalogue states. Free text, publisher
 * names, ids and year bounds are request-controlled and have effectively
 * unbounded cardinality; persisting one file per combination would let normal
 * search traffic (or a hostile client) grow storage/cache without limit.
 *
 * @param callable(): mixed $loader
 */
private function rememberCatalogValue(mysqli $db, string $key, array $filters, callable $loader): mixed
{
    if (!$this->hasBoundedCatalogCacheKey($filters)) {
        return $loader();
    }

    return \App\Support\QueryCache::remember(
        $key,
        static fn (): mixed => \App\Support\CatalogSnapshot::remember(
            $db,
            $key,
            // QueryCache::remember() has already resolved and memoized this
            // namespace generation for its own effective key, so the DB row
            // and the APCu/file entry are guaranteed to use the same token.
            \App\Support\QueryCache::namespaceGeneration('catalog_'),
            $loader,
            120
        ),
        120
    );
}

private function hasBoundedCatalogCacheKey(array $filters): bool
{
    $availability = (string) ($filters['disponibilita'] ?? '');

    return trim((string) ($filters['search'] ?? '')) === ''
        && (int) ($filters['genere_id'] ?? 0) === 0
        && trim((string) ($filters['editore'] ?? '')) === ''
        && trim((string) ($filters['anno_min'] ?? '')) === ''
        && trim((string) ($filters['anno_max'] ?? '')) === ''
        && trim((string) ($filters['tipo_media'] ?? '')) === ''
        && (int) ($filters['autore_id'] ?? 0) === 0
        && trim((string) ($filters['autore'] ?? '')) === ''
        && in_array($availability, ['', 'disponibile', 'prenotato', 'prestato'], true);
}

/** How many authors the sidebar receives at once; the rest is a search away. */
private const AUTHOR_FACET_LIMIT = 100;

/**
 * The authors the active filters reach, the author filter itself excluded, and
 * how many they are in all: the sidebar carries the first ones, its search box
 * asks here for the others (#569).
 *
 * @return array{autori: list<array<string, mixed>>, autori_total: int|null}
 */
private function authorFacet(mysqli $db, array $filters, string $name = ''): array
{
    $filters['autore_id'] = 0;
    $visibility = trim((string) ($filters['search'] ?? '')) !== ''
        ? \App\Support\BookVisibility::discoverable($db, 'l')
        : \App\Support\BookVisibility::catalogue($db, 'l');
    $where = $this->buildWhereConditions($filters, $db);
    $search = \App\Support\AuthorName::searchSql($name);
    $conditions = array_merge(["la.ruolo IN ('principale', 'co-autore')"], $where['conditions'], $search['conditions']);
    $params = array_merge($where['params'], $search['params']);
    $types = $where['types'] . str_repeat('s', count($search['params']));
    $from = "
        FROM autori a
        JOIN libri_autori la ON la.autore_id = a.id
        JOIN libri l ON l.id = la.libro_id AND l.deleted_at IS NULL AND " . $visibility . "
        LEFT JOIN editori e ON l.editore_id = e.id
        LEFT JOIN generi g ON l.genere_id = g.id
        LEFT JOIN generi gp ON g.parent_id = gp.id
        LEFT JOIN generi gpp ON gp.parent_id = gpp.id
        LEFT JOIN generi sg ON l.sottogenere_id = sg.id
        WHERE " . implode(' AND ', $conditions);
    $rows = static function (string $sql) use ($db, $types, $params): array {
        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            \App\Support\SecureLogger::error('Author facet prepare failed', ['db_error' => $db->error]);
            return [];
        }
        if ($params !== []) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $found = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $found;
    };

    $limit = self::AUTHOR_FACET_LIMIT;
    $authors = $rows('SELECT a.id, ' . \App\Support\AuthorName::displaySql('a') . ' AS nome, COUNT(DISTINCT l.id) AS cnt'
        . $from . ' GROUP BY a.id, a.nome, a.pseudonimo ORDER BY '
        . \App\Support\AuthorName::preferredSql('a') . ', a.id LIMIT ' . $limit);
    $cut = count($authors) >= $limit;

    // Article-only authors belong to the same named facet as book authors.
    $unified = new \App\Services\UnifiedCatalogService($db);
    $articleAuthors = [];
    try {
        $articleAuthors = $unified->authorFacets($filters, $name, $limit);
    } catch (\Throwable $e) {
        \App\Support\SecureLogger::error('Article author facet unavailable: ' . $e->getMessage());
    }
    if ($articleAuthors !== []) {
        $cut = $cut || count($articleAuthors) >= $limit;
        $byAuthor = [];
        foreach (array_merge($authors, $articleAuthors) as $author) {
            $id = (int) $author['id'];
            if (isset($byAuthor[$id])) {
                $byAuthor[$id]['cnt'] = (int) $byAuthor[$id]['cnt'] + (int) $author['cnt'];
            } else {
                $byAuthor[$id] = $author;
            }
        }
        $authors = array_values($byAuthor);
        usort($authors, static fn ($a, $b) => strcasecmp((string) $a['nome'], (string) $b['nome']));
    }

    $total = count($authors);
    $authors = array_slice($authors, 0, $limit);
    // Each source was cut on its own: an author can have come from one of them
    // and been left out of the other. Counted again, by id.
    if ($cut && $articleAuthors !== []) {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $authors);
        try {
            $counts = array_column($rows('SELECT a.id, COUNT(DISTINCT l.id) AS cnt' . $from
                . ' AND a.id IN (' . implode(',', $ids) . ') GROUP BY a.id'), 'cnt', 'id');
            foreach ($unified->authorFacets($filters, $name, $limit, $ids) as $row) {
                $counts[(int) $row['id']] = (int) ($counts[(int) $row['id']] ?? 0) + (int) $row['cnt'];
            }
            foreach ($authors as &$author) {
                $author['cnt'] = (int) ($counts[(int) $author['id']] ?? $author['cnt']);
            }
            unset($author);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Author facet counts unavailable: ' . $e->getMessage());
        }
    }

    // The exact number costs a second scan: only when something was left out.
    // When it cannot be had the total is null: unknown, not the length of the list.
    if ($cut) {
        try {
            $ids = array_fill_keys(array_map(static fn (array $row): int => (int) $row['id'], $rows('SELECT DISTINCT a.id' . $from)), true);
            if ($articleAuthors !== []) {
                $ids += array_fill_keys($unified->authorFacetIds($filters, $name), true);
            }
            $total = max($total, count($ids));
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Author facet total unavailable: ' . $e->getMessage());
            $total = null;
        }
    }

    return ['autori' => $authors, 'autori_total' => $total];
}

private function computeFilterOptions(mysqli $db, array $filters = []): array
{
    // The SAME rule catalog() applies to the grid, for the same reason: a
    // search may reach a book the library wants and does not own, so the facet
    // counts beside those results have to be counting the same population.
    // Computing it here rather than taking it as an argument keeps the one
    // rule in one expression — a second copy is how the two drifted apart in
    // the first place, showing a wanted title in the grid that every facet
    // then denied, and that vanished the moment a facet was clicked.
    $visibility = trim((string) ($filters['search'] ?? '')) !== ''
        ? \App\Support\BookVisibility::discoverable($db, 'l')
        : \App\Support\BookVisibility::catalogue($db, 'l');

    $options = [];
    // ---------- Generi ----------
    // Build filter conditions excluding the current 'genere' filter
    $filtersForGeneri = $filters;
    $filtersForGeneri['genere_id'] = 0;
    $whereGen = $this->buildWhereConditions($filtersForGeneri, $db);
    $conditionsGen = $whereGen['conditions'];
    $paramsGen = $whereGen['params'];
    $typesGen = $whereGen['types'];

    // A genre counts the books filed under it or under any genre below it, at
    // any depth: the rule the genre filter applies (GenreTree). The books are
    // grouped by their (genre, subgenre) pair in SQL, then each pair's count
    // is rolled up its ancestors in PHP. A book has one pair, and the pair's
    // ancestors are a set, so a book whose genre and subgenre share an
    // ancestor is counted once there. A genre is listed when a visible book
    // sits under it; the other filters only change its count.
    $countExpr = !empty($conditionsGen)
        ? 'SUM(CASE WHEN ' . implode(' AND ', $conditionsGen) . ' THEN 1 ELSE 0 END)'
        : 'COUNT(*)';
    $queryPairs = "
        SELECT l.genere_id, l.sottogenere_id, {$countExpr} AS cnt
        FROM libri l
        LEFT JOIN editori e ON l.editore_id = e.id
        WHERE l.deleted_at IS NULL AND " . $visibility . "
          AND (l.genere_id IS NOT NULL OR l.sottogenere_id IS NOT NULL)
        GROUP BY l.genere_id, l.sottogenere_id
    ";

    // The complete facets payload is already cached by getFilterOptions() for
    // bounded filter states. A second per-query cache here would recreate the
    // unbounded file-key problem for free-text searches.
    $loadGenres = function() use ($db, $queryPairs, $typesGen, $paramsGen) {
        $stmt = $db->prepare($queryPairs);
        if ($stmt === false) {
            \App\Support\SecureLogger::error('FrontendController::getFilterOptions prepare failed', ['db_error' => $db->error]);
            return [];
        }
        if (!empty($paramsGen)) {
            $stmt->bind_param($typesGen, ...$paramsGen);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $pairs = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        if ($pairs === []) {
            return [];
        }
        $genres = [];
        $res = $db->query('SELECT id, nome, parent_id FROM generi');
        if ($res instanceof \mysqli_result) {
            foreach ($res->fetch_all(MYSQLI_ASSOC) as $g) {
                $genres[(int) $g['id']] = $g;
            }
            $res->free();
        }
        return self::rollUpGenreCounts($genres, $pairs);
    };
    $generi_flat = $loadGenres();
    $options['generi'] = $this->buildGenreHierarchy($generi_flat);

    // ---------- Editori ----------
    // Build filter conditions excluding the current 'editore' filter
    $filtersForEditori = $filters;
    $filtersForEditori['editore'] = '';
    $whereEd = $this->buildWhereConditions($filtersForEditori, $db);
    $conditionsEd = $whereEd['conditions'];
    $paramsEd = $whereEd['params'];
    $typesEd = $whereEd['types'];

    // issue #143: also count books where the publisher is a secondary one in
    // the junction; gate on table existence (pre-migration safety).
    $facetExists = \App\Support\SchemaInfo::hasLibriEditori($db)
        ? " OR EXISTS (SELECT 1 FROM libri_editori le WHERE le.libro_id = l.id AND le.editore_id = e.id)"
        : "";
    $queryEditori = "
        SELECT MIN(e.nome) AS nome, COUNT(DISTINCT l.id) AS cnt
        FROM editori e
        JOIN libri l ON (e.id = l.editore_id{$facetExists})
                        AND l.deleted_at IS NULL AND " . $visibility . "
        LEFT JOIN generi g ON l.genere_id = g.id
        LEFT JOIN generi gp ON g.parent_id = gp.id
        LEFT JOIN generi gpp ON gp.parent_id = gpp.id
        LEFT JOIN generi sg ON l.sottogenere_id = sg.id
    ";
    if (!empty($conditionsEd)) {
        // Keep all conditions including genre filter
        // Only editore filter is excluded (via filtersForEditori)
        $queryEditori .= " WHERE " . implode(' AND ', $conditionsEd);
    }
    // Group by NAME, not id: the catalog filter matches publishers by e.nome
    // (editori.nome has no UNIQUE constraint — same-named rows are legitimate),
    // so grouping per id would render duplicate labels each with a partial count
    // that no single filtered result could match. Grouping by name merges them
    // and makes each badge equal the count the name filter returns. The group
    // key keeps accents distinct (#501) — "Haffner" and "Häffner" are two
    // publishers — while still ignoring case, exactly like the filter does.
    $queryEditori .= " GROUP BY LOWER(e.nome) COLLATE utf8mb4_bin HAVING cnt > 0 ORDER BY nome";

    $stmt = $db->prepare($queryEditori);
    if (!empty($paramsEd)) {
        $stmt->bind_param($typesEd, ...$paramsEd);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $options['editori'] = $result->fetch_all(MYSQLI_ASSOC);

    // ---------- Availability Stats ----------
    // Get availability counts based on current filters (excluding availability filter)
    $filtersForAvailability = $filters;
    $filtersForAvailability['disponibilita'] = '';
    $whereAvail = $this->buildWhereConditions($filtersForAvailability, $db);
    $conditionsAvail = $whereAvail['conditions'];
    $paramsAvail = $whereAvail['params'];
    $typesAvail = $whereAvail['types'];

    $availabilityBaseQuery = "
        FROM libri l
        LEFT JOIN editori e ON l.editore_id = e.id
        LEFT JOIN generi g ON l.genere_id = g.id
        LEFT JOIN generi gp ON g.parent_id = gp.id
        LEFT JOIN generi gpp ON gp.parent_id = gpp.id
        LEFT JOIN generi sg ON l.sottogenere_id = sg.id
        WHERE l.deleted_at IS NULL AND " . $visibility . "
    ";
    if (!empty($conditionsAvail)) {
        // Keep all conditions except availability filter (which is excluded via filtersForAvailability)
        // Note: The availability filter is never in conditions because it's excluded, so we just use them as-is
        $availabilityBaseQuery .= " AND " . implode(' AND ', $conditionsAvail);
    }

    // Compute every mutually-exclusive availability facet and the real catalogue
    // total in one scan. The direct total includes records with no copies, while
    // the conditional counts mirror the corresponding filter predicates.
    $queryStats = "SELECT
        COUNT(DISTINCT l.id) AS total_cnt,
        COUNT(DISTINCT CASE WHEN l.copie_disponibili > 0 THEN l.id END) AS available_cnt,
        COUNT(DISTINCT CASE WHEN l.stato = 'prenotato' THEN l.id END) AS reserved_cnt,
        COUNT(DISTINCT CASE WHEN l.stato = 'prestato' THEN l.id END) AS borrowed_cnt
        " . $availabilityBaseQuery;
    $stmt = $db->prepare($queryStats);
    if (!empty($paramsAvail)) {
        $stmt->bind_param($typesAvail, ...$paramsAvail);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $totalCount = (int) ($row['total_cnt'] ?? 0);
    $availableCount = (int) ($row['available_cnt'] ?? 0);
    $reservedCount = (int) ($row['reserved_cnt'] ?? 0);
    $borrowedCount = (int) ($row['borrowed_cnt'] ?? 0);

    $options['availability_stats'] = [
        'available' => $availableCount,
        'reserved' => $reservedCount,
        'borrowed' => $borrowedCount,
        'total' => $totalCount
    ];

    // Shared LEFT JOIN block so the remove-self WHERE conditions (which reference
    // e./g./gp./gpp./sg. aliases) resolve in every facet query below.
    $facetJoins = "
        LEFT JOIN editori e ON l.editore_id = e.id
        LEFT JOIN generi g ON l.genere_id = g.id
        LEFT JOIN generi gp ON g.parent_id = gp.id
        LEFT JOIN generi gpp ON gp.parent_id = gpp.id
        LEFT JOIN generi sg ON l.sottogenere_id = sg.id
    ";

    // ---------- Autori (remove-self: count excluding the autore_id filter) ----------
    $authorFacet = $this->authorFacet($db, $filters);
    $options['autori'] = $authorFacet['autori'];
    $options['autori_total'] = $authorFacet['autori_total'];
    $selectedAuthor = (int)($filters['autore_id'] ?? 0);
    if ($selectedAuthor > 0 && !in_array($selectedAuthor, array_map(static fn($a) => (int)$a['id'], $options['autori']), true)) {
        $stmt = $db->prepare('SELECT id, '.\App\Support\AuthorName::displaySql('a')." nome, 0 cnt FROM autori a WHERE id=?");
        $stmt->bind_param('i', $selectedAuthor); $stmt->execute();
        $selected = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($selected) { $options['autori'][] = $selected; }
    }

    // ---------- Tipo media (remove-self + per-type counts, only types present) ----------
    $options['media_types'] = [];
    if ($this->hasLibriColumn($db, 'tipo_media')) {
        $mediaLabels = \App\Support\MediaLabels::allTypes();
        $filtersForMedia = $filters;
        $filtersForMedia['tipo_media'] = '';
        $whereMt = $this->buildWhereConditions($filtersForMedia, $db);
        $queryMt = "
            SELECT l.tipo_media AS value, COUNT(DISTINCT l.id) AS cnt
            FROM libri l
            {$facetJoins}
            WHERE l.deleted_at IS NULL AND " . $visibility . " AND l.tipo_media IS NOT NULL AND l.tipo_media <> ''
        ";
        if (!empty($whereMt['conditions'])) {
            $queryMt .= " AND " . implode(' AND ', $whereMt['conditions']);
        }
        $queryMt .= " GROUP BY l.tipo_media HAVING cnt > 0 ORDER BY cnt DESC, l.tipo_media";
        $stmt = $db->prepare($queryMt);
        if ($stmt !== false) {
            if (!empty($whereMt['params'])) {
                $stmt->bind_param($whereMt['types'], ...$whereMt['params']);
            }
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $val = (string) $r['value'];
                $mediaMeta = $mediaLabels[$val] ?? null;
                $options['media_types'][] = [
                    'value' => $val,
                    // Translated here: the facets cache is keyed by locale.
                    'label' => $mediaMeta !== null ? __($mediaMeta['label']) : ucfirst($val),
                    'icon'  => $mediaMeta !== null ? $mediaMeta['icon'] : 'fa-tag',
                    'cnt'   => (int) $r['cnt'],
                ];
            }
        }
    }

    // ---------- Anno: dynamic bounds (remove-self on anno_min/anno_max) ----------
    $filtersForAnno = $filters;
    $filtersForAnno['anno_min'] = '';
    $filtersForAnno['anno_max'] = '';
    $whereAn = $this->buildWhereConditions($filtersForAnno, $db);
    $queryAnno = "
        SELECT MIN(l.anno_pubblicazione) AS ymin, MAX(l.anno_pubblicazione) AS ymax,
               COUNT(DISTINCT l.anno_pubblicazione) AS ydistinct
        FROM libri l
        {$facetJoins}
        WHERE l.deleted_at IS NULL AND " . $visibility . " AND l.anno_pubblicazione > 0
    ";
    if (!empty($whereAn['conditions'])) {
        $queryAnno .= " AND " . implode(' AND ', $whereAn['conditions']);
    }
    $annoBounds = ['min' => 0, 'max' => 0, 'distinct' => 0];
    $stmt = $db->prepare($queryAnno);
    if ($stmt !== false) {
        if (!empty($whereAn['params'])) {
            $stmt->bind_param($whereAn['types'], ...$whereAn['params']);
        }
        $stmt->execute();
        $rowAn = $stmt->get_result()->fetch_assoc() ?: [];
        $annoBounds = [
            'min' => (int) ($rowAn['ymin'] ?? 0),
            'max' => (int) ($rowAn['ymax'] ?? 0),
            'distinct' => (int) ($rowAn['ydistinct'] ?? 0),
        ];
    }
    $options['anno_bounds'] = $annoBounds;

    // ---------- Suppress flags: a facet with <=1 reachable value is noise ----------
    // Genre uses a stricter rule: only suppressed when ZERO genres are reachable
    // (an empty "Generi" header is pure noise) — a single genre is still useful
    // to show, and the hierarchical drill-down stays otherwise.
    $genreReachable = 0;
    $flattenGenres = function (array $nodes) use (&$flattenGenres, &$genreReachable): void {
        foreach ($nodes as $n) {
            if ((int) ($n['cnt'] ?? 0) > 0) {
                $genreReachable++;
            }
            if (!empty($n['children']) && is_array($n['children'])) {
                $flattenGenres($n['children']);
            }
        }
    };
    if (!empty($options['generi'])) {
        $flattenGenres($options['generi']);
    }
    $options['suppress'] = [
        'genere'     => ($genreReachable === 0),
        'editore'    => count($options['editori']) <= 1,
        'autore'     => count($options['autori']) <= 1,
        'tipo_media' => count($options['media_types']) <= 1,
        'anno'       => ($annoBounds['distinct'] <= 1),
    ];

    return $options;
}

    public function homeAPI(Request $request, Response $response, mysqli $db, string $section): Response
    {
        // A page below 1 is the first page: (page - 1) * limit would otherwise
        // be a negative OFFSET, which the server refuses.
        $rawPage = $request->getQueryParams()['page'] ?? 1;
        $page = max(1, is_scalar($rawPage) ? (int) $rawPage : 1);
        $limit = 12;
        $offset = ($page - 1) * $limit;

        $html = '';
        $pagination = ['current_page' => $page, 'total_pages' => 1, 'total_books' => 0];

        $books = [];
        $genere_id = 0;

        switch ($section) {
            case 'latest':
                // Read sort preference from CMS settings
                $latestSort = $this->getLatestBooksSort($db);

                // Ultimi libri aggiunti
                $query = "
                    SELECT l.*,
                           (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                            WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore,
                           (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                            WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore_principale_nome,
                           e.nome AS editore,
                           g.nome AS genere
                    FROM libri l
                    LEFT JOIN editori e ON l.editore_id = e.id
                    LEFT JOIN generi g ON l.genere_id = g.id
                    WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                    ORDER BY l.{$latestSort} DESC
                    LIMIT ? OFFSET ?
                ";
                $stmt = $db->prepare($query);
                $stmt->bind_param("ii", $limit, $offset);
                $stmt->execute();
                $result = $stmt->get_result();
                break;

            case 'genre':
                $rawGenreId = $request->getQueryParams()['id'] ?? 0;
                $genere_id = is_scalar($rawGenreId) ? (int) $rawGenreId : 0;
                if ($genere_id <= 0) {
                    return $response->withStatus(400);
                }
                // The count below is cached under the genre id. Without this
                // check every integer an anonymous caller asks for becomes a
                // cache entry of its own.
                $genreStmt = $db->prepare('SELECT 1 FROM generi WHERE id = ?');
                $genreStmt->bind_param('i', $genere_id);
                $genreStmt->execute();
                $genreExists = $genreStmt->get_result()->fetch_row() !== null;
                $genreStmt->close();
                if (!$genreExists) {
                    return $response->withStatus(404);
                }

                $query = "
                    SELECT l.*,
                           (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                            WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore,
                           (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                            WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore_principale_nome,
                           e.nome AS editore
                    FROM libri l
                    LEFT JOIN editori e ON l.editore_id = e.id
                    WHERE l.genere_id = ? AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                    ORDER BY l.created_at DESC
                    LIMIT ? OFFSET ?
                ";
                $stmt = $db->prepare($query);
                $stmt->bind_param("iii", $genere_id, $limit, $offset);
                $stmt->execute();
                $result = $stmt->get_result();
                break;

            default:
                return $response->withStatus(404);
        }

        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $books[] = $row;
            }
        }

        // Generate HTML for the books
        ob_start();
        include __DIR__ . '/../Views/frontend/home-books-grid.php';
        $html = ob_get_clean();

        // Calculate pagination for total count (cached: identical for every
        // page request of the same section; 'home_' prefix cleared on book saves)
        $total = null;
        switch ($section) {
            case 'latest':
                $total = \App\Support\QueryCache::remember('home_api_count_latest', function () use ($db) {
                    $row = $db->query("SELECT COUNT(*) as total FROM libri WHERE deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db) . "")->fetch_assoc();
                    return (int) ($row['total'] ?? 0);
                }, 120);
                break;
            case 'genre':
                $total = \App\Support\QueryCache::remember('home_api_count_genre_' . $genere_id, function () use ($db, $genere_id) {
                    $countStmt = $db->prepare("SELECT COUNT(*) as total FROM libri WHERE genere_id = ? AND deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db) . "");
                    $countStmt->bind_param("i", $genere_id);
                    $countStmt->execute();
                    $row = $countStmt->get_result()->fetch_assoc();
                    $countStmt->close();
                    return (int) ($row['total'] ?? 0);
                }, 120);
                break;
        }

        if ($total !== null) {
            $pagination = [
                'current_page' => $page,
                'total_pages' => ceil($total / $limit),
                'total_books' => $total,
                'start' => $offset + 1,
                'end' => min($offset + $limit, $total)
            ];
        }

        $responseData = [
            'html' => $html,
            'pagination' => $pagination
        ];

        $response->getBody()->write(json_encode($responseData));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function authorArchive(Request $request, Response $response, mysqli $db, string $authorName): Response
    {
        // URL decode author name
        $authorName = urldecode($authorName);

        // Find EVERY author with this name. Homonyms are legitimate (autori has no
        // UNIQUE on nome by design), so resolving a single id with LIMIT 1 would
        // show an arbitrary homonym and hide the others' bibliography — mirrors
        // publisherArchive(). The header shows the lowest id, deterministically.
        // Homonyms only: same spelling, accents included (#501). The collation
        // alone would treat "Haffner" and "Häffner" as one name and merge two
        // people's bibliographies on one page.
        $byName = \App\Support\ExactSearch::equalsCondition('nome', $authorName);
        $authorQuery = "SELECT id, nome, pseudonimo, biografia, sito_web, foto, collegamenti FROM autori WHERE {$byName['sql']} ORDER BY id";
        $stmt = $db->prepare($authorQuery);
        $stmt->bind_param($byName['types'], ...$byName['params']);
        $stmt->execute();
        $authorResult = $stmt->get_result();

        $author = null;
        $authorIds = [];
        while ($arow = $authorResult->fetch_assoc()) {
            if ($author === null) {
                $author = $arow;
            }
            $authorIds[] = (int) $arow['id'];
        }
        $stmt->close();

        if ($author === null) {
            return $this->render404($response);
        }

        return $this->renderAuthorArchive($request, $response, $db, $author, $authorIds);
    }

    public function publisherArchive(Request $request, Response $response, mysqli $db, string $publisherName): Response
    {
        $params = $request->getQueryParams();
        $limit = 12;
        $page = max(1, (int)($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;

        // URL decode publisher name
        $publisherName = urldecode($publisherName);

        // Find EVERY publisher with this name. Duplicates legitimately share a
        // name (the merge feature exists because of that), so resolving a single
        // id with LIMIT 1 would hide the books of the other same-named publishers.
        // Same spelling, accents included (#501): see authorArchive().
        $byName = \App\Support\ExactSearch::equalsCondition('nome', $publisherName);
        $publisherQuery = "SELECT id, nome, indirizzo, sito_web FROM editori WHERE {$byName['sql']} ORDER BY id";
        $stmt = $db->prepare($publisherQuery);
        $stmt->bind_param($byName['types'], ...$byName['params']);
        $stmt->execute();
        $publisherResult = $stmt->get_result();

        $publisher = null;
        $publisherIds = [];
        while ($prow = $publisherResult->fetch_assoc()) {
            if ($publisher === null) {
                $publisher = $prow;
            }
            $publisherIds[] = (int) $prow['id'];
        }
        if ($publisherIds === []) {
            return $this->render404($response);
        }
        $publisherId = $publisherIds[0];

        // issue #143: match the publisher whether it is the primary
        // (libri.editore_id) or a secondary one in the multi-publisher junction;
        // gate the junction subquery on table existence so the public archive
        // degrades to primary-only on pre-migration installs instead of a 500.
        $hasJunction = \App\Support\SchemaInfo::hasLibriEditori($db);
        $ph = implode(',', array_fill(0, count($publisherIds), '?'));
        $idTypes = str_repeat('i', count($publisherIds));
        $exists = $hasJunction
            ? " OR EXISTS (SELECT 1 FROM libri_editori le WHERE le.libro_id = l.id AND le.editore_id IN ($ph))"
            : "";

        // Count total books
        $countQuery = "
            SELECT COUNT(l.id) as total
            FROM libri l
            WHERE (l.editore_id IN ($ph){$exists})
                  AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
        ";
        $stmt = $db->prepare($countQuery);
        $countTypes = $hasJunction ? $idTypes . $idTypes : $idTypes;
        $countArgs  = $hasJunction ? array_merge($publisherIds, $publisherIds) : $publisherIds;
        $stmt->bind_param($countTypes, ...$countArgs);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $totalBooks = $row['total'] ?? 0;
        $totalPages = ceil($totalBooks / $limit);

        // Query per i libri dell'editore
        $booksQuery = "
            SELECT l.*,
                   (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore,
                   (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore_principale_nome,
                   e.nome AS editore,
                   g.nome AS genere
            FROM libri l
            LEFT JOIN editori e ON l.editore_id = e.id
            LEFT JOIN generi g ON l.genere_id = g.id
            WHERE (l.editore_id IN ($ph){$exists})
                  AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
            ORDER BY l.created_at DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = $db->prepare($booksQuery);
        $booksTypes = ($hasJunction ? $idTypes . $idTypes : $idTypes) . 'ii';
        $booksArgs  = $hasJunction
            ? array_merge($publisherIds, $publisherIds, [$limit, $offset])
            : array_merge($publisherIds, [$limit, $offset]);
        $stmt->bind_param($booksTypes, ...$booksArgs);
        $stmt->execute();
        $result = $stmt->get_result();

        $books = [];
        while ($book = $result->fetch_assoc()) {
            $books[] = $book;
        }

        // A page past the last one has nothing to list: answering 200 with an
        // empty, self-canonical page is a soft 404 that search engines index.
        if ($page > 1 && $page > $totalPages) {
            return $this->render404($response);
        }

        ob_start();
        // Title, meta, canonical and JSON-LD are centralized in archive.php,
        // shared with the author and genre archives (localized, name-based
        // canonical, CollectionPage + BreadcrumbList schema).
        $archive_type = 'editore';
        $archive_info = array_merge($publisher, \App\Support\PublisherProfile::read($db, $publisherId));
        $container = $this->container;
        include __DIR__ . '/../Views/frontend/archive.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response->withHeader('Content-Type', 'text/html');
    }

    /**
     * Public publisher page by ID — mirrors authorArchiveById(). The header search
     * links a publisher result to /editore/{id}, but only the by-name route existed,
     * so /editore/5 matched the {name} route with name="5", found no publisher named
     * "5" and 404'd. Resolve the id to the publisher name and delegate to
     * publisherArchive(), which aggregates same-named publishers and renders the
     * shared frontend/archive.php — the same layout as the author page.
     */
    public function publisherArchiveById(Request $request, Response $response, mysqli $db, int $publisherId): Response
    {
        $stmt = $db->prepare("SELECT nome FROM editori WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $publisherId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return $this->render404($response);
        }

        // publisherArchive() urldecode()s its argument, so hand it an encoded name.
        return $this->publisherArchive($request, $response, $db, rawurlencode((string) $row['nome']));
    }

    public function bookDetailSEO(Request $request, Response $response, mysqli $db, int $id, string $slug = ''): Response
    {
        // Richiama il metodo esistente modificando i parametri della query
        $modifiedRequest = $request->withQueryParams(['id' => $id]);
        return $this->bookDetail($modifiedRequest, $response, $db);
    }

    public function genreArchive(Request $request, Response $response, mysqli $db, string $genreName): Response
    {
        $params = $request->getQueryParams();
        $limit = 12;
        $page = max(1, (int)($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;

        // URL decode genre name
        $genreName = urldecode($genreName);

        // The address has only the name, and genres under different parents can
        // share it: the page is the page of all of them, or the books of the
        // others could not be reached. The first one, in the order of the
        // imports, stands for them in the title.
        $genreQuery = "SELECT id, nome FROM generi WHERE nome = ? ORDER BY parent_id, id";
        $stmt = $db->prepare($genreQuery);
        $stmt->bind_param('s', $genreName);
        $stmt->execute();
        $genreResult = $stmt->get_result();

        if ($genreResult->num_rows === 0) {
            return $this->render404($response);
        }

        $sameName = $genreResult->fetch_all(MYSQLI_ASSOC);
        $genre = $sameName[0];

        // Collect these genres + all descendants (any depth via BFS)
        $queue = array_map(static fn (array $row): int => (int) $row['id'], $sameName);
        $visited = array_fill_keys($queue, true);
        while (!empty($queue)) {
            $placeholders = implode(',', array_fill(0, count($queue), '?'));
            $descStmt = $db->prepare("SELECT id FROM generi WHERE parent_id IN ($placeholders)");
            if ($descStmt === false) {
                \App\Support\SecureLogger::error('Failed to prepare descendant genre query', ['db_error' => $db->error]);
                return $response->withStatus(500);
            }
            $types = str_repeat('i', count($queue));
            $descStmt->bind_param($types, ...$queue);
            $descStmt->execute();
            $descResult = $descStmt->get_result();
            $queue = [];
            while ($row = $descResult->fetch_assoc()) {
                $childId = (int) $row['id'];
                if (!isset($visited[$childId])) {
                    $visited[$childId] = true;
                    $queue[] = $childId;
                }
            }
            $descStmt->close();
        }

        $genreIds = array_keys($visited);
        $idPlaceholders = implode(',', array_fill(0, count($genreIds), '?'));
        $idTypes = str_repeat('i', count($genreIds));

        // A book belongs to a genre through genere_id OR sottogenere_id, as
        // the catalogue filter already reads it (buildWhereConditions): one
        // filed under "Narrativa" with the sub-genre "Giallo" is a "Giallo"
        // book, and was missing from that genre's own page.
        $genreMatch = "(l.genere_id IN ($idPlaceholders) OR l.sottogenere_id IN ($idPlaceholders))";
        $genreMatchIds = array_merge($genreIds, $genreIds);
        $genreMatchTypes = $idTypes . $idTypes;

        // Count total books
        $countQuery = "
            SELECT COUNT(l.id) as total
            FROM libri l
            WHERE {$genreMatch} AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
        ";
        $stmt = $db->prepare($countQuery);
        if ($stmt === false) {
            \App\Support\SecureLogger::error('Failed to prepare genre count query', ['db_error' => $db->error]);
            return $response->withStatus(500);
        }
        $stmt->bind_param($genreMatchTypes, ...$genreMatchIds);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $totalBooks = $row['total'] ?? 0;
        $totalPages = ceil($totalBooks / $limit);

        // Query per i libri del genere e dei suoi discendenti
        $booksQuery = "
            SELECT l.*,
                   (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore,
                   (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore_principale_nome,
                   e.nome AS editore,
                   g.nome AS genere
            FROM libri l
            LEFT JOIN generi g ON l.genere_id = g.id
            LEFT JOIN editori e ON l.editore_id = e.id
            WHERE {$genreMatch} AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
            ORDER BY l.created_at DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = $db->prepare($booksQuery);
        if ($stmt === false) {
            \App\Support\SecureLogger::error('Failed to prepare genre books query', ['db_error' => $db->error]);
            return $response->withStatus(500);
        }
        $allParams = array_merge($genreMatchIds, [$limit, $offset]);
        $stmt->bind_param($genreMatchTypes . 'ii', ...$allParams);
        $stmt->execute();
        $result = $stmt->get_result();

        $books = [];
        while ($book = $result->fetch_assoc()) {
            $books[] = $book;
        }

        // A page past the last one has nothing to list: answering 200 with an
        // empty, self-canonical page is a soft 404 that search engines index.
        if ($page > 1 && $page > $totalPages) {
            return $this->render404($response);
        }

        ob_start();
        // Title, meta, canonical and JSON-LD are centralized in archive.php.
        $archive_type = 'genere';
        $archive_info = $genre;
        $container = $this->container;
        include __DIR__ . '/../Views/frontend/archive.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response->withHeader('Content-Type', 'text/html');
    }

    public function getBookUrl(array $book): string
    {
        return book_url($book);
    }

    /**
     * Roll per-(genre, subgenre) book counts up the genre tree. Every genre on
     * the way to the root gets the pair's count once, so a book filed under a
     * genre and a subgenre of the same branch is not counted twice. A seen-set
     * ends the walk on a parent_id cycle.
     *
     * @param array<int, array<string, mixed>> $genres id => {id, nome, parent_id}
     * @param list<array<string, mixed>> $pairs {genere_id, sottogenere_id, cnt}
     * @return list<array{id:int, nome:string, parent_id:int|null, cnt:int}>
     */
    private static function rollUpGenreCounts(array $genres, array $pairs): array
    {
        $counts = [];
        foreach ($pairs as $pair) {
            $branch = [];
            foreach ([(int) ($pair['genere_id'] ?? 0), (int) ($pair['sottogenere_id'] ?? 0)] as $next) {
                while ($next > 0 && isset($genres[$next]) && !isset($branch[$next])) {
                    $branch[$next] = true;
                    $next = (int) ($genres[$next]['parent_id'] ?? 0);
                }
            }
            foreach (array_keys($branch) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + (int) $pair['cnt'];
            }
        }
        $rows = [];
        foreach ($counts as $id => $cnt) {
            $parent = (int) ($genres[$id]['parent_id'] ?? 0);
            $rows[] = [
                'id' => $id,
                'nome' => (string) $genres[$id]['nome'],
                'parent_id' => $parent > 0 ? $parent : null,
                'cnt' => $cnt,
            ];
        }
        usort($rows, static fn(array $a, array $b): int =>
            [(int) $a['parent_id'], mb_strtolower($a['nome'])] <=> [(int) $b['parent_id'], mb_strtolower($b['nome'])]);
        return $rows;
    }

    private function buildGenreHierarchy(array $generi_flat): array
    {
        $generi = [];
        $generi_by_id = [];

        // Prima passa: crea tutti i generi e indicizza per ID
        // Also cast parent_id to int for proper key matching
        foreach ($generi_flat as $genere) {
            $genere['id'] = (int)$genere['id'];
            $genere['parent_id'] = $genere['parent_id'] !== null && $genere['parent_id'] !== '' ? (int)$genere['parent_id'] : null;
            $generi_by_id[$genere['id']] = $genere;
            $generi_by_id[$genere['id']]['children'] = [];
        }

        // Seconda passa: costruisce la gerarchia
        // Store parent-child relationships by storing references
        foreach ($generi_by_id as $id => $genere) {
            // Check for null or empty parent_id (MySQL returns empty string for NULL)
            if ($genere['parent_id'] !== null && $genere['parent_id'] !== 0) {
                // È un sottogenere, aggiungilo al parent
                if (isset($generi_by_id[$genere['parent_id']])) {
                    // Store reference to the actual genre object in $generi_by_id
                    $generi_by_id[$genere['parent_id']]['children'][] = &$generi_by_id[$id];
                }
            }
        }

        // Third pass: collect only root genres from $generi_by_id
        // This ensures that changes to children are reflected
        foreach ($generi_by_id as $id => $genere) {
            if ($genere['parent_id'] === null || $genere['parent_id'] === 0) {
                $generi[] = $genere;
            }
        }

        return $generi;
    }

    private function collectGenreTreeIds(array $childrenByParent, int $rootId): array
    {
        $ids = [$rootId];
        $queue = [$rootId];
        $visited = [$rootId => true];

        while (!empty($queue)) {
            $current = array_shift($queue);
            $children = $childrenByParent[$current] ?? [];

            foreach ($children as $childId) {
                if (!isset($visited[$childId])) {
                    $ids[] = $childId;
                    $queue[] = $childId;
                    $visited[$childId] = true;
                }
            }
        }

        return $ids;
    }

    /**
     * The hero's cover settings, stored as JSON in home_content.content of the
     * 'hero' row: {"cover_mode": "latest"|"selected", "cover_books": [ids]}.
     * Anything else reads as the default, the latest covers.
     *
     * @return array{mode: string, books: list<int>}
     */
    public static function heroCoverConfig(?string $raw): array
    {
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $mode = is_array($data) && ($data['cover_mode'] ?? '') === 'selected' ? 'selected' : 'latest';
        $books = [];
        foreach ((array) (is_array($data) ? ($data['cover_books'] ?? []) : []) as $id) {
            $id = (int) $id;
            if ($id > 0 && !in_array($id, $books, true)) {
                $books[] = $id;
            }
        }
        return ['mode' => $mode, 'books' => array_slice($books, 0, 4)];
    }

    /**
     * Up to four books with a cover for the home hero: the ones the CMS picked,
     * in the order it picked them, or the latest catalogued covers. A picked
     * book that lost its cover, was deleted or left the catalogue is skipped;
     * when none is left the hero falls back to the latest covers.
     *
     * @return list<array<string, mixed>>
     */
    private function heroCovers(mysqli $db, ?string $raw, string $latestSort = 'created_at'): array
    {
        // "Latest" follows the same order as the home's latest-arrivals section.
        $latestSort = in_array($latestSort, ['created_at', 'updated_at'], true) ? $latestSort : 'created_at';
        $config = self::heroCoverConfig($raw);
        $select = "SELECT l.id, l.titolo, l.copertina_url,
                   (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore,
                   (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore_principale_nome
            FROM libri l
            WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
              AND l.copertina_url IS NOT NULL AND l.copertina_url <> '' AND l.copertina_url NOT LIKE '%placeholder%'";
        $rows = [];
        try {
            if ($config['mode'] === 'selected' && $config['books'] !== []) {
                $marks = implode(',', array_fill(0, count($config['books']), '?'));
                $stmt = $db->prepare($select . " AND l.id IN ($marks)");
                if ($stmt !== false) {
                    $stmt->bind_param(str_repeat('i', count($config['books'])), ...$config['books']);
                    $stmt->execute();
                    $byId = [];
                    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                        $byId[(int) $row['id']] = $row;
                    }
                    $stmt->close();
                    foreach ($config['books'] as $id) {
                        if (isset($byId[$id])) {
                            $rows[] = $byId[$id];
                        }
                    }
                }
            }
            if ($rows === []) {
                $result = $db->query($select . " ORDER BY l.{$latestSort} DESC, l.id DESC LIMIT 4");
                if ($result instanceof \mysqli_result) {
                    $rows = $result->fetch_all(MYSQLI_ASSOC);
                    $result->free();
                }
            }
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('[Home] hero covers: ' . $e->getMessage());
            return [];
        }
        return $rows;
    }

    /**
     * Build the cacheable, visitor-independent home page dataset.
     *
     * One home_content read serves both the active-sections map (with full SEO
     * fields) and the ordered-sections list, plus the latest-books sort and the
     * genre-carousel visibility flag — previously four separate queries.
     *
     * @return array{homeContent: array, sectionsOrdered: array, latest_books: array,
     *               latestBooksTotal: int, genres_with_books: array, genreCarouselEnabled: bool,
     *               eventsFeatureEnabled: bool, homeEvents: array, totalBooks: int, availableBooks: int,
     *               totalGenres: int, heroCovers: list<array<string, mixed>>}
     */
    private function buildHomePageData(mysqli $db): array
    {
        // Carica i contenuti CMS della home (inclusi campi SEO completi)
        $homeContent = [];
        $sectionsOrdered = [];
        $query_home = "SELECT section_key, title, subtitle, content, button_text, button_link,
                              seo_title, seo_description, seo_keywords, og_image,
                              og_title, og_description, og_type, og_url,
                              twitter_card, twitter_title, twitter_description, twitter_image,
                              is_active, display_order
                       FROM home_content
                       ORDER BY display_order ASC, section_key ASC";
        $result_home = $db->query($query_home);
        if ($result_home) {
            while ($row = $result_home->fetch_assoc()) {
                $sectionsOrdered[$row['section_key']] = $row;
                if ((int) $row['is_active'] === 1) {
                    $homeContent[$row['section_key']] = $row;
                }
            }
            $result_home->free();
        }

        // Sort preference for the latest-books section (was a dedicated query)
        $latestSortRaw = $sectionsOrdered['latest_books_title']['content'] ?? 'created_at';
        $latestBooksSort = in_array($latestSortRaw, ['created_at', 'updated_at'], true) ? $latestSortRaw : 'created_at';

        // Ultimi 12 libri inseriti (12 = page size of /api/home/latest, so the
        // server-rendered first page lines up with the load-more pagination)
        $query_slider = "
            SELECT l.*,
                   (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore,
                   (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore_principale_nome,
                   g.nome AS genere
            FROM libri l
            LEFT JOIN generi g ON l.genere_id = g.id
            WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
            ORDER BY l.{$latestBooksSort} DESC
            LIMIT 12
        ";
        $latest_books = [];
        $result_slider = $db->query($query_slider);
        if ($result_slider) {
            $latest_books = $result_slider->fetch_all(MYSQLI_ASSOC);
            $result_slider->free();
        }

        // Hero counters + latest pagination in one aggregate scan
        $totalBooks = 0;
        $availableBooks = 0;
        $statsResult = $db->query("
            SELECT COUNT(*) AS total_cnt,
                   COUNT(CASE WHEN copie_disponibili > 0 THEN 1 END) AS available_cnt
            FROM libri
            WHERE deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db) . "
        ");
        if ($statsResult) {
            $statsRow = $statsResult->fetch_assoc();
            $totalBooks = (int) ($statsRow['total_cnt'] ?? 0);
            $availableBooks = (int) ($statsRow['available_cnt'] ?? 0);
            $statsResult->free();
        }

        // Costruisci i caroselli partendo dai generi radice (parent_id NULL)
        $genres_with_books = [];
        $allGenres = [];
        $childrenByParent = [];

        $resultAllGenres = $db->query("SELECT id, nome, parent_id FROM generi");
        if ($resultAllGenres) {
            while ($genreRow = $resultAllGenres->fetch_assoc()) {
                $genreRow['id'] = (int)$genreRow['id'];
                $genreRow['parent_id'] = $genreRow['parent_id'] !== null ? (int)$genreRow['parent_id'] : null;
                $allGenres[$genreRow['id']] = $genreRow;

                if ($genreRow['parent_id'] !== null) {
                    $parentId = $genreRow['parent_id'];
                    if (!isset($childrenByParent[$parentId])) {
                        $childrenByParent[$parentId] = [];
                    }
                    $childrenByParent[$parentId][] = $genreRow['id'];
                }
            }
            $resultAllGenres->free();
        }

        if (!empty($allGenres)) {
            $rootGenres = array_filter($allGenres, static function ($genre) {
                return $genre['parent_id'] === null;
            });

            usort($rootGenres, static function ($a, $b) {
                return strcmp($a['nome'], $b['nome']);
            });

            foreach ($rootGenres as $rootGenre) {
                $genreIds = $this->collectGenreTreeIds($childrenByParent, (int)$rootGenre['id']);

                if (empty($genreIds)) {
                    continue;
                }

                // Use proper prepared statements with dynamic placeholders
                $uniqueGenreIds = array_unique(array_map('intval', $genreIds));
                $inClause = '(' . implode(',', array_fill(0, count($uniqueGenreIds), '?')) . ')';
                $query_genre_books = "
                    SELECT l.*,
                           (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                            WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore,
                           (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                            WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore') ORDER BY la.ruolo = 'principale' DESC LIMIT 1) AS autore_principale_nome
                    FROM libri l
                    WHERE l.genere_id IN " . $inClause . " AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                    ORDER BY l.created_at DESC
                    LIMIT 12
                ";
                $stmt_genre_books = $db->prepare($query_genre_books);
                if ($stmt_genre_books === false) {
                    \App\Support\SecureLogger::error('Failed to prepare genre books query', ['db_error' => $db->error]);
                    continue;
                }
                $types = str_repeat('i', count($uniqueGenreIds));
                $stmt_genre_books->bind_param($types, ...$uniqueGenreIds);
                $stmt_genre_books->execute();
                $result_genre_books = $stmt_genre_books->get_result();

                if ($result_genre_books && $result_genre_books->num_rows > 0) {
                    $genres_with_books[] = [
                        'genre' => $rootGenre,
                        'books' => $result_genre_books->fetch_all(MYSQLI_ASSOC)
                    ];
                }
                $stmt_genre_books->close();
            }
        }

        // Genre carousel visibility from the already-loaded sections map.
        // A missing row keeps the historical default: enabled.
        $genreCarouselRow = $sectionsOrdered['genre_carousel'] ?? null;
        $genreCarouselEnabled = $genreCarouselRow === null || (int) $genreCarouselRow['is_active'] === 1;

        // Home events preview (respect CMS visibility)
        $homeEvents = [];
        $eventsFeatureEnabled = false;
        try {
            $settingsRepository = new \App\Models\SettingsRepository($db);
            $eventsFeatureEnabled = $settingsRepository->get('cms', 'events_page_enabled', '1') === '1';
        } catch (\Throwable $e) {
            $eventsFeatureEnabled = false;
        }

        if ($eventsFeatureEnabled) {
            $eventsResult = $db->query("
                SELECT id, title, slug, event_date, event_time, featured_image
                FROM events
                WHERE is_active = 1 AND event_date >= CURDATE()
                ORDER BY event_date ASC, event_time ASC, created_at DESC
                LIMIT 3
            ");
            if ($eventsResult) {
                $homeEvents = $eventsResult->fetch_all(MYSQLI_ASSOC);
                $eventsResult->free();
            }

            // Fallback: if no upcoming events, show latest active events
            if (empty($homeEvents)) {
                $fallbackResult = $db->query("
                    SELECT id, title, slug, event_date, event_time, featured_image
                    FROM events
                    WHERE is_active = 1
                    ORDER BY event_date DESC, created_at DESC
                    LIMIT 3
                ");
                if ($fallbackResult) {
                    $homeEvents = $fallbackResult->fetch_all(MYSQLI_ASSOC);
                    $fallbackResult->free();
                }
            }
        }

        // This payload is stored in the SHARED home cache (home_page_data_v2).
        // Strip live availability (copie_*/stato — a stale count is a
        // double-loan risk) AND the private/non-shareable columns (l.* pulled
        // private_comment, lending_patron, search_index, …). Availability is
        // re-read live per request in home() via mergeLiveAvailability().
        $latest_books = array_map([$this, 'stripSharedCacheFields'], $latest_books);
        foreach ($genres_with_books as $gi => $gsection) {
            $genres_with_books[$gi]['books'] = array_map([$this, 'stripSharedCacheFields'], $gsection['books']);
        }

        return [
            'homeContent' => $homeContent,
            'sectionsOrdered' => $sectionsOrdered,
            'heroCovers' => $this->heroCovers($db, $homeContent['hero']['content'] ?? null, $latestBooksSort),
            'latest_books' => $latest_books,
            'latestBooksTotal' => $totalBooks,
            'genres_with_books' => $genres_with_books,
            'genreCarouselEnabled' => $genreCarouselEnabled,
            'eventsFeatureEnabled' => $eventsFeatureEnabled,
            'homeEvents' => $homeEvents,
            'totalBooks' => $totalBooks,
            'availableBooks' => $availableBooks,
            'totalGenres' => count(array_filter($allGenres, static fn (array $g): bool => $g['parent_id'] === null)),
        ];
    }

    /**
     * Get the sort column for the "latest books" section from CMS settings.
     */
    private function getLatestBooksSort(\mysqli $db): string
    {
        $stmt = $db->prepare("SELECT content FROM home_content WHERE section_key = 'latest_books_title' LIMIT 1");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $sort = $row['content'] ?? 'created_at';
        return in_array($sort, ['created_at', 'updated_at'], true) ? $sort : 'created_at';
    }

    /**
     * The genre with this id in the facet tree, and its parent (null for a
     * root). Depth-first; buildGenreHierarchy() keeps a genre in one place
     * only, so the walk cannot revisit a node.
     *
     * @param array<int, array<string, mixed>> $genres
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private static function findGenreInTree(array $genres, int $genreId, ?array $parent = null): array
    {
        foreach ($genres as $genre) {
            if ((int) $genre['id'] === $genreId) {
                return [$genre, $parent];
            }
            if (!empty($genre['children'])) {
                $found = self::findGenreInTree($genre['children'], $genreId, $genre);
                if ($found[0] !== null) {
                    return $found;
                }
            }
        }
        return [null, null];
    }

    /**
     * Get the appropriate genres to display based on current filter selection
     * Implements hierarchical navigation:
     * - Level 0: Show all root genres (parent_id = null)
     * - Level 1: Show children of the selected root genre
     * - Level 2: Show children of a selected genre whose parent is a root
     * - Level 3: Show children of a selected genre at any deeper level
     *
     * @param array $allGenres Full genre hierarchy from buildGenreHierarchy
     * @param int $selectedGenreId Currently selected genre ID (0 = none)
     * @return array ['genres' => display genres, 'level' => current level, 'parent' => parent genre for back button]
     */
    private function getDisplayGenres(mysqli $db, array $allGenres, int $selectedGenreId): array
    {
        if ($selectedGenreId === 0) {
            // Level 0: Show all root genres
            return [
                'genres' => $allGenres,
                'level' => 0,
                'parent' => null
            ];
        }

        // Find the selected genre in the hierarchy by ID, at any depth: the
        // genre facet now lists every level, and so does the filter.
        [$selectedGenreData, $parentGenre] = self::findGenreInTree($allGenres, $selectedGenreId);

        if ($selectedGenreData === null) {
            // Genres without visible books are absent from the facet tree, but
            // a saved catalogue URL can still select one by ID.
            $genre = (new GenereRepository($db))->getById($selectedGenreId);
            $display = ['genres' => $allGenres, 'level' => 0, 'parent' => null];
            if ($genre !== null) {
                $display['selectedGenre'] = ['id' => $selectedGenreId, 'nome' => $genre['nome']];
            }
            return $display;
        }

        // Determine level: if selected genre is a root (no parent), it's level 1
        // If it has a parent, check if parent is root: level 2, otherwise level 3
        $selectedIsRoot = $selectedGenreData['parent_id'] === null || $selectedGenreData['parent_id'] === '' || $selectedGenreData['parent_id'] === 0;
        $level = 0;
        if ($selectedIsRoot) {
            $level = 1; // Selected is Level 1 (Radice), show Level 2 (Generi)
        } elseif ($parentGenre) {
            $parentIsRoot = $parentGenre['parent_id'] === null || $parentGenre['parent_id'] === '' || $parentGenre['parent_id'] === 0;
            $level = $parentIsRoot ? 2 : 3; // Level 2 or 3 selected
        }

        return [
            'genres' => !empty($selectedGenreData['children']) ? $selectedGenreData['children'] : [],
            'level' => $level,
            'parent' => $parentGenre,
            'selectedGenre' => $selectedGenreData
        ];
    }

    public function authorArchiveById(Request $request, Response $response, mysqli $db, int $authorId): Response
    {
        // Query per trovare l'autore by ID
        // #163: also load photo + relevant source/website links for the public page.
        $authorQuery = "SELECT id, nome, pseudonimo, biografia, sito_web, foto, collegamenti FROM autori WHERE id = ? LIMIT 1";
        $stmt = $db->prepare($authorQuery);
        $stmt->bind_param('i', $authorId);
        $stmt->execute();
        $authorResult = $stmt->get_result();

        if ($authorResult->num_rows === 0) {
            return $this->render404($response);
        }

        $author = $authorResult->fetch_assoc();
        $stmt->close();

        return $this->renderAuthorArchive($request, $response, $db, $author, [$authorId]);
    }

    /**
     * Shared author archive for the id route (one identity) and the name route
     * (every same-named identity). Lists every book the person is credited on in
     * ANY role — a translator or illustrator linked from a book page must find
     * that book here — plus their Emeroteca articles when the plugin is active.
     *
     * @param array<string,mixed> $author header identity
     * @param list<int> $authorIds
     */
    private function renderAuthorArchive(Request $request, Response $response, mysqli $db, array $author, array $authorIds): Response
    {
        $params = $request->getQueryParams();
        $limit = 12;
        $page = max(1, (int)($params['page'] ?? 1));
        $offset = ($page - 1) * $limit;

        $idMarks = implode(',', array_fill(0, count($authorIds), '?'));
        $idTypes = str_repeat('i', count($authorIds));

        // Count total books
        $countQuery = "
            SELECT COUNT(DISTINCT l.id) as total
            FROM libri l
            JOIN libri_autori la ON l.id = la.libro_id
            WHERE la.autore_id IN ($idMarks) AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
        ";
        $stmt = $db->prepare($countQuery);
        $stmt->bind_param($idTypes, ...$authorIds);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $totalBooks = $row['total'] ?? 0;
        $totalPages = ceil($totalBooks / $limit);

        // Query per i libri dell'autore. La disponibilità arriva da
        // l.copie_disponibili (via l.*): è il campo canonico mantenuto da
        // DataIntegrity e usato da catalogo/scheda. Ricalcolarla qui contando i
        // prestiti per stato ignorava overlap di date, attivo=1, pendenti con
        // copia e copie non prestabili, mostrando disponibilità incoerenti.
        $booksQuery = "
            SELECT DISTINCT l.*,
                   (SELECT " . \App\Support\AuthorName::displaySql('a2') . " FROM libri_autori la2 JOIN autori a2 ON la2.autore_id = a2.id
                    WHERE la2.libro_id = l.id AND la2.ruolo = 'principale' LIMIT 1) AS autore,
                   (SELECT a2.nome FROM libri_autori la2 JOIN autori a2 ON la2.autore_id = a2.id
                    WHERE la2.libro_id = l.id AND la2.ruolo = 'principale' LIMIT 1) AS autore_principale_nome,
                   e.nome AS editore,
                   g.nome AS genere
            FROM libri l
            JOIN libri_autori la ON l.id = la.libro_id
            LEFT JOIN editori e ON l.editore_id = e.id
            LEFT JOIN generi g ON l.genere_id = g.id
            WHERE la.autore_id IN ($idMarks) AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
            ORDER BY l.anno_pubblicazione DESC, l.titolo ASC
            LIMIT ? OFFSET ?
        ";

        $stmt = $db->prepare($booksQuery);
        $stmt->bind_param($idTypes . 'ii', ...array_merge($authorIds, [$limit, $offset]));
        $stmt->execute();
        $books = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // `autore_ids` is the archive-only any-role filter: the catalogue's
        // `autore_id` is principale/co-autore only and would re-apply that
        // restriction when the unified page overwrites $books/$totalBooks.
        $authorFilters = $this->getFilters([]);
        $authorFilters['autore_ids'] = $authorIds;
        $authorFilters['sort'] = 'publication_desc';
        $authorConditions = $this->buildWhereConditions($authorFilters, $db);
        $authorFrom = 'FROM libri l LEFT JOIN editori e ON e.id=l.editore_id LEFT JOIN generi g ON g.id=l.genere_id LEFT JOIN generi gp ON gp.id=g.parent_id WHERE l.deleted_at IS NULL AND '
            . \App\Support\BookVisibility::catalogue($db, 'l') . ' AND ' . implode(' AND ', $authorConditions['conditions']);
        try {
            $mixed = (new \App\Services\UnifiedCatalogService($db))->page(
                $authorFrom, $this->catalogAuthorSelect($db), $authorConditions['types'], $authorConditions['params'],
                $authorFilters, (int)$totalBooks, $limit, $offset
            );
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Unified catalogue unavailable', ['error' => $e->getMessage()]);
            $mixed = null;
        }
        if ($mixed !== null) {
            $books = $mixed['rows'];
            $totalBooks = $mixed['total'];
            $totalPages = ceil($totalBooks / $limit);
        }
        $totalArticles = $mixed['articles'] ?? 0;

        // Pagination info
        $pagination = [
            'current_page' => $page,
            'total_pages' => $totalPages,
            'total_books' => $totalBooks,
            'has_prev' => $page > 1,
            'has_next' => $page < $totalPages,
            'prev_page' => $page > 1 ? $page - 1 : null,
            'next_page' => $page < $totalPages ? $page + 1 : null
        ];

        // A page past the last one has nothing to list: answering 200 with an
        // empty, self-canonical page is a soft 404 that search engines index.
        if ($page > 1 && $page > $totalPages) {
            return $this->render404($response);
        }

        // Render template
        $container = $this->container;
        ob_start();
        // Title, meta, canonical and JSON-LD are centralized in archive.php.
        $archive_type = 'autore';
        $archive_info = $author;
        include __DIR__ . '/../Views/frontend/archive.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response->withHeader('Content-Type', 'text/html');
    }


    private function getRelatedBooks(mysqli $db, int $book_id, array $book, array $authors, array $seriesBooks = []): array
    {
        $related_books = [];
        // Fetch a superset so the book page can show as many related books as
        // fit the viewport width (the grid shows one row and hides the overflow
        // on narrower screens) instead of a fixed 3. #279-adjacent UX request.
        $limit = 6;
        $allCreatorsSelect = "
            (SELECT GROUP_CONCAT(DISTINCT " . \App\Support\AuthorName::displaySql('a_all') . "
                     ORDER BY (la_all.ruolo = 'principale') DESC,
                              COALESCE(la_all.ordine_credito, 0), la_all.autore_id
                     SEPARATOR ', ')
               FROM libri_autori la_all
               JOIN autori a_all ON a_all.id = la_all.autore_id
              WHERE la_all.libro_id = l.id
                AND la_all.ruolo IN ('principale', 'co-autore'))";
        $primaryCreatorNameSelect = "
            (SELECT a_primary.nome
               FROM libri_autori la_primary
               JOIN autori a_primary ON a_primary.id = la_primary.autore_id
              WHERE la_primary.libro_id = l.id
                AND la_primary.ruolo IN ('principale', 'co-autore')
              ORDER BY (la_primary.ruolo = 'principale') DESC,
                       COALESCE(la_primary.ordine_credito, 0), la_primary.autore_id
              LIMIT 1)";

        // Priority 0: Same series (collana) — reuse pre-fetched seriesBooks to avoid duplicate query
        if (!empty($seriesBooks)) {
            foreach (array_slice($seriesBooks, 0, $limit) as $sb) {
                if (!isset($sb['autori'])) {
                    $sb['autori'] = $sb['autore_principale'] ?? '';
                }
                $related_books[] = $sb;
            }
        }

        // Priorities 1-3 in one ranked query: same author, then same genre,
        // then recent additions. This preserves the previous ordering while
        // avoiding up to three sequential round-trips on every book page.
        if (count($related_books) < $limit) {
            $remaining = $limit - count($related_books);
            $exclude_ids = array_merge([$book_id], array_column($related_books, 'id'));
            $excludePlaceholders = implode(',', array_fill(0, count($exclude_ids), '?'));

            $creatorAuthors = array_values(array_filter(
                $authors,
                static fn (array $author): bool => in_array((string) ($author['ruolo'] ?? ''), ['principale', 'co-autore'], true)
            ));
            $authorIds = array_values(array_filter(array_map('intval', array_column($creatorAuthors, 'id'))));

            $priorityCases = [];
            $priorityTypes = '';
            $priorityParams = [];
            if ($authorIds !== []) {
                $authorPlaceholders = implode(',', array_fill(0, count($authorIds), '?'));
                $priorityCases[] = "WHEN EXISTS (
                    SELECT 1
                      FROM libri_autori la_match
                     WHERE la_match.libro_id = l.id
                       AND la_match.autore_id IN ($authorPlaceholders)
                       AND la_match.ruolo IN ('principale', 'co-autore')
                ) THEN 0";
                $priorityTypes .= str_repeat('i', count($authorIds));
                array_push($priorityParams, ...$authorIds);
            }
            if (!empty($book['genere_id'])) {
                $priorityCases[] = 'WHEN l.genere_id = ? THEN 1';
                $priorityTypes .= 'i';
                $priorityParams[] = (int) $book['genere_id'];
            }
            $priorityOrder = $priorityCases === []
                ? '2'
                : 'CASE ' . implode(' ', $priorityCases) . ' ELSE 2 END';

            $query = "
                SELECT l.*, {$allCreatorsSelect} AS autori,
                       {$primaryCreatorNameSelect} AS autore_principale_nome
                FROM libri l
                WHERE l.id NOT IN ($excludePlaceholders)
                AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                ORDER BY {$priorityOrder}, l.created_at DESC, l.id DESC
                LIMIT ?
            ";

            $stmt = $db->prepare($query);
            if ($stmt) {
                // Placeholder order follows the SQL text: WHERE exclusions,
                // ORDER BY ranking values, then LIMIT.
                $types = str_repeat('i', count($exclude_ids)) . $priorityTypes . 'i';
                $params = array_merge($exclude_ids, $priorityParams, [$remaining]);
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $related_books[] = $row;
                }
                $stmt->close();
            }
        }

        return array_slice($related_books, 0, $limit);
    }

    /**
     * Display events list page
     */
    public function events(Request $request, Response $response, mysqli $db): Response
    {
        // CRITICAL: Set UTF-8 charset
        $db->set_charset('utf8mb4');

        // Check if events page is enabled
        $repository = new \App\Models\SettingsRepository($db);
        $eventsEnabled = $repository->get('cms', 'events_page_enabled', '1');

        if ($eventsEnabled !== '1') {
            // Events page disabled: the site's own 404 (noindex), not a bare string.
            return $this->render404($response);
        }

        // Pagination
        $queryParams = $request->getQueryParams();
        $page = max(1, (int)($queryParams['page'] ?? 1));
        $perPage = 12;
        $offset = ($page - 1) * $perPage;

        // Get total count of active events
        $stmt_count = $db->prepare("SELECT COUNT(*) as total FROM events WHERE is_active = 1");
        $stmt_count->execute();
        $countResult = $stmt_count->get_result();
        $countRow = $countResult->fetch_assoc();
        $totalEvents = $countRow['total'] ?? 0;
        $totalPages = (int)ceil($totalEvents / $perPage);
        $stmt_count->close();

        if ($page > 1 && $page > $totalPages) {
            return $this->render404($response);
        }

        // Get events for current page
        $stmt = $db->prepare("
            SELECT id, title, slug, content, event_date, event_time, featured_image,
                   seo_title, seo_description
            FROM events
            WHERE is_active = 1
            ORDER BY event_date DESC, created_at DESC
            LIMIT ? OFFSET ?
        ");
        $stmt->bind_param('ii', $perPage, $offset);
        $stmt->execute();
        $result = $stmt->get_result();

        $events = [];
        while ($row = $result->fetch_assoc()) {
            $events[] = $row;
        }
        $stmt->close();

        // SEO meta tags for events list page
        $seoTitle = __("Eventi") . ' - ' . \App\Support\ConfigStore::get('app.name');
        $seoDescription = __("Scopri tutti gli eventi organizzati dalla biblioteca");
        $seoCanonical = absoluteUrl(RouteTranslator::route('events'));
        if ($page > 1) {
            // Same policy as catalogue and archives: later pages self-canonicalize.
            $seoCanonical .= '?page=' . $page;
        }
        if ((int) $totalEvents === 0) {
            // An empty listing is thin content: keep it out of the index.
            $seoRobots = 'noindex,follow';
        }

        // Title and subtitle of the header, as written in Settings → CMS → Eventi.
        $eventsHeader = ['title' => __(\App\Support\CatalogHeader::PAGES['events']['title']), 'subtitle' => __(\App\Support\CatalogHeader::PAGES['events']['subtitle'])];
        try {
            $eventsHeader = \App\Support\CatalogHeader::forLocale(new \App\Models\SettingsRepository($db), \App\Support\I18n::getLocale(), 'events');
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Events header texts unavailable', ['error' => $e->getMessage()]);
        }

        $container = $this->container;
        ob_start();
        include __DIR__ . '/../Views/frontend/events.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Display single event page
     */
    public function event(Request $request, Response $response, mysqli $db, array $args): Response
    {
        // CRITICAL: Set UTF-8 charset
        $db->set_charset('utf8mb4');

        $slug = $args['slug'] ?? '';

        // Check if events page is enabled
        $repository = new \App\Models\SettingsRepository($db);
        $eventsEnabled = $repository->get('cms', 'events_page_enabled', '1');

        if ($eventsEnabled !== '1') {
            // The site's own 404 page, in the visitor's language.
            return $this->render404($response);
        }

        // Featured-image layout (issue #137): admin-controlled rendering
        // strategy for the event hero image. Validated against the same
        // allow-list used by SettingsController to defend against legacy/
        // corrupted DB values.
        $eventImageLayoutAllowed = ['full', 'banner', 'contained', 'thumb'];
        $eventImageLayout = strtolower((string) $repository->get('cms', 'event_image_layout', 'contained'));
        if (!in_array($eventImageLayout, $eventImageLayoutAllowed, true) || $eventImageLayout === 'thumb') {
            // A 'thumb' saved before the presets were merged shows the hero cover, as 'contained'.
            $eventImageLayout = 'contained';
        }

        // Get event by slug
        $stmt = $db->prepare("
            SELECT id, title, slug, content, event_date, event_time, featured_image,
                   seo_title, seo_description, seo_keywords, og_image,
                   og_title, og_description, og_type, og_url,
                   twitter_card, twitter_title, twitter_description, twitter_image
            FROM events
            WHERE slug = ? AND is_active = 1
        ");
        $stmt->bind_param('s', $slug);
        $stmt->execute();
        $result = $stmt->get_result();
        $event = $result->fetch_assoc();
        $stmt->close();

        if (!$event) {
            return $this->render404($response);
        }

        // Prepare SEO variables with fallbacks
        $appName = \App\Support\ConfigStore::get('app.name');

        // Extract excerpt from content (first 160 chars of plain text)
        $contentPlain = strip_tags($event['content'] ?? '');
        $excerpt = mb_substr($contentPlain, 0, 160);
        if (mb_strlen($contentPlain) > 160) {
            $excerpt .= '...';
        }

        // SEO meta tags with event-specific data
        $seoTitle = $event['seo_title'] ?: ($event['title'] . ' - ' . $appName);
        $seoDescription = $event['seo_description'] ?: $excerpt;
        $seoKeywords = $event['seo_keywords'] ?? '';
        $seoCanonical = absoluteUrl(RouteTranslator::route('events') . '/' . $event['slug']);

        // Open Graph tags
        $ogTitle = $event['og_title'] ?: $event['title'];
        $ogDescription = $event['og_description'] ?: $seoDescription;
        $ogType = $event['og_type'] ?: 'article';
        $ogUrl = $event['og_url'] ?: $seoCanonical;
        $ogImage = !empty($event['og_image'])
            ? absoluteUrl($event['og_image'])
            : (!empty($event['featured_image']) ? absoluteUrl($event['featured_image']) : null); // null → layout's social image

        // Twitter Card tags
        $twitterCard = $event['twitter_card'] ?: 'summary_large_image';
        $twitterTitle = $event['twitter_title'] ?: $ogTitle;
        $twitterDescription = $event['twitter_description'] ?: $ogDescription;
        $twitterImage = !empty($event['twitter_image']) ? absoluteUrl($event['twitter_image']) : $ogImage;

        // Schema.org Event + breadcrumb (rich results: date, organizer).
        // No location column exists, so none is asserted rather than invented.
        $eventStart = (string) $event['event_date'];
        if (!empty($event['event_time'])) {
            $eventStart .= 'T' . $event['event_time'];
        }
        $eventSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => (string) $event['title'],
            'startDate' => $eventStart,
            'url' => $seoCanonical,
            'organizer' => [
                '@type' => 'Organization',
                'name' => $appName,
                'url' => rtrim(\App\Support\HtmlHelper::getBaseUrl(), '/') . '/',
            ],
        ];
        if ($seoDescription !== '') {
            $eventSchema['description'] = $seoDescription;
        }
        if (!empty($event['featured_image'])) {
            $eventSchema['image'] = absoluteUrl($event['featured_image']);
        }
        $eventBreadcrumbSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => __('Home'), 'item' => rtrim(\App\Support\HtmlHelper::getBaseUrl(), '/') . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => __('Eventi'), 'item' => absoluteUrl(RouteTranslator::route('events'))],
                ['@type' => 'ListItem', 'position' => 3, 'name' => (string) $event['title']],
            ],
        ];
        $seoSchema = json_encode(
            [$eventSchema, $eventBreadcrumbSchema],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
        );

        // Related events (upcoming, excluding current)
        $relatedEvents = [];
        $stmtRelated = $db->prepare("
            SELECT id, title, slug, event_date, event_time, featured_image
            FROM events
            WHERE is_active = 1 AND id != ? AND event_date >= CURDATE()
            ORDER BY event_date ASC, event_time ASC, id ASC
            LIMIT 3
        ");
        if ($stmtRelated) {
            $eventId = $event['id'];
            $stmtRelated->bind_param('i', $eventId);
            $stmtRelated->execute();
            $resultRelated = $stmtRelated->get_result();
            while ($row = $resultRelated->fetch_assoc()) {
                $relatedEvents[] = $row;
            }
            $stmtRelated->close();
        }

        $container = $this->container;
        ob_start();
        include __DIR__ . '/../Views/frontend/event-detail.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }
}
?>
