<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\HtmlHelper;

class SearchController
{
    /**
     * Public AJAX safeguards. SearchIndexBuilder also caps every query at
     * ExactSearch::MAX_FILTER_TERMS terms, whichever is lower wins.
     */
    private const AJAX_RELEVANCE_WORD_LIMIT = 24;
    private const AJAX_BOOK_RESULT_LIMIT = 50;

    /** Longest search text these anonymous endpoints accept (rest is dropped). */
    private const MAX_QUERY_CHARS = 200;

    /**
     * The `q` parameter, trimmed and cut to MAX_QUERY_CHARS: these endpoints
     * are public and every extra word costs SQL on the shared database.
     */
    private static function searchQuery(Request $request): string
    {
        $raw = $request->getQueryParams()['q'] ?? '';
        if (!is_scalar($raw)) {
            return '';
        }

        return trim(mb_substr(trim((string) $raw), 0, self::MAX_QUERY_CHARS, 'UTF-8'));
    }

    public function authors(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $rows = [];
        // Display name = "Pseudonimo (Nome)" when a pseudonym is set (issue #237),
        // and each query word may match either the real name or the pseudonym so an
        // author is findable by pen name.
        $label = \App\Support\AuthorName::displaySql('autori') . ' AS label';
        // `nome` travels alongside the display label because a caller that
        // resolves people by name — the bulk field editor (#380) — would
        // otherwise create a second author literally called "Pen name (Real
        // name)". Pickers that bind on the id simply ignore the extra key.
        // Life dates tell homonyms apart in the staff article-author picker, but
        // this route is public: only cataloguing sessions (operators, or a
        // custom role with 'catalog.manage', re-validated by
        // SessionRoleRefreshMiddleware) receive them, as on /api/autori.
        $isOperator = $this->isCatalogueSession($request);
        $lifeDates = $isOperator ? ', data_nascita, data_morte' : '';
        // The route is public. Only an operator session (the staff book form's
        // Choices.js initial load) gets the unbounded list; anyone else gets a
        // capped result set, and nothing at all for an empty query — the same
        // as /api/search/editori — instead of the whole authority file.
        $limitSql = $isOperator ? '' : ' LIMIT ' . self::AJAX_BOOK_RESULT_LIMIT;
        $select = "id, nome{$lifeDates}, {$label}";
        // Every word must match (AND); a quoted group is matched with its
        // exact spelling, accents included (#501).
        $cond = $q !== '' ? \App\Support\ExactSearch::wordsCondition(['nome', 'pseudonimo'], $q, \App\Support\ExactSearch::MAX_FILTER_TERMS) : null;
        if ($cond !== null) {
            $conditions = [$cond['sql']];
            $params = $cond['params'];
            $types = $cond['types'];
            $sql = "SELECT {$select} FROM autori WHERE " . implode(' AND ', $conditions)
                . " ORDER BY " . \App\Support\AuthorName::preferredSql('autori') . $limitSql;
            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $r['label'] = HtmlHelper::decode($r['label']);
                $r['nome'] = HtmlHelper::decode((string) $r['nome']);
                $rows[] = $r;
            }
        } elseif ($isOperator) {
            // Return all authors (for the cataloguing Choices.js initial load)
            $res = $db->query("SELECT {$select} FROM autori ORDER BY " . \App\Support\AuthorName::preferredSql('autori'));
            while ($r = $res->fetch_assoc()) {
                $r['label'] = HtmlHelper::decode($r['label']);
                $r['nome'] = HtmlHelper::decode((string) $r['nome']);
                $rows[] = $r;
            }
        }
        $response->getBody()->write(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function publishers(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $rows = [];
        // Every word must match (AND); a quoted group is matched with its
        // exact spelling, accents included (#501).
        $cond = $q !== '' ? \App\Support\ExactSearch::wordsCondition(['nome'], $q, \App\Support\ExactSearch::MAX_FILTER_TERMS) : null;
        if ($cond !== null) {
            $conditions = [$cond['sql']];
            $params = $cond['params'];
            $types = $cond['types'];
            // The route is public. An operator session keeps the whole match
            // list — the staff book form resolves a scraped publisher by name
            // through here, and a cut list would make it create a duplicate —
            // while anyone else gets a capped one, as on /api/search/autori.
            $limitSql = $this->isCatalogueSession($request) ? '' : ' LIMIT ' . self::AJAX_BOOK_RESULT_LIMIT;
            $sql = "SELECT id, nome AS label FROM editori WHERE " . implode(' AND ', $conditions) . " ORDER BY nome" . $limitSql;
            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $r['label'] = HtmlHelper::decode($r['label']);
                $rows[] = $r;
            }
        }
        $response->getBody()->write(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function users(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $rows=[];
        // Quoted value = exact spelling, accents included (#501). The full
        // name in either order is searched too, so "Mario Rossi" — what the
        // label shows — finds Mario Rossi, as the mobile staff picker does.
        $search = $q !== ''
            ? \App\Support\ExactSearch::filterCondition(['nome', 'cognome', 'telefono', 'email', 'codice_tessera', "CONCAT(nome, ' ', cognome)", "CONCAT(cognome, ' ', nome)"], $q)
            : null;
        if ($search !== null) {
            $stmt = $db->prepare("
                SELECT id,
                       CONCAT(
                           nome, ' ', cognome,
                           CASE
                               WHEN codice_tessera IS NOT NULL AND codice_tessera <> '' THEN CONCAT(' (Tessera: ', codice_tessera, ')')
                               ELSE ''
                           END
                       ) AS label
                FROM utenti
                WHERE {$search['sql']}" . \App\Support\Permissions::accountScopeSql('', \App\Support\Permissions::SCOPE_BORROWER) . "
                ORDER BY cognome, nome
                LIMIT 20
            ");
            $stmt->bind_param($search['types'], ...$search['params']);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $r['label'] = HtmlHelper::decode($r['label']);
                $rows[] = $r;
            }
        }
        
        $response->getBody()->write(json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function books(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $rows=[];
        $cond = \App\Support\SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', $q);
        if ($cond !== null) {
            // Denormalized FULLTEXT: search_index folds title, subtitle, authors,
            // publisher, ISBN/EAN, keywords and description, so one MATCH replaces
            // the OR-of-LIKE. Weighted ORDER BY prioritizes identifiers, title,
            // author, subtitle, publisher and keywords above description-only hits.
            $rel = \App\Support\SearchIndexBuilder::buildRelevanceOrder(
                $db,
                $q,
                'l.',
                self::AJAX_RELEVANCE_WORD_LIMIT
            );
            $stmt = $db->prepare("
                SELECT l.id, l.titolo, l.sottotitolo, l.isbn10, l.isbn13, l.ean, " . \App\Support\SharedIsbn::select($db) . ", l.stato,
                       (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . "
                                ORDER BY (la.ruolo = 'principale') DESC,
                                         COALESCE(la.ordine_credito, 0), a.nome SEPARATOR ', ')
                        FROM libri_autori la
                        JOIN autori a ON la.autore_id = a.id
                        WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')) AS autori,
                       l.copie_disponibili,
                       l.copie_totali
                FROM libri l
                WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . " AND {$cond['sql']}
                ORDER BY {$rel['sql']}
                LIMIT " . self::AJAX_BOOK_RESULT_LIMIT . "
            ");
            $stmt->bind_param($cond['types'] . $rel['types'], ...array_merge($cond['params'], $rel['params']));
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $titolo = HtmlHelper::decode($r['titolo']);
                $autori = !empty($r['autori']) ? HtmlHelper::decode($r['autori']) : '';

                // Build label with author
                $label = $titolo;
                if ($autori) {
                    $label .= ' - ' . $autori;
                }

                // Add ISBN/EAN info
                $isbn = '';
                if (!empty($r['isbn13'])) {
                    $isbn = $r['isbn13'];
                } elseif (!empty($r['isbn10'])) {
                    $isbn = $r['isbn10'];
                } elseif (!empty($r['ean'])) {
                    $isbn = $r['ean'];
                } elseif (!empty($r['isbn_set'])) {
                    $isbn = $r['isbn_set'];
                }

                $rows[] = [
                    'id' => (int)$r['id'],
                    'label' => $label,
                    'sottotitolo' => !empty($r['sottotitolo']) ? HtmlHelper::decode($r['sottotitolo']) : '',
                    'isbn' => $isbn,
                    'copie_disponibili' => (int)$r['copie_disponibili'],
                    'copie_totali' => (int)$r['copie_totali'],
                    'stato' => $r['stato']
                ];
            }
        }
        $response->getBody()->write(json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Operators and custom-role cataloguers: the book form's author picker
     * needs the full list for them, or they create duplicate authors.
     */
    private function isCatalogueSession(Request $request): bool
    {
        return $this->isOperatorSession($request)
            || $request->getAttribute(\App\Middleware\SessionRoleRefreshMiddleware::CATALOG_ATTRIBUTE, false) === true;
    }

    /**
     * Is the current session an operator one (admin or staff)?
     *
     * /api/search/unified takes no AUTHORISING middleware — unlike its sibling
     * /api/search/utenti, which chains AdminAuthMiddleware — and is reached
     * both from the back-office quick-search and from anonymous callers
     * (plugins publish their own sources into it through the
     * `search.unified.sources` hook, and the archives E2E suite drives it
     * logged out). So the endpoint stays open and the RESULTS are scoped
     * instead: a wanted title is an operator-only record HERE and is disclosed
     * only to a session that could edit it anyway.
     *
     * "Here" is load-bearing. The public header preview
     * (searchBooksWithDetails) runs BookVisibility::discoverable(), which a
     * plugin may widen so a visitor searching by name learns the library is
     * looking for that title. This gate is deliberately NOT widened: unified
     * search links to /admin/books/{id}, so widening it would hand anonymous
     * callers a back-office URL.
     *
     * The verdict is READ FROM THE REQUEST, not from $_SESSION.
     * SessionRoleRefreshMiddleware re-validated it against the DB for this
     * request; reading the session here would throw that away and go back to
     * the login-time snapshot, which keeps admitting a demoted or suspended
     * operator until the session expires (CWE-613). Absent attribute means
     * false, so a route that forgets the middleware discloses nothing.
     */
    private function isOperatorSession(Request $request): bool
    {
        return $request->getAttribute(
            \App\Middleware\SessionRoleRefreshMiddleware::ATTRIBUTE,
            false
        ) === true;
    }

    public function unifiedSearch(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $results = [];

        if ($q !== '') {
            // Search books by ISBN, EAN, title, subtitle.
            // The quick-search box links to url('/admin/books/{id}'), so an
            // operator must be able to find a title they have just recorded as
            // wanted; everyone else gets the public catalogue.
            $isOperator = $this->isOperatorSession($request);
            $bookResults = $this->searchBooks($db, $q, $isOperator);
            $results = array_merge($results, $bookResults);

            // Search authors
            $authorResults = $this->searchAuthors($db, $q);
            $results = array_merge($results, $authorResults);

            // Search publishers
            $publisherResults = $this->searchPublishers($db, $q);
            $results = array_merge($results, $publisherResults);

            // Cap core results to leave headroom for plugin sources.
            $results = array_slice($results, 0, 15);
            // The context tells a source whether its results will open in the
            // back office (an operator's quick search) or anywhere else: the
            // emeroteca then links articles to their edit form and adds the
            // periodicals (#453). Same role gate as the wanted titles above.
            $results = \App\Support\Hooks::apply('search.unified.sources', $results, [$q, $isOperator ? 'admin' : 'public']);
            // One list of records, best title match first, then alphabetical
            // (#463), instead of the books block followed by the articles.
            $results = is_array($results) ? \App\Support\QuickSearchOrder::apply($results, $q, null, 20) : [];

            // Note: User search is excluded from frontend unified search to keep admin data separate.
        }

        // Limit to 20 results total
        $results = array_slice($results, 0, 20);

        $response->getBody()->write(json_encode($results, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function searchPreview(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $results = [];

        if ($q !== '') {
            // Search books with full details for preview
            $bookResults = $this->searchBooksWithDetails($db, $q);
            $results = array_merge($results, $bookResults);

            // Search authors with details
            $authorResults = $this->searchAuthorsWithDetails($db, $q);
            $results = array_merge($results, $authorResults);

            // Search publishers with details
            $publisherResults = $this->searchPublishersWithDetails($db, $q);
            $results = array_merge($results, $publisherResults);

            // FIX F004: Cap core results to leave headroom for plugin sources,
            // mirroring the admin unifiedSearch pattern. Without this cap, core
            // results (up to 10 books + 5 authors + publishers) could fill the
            // final 15-slot limit and silently drop plugin-provided entries
            // (e.g. archive units from the Archives plugin) after Hooks::apply.
            $results = array_slice($results, 0, 12);
            $results = \App\Support\Hooks::apply('search.unified.sources', $results, [$q]);
        }

        // Limit to 15 results total
        $results = array_slice($results, 0, 15);

        $response->getBody()->write(json_encode($results, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }
    
    /**
     * @param bool $includeRequests TRUE only for an operator session: wanted
     *                              titles (desiderata) join the results so the
     *                              back-office quick-search can find a record
     *                              that has just been created. Defaults to
     *                              FALSE, which is the public catalogue.
     */
    private function searchBooks(mysqli $db, string $query, bool $includeRequests = false): array
    {
        $results = [];
        $cond = \App\Support\SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', $query);
        if ($cond === null) {
            return $results;
        }

        // Denormalized FULLTEXT: search_index folds ISBN/EAN, title, subtitle,
        // authors, publisher, keywords and description, so one MATCH replaces
        // the OR-of-LIKE.
        // Weighted ORDER BY prioritizes identifiers/title/author/publisher above
        // description-only hits.
        $rel = \App\Support\SearchIndexBuilder::buildRelevanceOrder(
            $db,
            $query,
            'l.',
            self::AJAX_RELEVANCE_WORD_LIMIT
        );
        $visibility = $includeRequests ? '1=1' : \App\Support\BookVisibility::catalogue($db, 'l');
        // Reported, never used to select: the predicate above decides who sees
        // a wanted title, this column only lets the operator quick-search say
        // so on a row it was already allowed to return.
        $wantedColumn = \App\Support\BookVisibility::hasDesiderata($db) ? 'l.is_desiderata' : '0';
        $stmt = $db->prepare("
            SELECT l.id, l.titolo AS label, l.sottotitolo, l.isbn10, l.isbn13, l.ean, " . \App\Support\SharedIsbn::select($db) . ",
                   {$wantedColumn} AS is_desiderata,
                   (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . "
                            ORDER BY (la.ruolo = 'principale') DESC,
                                     COALESCE(la.ordine_credito, 0), a.nome SEPARATOR ', ')
                    FROM libri_autori la
                    JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')) AS autori
            FROM libri l
            WHERE l.deleted_at IS NULL AND " . $visibility . " AND {$cond['sql']}
            ORDER BY {$rel['sql']} LIMIT 10
        ");
        $stmt->bind_param($cond['types'] . $rel['types'], ...array_merge($cond['params'], $rel['params']));
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $label = HtmlHelper::decode($row['label']);
            $identifier = '';

            // Show author if available
            if (!empty($row['autori'])) {
                $identifier = HtmlHelper::decode($row['autori']);
            }

            // Add ISBN/EAN as secondary info
            $isbn = '';
            if (!empty($row['isbn13'])) {
                $isbn = 'ISBN: ' . $row['isbn13'];
            } elseif (!empty($row['isbn10'])) {
                $isbn = 'ISBN: ' . $row['isbn10'];
            } elseif (!empty($row['ean'])) {
                $isbn = 'EAN: ' . $row['ean'];
            } elseif (!empty($row['isbn_set'])) {
                $isbn = __("ISBN dell'opera completa") . ': ' . $row['isbn_set'];
            }

            $results[] = [
                'id' => $row['id'],
                'label' => $label,
                'subtitle' => !empty($row['sottotitolo']) ? HtmlHelper::decode($row['sottotitolo']) : '',
                'identifier' => $identifier,
                'isbn' => $isbn,
                'type' => 'book',
                'wanted' => (int) ($row['is_desiderata'] ?? 0) === 1,
                'url' => url('/admin/books/' . (int)$row['id'])
            ];
        }

        return $results;
    }
    
    private function searchAuthors(mysqli $db, string $query): array
    {
        $results = [];
        // Every word must match (AND); a quoted group is matched with its
        // exact spelling, accents included (#501).
        $cond = \App\Support\ExactSearch::wordsCondition(['nome', 'pseudonimo'], $query, \App\Support\ExactSearch::MAX_FILTER_TERMS);
        if ($cond === null) {
            return [];
        }
        $conditions = [$cond['sql']];
        $params = $cond['params'];
        $types = $cond['types'];
        $sql = "SELECT id, " . \App\Support\AuthorName::displaySql('autori') . " AS label FROM autori WHERE "
            . implode(' AND ', $conditions) . " ORDER BY "
            . \App\Support\AuthorName::preferredSql('autori') . " LIMIT 5";
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        
        while ($row = $res->fetch_assoc()) {
            $results[] = [
                'id' => $row['id'],
                'label' => HtmlHelper::decode($row['label']),
                'type' => 'author',
                'url' => url('/admin/authors/' . (int)$row['id'])
            ];
        }
        
        return $results;
    }
    
    private function searchPublishers(mysqli $db, string $query): array
    {
        $results = [];
        // Every word must match (AND); a quoted group is matched with its
        // exact spelling, accents included (#501).
        $cond = \App\Support\ExactSearch::wordsCondition(['nome'], $query, \App\Support\ExactSearch::MAX_FILTER_TERMS);
        if ($cond === null) {
            return [];
        }
        $conditions = [$cond['sql']];
        $params = $cond['params'];
        $types = $cond['types'];
        $sql = "SELECT id, nome AS label FROM editori WHERE " . implode(' AND ', $conditions) . " ORDER BY nome LIMIT 5";
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        
        while ($row = $res->fetch_assoc()) {
            $results[] = [
                'id' => $row['id'],
                'label' => HtmlHelper::decode($row['label']),
                'type' => 'publisher',
                'url' => url('/admin/publishers/' . (int)$row['id'])
            ];
        }
        
        return $results;
    }

    private function searchBooksWithDetails(mysqli $db, string $query): array
    {
        $results = [];
        $cond = \App\Support\SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', $query);
        if ($cond === null) {
            return $results;
        }

        // Denormalized FULLTEXT: search_index already folds in the author names,
        // so the libri_autori/autori LEFT JOIN (and its DISTINCT dedupe) are gone.
        // Relevance: rank title/author hits above description-only hits (the
        // search_index folds the description in too, so a plain MATCH treats them
        // the same); the FULLTEXT still decides which rows qualify.
        $rel = \App\Support\SearchIndexBuilder::buildRelevanceOrder(
            $db,
            $query,
            'l.',
            self::AJAX_RELEVANCE_WORD_LIMIT
        );
        // The public header preview is a visitor asking for a title by name —
        // the one moment a wanted book should answer. Without the desiderata
        // plugin discoverable() IS catalogue(), so this is today's query.
        $wantedColumn = \App\Support\BookVisibility::hasDesiderata($db) ? 'l.is_desiderata' : '0';
        $stmt = $db->prepare("
            SELECT l.id, l.titolo, l.sottotitolo, l.copertina_url, l.anno_pubblicazione,
                   {$wantedColumn} AS is_desiderata,
                   (SELECT " . \App\Support\AuthorName::displaySql('a') . " FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore_principale,
                   (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale' LIMIT 1) AS autore_principale_nome
            FROM libri l
            WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::discoverable($db, 'l') . " AND {$cond['sql']}
            ORDER BY {$rel['sql']} LIMIT 8
        ");
        $stmt->bind_param($cond['types'] . $rel['types'], ...array_merge($cond['params'], $rel['params']));
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $coverUrl = trim((string)($row['copertina_url'] ?? ''));
            if ($coverUrl === '') {
                $coverUrl = '/uploads/copertine/placeholder.jpg';
            }
            $absoluteCoverUrl = absoluteUrl($coverUrl);

            $results[] = [
                'id' => $row['id'],
                'title' => HtmlHelper::decode($row['titolo']),
                'subtitle' => !empty($row['sottotitolo']) ? HtmlHelper::decode($row['sottotitolo']) : '',
                'author' => HtmlHelper::decode($row['autore_principale'] ?? ''),
                'year' => $row['anno_pubblicazione'],
                'cover' => $absoluteCoverUrl,
                'type' => 'book',
                'wanted' => (int) ($row['is_desiderata'] ?? 0) === 1,
                'url' => book_url([
                    'id' => $row['id'],
                    'titolo' => $row['titolo'],
                    'autore_principale' => $row['autore_principale_nome'] ?? ''
                ])
            ];
        }

        return $results;
    }

    private function searchAuthorsWithDetails(mysqli $db, string $query): array
    {
        $results = [];
        // Every word must match (AND); a quoted group is matched with its
        // exact spelling, accents included (#501).
        $cond = \App\Support\ExactSearch::wordsCondition(['a.nome', 'a.pseudonimo'], $query, \App\Support\ExactSearch::MAX_FILTER_TERMS);
        if ($cond === null) {
            return [];
        }
        $conditions = [$cond['sql']];
        $params = $cond['params'];
        $types = $cond['types'];

        $sql = "
            SELECT a.id, a.nome, a.pseudonimo, a.biografia,
                   (SELECT COUNT(DISTINCT la2.libro_id) FROM libri_autori la2 JOIN libri l2 ON la2.libro_id = l2.id WHERE la2.autore_id = a.id AND l2.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l2') . ") as libro_count
            FROM autori a
            WHERE " . implode(' AND ', $conditions) . "
            ORDER BY " . \App\Support\AuthorName::preferredSql('a') . " LIMIT 4
        ";
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $bioText = strip_tags(HtmlHelper::decode($row['biografia'] ?? ''));
            $biografia = $bioText !== '' ? (mb_strlen($bioText) > 100 ? mb_substr($bioText, 0, 100) . '...' : $bioText) : '';

            $results[] = [
                'id' => $row['id'],
                'name' => HtmlHelper::decode(\App\Support\AuthorName::display($row)),
                'biography' => $biografia,
                'book_count' => (int)$row['libro_count'],
                'type' => 'author',
                'url' => route_path('author') . '/' . (int)$row['id']
            ];
        }

        return $results;
    }

    private function searchPublishersWithDetails(mysqli $db, string $query): array
    {
        $results = [];
        // Every word must match (AND); a quoted group is matched with its
        // exact spelling, accents included (#501).
        $cond = \App\Support\ExactSearch::wordsCondition(['e.nome'], $query, \App\Support\ExactSearch::MAX_FILTER_TERMS);
        if ($cond === null) {
            return [];
        }
        $conditions = [$cond['sql']];
        $params = $cond['params'];
        $types = $cond['types'];

        // issue #143: count books where the publisher is primary OR a secondary
        // one in the junction; gate the subquery on table existence so the count
        // degrades to primary-only on pre-migration installs.
        $exists = \App\Support\SchemaInfo::hasLibriEditori($db)
            ? " OR EXISTS (SELECT 1 FROM libri_editori le WHERE le.libro_id = l2.id AND le.editore_id = e.id)"
            : "";
        $sql = "
            SELECT e.id, e.nome, e.indirizzo,
                   (SELECT COUNT(*) FROM libri l2
                    WHERE (l2.editore_id = e.id{$exists})
                          AND l2.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l2') . ") as libro_count
            FROM editori e
            WHERE " . implode(' AND ', $conditions) . "
            ORDER BY e.nome LIMIT 3
        ";
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $indirizzo = $row['indirizzo'] ? mb_substr(strip_tags(HtmlHelper::decode($row['indirizzo'])), 0, 100) . '...' : '';

            $results[] = [
                'id' => $row['id'],
                'name' => HtmlHelper::decode($row['nome']),
                'description' => $indirizzo,
                'book_count' => (int)$row['libro_count'],
                'type' => 'publisher',
                'url' => route_path('publisher') . '/' . (int)$row['id']
            ];
        }

        return $results;
    }

    public function genres(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $rows=[];
        $search = \App\Support\ExactSearch::filterCondition(['nome'], $q);
        if ($search !== null) {
            $stmt = $db->prepare("SELECT id, nome AS label FROM generi WHERE {$search['sql']} ORDER BY nome LIMIT 20");
            $stmt->bind_param($search['types'], ...$search['params']);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $r['label'] = HtmlHelper::decode($r['label']);
                $rows[] = $r;
            }
        }
        $response->getBody()->write(json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function locations(Request $request, Response $response, mysqli $db): Response
    {
        $q = self::searchQuery($request);
        $rows = [];
        $search = \App\Support\ExactSearch::filterCondition(['s.nome', 's.codice', 'CAST(m.numero_livello AS CHAR)'], $q);
        if ($search !== null) {
            $stmt = $db->prepare("
                SELECT p.id,
                       CONCAT(
                           COALESCE(NULLIF(s.codice, ''), s.nome, ''),
                           ' - Liv. ',
                           m.numero_livello
                       ) AS label
                FROM posizioni p
                JOIN scaffali s ON p.scaffale_id = s.id
                JOIN mensole m ON p.mensola_id = m.id
                WHERE {$search['sql']}
                ORDER BY s.ordine, m.numero_livello
                LIMIT 20
            ");
            $stmt->bind_param($search['types'], ...$search['params']);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $r['label'] = HtmlHelper::decode($r['label']);
                $rows[] = $r;
            }
        }
        $response->getBody()->write(json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
