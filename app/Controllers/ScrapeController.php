<?php
declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\DeweyAutoPopulator;
use App\Support\HttpClient;
use App\Support\IsbnFormatter;
use App\Support\SecureLogger;

class ScrapeController
{
    /**
     * Deterministic scraper fixtures for browser CI.
     *
     * This is deliberately opt-in and is never enabled by application config:
     * only the isolated CI virtual host sets PINAKES_E2E_SCRAPER_STUB=1. Keeping
     * network providers out of regression tests prevents upstream outages and
     * metadata changes from producing false failures or false passes.
     */
    private function isE2eScraperStubEnabled(): bool
    {
        $flag = $_ENV['PINAKES_E2E_SCRAPER_STUB']
            ?? getenv('PINAKES_E2E_SCRAPER_STUB')
            ?: '';
        return $flag === '1' || strtolower((string) $flag) === 'true';
    }

    /** @return array<string,mixed>|null */
    private function e2eScraperStubPayload(string $identifier): ?array
    {
        $cover = '/uploads/copertine/placeholder.jpg';
        $fixtures = [
            '9780140328721' => [
                'title' => 'Fantastic Mr. Fox',
                'authors' => ['Roald Dahl'],
                'publisher' => 'Puffin Books',
                'pubDate' => '2007',
                'year' => 2007,
                'image' => $cover,
                'source' => 'https://openlibrary.org',
                '_primary_source' => 'open-library',
                'tipo_media' => 'libro',
                'format' => 'cartaceo',
                'isbn' => $identifier,
                'isbn13' => $identifier,
            ],
            '9788804671664' => [
                'title' => 'E2E Italian catalogue fixture',
                'authors' => ['E2E Author'],
                'publisher' => 'E2E Editore',
                'pubDate' => '2016',
                'year' => 2016,
                'image' => $cover,
                'source' => 'https://openlibrary.org',
                '_primary_source' => 'open-library',
                'tipo_media' => 'libro',
                'format' => 'cartaceo',
                'isbn' => $identifier,
                'isbn13' => $identifier,
                'classificazione_dewey' => '188',
            ],
            // Edition, place and contributors (#412 follow-up): every source
            // hands these to the form under the same keys.
            '9788807900389' => [
                'title' => 'Il fu Mattia Pascal',
                'authors' => ['Luigi Pirandello'],
                'publisher' => 'Feltrinelli',
                'year' => 2013,
                'image' => $cover,
                'source' => 'https://opac.sbn.it',
                'tipo_media' => 'libro',
                'isbn' => $identifier,
                'isbn13' => $identifier,
                'edition' => '13',
                'place' => 'Milano',
                'editor' => ['Antonio Gagliardi'],
                'translator' => 'E2E Traduttore',
                'notes' => 'Collana: Universale Economica',
            ],
            '0720642442524' => [
                'title' => 'Nevermind',
                'authors' => ['Nirvana'],
                'publisher' => 'DGC',
                'pubDate' => '1991',
                'year' => 1991,
                'image' => $cover,
                'source' => 'discogs',
                'tipo_media' => 'disco',
                'format' => 'cd_audio',
                'ean' => $identifier,
            ],
            '5099902894225' => [
                'title' => 'Meddle',
                'authors' => ['Pink Floyd'],
                'publisher' => 'Harvest',
                'pubDate' => '1971',
                'year' => 1971,
                'image' => $cover,
                'source' => 'discogs',
                'tipo_media' => 'disco',
                'format' => 'cd_audio',
                'ean' => $identifier,
            ],
        ];

        return $fixtures[$identifier] ?? null;
    }

    /**
     * Normalize text by removing MARC-8 control characters and collapsing whitespace
     * MARC-8 uses NSB (0x88, 0x98) and NSE (0x89, 0x9C) for non-sorting blocks
     */
    private function normalizeText(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        return \App\Support\BookDataMerger::cleanText($text);
    }

    /**
     * Normalize all text fields in scraped data
     * Removes MARC-8 control characters and normalizes whitespace for ALL text fields
     */
    private function normalizeScrapedData(array $data): array
    {
        // Normalize ALL text fields that could come from any scraping source
        // This includes Z39.50/SRU (MARC), SBN, Open Library, Google Books, etc.
        $textFields = [
            'title', 'subtitle', 'publisher', 'description',
            'series', 'collana',  // Series/collection name
            'keywords', 'language',
            'author',  // Single author string
            'translator',
            'illustrator',
            'colorist',
            'source', 'notes',
            'edition', 'format',
            'place', 'country',  // Publication place
        ];
        foreach ($textFields as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = $this->normalizeText($data[$field]);
            }
        }

        // Edition and place as a reader writes them, whichever source sent
        // them: no ISBD brackets, no "[S.l.]" standing in for a place.
        if (isset($data['edition']) && is_string($data['edition'])) {
            $data['edition'] = \App\Support\EditionStatement::clean($data['edition']);
        }
        if (isset($data['place']) && is_string($data['place'])) {
            $data['place'] = \App\Support\PublicationPlace::clean($data['place']);
        }
        foreach (['edition', 'place'] as $field) {
            if (($data[$field] ?? null) === '') {
                unset($data[$field]);
            }
        }

