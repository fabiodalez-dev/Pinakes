<?php

declare(strict_types=1);

namespace App\Plugins\MobileApi\Controllers;

use App\Plugins\MobileApi\Support\Input;
use App\Plugins\MobileApi\Support\CursorCodec;
use App\Plugins\MobileApi\Support\ResponseEnvelope;
use App\Support\SearchIndexBuilder;
use App\Support\SecureLogger;
use mysqli;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Catalog read endpoints for the Mobile API (slice: Catalog).
 *
 *   GET /api/v1/catalog/search          — filtered, cursor-paginated search.
 *   GET /api/v1/catalog/books/{id}      — full book detail + personal history.
 *   GET /api/v1/catalog/genres          — genre cascade tree for the filter UI.
 *   GET /api/v1/catalog/languages       — real catalogue language values + counts.
 *
 * Design notes:
 *   - Soft-delete is non-negotiable: EVERY query on `libri` carries
 *     `AND l.deleted_at IS NULL` (CLAUDE.md rule 2 / spec §Security).
 *   - The same filter columns and JOIN shape as the public web catalog
 *     (FrontendController::buildWhereConditions) are reused so the app and the
 *     web agree on results; we only swap OFFSET paging for keyset/cursor paging
 *     on `l.id` (spec §Pagination → opaque `next_cursor`).
 *   - Search ranges over PUBLIC catalog data only — no per-user rows leak here.
 *     Personal history (read/reserved/wishlisted) is attached ONLY on book
 *     detail and ONLY for the authenticated user resolved by AppAuthMiddleware
 *     (never a client-supplied user_id; spec §Data isolation).
 *   - ETag / Last-Modified + If-None-Match → 304 on the read endpoints
 *     (spec §Caching).
 *   - Cover URLs are returned ABSOLUTE (spec §Book detail) via absoluteUrl().
 *   - Error bodies never leak internals; \Throwable is caught and logged via
 *     SecureLogger, the client sees a stable code + safe message.
 */
final class CatalogController
{
    /** Default / maximum page size for cursor pagination. */
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT     = 50;

    /** Placeholder cover when a title has none (kept relative for the app). */
    private const PLACEHOLDER_COVER = '/uploads/copertine/placeholder.jpg';

    /**
     * Search budget per request. Every word of `q` adds a relevance block
     * (ISBN/title/author/publisher/keywords/description CASEs) evaluated on every
     * candidate row, so a token holder must not choose that count freely.
     */
    private const MAX_QUERY_LENGTH = 256;
    /** Cap of the author / publisher / language filter values. */
    private const MAX_FILTER_LENGTH = 200;
    private const RELEVANCE_WORD_LIMIT = 12;

    /**
     * Operator view only (Mobile API 1.13.0): the stored book states the web
     * book list filters on (`stato_filter` in /admin/books), and its
     * wanted/catalogue switch (`desiderata_filter`).
     */
    public const STAFF_STATUSES = ['disponibile', 'prestato', 'prenotato', 'non_disponibile', 'danneggiato', 'perso'];
    public const STAFF_WANTED_VALUES = ['wanted', 'catalogue'];

    private mysqli $db;

    /**
     * Operator view (GET /staff/books): the same search, filters, sorts and
     * cursor contract as the public catalogue, but WITHOUT the catalogue
     * visibility predicate — staff manage wanted titles too — and with the
     * operator-only `is_wanted` / `updated_at` fields on every row. Soft-deleted
     * titles stay hidden in both views.
     */
    private bool $operatorView = false;

    public function __construct(mysqli $db, bool $operatorView = false)
    {
        $this->db = $db;
        $this->operatorView = $operatorView;
    }

    /** Visibility predicate for the current view (catalogue or operator). */
    private function visibility(string $alias): string
    {
        return $this->operatorView ? '1=1' : \App\Support\BookVisibility::catalogue($this->db, $alias);
    }

    // ─── GET /catalog/search ─────────────────────────────────────────────────