        // Normalize authors array
        if (isset($data['authors']) && is_array($data['authors'])) {
            // A source may send names or objects with a "name" (API Book Scraper does):
            // cast to string, an object would become the author "Array".
            $data['authors'] = array_values(array_filter(array_map(function ($a): string {
                $name = is_array($a) ? ($a['name'] ?? null) : $a;
                return is_string($name) ? $this->normalizeText($name) : '';
            }, $data['authors']), static fn(string $a): bool => $a !== ''));
        }
        // Editors: one name or a list (SBN, SRU and Open Library send a list)
        // Only names are kept: a number, a nested list or an object is not one.
        if (array_key_exists('editor', $data)) {
            $editors = is_array($data['editor']) ? $data['editor'] : [$data['editor']];
            $editors = array_values(array_filter(array_map(
                fn($e): string => is_string($e) ? $this->normalizeText($e) : '',
                $editors
            ), static fn(string $e): bool => $e !== ''));
            if ($editors === []) {
                unset($data['editor']);
            } else {
                $data['editor'] = $editors;
            }
        }
        // Translator and illustrator: the form takes one name each
        foreach (['translator', 'illustrator', 'colorist'] as $role) {
            if (array_key_exists($role, $data) && is_array($data[$role])) {
                $first = array_values(array_filter($data[$role], static fn($n): bool => is_string($n) && trim($n) !== ''))[0] ?? null;
                if ($first === null) {
                    unset($data[$role]);
                } else {
                    $data[$role] = $this->normalizeText($first);
                }
            }
        }

        // Normalize any other string fields we might have missed
        // This is a safety net for plugin-provided data
        $skipFields = ['isbn', 'isbn10', 'isbn13', 'ean', 'image', 'pubDate', 'year', 'pages', 'price', 'classificazione_dewey', 'classificazione_dowey'];
        foreach ($data as $key => $value) {
            if (is_string($value) && !in_array($key, $textFields) && !in_array($key, $skipFields)) {
                // Skip URLs and date-like values
                if (!preg_match('/^https?:\/\//i', $value) && !preg_match('/^\d{4}(-\d{2})?(-\d{2})?$/', $value)) {
                    $data[$key] = $this->normalizeText($value);
                }
            }
        }

        return $data;
    }

    /** Internal callers can retry plugin fetches; HTTP routes keep a single attempt. */
    public function byIsbn(Request $request, Response $response, int $maxAttempts = 1, string $context = 'Scraping'): Response
    {
        // FIX F003: Only release the PHP session lock when this is the top-level
        // HTTP entry point (route /api/scrape/isbn). In-process callers like
        // LibriController::fetchCover(), Support\ScrapingService::scrapeBookData()
        // (invoked by LibraryThingImportController, CsvImportController,
        // BulkEnrichmentService, etc.) also call byIsbn() in-process — calling
        // session_write_close() there would silently discard subsequent
        // $_SESSION writes by the caller (flash messages, CSRF rotations,
        // success states would evaporate).
        //
        // The HTTP route handler in app/Routes/web.php sets the
        // 'scrape.http_entry' request attribute to mark itself as the top-level
        // HTTP call. In-process callers pass a mock request that lacks this
        // attribute, so they keep the session lock held by their original
        // top-level request — preserving correctness for $_SESSION writes after
        // the scrape returns.
        //
        // Rationale for the original session_write_close(): release the lock so
        // concurrent requests from the same session (e.g. browser navigation
        // while a 10–30 s external API call is in flight) don't block waiting
        // for the lock. This optimisation only matters for the HTTP endpoint;
        // in-process callers are already serial within their own HTTP request,
        // so closing the session for them is both unnecessary and harmful.
        $isHttpEntry = (bool) $request->getAttribute('scrape.http_entry', false);
        if ($isHttpEntry && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
            // @session-unsafe: session is now closed for this request. Hook callbacks
            // (\App\Support\Hooks::apply()) MUST NOT read OR write $_SESSION after this
            // point — reads return a stale snapshot, writes are silently discarded.
        }

        $rawIdentifier = trim((string)($request->getQueryParams()['isbn'] ?? ''));
        if ($rawIdentifier === '') {
            $response->getBody()->write(json_encode([
                'error' => __('Parametro ISBN mancante.'),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        if ($this->isE2eScraperStubEnabled()) {
            $stubPayload = $this->e2eScraperStubPayload($rawIdentifier);
            if ($stubPayload !== null) {
                $response->getBody()->write((string) json_encode(
                    $stubPayload,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ));
                return $response->withHeader('Content-Type', 'application/json');
            }
        }
        // SSRF Protection: Validate ISBN format before constructing URL
        // A typed ISBN keeps working with an "ISBN" label, dots or Unicode
        // dashes/spaces; its compact form is what every source receives.
        $typedIsbn = IsbnFormatter::typedIsbn($rawIdentifier);
        $cleanIsbn = $typedIsbn ?? preg_replace('/[^0-9X]/', '', strtoupper($rawIdentifier));

        // Validate ISBN format (ISBN-10 or ISBN-13)
        $bookVariants = $typedIsbn !== null ? IsbnFormatter::bookVariants($typedIsbn) : [];
        $isBookIsbn = $bookVariants !== [];
        $isValid = $isBookIsbn;

        // Hook: scrape.isbn.validate — Allow custom ISBN validation.
        //
        // Positional args passed to plugin callbacks:
        //   [0] $rawIdentifier  — original user input, preserves letters/spaces
        //                         (plugins matching Cat# like "CDP 7912682"
        //                         need this form — the discogs plugin relies
        //                         on pos 1 being raw, see DiscogsPlugin::validateBarcode).
        //   [1] 'user_input'    — source tag, lets plugins scope behaviour.
        //   [2] $cleanIsbn      — digits-only normalised form, for plugins
        //                         that want both representations.
        //
        // Existing 2-arg signatures keep working — PHP silently ignores
        // extra positional args beyond the declared parameter list.
        $isValid = \App\Support\Hooks::apply(
            'scrape.isbn.validate',
            $isValid,
            [$rawIdentifier, 'user_input', $cleanIsbn]
        );

        if (!$isValid) {
            $response->getBody()->write(json_encode([
                'error' => __('Formato ISBN non valido.'),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Built-in ISBN requests should keep their canonical numeric form.
        // Plugin-accepted identifiers (Discogs Cat#, UPC/EAN barcodes, etc.)
        // must preserve the original user input so plugins can route/search
        // by the correct external parameter.
        $searchIdentifier = $isBookIsbn ? $cleanIsbn : $rawIdentifier;

        // Get available scraping sources
        $sources = $this->getDefaultSources();

        // Hook: scrape.sources - Allow plugins to add custom scraping sources
        $sources = \App\Support\Hooks::apply('scrape.sources', $sources, [$searchIdentifier]);

        // Check if any sources are available
        if (empty($sources)) {
            SecureLogger::debug('[ScrapeController] No scraping sources available');
            $response->getBody()->write(json_encode([
                'error' => __('Nessuna fonte di scraping disponibile. Installa almeno un plugin di scraping (es. Open Library o Scraping Pro).'),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(503)->withHeader('Content-Type', 'application/json');
        }

        SecureLogger::debug('[ScrapeController] Available sources', ['sources' => array_keys($sources)]);

        // Hook: scrape.fetch.custom - Allow plugins to completely replace scraping logic
        $customResult = $this->fetchPluginData($sources, $searchIdentifier, $maxAttempts, $context);

        // Check if plugin result has a title (complete data) or only partial data (e.g., cover only)
        $hasCompleteData = self::hasTitle($customResult);

        if ($hasCompleteData) {
            SecureLogger::debug('[ScrapeController] ISBN found via plugins', ['isbn' => $searchIdentifier]);

            // Plugin handled scraping completely, use its result
            $payload = $customResult;

            // Plugin returned metadata but no cover image — try built-in sources for cover
            if ($isBookIsbn && empty($payload['image'])) {
                SecureLogger::debug('[ScrapeController] Plugin data has no cover, trying built-in sources', ['isbn' => $searchIdentifier]);
                // The cover is optional: a failing lookup keeps the metadata.
                try {
                    $coverUrl = $this->findCoverFromBuiltinSources($searchIdentifier);
                } catch (\Throwable $coverError) {
                    $coverUrl = null;
                    SecureLogger::warning('[ScrapeController] Built-in cover lookup failed', ['isbn' => $searchIdentifier, 'error' => $coverError->getMessage()]);
                }
                if ($coverUrl !== null) {
                    $payload['image'] = $coverUrl;
                    SecureLogger::debug('[ScrapeController] Cover found from built-in source', ['isbn' => $searchIdentifier]);
                }
            }

            // Hook: scrape.data.modify - Let plugins enrich/transform the raw
            // payload BEFORE normalization, so any field they set/correct
            // (tipo_media, format, ISBN, cover) flows through the normalizers
            // below instead of being decided without it. scraping-pro fires this
            // in its own parse path; single-source setups (discogs alone, or the
            // built-in fallback) only reach it here, so we emit it for every
            // result. enrichWithDiscogsData is idempotent (early return when a
            // cover already exists), so a double-fire is harmless.
            $dataModifyContext = ['source' => 'core', 'identifier' => $searchIdentifier];
            $payload = \App\Support\Hooks::apply('scrape.data.modify', $payload, [$searchIdentifier, $dataModifyContext, $payload]);

            // Normalize text fields (remove MARC-8 control characters, collapse whitespace)
            $payload = $this->normalizeScrapedData($payload);

            // Try to enrich with SBN data if Dewey is missing
            if (empty($payload['classificazione_dewey'])) {
                $payload = $this->enrichWithSbnData($payload, $searchIdentifier, $sources);
            }

            $payload = $this->ensureTipoMedia($payload);

            // Normalize ISBN fields (auto-calculate missing isbn10/isbn13)
            $payload = $this->normalizeIsbnFields($payload, $searchIdentifier);

            // Hook: scrape.response - Modify final JSON response
            $payload = \App\Support\Hooks::apply('scrape.response', $payload, [$searchIdentifier, $sources, ['timestamp' => time()]]);

            // Auto-populate Dewey JSON if classification found (language-aware)
            DeweyAutoPopulator::processBookData($payload);

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                SecureLogger::error('[ScrapeController] JSON encode failed', [
                    'isbn' => $searchIdentifier,
                    'json_error' => json_last_error_msg()
                ]);
                $response->getBody()->write(json_encode([
                    'error' => __('Impossibile generare la risposta JSON.'),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            $response->getBody()->write($json);
            return $response->withHeader('Content-Type', 'application/json');
        }

        // Plugins returned no data or only partial data (e.g., cover only) - try built-in fallbacks
        SecureLogger::debug('[ScrapeController] Trying built-in fallbacks', ['isbn' => $searchIdentifier]);

        // Built-in fallback: try Google Books (no key or env GOOGLE_BOOKS_API_KEY) then Open Library
        $fallbackData = $isBookIsbn ? $this->fallbackFromGoogleBooks($searchIdentifier) : null;
        if ($isBookIsbn && !self::hasTitle($fallbackData)) {
            $fallbackData = $this->fallbackFromOpenLibrary($searchIdentifier);
        }

        if ($fallbackData !== null && self::hasTitle($fallbackData)) {
            // Merge partial plugin data into fallback data
            if (is_array($customResult)) {
                // Fallback data is the base, plugin data fills gaps (like cover)
                foreach ($customResult as $key => $value) {
                    // Check if fallback value is empty or missing
                    $fallbackEmpty = !isset($fallbackData[$key])
                        || $fallbackData[$key] === ''
                        || $fallbackData[$key] === [];
                    if ($fallbackEmpty) {
                        $fallbackData[$key] = $value;
                    }
                }
                SecureLogger::debug('[ScrapeController] Merged plugin partial data', ['isbn' => $searchIdentifier]);
            }

            // Hook: scrape.data.modify - Same plugin enrichment opportunity for
            // the built-in fallback path (Google Books / Open Library), fired
            // BEFORE normalization so plugin-set fields are normalized too; see
            // the custom-result branch above for the rationale.
            $dataModifyContext = ['source' => 'core', 'identifier' => $searchIdentifier];
            $fallbackData = \App\Support\Hooks::apply('scrape.data.modify', $fallbackData, [$searchIdentifier, $dataModifyContext, $fallbackData]);

            // Normalize text fields (remove MARC-8 control characters, collapse whitespace)
            $fallbackData = $this->normalizeScrapedData($fallbackData);

            // Try to enrich with SBN data if Dewey is missing
            if (empty($fallbackData['classificazione_dewey'])) {
                $fallbackData = $this->enrichWithSbnData($fallbackData, $searchIdentifier, $sources);
            }

            $fallbackData = $this->ensureTipoMedia($fallbackData);

            // Normalize ISBN fields (auto-calculate missing isbn10/isbn13)
            $fallbackData = $this->normalizeIsbnFields($fallbackData, $searchIdentifier);

            // Ensure plugins can still modify/log the final payload just like regular results
            $fallbackData = \App\Support\Hooks::apply('scrape.response', $fallbackData, [$searchIdentifier, $sources, ['timestamp' => time()]]);

            // Auto-populate Dewey JSON if classification found (language-aware)
            DeweyAutoPopulator::processBookData($fallbackData);

            $json = json_encode($fallbackData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                SecureLogger::error('[ScrapeController] JSON encode failed (fallback)', [
                    'isbn' => $searchIdentifier,
                    'json_error' => json_last_error_msg()
                ]);
                $response->getBody()->write(json_encode([
                    'error' => __('Impossibile generare la risposta JSON.'),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            $response->getBody()->write($json);
            return $response->withHeader('Content-Type', 'application/json');
        }

        // Even for 404, provide normalized ISBN variants for form population
        $errorData = [
            'error' => sprintf(
                __('ISBN non trovato. Fonti consultate: %s'),
                implode(', ', array_map(fn($s) => $s['name'] ?? 'Unknown', $sources))
            ),
            'isbn' => $searchIdentifier,
            'sources_checked' => array_keys($sources),
        ];

        // Add calculated ISBN variants so form can populate isbn10/isbn13 fields
        $variants = $bookVariants;
        if (!empty($variants['isbn10'])) {
            $errorData['isbn10'] = $variants['isbn10'];
        }
        if (!empty($variants['isbn13'])) {
            $errorData['isbn13'] = $variants['isbn13'];
        }

        $response->getBody()->write(json_encode($errorData, JSON_UNESCAPED_UNICODE));

        return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
    }

    /**
     * Retry plugin fetches before built-in fallback. Finalization happens once,
     * after a complete result or after fallback has filled partial plugin data.
     * HTTP callers use one attempt; imports retain their retry/backoff policy.
     */
    private function fetchPluginData(array $sources, string $identifier, int $maxAttempts, string $context): ?array
    {
        if (!\App\Support\Hooks::has('scrape.fetch.custom')) {
            return null;
        }

        $maxAttempts = max(1, $maxAttempts);
        $delaySeconds = 1;
        $partial = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $result = \App\Support\Hooks::apply('scrape.fetch.custom', null, [$sources, $identifier]);
                if (is_array($result)) {
                    // A later attempt only adds what it actually found: an
                    // empty or thinner retry must not drop the cover (or any
                    // other field) an earlier attempt already returned.
                    $partial = array_merge($partial ?? [], array_filter(
                        $result,
                        static fn ($value): bool => $value !== null && $value !== [] && (!is_string($value) || trim($value) !== '')
                    ));
                    if (self::hasTitle($partial)) {
                        return $partial;
                    }
                }
            } catch (\Throwable $e) {
                SecureLogger::warning('Scraping plugin: tentativo fallito', [
                    'context' => $context,
                    'isbn' => $identifier,
                    'attempt' => $attempt,
                    'maxAttempts' => $maxAttempts,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($attempt < $maxAttempts) {
                sleep($delaySeconds);
                $delaySeconds = min($delaySeconds * 2, 8);
            }
        }

        return $partial === [] ? null : $partial;
    }

    private static function hasTitle(?array $data): bool
    {
        $title = $data['title'] ?? null;
        return is_string($title) && trim($title) !== '';
    }

    /**
     * Get default scraping sources
     *
     * @return array Array of scraping sources
     */
    private function getDefaultSources(): array
    {
        // Built-in sources always available (no plugin required)
        return [
            'google_books' => [
                'name' => 'Google Books',
                'url_pattern' => 'https://www.googleapis.com/books/v1/volumes?q=isbn:{isbn}',
                'priority' => 50,
                'fields' => ['title', 'authors', 'publisher', 'description', 'image', 'pages', 'isbn'],
            ],
            'openlibrary' => [
                'name' => 'Open Library',
                'url_pattern' => 'https://openlibrary.org/isbn/{isbn}.json',
                'priority' => 60,
                'fields' => ['title', 'authors', 'publisher', 'description', 'image'],
            ],
        ];
    }

    /**
     * Minimal Google Books fallback when no plugin handled the ISBN.
     */
    private function fallbackFromGoogleBooks(string $isbn): ?array
    {
        // Rate limiting to prevent API bans
        if (!$this->checkRateLimit('google_books', 60)) {
            SecureLogger::debug('[ScrapeController] Google Books API rate limit exceeded', ['isbn' => $isbn]);
            return null;
        }

        $apiKey = getenv('GOOGLE_BOOKS_API_KEY') ?: '';
        $url = "https://www.googleapis.com/books/v1/volumes?q=isbn:" . urlencode($isbn);
        if ($apiKey !== '') {
            $url .= '&key=' . urlencode($apiKey);
        }

        $json = $this->safeHttpGet($url, 5);
        if (!$json) {
            return null;
        }

        $payload = json_decode($json, true);
        $item = is_array($payload) ? ($payload['items'][0] ?? null) : null;
        $info = is_array($item) ? ($item['volumeInfo'] ?? null) : null;
        if (!is_array($info)) {
            return null;
        }

        $authors = isset($info['authors']) && is_array($info['authors']) ? $info['authors'] : [];

        // Extract best quality image
        $image = null;
        if (!empty($info['imageLinks'])) {
            $imageLinks = $info['imageLinks'];
            $image = $imageLinks['extraLarge'] ?? $imageLinks['large'] ?? $imageLinks['medium'] ??
                     $imageLinks['small'] ?? $imageLinks['thumbnail'] ?? $imageLinks['smallThumbnail'] ?? null;
        }

        // Extract ISBN-13 and ISBN-10
        $isbn13 = '';
        $isbn10 = '';
        $isbnField = $isbn;
        if (!empty($info['industryIdentifiers']) && is_array($info['industryIdentifiers'])) {
            foreach ($info['industryIdentifiers'] as $id) {
                if (($id['type'] ?? '') === 'ISBN_13' && !empty($id['identifier'])) {
                    $isbn13 = $id['identifier'];
                    $isbnField = $isbn13;  // Prefer ISBN-13 as primary
                } elseif (($id['type'] ?? '') === 'ISBN_10' && !empty($id['identifier'])) {
                    $isbn10 = $id['identifier'];
                    // Use ISBN-10 as fallback if no ISBN-13
                    if (!$isbn13) {
                        $isbnField = $isbn10;
                    }
                }
            }
        }

        // Extract categories for keywords
        $keywords = '';
        if (!empty($info['categories']) && is_array($info['categories'])) {
            $keywords = implode(', ', $info['categories']);
        }

        // Extract price from saleInfo
        // Try retailPrice first, fallback to listPrice
        $price = null;
        if (!empty($item['saleInfo']['retailPrice'])) {
            $priceData = $item['saleInfo']['retailPrice'];
            $amount = $priceData['amount'] ?? null;
            $currency = $priceData['currencyCode'] ?? 'EUR';
            if ($amount !== null) {
                $price = number_format((float)$amount, 2, '.', '') . ' ' . $currency;
            }
        } elseif (!empty($item['saleInfo']['listPrice'])) {
            // Fallback to listPrice if retailPrice not available
            $priceData = $item['saleInfo']['listPrice'];
            $amount = $priceData['amount'] ?? null;
            $currency = $priceData['currencyCode'] ?? 'EUR';
            if ($amount !== null) {
                $price = number_format((float)$amount, 2, '.', '') . ' ' . $currency;
            }
        }

        // Extract and normalize publication date
        $pubDate = $info['publishedDate'] ?? '';
        $year = '';
        if ($pubDate) {
            // Normalize ISO 8601 datetime to simple date
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T/', $pubDate, $matches)) {
                // ISO format with time: "2018-05-03T00:00:00+02:00" -> "2018-05-03"
                $pubDate = "{$matches[1]}-{$matches[2]}-{$matches[3]}";
            }

            $year = substr($pubDate, 0, 4);
            // Keep YYYY-MM-DD ISO format for API consistency; frontend will format for display
        }

        // Extract language
        $language = $info['language'] ?? '';
        if ($language) {
            $languageNames = [
                'it' => 'Italiano', 'en' => 'English', 'fr' => 'Français',
                'de' => 'Deutsch', 'es' => 'Español', 'pt' => 'Português',
                'ru' => 'Русский', 'zh' => '中文', 'ja' => '日本語',
                'ar' => 'العربية', 'nl' => 'Nederlands', 'sv' => 'Svenska',
                'no' => 'Norsk', 'da' => 'Dansk', 'fi' => 'Suomi',
                'pl' => 'Polski', 'cs' => 'Čeština', 'hu' => 'Magyar',
                'ro' => 'Română', 'el' => 'Ελληνικά', 'tr' => 'Türkçe',
                'he' => 'עברית', 'hi' => 'हिन्दी', 'ko' => '한국어',
                'th' => 'ไทย', 'la' => 'Latina',
            ];
            $language = $languageNames[$language] ?? strtoupper($language);
        }

        return [
            'specialist' => ['soggetti' => $info['categories'] ?? []],
            'title' => $info['title'] ?? '',
            'subtitle' => $info['subtitle'] ?? '',
            'authors' => $authors,
            'publisher' => $info['publisher'] ?? '',
            'pubDate' => $pubDate,
            'year' => $year,
            'pages' => $info['pageCount'] ?? '',
            'isbn' => $isbnField ?: $isbn,
            'isbn10' => $isbn10,
            'isbn13' => $isbn13,
            'ean' => self::scrapedBookVariants(['isbn13' => $isbn13, 'isbn10' => $isbn10, 'isbn' => $isbn])['isbn13'] ?? null,
            'description' => $info['description'] ?? '',
            'image' => $image,
            'language' => $language,
            'keywords' => $keywords,
            'price' => $price,
        ];
    }

    /**
     * Minimal Open Library fallback when no plugin handled the ISBN.
     */
    private function fallbackFromOpenLibrary(string $isbn): ?array
    {
        // Rate limiting to prevent API bans
        if (!$this->checkRateLimit('openlibrary', 60)) {
            SecureLogger::debug('[ScrapeController] Open Library API rate limit exceeded', ['isbn' => $isbn]);
            return null;
        }

        $url = "https://openlibrary.org/isbn/" . urlencode($isbn) . ".json";
        $json = $this->safeHttpGet($url, 5);
        if (!$json) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        $title = $data['title'] ?? '';
        if ($title === '') {
            return null;
        }

        $authors = [];
        if (!empty($data['authors']) && is_array($data['authors'])) {
            foreach ($data['authors'] as $author) {
                // The key comes from the provider's response: accept only the
                // canonical OpenLibrary author path, so it cannot steer the
                // fetch to another path or host ("@evil", "/../", "?q=").
                $authorKey = is_array($author) ? ($author['key'] ?? null) : null;
                if (self::isOpenLibraryAuthorKey($authorKey)) {
                    $authorJson = $this->safeHttpGet('https://openlibrary.org' . $authorKey . '.json', 5, true);
                    if ($authorJson) {
                        $a = json_decode($authorJson, true);
                        if (!empty($a['name'])) {
                            $authors[] = $a['name'];
                        }
                    }
                }
            }
        }

        $cover = null;
        if (!empty($data['covers'][0])) {
            $cover = "https://covers.openlibrary.org/b/id/{$data['covers'][0]}-L.jpg";
        }

        return [
            'title' => $title,
            'specialist' => [
                'soggetti' => $data['subjects'] ?? [],
                'indice' => is_array($data['table_of_contents'] ?? null) ? implode("\n", array_column($data['table_of_contents'], 'title')) : '',
                'legatura' => $data['physical_format'] ?? '',
            ],
            'subtitle' => $data['subtitle'] ?? '',
            'authors' => $authors,
            'publisher' => $data['publishers'][0] ?? '',
            'pubDate' => $data['publish_date'] ?? '',
            'pages' => $data['number_of_pages'] ?? '',
            'isbn' => $isbn,
            'description' => is_array($data['description'] ?? null) ? ($data['description']['value'] ?? '') : ($data['description'] ?? ''),
            'image' => $cover,
            'edition' => trim((string) ($data['edition_name'] ?? '')),
            'place' => \App\Support\PublicationPlace::fromList(
                is_array($data['publish_places'] ?? null) ? $data['publish_places'] : []
            ),
        ];
    }

    /**
     * Try built-in sources (Google Books, Open Library) for cover image only.
     * Used when a plugin returned complete metadata but no cover image.
     *
     * @param string $isbn ISBN to search
     * @return string|null Cover image URL or null
     */
    public function findCoverFromBuiltinSources(string $isbn): ?string
    {
        // 1. Try Google Books (reliable, has good cover database)
        $gbData = $this->fallbackFromGoogleBooks($isbn);
        if (!empty($gbData['image'])) {
            return $gbData['image'];
        }

        // 2. Try Open Library (has covers for many editions)
        $olData = $this->fallbackFromOpenLibrary($isbn);
        if (!empty($olData['image'])) {
            return $olData['image'];
        }

        return null;
    }

    /**
     * True for a canonical OpenLibrary author key ("/authors/OL123A").
     */
    public static function isOpenLibraryAuthorKey(mixed $key): bool
    {
        return is_string($key) && preg_match('#^/authors/OL\d+A$#D', $key) === 1;
    }

    /**
     * Safe HTTP GET with timeout and basic validation.
     */
    private function safeHttpGet(string $url, int $timeout = 5, bool $ssrfGuard = false): ?string
    {
        // Routed through the shared HttpClient (Guzzle): same timeouts, SSL
        // verification, User-Agent and http/https-only redirect policy as the
        // previous curl call. Returns null on transport failure or HTTP >= 400.
        // $ssrfGuard pins the vetted public IP and refuses cross-host
        // redirects, for URLs built from provider-supplied data.
        $res = HttpClient::get($url, [], [
            'connect_timeout' => max(1, $timeout),
            'timeout' => max(2, $timeout + 2),
            'max_redirects' => 3,
            'ssrf_guard' => $ssrfGuard,
        ]);

        if (!$res['ok'] || $res['status'] >= 400) {
            return null;
        }

        return $res['body'];
    }

    /**
     * Check rate limit for external API calls
     * Prevents IP bans from Google Books and Open Library due to excessive requests
     *
     * @param string $apiName Nome API (es. 'google_books', 'openlibrary')
     * @param int $maxCallsPerMinute Max chiamate al minuto (default 60 — safe for all public APIs, allows batch imports)
     * @return bool True se OK, False se rate limit superato
     */
    private function checkRateLimit(string $apiName, int $maxCallsPerMinute = 60): bool
    {
        $storageDir = __DIR__ . '/../../storage/rate_limits';
        if (!is_dir($storageDir)) {
            if (!@mkdir($storageDir, 0755, true) && !is_dir($storageDir)) {
                return true; // Fail open: allow call if storage unavailable
            }
        }

        $rateLimitFile = $storageDir . '/' . $apiName . '.json';

        // Use flock for atomic read-modify-write to prevent TOCTOU race condition
        $fp = fopen($rateLimitFile, 'c+');
        if (!$fp) {
            return true; // Fail open if file can't be opened
        }

        flock($fp, LOCK_EX);
        $now = time();

        // Load existing rate limit data
        $data = ['calls' => [], 'last_cleanup' => $now];
        $json = stream_get_contents($fp);
        if ($json !== false && $json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }

        // Remove calls older than 60 seconds
        $data['calls'] = array_values(array_filter($data['calls'], fn($timestamp) => ($now - $timestamp) < 60));

        // Check if rate limit exceeded
        if (\count($data['calls']) >= $maxCallsPerMinute) {
            SecureLogger::debug('[ScrapeController] Rate limit exceeded', [
                'api' => $apiName,
                'calls' => \count($data['calls']),
                'limit' => $maxCallsPerMinute
            ]);
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }

        // Record this call
        $data['calls'][] = $now;
        $data['last_cleanup'] = $now;

        // Write back atomically
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        flock($fp, LOCK_UN);
        fclose($fp);

        return true;
    }

    /**
     * Try to enrich book data with SBN-specific fields (Dewey, etc.)
     * by querying with alternate ISBN variants.
     *
     * This method gracefully handles the case where the SBN plugin is not installed.
     *
     * @param array $data Existing book data
     * @param string $originalIsbn The ISBN that was originally searched
     * @param array $sources The scraping sources of this search: with 'sbn' among them the
     *                       plugin has already asked SBN for the original ISBN
     * @return array Enriched book data
     */
    private function enrichWithSbnData(array $data, string $originalIsbn, array $sources = []): array
    {
        // Get all ISBN variants (including from scraped data)
        $variants = self::scrapedBookVariants($data) ?: IsbnFormatter::bookVariants($originalIsbn);

        // No variants to try
        if (empty($variants)) {
            return $data;
        }

        // Check if SBN plugin is installed
        $sbnClientPath = dirname(__DIR__, 2) . '/storage/plugins/z39-server/classes/SbnClient.php';
        if (!file_exists($sbnClientPath)) {
            SecureLogger::debug('[ScrapeController] SBN plugin not installed, skipping enrichment');
            return $data;
        }

        try {
            if (!self::sbnLookupEnabled()) {
                SecureLogger::debug('[ScrapeController] SBN disabled in the Z39 settings, skipping enrichment');
                return $data;
            }
            require_once $sbnClientPath;
            $sbnClient = new \Plugins\Z39Server\Classes\SbnClient(timeout: 10);

            foreach ($variants as $format => $isbn) {
                // Skip the original ISBN only if it was already tried via hooks:
                // a 979 ISBN has no other form to ask for.
                if ($isbn === $originalIsbn && isset($sources['sbn'])) {
                    continue;
                }

                SecureLogger::debug('[ScrapeController] Trying SBN enrichment', ['isbn' => $isbn, 'format' => $format]);
                $sbnResult = $sbnClient->searchByIsbn($isbn);

                if ($sbnResult && !empty($sbnResult['classificazione_dewey'])) {
                    $data['classificazione_dewey'] = $sbnResult['classificazione_dewey'];
                    if (!empty($sbnResult['_dewey_name_sbn'])) {
                        $data['_dewey_name_sbn'] = $sbnResult['_dewey_name_sbn'];
                    }

                    // Fill other missing SBN fields
                    $sbnFields = ['collana', 'numero_pagine', 'lingua', 'isbn13', 'isbn10', 'series', 'pages'];
                    foreach ($sbnFields as $field) {
                        if (empty($data[$field]) && !empty($sbnResult[$field])) {
                            $data[$field] = $sbnResult[$field];
                        }
                    }

                    SecureLogger::debug('[ScrapeController] SBN enrichment successful', [
                        'isbn' => $isbn,
                        'dewey' => $data['classificazione_dewey']
                    ]);
                    break;
                }
            }
        } catch (\Throwable $e) {
            // Silently fail if SBN client has issues - enrichment is optional
            SecureLogger::debug('[ScrapeController] SBN enrichment failed', ['error' => $e->getMessage()]);
        }

        return $data;
    }

    /**
     * Whether the Z39 plugin's settings allow asking SBN: SBN itself and the search
     * client it belongs to. Both are on until somebody turns them off, as in the
     * plugin's defaults; they are read here because the plugin may be inactive.
     */
    private static function sbnLookupEnabled(): bool
    {
        $db = \App\Support\ConfigStore::sharedConnection();
        if ($db === null) {
            return false; // the settings cannot be read: nothing says SBN may be asked
        }
        $plugins = new \App\Support\PluginManager($db, \App\Support\Hooks::getInstance() ?? new \App\Support\HookManager($db));
        $plugin = $plugins->getPluginByName('z39-server');
        if ($plugin === null) {
            return true;
        }
        foreach (['enable_client', 'enable_sbn'] as $setting) {
            if (!in_array($plugins->getSetting((int) $plugin['id'], $setting, '1'), ['1', 'true'], true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Normalize ISBN fields in book data.
     *
     * Ensures both isbn10 and isbn13 fields are populated when possible,
     * by calculating the missing variant from the available one.
     *
     * @param array $data Book data
     * @param string $originalIsbn The ISBN that was originally searched
     * @return array Data with normalized ISBN fields
     */
    private function normalizeIsbnFields(array $data, string $originalIsbn): array
    {
        $formatRaw = $data['format'] ?? $data['formato'] ?? null;
        $tipoMediaRaw = $data['tipo_media'] ?? null;

        // Distinguish "validated ISBN request" (e.g. byIsbn accepted a real
        // ISBN-10/13) from "plugin-accepted barcode request" (e.g. Discogs
        // validateBarcode accepted a 12/13-digit EAN/UPC that's NOT an ISBN).
        // For the former we can always assume `libro` and backfill ISBN fields
        // safely. For the latter, missing media signals mean the plugin was
        // partial — skip backfill to avoid the music-as-book regression.
        $hasFormatSignal    = $formatRaw !== null && $formatRaw !== '';
        $hasTipoMediaSignal = $tipoMediaRaw !== null && $tipoMediaRaw !== '';
        $requestedVariants = IsbnFormatter::bookVariants($originalIsbn);
        $scrapedVariants   = self::scrapedBookVariants($data);
        $isValidatedIsbn   = $requestedVariants !== [] || $scrapedVariants !== [];
        if (!$hasFormatSignal && !$hasTipoMediaSignal && !$isValidatedIsbn) {
            // Barcode-only request (no ISBN format) AND no media signal from
            // the plugin → can't safely decide. Warning because either the
            // plugin misbehaved OR the barcode is non-book media without
            // explicit labelling.
            SecureLogger::warning('[ScrapeController] Barcode request with no media-type signal — skipping ISBN normalization', [
                'isbn' => $originalIsbn,
                'source' => $data['source'] ?? $data['_source'] ?? 'unknown',
                'payload_keys' => array_keys($data),
            ]);
            return $data;
        }

        $resolvedTipoMedia = \App\Support\MediaLabels::resolveTipoMedia($formatRaw, $tipoMediaRaw);
        $data['tipo_media'] = $resolvedTipoMedia;

        // Skip ISBN auto-population for non-book media.
        // The barcode is an EAN, not an ISBN — don't stuff it into isbn13/isbn10.
        if ($resolvedTipoMedia !== 'libro') {
            return $data;
        }

        // The provider may identify a different edition. Derive missing fields
        // from that edition instead of mixing them with the lookup ISBN.
        $variants = $scrapedVariants ?: $requestedVariants;

        foreach (['isbn13', 'isbn10'] as $field) {
            if (isset($variants[$field])) {
                $data[$field] = $variants[$field];
            } else {
                unset($data[$field]);
            }
        }
        if ($variants !== []) {
            $data['isbn'] = $variants['isbn13'] ?? $variants['isbn10'];
        }

        return $data;
    }

    private static function scrapedBookVariants(array $data): array
    {
        foreach (['isbn13', 'isbn10', 'isbn'] as $field) {
            $value = $data[$field] ?? null;
            if (is_string($value) || is_int($value)) {
                $variants = IsbnFormatter::bookVariants((string) $value);
                if ($variants !== []) {
                    return $variants;
                }
            }
        }
        return [];
    }

    private function ensureTipoMedia(array $payload): array
    {
        $format = $payload['format'] ?? $payload['formato'] ?? null;
        $tipoMedia = $payload['tipo_media'] ?? null;

        if (($format === null || $format === '') && ($tipoMedia === null || $tipoMedia === '')) {
            return $payload;
        }

        $payload['tipo_media'] = \App\Support\MediaLabels::resolveTipoMedia($format, $tipoMedia);
        return $payload;
    }
}