    public function search(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        try {
            $params = $request->getQueryParams();
            if (($invalid = $this->invalidOperatorFilter($params)) !== null) {
                return ResponseEnvelope::error($response, 'validation_error', __('Valore non valido.'), 422, ['field' => $invalid]);
            }

            $limit = $this->clampLimit($params['limit'] ?? null);
            $query = isset($params['q']) ? trim(Input::str($params['q'])) : '';
            if (mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH) {
                $query = trim(mb_substr($query, 0, self::MAX_QUERY_LENGTH, 'UTF-8'));
            }
            // buildFilters() re-reads q: hand it the capped value, not the raw one.
            if (isset($params['q'])) {
                $params['q'] = $query;
            }
            $requestedSort = isset($params['sort']) ? trim(Input::str($params['sort'])) : null;
            // Relevance is the default for a text query and can be selected
            // explicitly by mobile clients. Facet-only browsing keeps the
            // established newest/oldest/title/author keyset sorts.
            $useRelevance = $query !== ''
                && ($requestedSort === null || $requestedSort === '' || $requestedSort === 'relevance');
            $sort = $useRelevance
                ? ['key' => 'relevance', 'col' => 'relevance_score', 'dir' => 'DESC',
                   'order' => 'relevance_score DESC, l.titolo ASC, l.id ASC', 'field' => 'relevance_score']
                : $this->sortSpec($requestedSort);
            $relevance = $useRelevance
                ? SearchIndexBuilder::buildRelevanceOrder($this->db, $query, 'l.', self::RELEVANCE_WORD_LIMIT)
                : null;

            $cursor = CursorCodec::decode(isset($params['cursor']) ? Input::str($params['cursor']) : null);
            // The cursor is opaque to clients and only carries the last row's sort
            // anchor (value + id). It is NEVER trusted as authorization input. A
            // cursor minted under a different sort is ignored so switching the sort
            // order restarts cleanly from the first page.
            $anchor = null;
            if (is_array($cursor)
                && ($cursor['sort'] ?? null) === $sort['key']
                && isset($cursor['last_id']) && is_numeric($cursor['last_id'])
            ) {
                if ($useRelevance
                    && isset($cursor['last_score']) && is_numeric($cursor['last_score'])
                    && isset($cursor['last_title']) && is_string($cursor['last_title'])
                ) {
                    $anchor = [
                        'id' => (int) $cursor['last_id'],
                        'score' => (int) $cursor['last_score'],
                        'title' => $cursor['last_title'],
                    ];
                } elseif (!$useRelevance && array_key_exists('last_val', $cursor)
                    && ($sort['composite'] ?? false) === true
                ) {
                    // Author sorts carry an extra null-group flag (`last_nf`) that
                    // drives the 3-term keyset comparator over (nf, surname, id). A
                    // pre-fix cursor minted without it cannot be paged safely, so it
                    // is ignored and the request restarts from the first page.
                    if (isset($cursor['last_nf']) && is_numeric($cursor['last_nf'])) {
                        $anchor = [
                            'id'  => (int) $cursor['last_id'],
                            'val' => $cursor['last_val'],
                            'nf'  => (int) $cursor['last_nf'],
                        ];
                    }
                } elseif (!$useRelevance && array_key_exists('last_val', $cursor)) {
                    $anchor = ['id' => (int) $cursor['last_id'], 'val' => $cursor['last_val']];
                }
            }

            [$conditions, $bindParams, $bindTypes] = $this->buildFilters($params);

            $having = '';
            /** @var list<int|string> $havingParams */
            $havingParams = [];
            $havingTypes = '';

            // Keyset anchor in the chosen sort direction; id breaks ties so no row
            // is skipped or repeated across pages. Null anchor == first page.
            if ($anchor !== null) {
                if ($useRelevance) {
                    // Relevance is a SELECT alias, so its three-term keyset
                    // comparator belongs in HAVING after GROUP BY:
                    // score DESC, title ASC, id ASC.
                    $having = 'HAVING (relevance_score < ?'
                        . ' OR (relevance_score = ? AND l.titolo > ?)'
                        . ' OR (relevance_score = ? AND l.titolo = ? AND l.id > ?))';
                    $havingParams = [
                        (int) $anchor['score'],
                        (int) $anchor['score'],
                        (string) $anchor['title'],
                        (int) $anchor['score'],
                        (string) $anchor['title'],
                        (int) $anchor['id'],
                    ];
                    $havingTypes = 'iisisi';
                } else {
                    $cmp = $sort['dir'] === 'ASC' ? '>' : '<';
                    if (($sort['composite'] ?? false) === true) {
                        // Author sorts order by (surname IS NULL) ASC, surname {dir},
                        // id {dir} so authorless titles stay LAST in BOTH directions.
                        // A single-column keyset comparator cannot express that, so
                        // walk the 3-term lexicographic tuple (nf, scol, id):
                        //   (nf > ?) OR (nf = ? AND scol {cmp} ?) OR (nf = ? AND scol = ? AND id {cmp} ?)
                        // The null-group comparator is ALWAYS '>' (the leading
                        // `(col IS NULL) ASC` term never flips with direction), while
                        // scol and id follow the chosen direction.
                        $col  = $sort['col'];
                        $nf   = "({$col} IS NULL)";
                        $scol = "COALESCE({$col}, '')";
                        $nfVal = (int) ($anchor['nf'] ?? 0);
                        $conditions[]  = "({$nf} > ? OR ({$nf} = ? AND {$scol} {$cmp} ?)"
                            . " OR ({$nf} = ? AND {$scol} = ? AND l.id {$cmp} ?))";
                        $bindParams[]  = $nfVal;
                        $bindParams[]  = $nfVal;
                        $bindParams[]  = (string) $anchor['val'];
                        $bindParams[]  = $nfVal;
                        $bindParams[]  = (string) $anchor['val'];
                        $bindParams[]  = $anchor['id'];
                        $bindTypes    .= 'iisisi';
                    } elseif ($sort['col'] === 'l.id') {
                        $conditions[]  = "l.id {$cmp} ?";
                        $bindParams[]  = $anchor['id'];
                        $bindTypes    .= 'i';
                    } else {
                        $conditions[]  = "({$sort['col']} {$cmp} ? OR ({$sort['col']} = ? AND l.id {$cmp} ?))";
                        $bindParams[]  = (string) $anchor['val'];
                        $bindParams[]  = (string) $anchor['val'];
                        $bindParams[]  = $anchor['id'];
                        $bindTypes    .= 'ssi';
                    }
                }
            }

            // Books the library only wishes to own are not holdings: the app
            // is the same public catalogue as the website, so it must hide them
            // exactly as the web catalogue does.
            $where = 'l.deleted_at IS NULL AND ' . $this->visibility('l');
            if ($conditions !== []) {
                $where .= ' AND ' . implode(' AND ', $conditions);
            }

            // Fetch limit+1 to know whether a further page exists without a
            // second COUNT round-trip.
            $fetch = $limit + 1;
            $authorDisplaySql = \App\Support\AuthorName::displaySql('a');
            // Principal-author SURNAME, matching the web catalog's `autore_cognome`
            // column (FrontendController). It keys the author_asc/author_desc keyset
            // sort; `autore` above stays the display name mapListItem returns, so the
            // two are never conflated. Distinct subquery aliases (la2) avoid clashes.
            $authorSurnameSql = \App\Support\AuthorName::preferredSql('a');
            $isbnSet = \App\Support\SharedIsbn::select($this->db);
            $wantedSelect = $this->operatorView && \App\Support\BookVisibility::hasDesiderata($this->db)
                ? ', l.is_desiderata'
                : '';
            // The stored book state the web list shows (Mobile API 1.13.0).
            if ($this->operatorView) {
                $wantedSelect .= ', l.stato';
            }
            $relevanceSelect = $relevance !== null
                ? ",\n                    {$relevance['score_sql']} AS relevance_score"
                : '';

            // CI-SOFT-DELETE-EXEMPT: $where is initialized above with l.deleted_at IS NULL before any optional filter.
            $sql = "
                SELECT
                    l.id, l.titolo, l.sottotitolo, l.anno_pubblicazione, l.lingua,
                    l.copertina_url, l.copie_totali, l.copie_disponibili,
                    l.isbn13, l.isbn10, l.ean, {$isbnSet}, l.tipo_media, l.updated_at{$wantedSelect},
                    (SELECT {$authorDisplaySql} FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                     WHERE la.libro_id = l.id AND la.ruolo IN ('principale', 'co-autore')
                     ORDER BY (la.ruolo = 'principale') DESC, la.ordine_credito, la.autore_id LIMIT 1) AS autore,
                    (SELECT SUBSTRING_INDEX({$authorSurnameSql}, ' ', -1) FROM libri_autori la2 JOIN autori a ON la2.autore_id = a.id
                     WHERE la2.libro_id = l.id AND la2.ruolo = 'principale'
                     ORDER BY la2.ordine_credito, la2.autore_id LIMIT 1) AS autore_cognome,
                    e.nome AS editore,
                    g.nome AS genere{$relevanceSelect}
                FROM libri l
                LEFT JOIN editori e ON l.editore_id = e.id
                LEFT JOIN generi g  ON l.genere_id  = g.id
                LEFT JOIN generi gp ON g.parent_id  = gp.id
                LEFT JOIN generi gpp ON gp.parent_id = gpp.id
                LEFT JOIN generi sg ON l.sottogenere_id = sg.id
                WHERE {$where}
                GROUP BY l.id
                {$having}
                ORDER BY {$sort['order']}
                LIMIT ?
            ";

            // Score placeholders live in SELECT and therefore precede WHERE,
            // HAVING and LIMIT placeholders in the bind order.
            $allParams = $relevance !== null ? $relevance['params'] : [];
            $allTypes = $relevance !== null ? $relevance['types'] : '';
            $allParams = array_merge($allParams, $bindParams, $havingParams, [$fetch]);
            $allTypes .= $bindTypes . $havingTypes . 'i';

            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                SecureLogger::error('[MobileApi] catalog search prepare failed: ' . $this->db->error);
                return ResponseEnvelope::error($response, 'internal_error', __('Ricerca non disponibile.'), 500);
            }
            // $allParams always contains at least the LIMIT placeholder bound
            // above, so binding is unconditional.
            $stmt->bind_param($allTypes, ...$allParams);
            $stmt->execute();
            $res = $stmt->get_result();

            $rows = [];
            while ($res !== false && ($row = $res->fetch_assoc()) !== null) {
                $rows[] = $row;
            }
            $stmt->close();

            $hasMore = count($rows) > $limit;
            if ($hasMore) {
                $rows = array_slice($rows, 0, $limit);
            }

            $items = array_map(fn (array $r): array => $this->mapListItem($r), $rows);

            $nextCursor = null;
            if ($hasMore && $rows !== []) {
                $last    = $rows[count($rows) - 1];
                if ($useRelevance) {
                    $payload = [
                        'sort' => 'relevance',
                        'last_id' => (int) $last['id'],
                        'last_score' => (int) ($last['relevance_score'] ?? 0),
                        'last_title' => (string) ($last['titolo'] ?? ''),
                    ];
                } else {
                    $lastVal = $sort['col'] === 'l.id'
                        ? (int) $last['id']
                        : (string) ($last[$sort['field']] ?? '');
                    $payload = [
                        'sort'     => $sort['key'],
                        'last_id'  => (int) $last['id'],
                        'last_val' => $lastVal,
                    ];
                }
                if (!$useRelevance && ($sort['composite'] ?? false) === true) {
                    // Mint the null-group flag alongside the surname so the next
                    // page resumes on the correct side of the authorless-last
                    // boundary (mirrors the `(surname IS NULL) ASC` ORDER BY term).
                    $payload['last_nf'] = ($last[$sort['field']] ?? null) === null ? 1 : 0;
                }
                $nextCursor = CursorCodec::encode($payload);
            }

            $meta = [
                'count'       => count($items),
                'limit'       => $limit,
                'next_cursor' => $nextCursor,
                'has_more'    => $hasMore,
            ];

            // Validator over the whole page the app receives (titles, authors,
            // covers, availability…), so an edited title is a new ETag and
            // never a 304 that keeps the stale one on the phone.
            $etag = $this->computeListEtag($items);
            if ($this->notModified($request, $etag)) {
                return $this->notModifiedResponse($response, $etag);
            }

            $response = ResponseEnvelope::success($response, $items, $meta, 200);

            return $response
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] catalog search failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Ricerca non disponibile.'), 500);
        }
    }

    // ─── GET /catalog/books/{id} ─────────────────────────────────────────────

    public function bookDetail(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $bookId
    ): ResponseInterface {
        try {
            if ($bookId <= 0) {
                return ResponseEnvelope::error($response, 'not_found', __('Libro non trovato.'), 404);
            }

            $book = $this->fetchBookCore($bookId);
            if ($book === null) {
                return ResponseEnvelope::error($response, 'not_found', __('Libro non trovato.'), 404);
            }

            $authors    = $this->fetchAuthors($bookId);
            $publishers = $this->fetchPublishers($bookId, $book);
            $copies     = $this->fetchCopies($bookId);
            $related    = $this->fetchRelated($bookId, $authors);

            // Identity comes ONLY from AppAuthMiddleware (token-resolved user),
            // never from a query/body param (spec §Data isolation).
            $user   = $request->getAttribute(\App\Plugins\MobileApi\Support\AppAuthMiddleware::ATTR_USER);
            $userId = (is_array($user) && isset($user['id'])) ? (int) $user['id'] : 0;
            $history = $userId > 0 ? $this->fetchPersonalHistory($userId, $bookId) : $this->emptyHistory();

            $coverRel = $this->coverPath($book['copertina_url'] ?? null);

            // Digital assets (digital-library plugin stores them on libri.audio_url
            // / libri.file_url). Absolute URLs so the app can stream/open them; an
            // already-absolute external URL (e.g. a hosted audio) is passed through.
            $absMedia = static function ($raw): ?string {
                $v = trim((string) ($raw ?? ''));
                if ($v === '') {
                    return null;
                }
                return preg_match('#^https?://#i', $v) === 1 ? $v : absoluteUrl($v);
            };
            // Who may open each file (issue #480): the reader the token names. A file
            // they may open gets a signed link (the app's player and PDF reader fetch
            // without a session); a closed one keeps its entry with a null url and the
            // reason; a staff-only file is not listed to anyone else, as on the web.
            $viewer = $userId > 0 ? \App\Support\Permissions::viewer($userId, $this->db) : null;
            $showLocked = \App\Support\DigitalAccess::showLockedEntries($this->db);
            // Every attachment with its decision first: whether an edition exists does not
            // depend on whether the settings list closed entries (has_audio / has_ebook below).
            $evaluated = [];
            foreach (\App\Support\DigitalAccess::forViewer($book, \App\Support\DigitalAttachments::fromBook($book), $viewer, $this->db) as $attachment) {
                $granted = $attachment['access'] === \App\Support\DigitalAccess::GRANTED;
                $link = $granted ? $absMedia($attachment['url']) : null;
                // fileNameOf() recognises only this installation's files: a link to another
                // site never carries a signature.
                if ($link !== null && $userId > 0 && \App\Support\DigitalAccess::fileNameOf($link) !== null) {
                    $link = \App\Support\DigitalAccess::signedUrl($link, $userId, $this->db);
                }
                $evaluated[] = [
                    'url' => $link, 'label' => $attachment['label'], 'kind' => $attachment['kind'],
                    'visibility' => $attachment['visibility_resolved'], 'access' => $attachment['access'],
                    'format' => strtolower((string) pathinfo((string) (parse_url($attachment['url'], PHP_URL_PATH) ?? ''), PATHINFO_EXTENSION)) ?: null,
                ];
            }
            $attachments = array_values(array_filter($evaluated, static fn (array $a): bool => $a['access'] === \App\Support\DigitalAccess::GRANTED
                || ($showLocked && $a['access'] !== \App\Support\DigitalAccess::STAFF_ONLY)));
            // What exists for this reader: the closed entries too (also when the settings hide
            // them), never a staff-only file, which the web does not reveal either.
            $present = array_values(array_filter($evaluated, static fn (array $a): bool => $a['access'] !== \App\Support\DigitalAccess::STAFF_ONLY));
            $first = static function (array $list, string $kind, bool $openOnly): ?array {
                foreach ($list as $attachment) {
                    if ($attachment['kind'] === $kind && (!$openOnly || $attachment['url'] !== null)) {
                        return $attachment;
                    }
                }
                return null;
            };
            $audioUrl = $first($attachments, 'audio', true)['url'] ?? null;
            // URL and format from the SAME edition: the first one the reader may open, else
            // (url null) the first one listed, so the app can say which format is closed.
            $ebook = $first($attachments, 'ebook', true) ?? $first($attachments, 'ebook', false);
            $ebookUrl = $ebook['url'] ?? null;
            $ebookFormat = $ebook['format'] ?? null;

            // Availability state, so the app can colour-code WHY a title isn't free:
            // available (green) / on_loan (red, a copy is checked out) / reserved
            // (amber, held by a scheduled loan or an active reservation) / unavailable.
            $copiesAvail = (int) ($book['copie_disponibili'] ?? 0);
            $availState  = 'available';
            if ($copiesAvail <= 0) {
                $availState = 'unavailable';
                // A 'da_ritirare' loan (approved, awaiting pickup) is RESERVED, not
                // on_loan: the copy is still physically in the library. This matches
                // DataIntegrity (prenotato/da_ritirare → copy stato 'prenotato') and the
                // web catalog badge. Only in_corso/in_ritardo mean a copy is checked out.
                // The ordered probe keeps on_loan precedence, so an actually-loaned copy
                // still wins over a held one.
                // A pending conversion loan that already holds a copy
                // (attivo=0, stato='pendente', copia_id NOT NULL) occupies
                // capacity in CapacityService/DataIntegrity; without this probe,
                // once its source reservation is completed the book would report
                // 'unavailable' instead of the correct 'reserved'.
                $holds = [
                    'on_loan'  => "SELECT 1 FROM prestiti WHERE libro_id = ? AND attivo = 1 AND stato IN ('in_corso','in_ritardo') LIMIT 1",
                    'reserved' => "SELECT 1 FROM prestiti WHERE libro_id = ? AND attivo = 1 AND stato IN ('prenotato','da_ritirare') LIMIT 1",
                    'reserved_pending' => "SELECT 1 FROM prestiti WHERE libro_id = ? AND attivo = 0 AND stato = 'pendente' AND copia_id IS NOT NULL LIMIT 1",
                    'reserved2'=> "SELECT 1 FROM prenotazioni WHERE libro_id = ? AND stato = 'attiva' LIMIT 1",
                ];
                foreach ($holds as $state => $sql) {
                    $q = $this->db->prepare($sql);
                    if ($q === false) {
                        continue;
                    }
                    $q->bind_param('i', $bookId);
                    $q->execute();
                    $hit = ($r = $q->get_result()) !== false && $r->fetch_row() !== null;
                    $q->close();
                    if ($hit) {
                        // Collapse the internal probe keys onto the public state.
                        $availState = in_array($state, ['reserved2', 'reserved_pending'], true) ? 'reserved' : $state;
                        break;
                    }
                }
            }

            $data = [
                'id'                 => (int) $book['id'],
                'title'              => (string) ($book['titolo'] ?? ''),
                'subtitle'           => $this->nullableString($book['sottotitolo'] ?? null),
                'year'               => $book['anno_pubblicazione'] !== null ? (int) $book['anno_pubblicazione'] : null,
                'language'           => $this->nullableString($book['lingua'] ?? null),
                'pages'              => $book['numero_pagine'] !== null ? (int) $book['numero_pagine'] : null,
                'description'        => $this->nullableString($book['descrizione'] ?? null),
                'isbn13'             => $this->nullableString($book['isbn13'] ?? null),
                'isbn10'             => $this->nullableString($book['isbn10'] ?? null),
                'ean'                => $this->nullableString($book['ean'] ?? null),
                ...($this->nullableString($book['isbn_set'] ?? null) !== null ? ['isbn_set' => $this->nullableString($book['isbn_set'])] : []),
                'media_type'         => $this->nullableString($book['tipo_media'] ?? null),
                'format'             => $this->nullableString($book['formato'] ?? null),
                'series'             => $this->nullableString($book['collana'] ?? null),
                'cover_url'          => absoluteUrl($coverRel),
                'audio_url'          => $audioUrl,
                'ebook_url'          => $ebookUrl,
                'ebook_format'       => $ebookFormat,
                // The edition exists even while closed to this reader: the app still says so.
                'has_audio'          => $first($present, 'audio', false) !== null,
                'has_ebook'          => $first($present, 'ebook', false) !== null,
                'digital_attachments' => array_map(static fn(array $attachment): array => array_diff_key($attachment, ['format' => true]), $attachments),
                'citations' => array_map(static fn(array $citation): array => array_intersect_key($citation, array_flip(['key', 'label', 'text', 'html'])), \App\Support\CitationStyles::all(\App\Support\BookCitation::input($book, array_map(static fn(array $author): array => ['nome' => $author['canonical_name'], 'pseudonimo' => $author['pseudonym'], 'ruolo' => $author['role']], $authors)))),
                'ris_url' => absoluteUrl('/books/' . $bookId . '/citation.ris'),
                'genre_path' => $this->genreTrail((int) ($book['sottogenere_id'] ?? $book['genere_id'] ?? 0)),
                'edition' => $this->nullableString($book['edizione'] ?? null),
                'publication_place' => $this->nullableString($book['luogo_pubblicazione'] ?? null),
                'genre'              => [
                    'id'          => isset($book['genere_id']) ? (int) $book['genere_id'] : null,
                    'name'        => $this->nullableString($book['genere'] ?? null),
                    'parent'      => $this->nullableString($book['genere_parent'] ?? null),
                    'grandparent' => $this->nullableString($book['genere_grandparent'] ?? null),
                    'subgenre'    => $this->nullableString($book['sottogenere'] ?? null),
                ],
                'publisher'          => (string) ($book['editore'] ?? ''),
                'publishers'         => $publishers,
                'authors'            => $authors,
                'availability'       => [
                    'copies_total'     => (int) ($book['copie_totali'] ?? 0),
                    'copies_available' => (int) ($book['copie_disponibili'] ?? 0),
                    'loanable_now'     => ((int) ($book['copie_disponibili'] ?? 0)) > 0,
                    'state'            => $availState, // available | on_loan | reserved | unavailable
                ],
                'copies'             => $copies,
                'location'           => $this->buildLocation($book),
                'related'            => $related,
                'personal_history'   => $history,
            ];

            $lastModified = $this->lastModified($book);
            $etag = '"' . sha1(json_encode([$userId, $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . '"';

            if ($this->notModified($request, $etag)) {
                return $this->notModifiedResponse($response, $etag, $lastModified);
            }

            $response = ResponseEnvelope::success($response, $data, [], 200);
            $response = $response
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
            if ($lastModified !== null) {
                $response = $response->withHeader('Last-Modified', $lastModified);
            }

            return $response;
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] catalog book detail failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Dettaglio non disponibile.'), 500);
        }
    }

    // ─── GET /catalog/genres ─────────────────────────────────────────────────

    public function genres(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        try {
            // Reuse the core taxonomy repository for the flat list, then build the
            // cascade tree (max 3 levels in this schema) the filter UI expects.
            $repo = new \App\Models\GenereRepository($this->db);
            $flat = $repo->getAllFlat();

            $tree = $this->buildGenreTree($flat);

            $etag = $this->computeGenresEtag($flat);
            if ($this->notModified($request, $etag)) {
                return $this->notModifiedResponse($response, $etag);
            }

            $response = ResponseEnvelope::success($response, $tree, ['count' => count($flat)], 200);

            return $response
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] catalog genres failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Generi non disponibili.'), 500);
        }
    }

    // ─── GET /catalog/languages ──────────────────────────────────────────────

    /**
     * Distinct language values actually present in the (non-deleted) catalogue,
     * each with its book count. `libri.lingua` is unnormalized free text, so a
     * hardcoded language list in the app cannot match it (e.g. the app sends
     * "German" while the row says "Deutsch"): filtering by language then returns
     * nothing, which is exactly issue #282. The app should populate its language
     * filter from THIS endpoint — the real collection values — the same way it
     * already sources genres / authors / publishers. Read-only, ETag-cached.
     */
    public function languages(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        try {
            $rows = [];
            // Static query, no user input; soft-delete honoured per CLAUDE.md rule 2.
            $res = $this->db->query(
                "SELECT MIN(TRIM(lingua)) AS language, COUNT(*) AS count
                   FROM libri
                  WHERE deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($this->db) . " AND lingua IS NOT NULL AND TRIM(lingua) <> ''
                  GROUP BY LOWER(TRIM(lingua))
                  ORDER BY count DESC, language ASC"
            );
            if ($res === false) {
                // A query failure must not masquerade as "no languages" (200 with
                // an empty list). Log and 500, mirroring search()'s prepare-failure
                // handling.
                SecureLogger::error('[MobileApi] catalog languages query failed: ' . $this->db->error);
                return ResponseEnvelope::error($response, 'internal_error', __('Lingue non disponibili.'), 500);
            }
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'language' => (string) $r['language'],
                    'count'    => (int) $r['count'],
                ];
            }

            $etag = $this->computeLanguagesEtag($rows);
            if ($this->notModified($request, $etag)) {
                return $this->notModifiedResponse($response, $etag);
            }

            $response = ResponseEnvelope::success($response, $rows, ['count' => count($rows)], 200);

            return $response
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] catalog languages failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Lingue non disponibili.'), 500);
        }
    }

    /**
     * @param list<array{language: string, count: int}> $rows
     */
    private function computeLanguagesEtag(array $rows): string
    {
        $seed = '';
        foreach ($rows as $r) {
            $seed .= $r['language'] . ':' . $r['count'] . '|';
        }

        return '"' . sha1('languages:' . $seed) . '"';
    }

    // ─── Filters ─────────────────────────────────────────────────────────────

    /**
     * A free-text filter value (author, publisher, language), trimmed and cut
     * to MAX_FILTER_LENGTH characters (the 200-character cut FrontendController
     * applies to archive-hook queries), so an oversized value cannot inflate
     * the LIKE/exact-match conditions built from it.
     *
     * @param array<string, mixed> $params
     */
    private static function filterParam(array $params, string $key): string
    {
        if (!isset($params[$key])) {
            return '';
        }
        $value = trim(Input::str($params[$key]));
        if (mb_strlen($value, 'UTF-8') > self::MAX_FILTER_LENGTH) {
            $value = trim(mb_substr($value, 0, self::MAX_FILTER_LENGTH, 'UTF-8'));
        }

        return $value;
    }

    /**
     * Build the WHERE fragment for the search filters supported by the spec:
     *   q, author, publisher, genre (cascade id, matched at any level),
     *   language, available (bool).
     *
     * Mirrors the public catalog filter columns so app + web agree. Uses
     * prepared placeholders throughout (no string interpolation of user input).
     *
     * @param array<string, mixed> $params
     * @return array{0: list<string>, 1: list<int|string>, 2: string}
     */
    private function buildFilters(array $params): array
    {
        $conditions = [];
        /** @var list<int|string> $bind */
        $bind  = [];
        $types = '';

        $q = isset($params['q']) ? trim(Input::str($params['q'])) : '';
        if ($q !== '') {
            // Reuse the web catalog's denormalized FULLTEXT condition so mobile
            // and web agree on multi-word semantics, wildcard normalization,
            // stopwords, secondary publishers and entity-decoded values.
            $search = SearchIndexBuilder::buildSearchCondition($this->db, 'l.search_index', $q);
            if ($search !== null) {
                $conditions[] = $search['sql'];
                $bind = array_merge($bind, $search['params']);
                $types .= $search['types'];
            }
            // A non-empty query with no usable FULLTEXT token (pure wildcards
            // like '*') adds no condition and falls through to a full-catalogue
            // browse — matching the web catalog page, which is this endpoint's
            // analogue. (Stopwords like 'the' still match via the LIKE fallback
            // inside buildSearchCondition, so they are unaffected.)
        }

        $author = self::filterParam($params, 'author');
        if ($author !== '') {
            if (is_numeric($author)) {
                $conditions[] = "EXISTS (SELECT 1 FROM libri_autori la_a
                                         WHERE la_a.libro_id = l.id AND la_a.autore_id = ?
                                           AND la_a.ruolo IN ('principale', 'co-autore'))";
                $bind[]  = (int) $author;
                $types  .= 'i';
            } else {
                // Quoted value = exact spelling, accents included (#501).
                $authorCond = \App\Support\ExactSearch::filterCondition(['a_a.nome', 'a_a.pseudonimo'], $author);
                if ($authorCond !== null) {
                    $conditions[] = "EXISTS (SELECT 1 FROM libri_autori la_a JOIN autori a_a ON la_a.autore_id = a_a.id
                                             WHERE la_a.libro_id = l.id
                                               AND la_a.ruolo IN ('principale', 'co-autore')
                                               AND {$authorCond['sql']})";
                    array_push($bind, ...$authorCond['params']);
                    $types .= $authorCond['types'];
                }
            }
        }

        $publisher = self::filterParam($params, 'publisher');
        if ($publisher !== '') {
            $hasJunction = \App\Support\SchemaInfo::hasLibriEditori($this->db);
            if (is_numeric($publisher)) {
                $conditions[] = $hasJunction
                    ? '(l.editore_id = ? OR EXISTS (SELECT 1 FROM libri_editori le_p WHERE le_p.libro_id = l.id AND le_p.editore_id = ?))'
                    : 'l.editore_id = ?';
                $bind[] = (int) $publisher;
                $types .= 'i';
                if ($hasJunction) {
                    $bind[] = (int) $publisher;
                    $types .= 'i';
                }
            } else {
                // Quoted value = exact spelling, accents included (#501).
                // A mixed value (`"häffner" verlag`) keeps each word's rule.
                $primaryCond = \App\Support\ExactSearch::filterCondition(['e.nome'], $publisher);
                $linkedCond = \App\Support\ExactSearch::filterCondition(['e_p.nome'], $publisher);
                if ($primaryCond !== null && $linkedCond !== null) {
                    $conditions[] = $hasJunction
                        ? "({$primaryCond['sql']} OR EXISTS (SELECT 1 FROM libri_editori le_p JOIN editori e_p ON e_p.id = le_p.editore_id WHERE le_p.libro_id = l.id AND {$linkedCond['sql']}))"
                        : $primaryCond['sql'];
                    array_push($bind, ...$primaryCond['params']);
                    $types .= $primaryCond['types'];
                    if ($hasJunction) {
                        array_push($bind, ...$linkedCond['params']);
                        $types .= $linkedCond['types'];
                    }
                }
            }
        }

        $authorId = isset($params['author_id']) ? Input::int($params['author_id']) : 0;
        if ($authorId > 0) {
            $conditions[] = 'EXISTS (SELECT 1 FROM libri_autori lai WHERE lai.libro_id = l.id AND lai.autore_id = ?)';
            $bind[] = $authorId; $types .= 'i';
        }

        // Operator view only (GET /staff/books): the supplier the copy was
        // acquired from (Pinakes 0.9.0, the book list's supplier filter).
        // Ignored while the suppliers module is off, like on the web.
        $supplierId = $this->operatorView && isset($params['supplier_id']) ? Input::int($params['supplier_id']) : 0;
        if ($supplierId > 0 && \App\Support\Features::enabled('suppliers')
            && (new \App\Models\SupplierRepository($this->db))->isAvailable()) {
            $conditions[] = 'l.fornitore_id = ?';
            $bind[] = $supplierId; $types .= 'i';
        }

        // Genre cascade id: match the id at ANY level of the hierarchy (same
        // semantics as the web catalog) so filtering by a top genre also returns
        // books classified under its descendants.
        $genreId = isset($params['genre']) ? Input::int($params['genre']) : 0;
        if ($genreId > 0) {
            $family = \App\Support\GenreTree::withDescendants($this->db, $genreId);
            $marks = implode(',', array_fill(0, count($family), '?'));
            $conditions[] = "(l.genere_id IN ($marks) OR l.sottogenere_id IN ($marks))";
            array_push($bind, ...$family, ...$family);
            $types .= str_repeat('i', count($family) * 2);
        }

        $language = self::filterParam($params, 'language');
        if ($language !== '') {
            // libri.lingua is unnormalized free text (#282): tolerate case /
            // surrounding whitespace so a value taken from /catalog/languages
            // matches regardless of how the client echoes it back.
            $conditions[] = 'LOWER(TRIM(l.lingua)) = LOWER(TRIM(?))';
            $bind[]  = $language;
            $types  .= 's';
        }

        // Operator view only (GET /staff/books, Mobile API 1.13.0): the web book
        // list's status and wanted filters (0.9.8). Values were checked by
        // invalidOperatorFilter(). Without a confirmed `is_desiderata` column
        // "wanted" lists nothing, as on the web: a bulk action on that page
        // must never pick up titles the library holds.
        if ($this->operatorView) {
            $status = self::filterParam($params, 'status');
            if ($status !== '') {
                $conditions[] = 'l.stato = ?';
                $bind[] = $status; $types .= 's';
            }
            $wanted = self::filterParam($params, 'wanted');
            if ($wanted !== '') {
                if (\App\Support\BookVisibility::hasDesiderata($this->db)) {
                    $conditions[] = $wanted === 'wanted' ? 'l.is_desiderata = 1' : 'l.is_desiderata = 0';
                } elseif ($wanted === 'wanted') {
                    $conditions[] = '1 = 0';
                }
            }
        }

        // available=1/true → loanable now (at least one available copy).
        if (isset($params['available'])) {
            $av = strtolower(trim(Input::str($params['available'])));
            if (in_array($av, ['1', 'true', 'yes'], true)) {
                $conditions[] = 'l.copie_disponibili > 0';
            } elseif (in_array($av, ['0', 'false', 'no'], true)) {
                $conditions[] = 'l.copie_disponibili <= 0';
            }
        }

        return [$conditions, $bind, $types];
    }

    /**
     * The operator-only filter that carries a value this API does not know,
     * or null. Only GET /staff/books reads them; the public catalogue ignores
     * the keys, as before. An empty value means "no filter".
     *
     * @param array<string, mixed> $params
     */
    private function invalidOperatorFilter(array $params): ?string
    {
        if (!$this->operatorView) {
            return null;
        }
        foreach (['status' => self::STAFF_STATUSES, 'wanted' => self::STAFF_WANTED_VALUES] as $key => $allowed) {
            if (!array_key_exists($key, $params)) {
                continue;
            }
            if (!is_string($params[$key])) {
                return $key;
            }
            $value = trim($params[$key]);
            if ($value !== '' && !in_array($value, $allowed, true)) {
                return $key;
            }
        }

        return null;
    }

    // ─── Row mappers ─────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function mapListItem(array $r): array
    {
        $item = $this->summaryFromRow($r);
        if ($this->operatorView) {
            $item['is_wanted'] = (int) ($r['is_desiderata'] ?? 0) === 1;
            $item['updated_at'] = $this->nullableString($r['updated_at'] ?? null);
            $item['status'] = $this->nullableString($r['stato'] ?? null);
        }

        return $item;
    }

    /**
     * The public `BookSummary` shape for a libri row (shared with the delta
     * sync endpoint so both describe a title identically).
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public function summaryFromRow(array $r): array
    {
        $available = (int) ($r['copie_disponibili'] ?? 0);

        return [
            'id'               => (int) $r['id'],
            'title'            => (string) ($r['titolo'] ?? ''),
            'subtitle'         => $this->nullableString($r['sottotitolo'] ?? null),
            'author'           => $this->nullableString($r['autore'] ?? null),
            'publisher'        => $this->nullableString($r['editore'] ?? null),
            'genre'            => $this->nullableString($r['genere'] ?? null),
            'year'             => $r['anno_pubblicazione'] !== null ? (int) $r['anno_pubblicazione'] : null,
            'language'         => $this->nullableString($r['lingua'] ?? null),
            'media_type'       => $this->nullableString($r['tipo_media'] ?? null),
            'isbn13'           => $this->nullableString($r['isbn13'] ?? null),
            ...(($set = $this->nullableString($r['isbn_set'] ?? null)) !== null ? ['isbn_set' => $set] : []),
            'cover_url'        => absoluteUrl($this->coverPath($r['copertina_url'] ?? null)),
            'copies_total'     => (int) ($r['copie_totali'] ?? 0),
            'copies_available' => $available,
            'loanable_now'     => $available > 0,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    /**
     * GET /catalog/books/{id}/availability — per-day loan availability that
     * feeds the date-picker calendar. Reuses the SAME computation as the website
     * (ReservationsController::getBookAvailabilityData) so app and web agree, and
     * excludes the requesting user's own reservations so their pending booking
     * does not read back as unavailable.
     */
    public function bookAvailability(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $bookId
    ): ResponseInterface {
        try {
            if ($bookId <= 0 || $this->fetchBookCore($bookId) === null) {
                return ResponseEnvelope::error($response, 'not_found', __('Libro non trovato.'), 404);
            }

            $user   = $request->getAttribute(\App\Plugins\MobileApi\Support\AppAuthMiddleware::ATTR_USER);
            $userId = (is_array($user) && isset($user['id'])) ? (int) $user['id'] : 0;

            $avail = (new \App\Controllers\ReservationsController($this->db))
                ->getBookAvailabilityData($bookId, null, 180, $userId > 0 ? $userId : null);
            if ($avail === null) {
                // Soft-deleted between the fetchBookCore() guard above and here.
                return ResponseEnvelope::error($response, 'not_found', __('Libro non trovato.'), 404);
            }

            // The return date POST /reservations sets: the chosen start plus the
            // configured loan duration (UserActionsController::loan()/reserve()), so
            // the app can show it before the reader sends the request.
            $data = self::mapAvailability($avail)
                + [
                    'loan_duration_days' => (int) $avail['loan_duration_days'],
                    // Upper bound POST /reservations accepts for end_date (Mobile API 1.8.2).
                    'max_loan_duration_days' => (int) ($avail['max_loan_duration_days'] ?? 90),
                ];
            // The reader's circulation rules for this title (Pinakes 0.9.0,
            // additive): consultation-only material is not requestable and a
            // patron type without reservations cannot join the waitlist.
            $viewer = (new \App\Services\CirculationPolicy($this->db))->forViewer($userId > 0 ? $userId : null, $bookId);
            $data['loanable'] = $viewer->loanable;
            $data['reservations_enabled'] = $viewer->user->reservationsEnabled;

            return ResponseEnvelope::success($response, $data, []);
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] book availability failed: ' . $e->getMessage());
            return ResponseEnvelope::error($response, 'internal_error', __('Disponibilità non disponibile.'), 500);
        }
    }

    /**
     * The /availability payload built from
     * ReservationsController::getBookAvailabilityData(). Shared with the staff
     * route GET /staff/books/{id}/availability (Mobile API 1.7.0).
     *
     * @param array<string, mixed> $avail
     * @return array{total_copies:int, earliest_available:mixed, unavailable_dates:list<mixed>, closed_dates:list<mixed>, days:list<array<string, mixed>>}
     */
    public static function mapAvailability(array $avail): array
    {
        return [
            'total_copies'       => (int) ($avail['total_copies'] ?? 0),
            'earliest_available' => $avail['earliest_available'] ?? null,
            'unavailable_dates'  => array_values((array) ($avail['unavailable_dates'] ?? [])),
            // Closures calendar (additive): days the library is closed, which
            // cannot be a start/pickup day; a return date on one moves forward.
            'closed_dates'       => array_values((array) ($avail['closed_dates'] ?? [])),
            'days'               => self::normalizeMobileAvailabilityDays(
                array_values((array) ($avail['days'] ?? [])),
                (int) ($avail['total_copies'] ?? 0)
            ),
        ];
    }

    /**
     * Convert the website availability labels (borrowed/reserved) into the
     * app calendar contract: free, partial, full.
     *
     * @param list<array<string, mixed>> $days
     * @return list<array<string, mixed>>
     */
    private static function normalizeMobileAvailabilityDays(array $days, int $totalCopies): array
    {
        foreach ($days as &$day) {
            $available = (int) ($day['available'] ?? 0);
            if ($available <= 0 || $totalCopies <= 0) {
                $day['state'] = 'full';
            } elseif ($available < $totalCopies) {
                $day['state'] = 'partial';
            } else {
                $day['state'] = 'free';
            }
        }
        unset($day);

        return $days;
    }

    private function fetchBookCore(int $bookId): ?array
    {
        $sql = "
            SELECT l.*,
                   g.nome  AS genere,
                   gp.nome AS genere_parent,
                   gpp.nome AS genere_grandparent,
                   sg.nome AS sottogenere,
                   e.nome  AS editore
            FROM libri l
            LEFT JOIN generi g   ON l.genere_id = g.id
            LEFT JOIN generi gp  ON g.parent_id = gp.id
            LEFT JOIN generi gpp ON gp.parent_id = gpp.id
            LEFT JOIN generi sg  ON l.sottogenere_id = sg.id
            LEFT JOIN editori e  ON l.editore_id = e.id
            WHERE l.id = ? AND l.deleted_at IS NULL AND " . $this->visibility('l') . "
            LIMIT 1
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = ($res !== false) ? $res->fetch_assoc() : null;
        $stmt->close();

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAuthors(int $bookId): array
    {
        $sql = "
            SELECT a.id, a.nome, a.pseudonimo, la.ruolo
            FROM autori a
            JOIN libri_autori la ON a.id = la.autore_id
            WHERE la.libro_id = ?
            ORDER BY CASE la.ruolo
                WHEN 'principale' THEN 1 WHEN 'co-autore' THEN 2
                WHEN 'traduttore' THEN 3 WHEN 'illustratore' THEN 4
                WHEN 'curatore' THEN 5 WHEN 'colorista' THEN 6 ELSE 7 END, a.nome
        ";
        $out  = [];
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return $out;
        }
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res !== false && ($row = $res->fetch_assoc()) !== null) {
            $out[] = [
                'id'             => (int) $row['id'],
                'name'           => \App\Support\AuthorName::display($row),
                'canonical_name' => (string) $row['nome'],
                'pseudonym'      => $this->nullableString($row['pseudonimo'] ?? null),
                'role'           => (string) ($row['ruolo'] ?? ''),
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * @param array<string, mixed> $book
     * @return list<array<string, mixed>>
     */
    private function fetchPublishers(int $bookId, array $book): array
    {
        $out = [];
        if (\App\Support\SchemaInfo::hasLibriEditori($this->db)) {
            $stmt = $this->db->prepare(
                'SELECT e.id, e.nome FROM libri_editori le JOIN editori e ON le.editore_id = e.id
                 WHERE le.libro_id = ? ORDER BY le.ordine, e.nome'
            );
            if ($stmt !== false) {
                $stmt->bind_param('i', $bookId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($res !== false && ($row = $res->fetch_assoc()) !== null) {
                    $out[] = ['id' => (int) $row['id'], 'name' => (string) $row['nome']];
                }
                $stmt->close();
            }
        }
        if ($out === [] && !empty($book['editore'])) {
            $out[] = ['id' => (int) ($book['editore_id'] ?? 0), 'name' => (string) $book['editore']];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchCopies(int $bookId): array
    {
        $out = [];
        // copie table may be absent on minimal installs — guard gracefully.
        $stmt = $this->db->prepare(
            'SELECT id, numero_inventario, stato FROM copie WHERE libro_id = ? ORDER BY id'
        );
        if ($stmt === false) {
            return $out;
        }
        $stmt->bind_param('i', $bookId);
        if (!$stmt->execute()) {
            $stmt->close();
            return $out;
        }
        $res = $stmt->get_result();
        while ($res !== false && ($row = $res->fetch_assoc()) !== null) {
            $out[] = [
                'id'        => (int) $row['id'],
                'inventory' => $this->nullableString($row['numero_inventario'] ?? null),
                'status'    => (string) ($row['stato'] ?? ''),
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Related titles: same author(s), newest first, soft-delete safe.
     *
     * @param list<array<string, mixed>> $authors
     * @return list<array<string, mixed>>
     */
    private function fetchRelated(int $bookId, array $authors): array
    {
        $creatorAuthors = array_values(array_filter(
            $authors,
            static fn (array $a): bool => in_array((string) ($a['role'] ?? ''), ['principale', 'co-autore'], true)
        ));
        $authorIds = array_values(array_filter(array_map(
            static fn (array $a): int => (int) ($a['id'] ?? 0),
            $creatorAuthors
        )));
        if ($authorIds === []) {
            return [];
        }

        $ph  = implode(',', array_fill(0, count($authorIds), '?'));
        $authorDisplaySql = \App\Support\AuthorName::displaySql('a');
        $sql = "
            SELECT DISTINCT l.id, l.titolo, l.copertina_url, l.anno_pubblicazione,
                   (SELECT {$authorDisplaySql} FROM libri_autori la2 JOIN autori a ON la2.autore_id = a.id
                    WHERE la2.libro_id = l.id AND la2.ruolo IN ('principale', 'co-autore')
                    ORDER BY (la2.ruolo = 'principale') DESC, la2.ordine_credito, la2.autore_id LIMIT 1) AS autore
            FROM libri l
            JOIN libri_autori la ON l.id = la.libro_id
            WHERE la.autore_id IN ($ph)
              AND la.ruolo IN ('principale', 'co-autore')
              AND l.id != ?
              AND l.deleted_at IS NULL
              AND " . \App\Support\BookVisibility::catalogue($this->db, 'l') . "
            GROUP BY l.id
            ORDER BY l.created_at DESC
            LIMIT 6
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $types = str_repeat('i', count($authorIds)) . 'i';
        $args  = array_merge($authorIds, [$bookId]);
        $stmt->bind_param($types, ...$args);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($res !== false && ($row = $res->fetch_assoc()) !== null) {
            $out[] = [
                'id'        => (int) $row['id'],
                'title'     => (string) $row['titolo'],
                'author'    => $this->nullableString($row['autore'] ?? null),
                'year'      => $row['anno_pubblicazione'] !== null ? (int) $row['anno_pubblicazione'] : null,
                'cover_url' => absoluteUrl($this->coverPath($row['copertina_url'] ?? null)),
            ];
        }
        $stmt->close();

        return $out;
    }

    // ─── Personal history (authed user only) ─────────────────────────────────

    /**
     * Whether the authenticated user has read / reserved / wishlisted this title.
     * Strictly scoped to the resolved $userId — the caller passes the
     * token-resolved id, never a client value (spec §Data isolation).
     *
     * @return array{has_read:bool, has_reserved:bool, has_wishlisted:bool, has_active_loan:bool, has_pending_request:bool}
     */
    private function fetchPersonalHistory(int $userId, int $bookId): array
    {
        return [
            // "read" = has ever had a returned loan of this title.
            'has_read'        => $this->existsScoped(
                "SELECT 1 FROM prestiti WHERE utente_id = ? AND libro_id = ?
                  AND stato IN ('restituito') LIMIT 1",
                $userId,
                $bookId
            ),
            // "reserved" = has a pending/active reservation OR a not-yet-returned loan.
            'has_reserved'    => $this->existsScoped(
                "SELECT 1 FROM prenotazioni WHERE utente_id = ? AND libro_id = ?
                  AND stato = 'attiva' LIMIT 1",
                $userId,
                $bookId
            ),
            // Same predicate as the wishlist list and the web status endpoint,
            // so the heart icon never contradicts either.
            'has_wishlisted'  => $this->existsScoped(
                'SELECT 1 FROM wishlist w JOIN libri l ON l.id = w.libro_id AND l.deleted_at IS NULL AND '
                    . \App\Support\BookVisibility::catalogue($this->db, 'l')
                    . ' WHERE w.utente_id = ? AND w.libro_id = ? LIMIT 1',
                $userId,
                $bookId
            ),
            'has_active_loan' => $this->existsScoped(
                "SELECT 1 FROM prestiti WHERE utente_id = ? AND libro_id = ?
                  AND attivo = 1 AND stato IN ('prenotato','da_ritirare','in_corso','in_ritardo') LIMIT 1",
                $userId,
                $bookId
            ),
            // A loan request awaiting staff approval (attivo = 0, so it is NOT an
            // active loan yet). The app uses this to block a duplicate request and
            // show "you have a pending request" instead of a generic Reserve CTA.
            'has_pending_request' => $this->existsScoped(
                "SELECT 1 FROM prestiti WHERE utente_id = ? AND libro_id = ?
                  AND stato = 'pendente' LIMIT 1",
                $userId,
                $bookId
            ),
        ];
    }

    /** @return array{has_read:bool, has_reserved:bool, has_wishlisted:bool, has_active_loan:bool, has_pending_request:bool} */
    private function emptyHistory(): array
    {
        return [
            'has_read'             => false,
            'has_reserved'         => false,
            'has_wishlisted'       => false,
            'has_active_loan'      => false,
            'has_pending_request'  => false,
        ];
    }

    private function existsScoped(string $sql, int $userId, int $bookId): bool
    {
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('ii', $userId, $bookId);
        if (!$stmt->execute()) {
            $stmt->close();
            return false;
        }
        $res    = $stmt->get_result();
        $exists = ($res !== false) && $res->num_rows > 0;
        $stmt->close();

        return $exists;
    }

    // ─── Location / shelf ────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $book
     * @return array<string, mixed>|null
     */
    private function buildLocation(array $book): ?array
    {
        $label = isset($book['collocazione']) ? trim((string) $book['collocazione']) : '';
        $scaffaleId = isset($book['scaffale_id']) ? (int) $book['scaffale_id'] : 0;
        $mensolaId  = isset($book['mensola_id']) ? (int) $book['mensola_id'] : 0;
        $progr      = isset($book['posizione_progressiva']) ? (int) $book['posizione_progressiva'] : 0;

        if ($label === '' && $scaffaleId === 0 && $mensolaId === 0 && $progr === 0) {
            return null;
        }

        return [
            'label'        => $label !== '' ? $label : null,
            'shelf_id'     => $scaffaleId > 0 ? $scaffaleId : null,
            'shelf_unit_id'=> $mensolaId > 0 ? $mensolaId : null,
            'position'     => $progr > 0 ? $progr : null,
        ];
    }

    // ─── Genre tree ──────────────────────────────────────────────────────────

    /**
     * Build a nested cascade tree from the flat genre list. The schema supports
     * up to 3 levels (genre → subgenre → sub-subgenre via parent_id chains).
     *
     * @return list<array<string, mixed>>
     */
    private function genreTrail(int $id): array
    {
        $path = []; $seen = [];
        while ($id > 0 && !isset($seen[$id])) {
            $seen[$id] = true;
            $stmt = $this->db->prepare('SELECT id, nome, parent_id FROM generi WHERE id = ?');
            if ($stmt === false) { break; }
            try { $stmt->bind_param('i', $id); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); }
            finally { $stmt->close(); }
            if (!$row) { break; }
            array_unshift($path, ['id' => (int) $row['id'], 'name' => (string) $row['nome']]);
            $id = (int) ($row['parent_id'] ?? 0);
        }
        return $path;
    }

    /** @param list<array<string, mixed>> $flat */
    private function buildGenreTree(array $flat): array
    {
        /** @var array<int, list<array<string, mixed>>> $childrenByParent */
        $childrenByParent = [];
        foreach ($flat as $g) {
            $parent = isset($g['parent_id']) ? (int) $g['parent_id'] : 0;
            $childrenByParent[$parent][] = $g;
        }

        return $this->buildGenreBranch($childrenByParent, 0);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $childrenByParent
     * @return list<array<string, mixed>>
     */
    private function buildGenreBranch(array $childrenByParent, int $parentId): array
    {
        $branch = [];
        foreach ($childrenByParent[$parentId] ?? [] as $g) {
            $id = (int) ($g['id'] ?? 0);
            $branch[] = [
                'id'       => $id,
                'name'     => (string) ($g['nome'] ?? ''),
                'children' => $this->buildGenreBranch($childrenByParent, $id),
            ];
        }

        return $branch;
    }

    // ─── Caching helpers (ETag / Last-Modified / 304) ────────────────────────

    /**
     * @param list<array<string, mixed>> $items
     */
    private function computeListEtag(array $items): string
    {
        try {
            $seed = json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            $seed = serialize($items);
        }

        return '"' . sha1('catalog-list:' . $seed) . '"';
    }

    /**
     * @param list<array<string, mixed>> $flat
     */
    private function computeGenresEtag(array $flat): string
    {
        $seed = '';
        foreach ($flat as $g) {
            $seed .= ($g['id'] ?? '') . ':' . ($g['parent_id'] ?? '0') . ':' . ($g['nome'] ?? '') . '|';
        }

        return '"' . sha1('genres:' . $seed) . '"';
    }

    /**
     * @param array<string, mixed> $book
     */
    private function lastModified(array $book): ?string
    {
        $raw = $book['updated_at'] ?? $book['created_at'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $ts = strtotime($raw);
        if ($ts === false) {
            return null;
        }

        return gmdate('D, d M Y H:i:s', $ts) . ' GMT';
    }

    private function notModified(ServerRequestInterface $request, string $etag): bool
    {
        $ifNoneMatch = trim($request->getHeaderLine('If-None-Match'));
        if ($ifNoneMatch === '' || $ifNoneMatch === '*') {
            // No validator, or the "*" wildcard. "*" is only meaningful for
            // conditional writes; for a GET we don't honor it (it would let any
            // client force a 304 without ever having seen the resource) — serve the
            // full representation instead.
            return false;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            // Strip a weak validator prefix before comparing.
            $candidate = preg_replace('/^W\//', '', $candidate) ?? $candidate;
            // Apache mod_deflate (and some proxies) append a "-gzip"/"-br" suffix
            // to the ETag they emit when compressing the response. The client then
            // echoes that mangled value back in If-None-Match, so strip the suffix
            // before comparing — otherwise 304 revalidation never succeeds behind a
            // compressing web server (the exact production setup).
            $candidate = preg_replace('/-(gzip|br)("?)$/', '$2', $candidate) ?? $candidate;
            if (hash_equals($etag, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function notModifiedResponse(
        ResponseInterface $response,
        string $etag,
        ?string $lastModified = null
    ): ResponseInterface {
        $response = $response
            ->withStatus(304)
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        if ($lastModified !== null) {
            $response = $response->withHeader('Last-Modified', $lastModified);
        }

        return $response;
    }

    // ─── Small utilities ─────────────────────────────────────────────────────

    /**
     * Resolve the `sort` query param to a keyset-safe spec. Mirrors the web
     * catalog's options. `col`/`dir` drive the keyset anchor; `order` is the full
     * ORDER BY (tie-broken on the unique id); `field` is the result-row key whose
     * value seeds the next cursor.
     *
     * Author sorts (author_asc/desc) key off the primary-author SURNAME
     * (`SUBSTRING_INDEX(preferredSql, ' ', -1)`, ruolo='principale') — the SAME
     * key the web catalog sorts on (FrontendController::buildOrderBy /
     * `autore_cognome`), so app and web agree. Authorless titles sort LAST in
     * BOTH directions via a leading `(surname IS NULL) ASC` term that never flips
     * with `dir`. These sorts set `composite => true`: the keyset then walks the
     * 3-term (nf, surname, id) tuple instead of the single-column comparator, and
     * the cursor additionally carries the null-group flag (`last_nf`). Keyset-safe
     * but not index-backed, so heavier than the column-based sorts on a large
     * unfiltered catalogue.
     *
     * @return array{key:string, col:string, dir:string, order:string, field:string, composite?:bool}
     */
    private function sortSpec(?string $sort): array
    {
        switch ($sort) {
            case 'oldest':
                return ['key' => 'oldest', 'col' => 'l.id', 'dir' => 'ASC',
                        'order' => 'l.id ASC', 'field' => 'id'];
            case 'title_asc':
                return ['key' => 'title_asc', 'col' => 'l.titolo', 'dir' => 'ASC',
                        'order' => 'l.titolo ASC, l.id ASC', 'field' => 'titolo'];
            case 'title_desc':
                return ['key' => 'title_desc', 'col' => 'l.titolo', 'dir' => 'DESC',
                        'order' => 'l.titolo DESC, l.id DESC', 'field' => 'titolo'];
            case 'author_asc':
            case 'author_desc':
                // Sort by the primary-author SURNAME (issue #282), the SAME key the
                // web catalog uses (FrontendController's `autore_cognome`), so app
                // and web agree. `col` is the raw, NULL-able surname subquery — the
                // keyset needs the full expression because the SELECT alias
                // `autore_cognome` is not visible in the WHERE clause. Authorless
                // titles sort LAST in BOTH directions via a leading
                // `(surname IS NULL) ASC` term that never flips with `dir`;
                // COALESCE(surname, '') then orders the present surnames. The
                // 3-term keyset comparator lives in search()'s anchor builder,
                // switched on by `composite => true`.
                $authorSurnameSql = \App\Support\AuthorName::preferredSql('a');
                $surnameExpr = "(SELECT SUBSTRING_INDEX({$authorSurnameSql}, ' ', -1) "
                    . "FROM libri_autori la2 JOIN autori a ON la2.autore_id = a.id "
                    . "WHERE la2.libro_id = l.id AND la2.ruolo = 'principale' "
                    . "ORDER BY la2.ordine_credito, la2.autore_id LIMIT 1)";
                $dir = $sort === 'author_desc' ? 'DESC' : 'ASC';
                // ORDER BY reuses the SELECT alias `autore_cognome` (emitted from
                // this same subquery) so it is evaluated once per row for ordering.
                return ['key' => $sort, 'col' => $surnameExpr, 'dir' => $dir,
                        'order' => "(autore_cognome IS NULL) ASC, COALESCE(autore_cognome, '') {$dir}, l.id {$dir}",
                        'field' => 'autore_cognome', 'composite' => true];
            case 'newest':
            default:
                return ['key' => 'newest', 'col' => 'l.id', 'dir' => 'DESC',
                        'order' => 'l.id DESC', 'field' => 'id'];
        }
    }

    private function clampLimit(mixed $raw): int
    {
        $limit = is_numeric($raw) ? (int) $raw : self::DEFAULT_LIMIT;
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }
        if ($limit > self::MAX_LIMIT) {
            $limit = self::MAX_LIMIT;
        }

        return $limit;
    }

    private function coverPath(mixed $raw): string
    {
        $cover = is_string($raw) ? trim($raw) : '';

        return $cover !== '' ? $cover : self::PLACEHOLDER_COVER;
    }

    private function nullableString(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);

        return $s !== '' ? $s : null;
    }
}
