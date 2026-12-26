<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Maintains the denormalized `libri`.`search_index` FULLTEXT column.
 *
 * `search_index` folds together, per book, the fields users actually search
 * by — title, subtitle, the book's author names, its publisher name(s),
 * ISBN10/ISBN13/EAN, keywords and the (plain-text) description — so the catalog
 * / autocomplete / preview searches can match on a single MATCH(search_index)
 * AGAINST(...) instead of a long OR-of-LIKE chain plus a per-row author EXISTS
 * subquery. Common HTML entities are decoded on the concatenated value so
 * entity-encoded fields (`L&#039;orologio`) tokenize as real words.
 *
 * Author and publisher names live in JOINed tables (libri_autori/autori,
 * editori, libri_editori), so the column can NOT be a MySQL generated column:
 * it is rebuilt here after every book/author/publisher save, and seeded once by
 * migrate_0.7.31.sql for pre-existing rows.
 *
 * SOFT-DELETE: every UPDATE is scoped `AND deleted_at IS NULL` (project rule 2).
 */
final class SearchIndexBuilder
{
    /** @return array{string,string}|null */
    public static function catalogueFilter(string $query): ?array
    {
        if (!preg_match('/^(series|serie|collana|role|ruolo|branch|sede):\s*(\S.*)$/iuD', trim($query), $parts)) {
            return null;
        }
        $kind = match (strtolower($parts[1])) {
            'series', 'serie', 'collana' => 'series',
            'role', 'ruolo' => 'role',
            default => 'branch',
        };
        return [$kind, $parts[2]];
    }

    /** @return array{sql:string,params:array<int,string>,types:string} */
    private static function includeIdentifiers(\mysqli $db, string $column, string $query, array $parts, array $params, string $types): array
    {
        $dot = strpos($column, '.');
        $prefix = $dot === false ? '' : substr($column, 0, $dot + 1);
        $sql = '(' . implode(' AND ', $parts) . ')';
        // A newly imported row may already have an ISBN while its text index
        // is pending. Match either edition code, including pasted ISBNs.
        $isbn = IsbnFormatter::typedIsbn(ExactSearch::singlePhrase($query) ?? $query);
        if ($isbn !== null) {
            $codes = IsbnFormatter::bookVariants($isbn);
            $sql = "($sql OR {$prefix}isbn13 = ? OR {$prefix}ean = ?";
            $params[] = $codes['isbn13'];
            $params[] = $codes['isbn13'];
            $types .= 'ss';
            if (isset($codes['isbn10'])) {
                $sql .= " OR {$prefix}isbn10 = ?";
                $params[] = $codes['isbn10'];
                $types .= 's';
            }
            $sql .= ')';
        }
        return SharedIsbn::orVolumes($db, ['sql' => $sql, 'params' => $params, 'types' => $types], $isbn ?? $query, $prefix);
    }

    private function __construct()
    {
    }

    /**
     * Rebuild one book's search_index from its current title, subtitle, author
     * names, publisher name(s), ISBN/EAN, keywords and plain-text description.
     * No-op if the column does not exist yet (e.g. code deployed but migration
     * not yet run).
     */
    public static function rebuild(\mysqli $db, int $bookId): void
    {
        if ($bookId <= 0) {
            return;
        }
        self::rebuildMany($db, [$bookId]);
    }

    /**
     * Rebuild search_index for every (non-deleted) book linked to an author.
     * Called when an author's name changes (edit / merge / delete).
     */
    public static function rebuildForAuthor(\mysqli $db, int $authorId): void
    {
        if ($authorId <= 0) {
            return;
        }
        self::rebuildMany($db, self::bookIdsForAuthor($db, $authorId));
    }

    /**
     * Rebuild search_index for every (non-deleted) book linked to a publisher,
     * via either the primary FK (libri.editore_id) or the secondary junction
     * (libri_editori). Called when a publisher's name changes.
     */
    public static function rebuildForPublisher(\mysqli $db, int $publisherId): void
    {
        if ($publisherId <= 0) {
            return;
        }
        self::rebuildMany($db, self::bookIdsForPublisher($db, $publisherId));
    }

    /**
     * Collect the book ids linked to an author BEFORE any mutating statement,
     * so callers can snapshot the affected set ahead of a merge/delete that
     * removes the linking rows. Returns non-deleted books only.
     *
     * @return int[]
     */
    public static function bookIdsForAuthor(\mysqli $db, int $authorId): array
    {
        if ($authorId <= 0) {
            return [];
        }
        $ids = [];
        try {
            $stmt = $db->prepare(
                'SELECT la.libro_id FROM libri_autori la
                 JOIN libri l ON l.id = la.libro_id
                 WHERE la.autore_id = ? AND l.deleted_at IS NULL'
            );
            if ($stmt === false) {
                return [];
            }
            $stmt->bind_param('i', $authorId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_row()) {
                $ids[] = (int) $row[0];
            }
            $stmt->close();
        } catch (\Throwable $e) {
            SecureLogger::warning('SearchIndexBuilder::bookIdsForAuthor failed', [
                'author_id' => $authorId,
                'error' => $e->getMessage(),
            ]);
        }
        return $ids;
    }

    /**
     * Collect the book ids linked to a publisher (primary FK OR secondary
     * junction) BEFORE any mutating statement. Returns non-deleted books only.
     *
     * @return int[]
     */
    public static function bookIdsForPublisher(\mysqli $db, int $publisherId): array
    {
        if ($publisherId <= 0) {
            return [];
        }
        $ids = [];
        try {
            $stmt = $db->prepare(
                'SELECT id FROM libri WHERE editore_id = ? AND deleted_at IS NULL'
            );
            if ($stmt === false) {
                return [];
            }
            $stmt->bind_param('i', $publisherId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_row()) {
                $ids[(int) $row[0]] = (int) $row[0];
            }
            $stmt->close();

            if (SchemaInfo::hasLibriEditori($db)) {
                $stmt = $db->prepare(
                    'SELECT le.libro_id FROM libri_editori le
                     JOIN libri l ON l.id = le.libro_id
                     WHERE le.editore_id = ? AND l.deleted_at IS NULL'
                );
                if ($stmt !== false) {
                    $stmt->bind_param('i', $publisherId);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    while ($row = $res->fetch_row()) {
                        $ids[(int) $row[0]] = (int) $row[0];
                    }
                    $stmt->close();
                }
            }
        } catch (\Throwable $e) {
            SecureLogger::warning('SearchIndexBuilder::bookIdsForPublisher failed', [
                'publisher_id' => $publisherId,
                'error' => $e->getMessage(),
            ]);
        }
        return array_values($ids);
    }

    /**
     * Rebuild a batch of books. Accepts a pre-captured id list (see
     * bookIdsForAuthor/bookIdsForPublisher) so merge/delete callers can snapshot
     * the affected set before the linking rows disappear.
     *
     * @param int[] $bookIds
     */
    public static function rebuildMany(\mysqli $db, array $bookIds): void
    {
        // De-dupe + drop non-positive ids.
        $ids = [];
        foreach ($bookIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return;
        }

        // The same write paths that maintain search_index also own the
        // catalog's principal-author projection. Keep this before the
        // search_index schema guard so a partially upgraded installation can
        // repair whichever derived structure is already available.
        CatalogAuthorProjection::rebuildMany($db, $ids);

        if (!self::columnExists($db)) {
            return;
        }

        try {
            // Match the migration's backfill: a book with many authors/publishers
            // must not have its GROUP_CONCAT silently truncated at the 1024-byte
            // default. Set once for the whole batch — best-effort.
            try {
                $db->query('SET SESSION group_concat_max_len = 1000000');
            } catch (\Throwable $ignored) {
            }

            $hasJunction = SchemaInfo::hasLibriEditori($db);
            $setIsbnField = SharedIsbn::available($db)
                ? 'l.isbn_set, ' . SharedIsbn::isbn10Sql('l.isbn_set') . ','
                : '';

            // ONE UPDATE per chunk (not per book): renaming/merging a prolific
            // author/publisher with thousands of linked books would otherwise fire
            // thousands of synchronous UPDATEs on the request thread. Chunk so the
            // IN(...) placeholder count stays well under the bind limit.
            foreach (array_chunk($ids, self::REBUILD_CHUNK) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));

                // Secondary publishers (issue #143) folded in only when the
                // junction table exists; both correlated subqueries are scoped to
                // the chunk's ids so they stay cheap.
                $junctionJoin = $hasJunction
                    ? "LEFT JOIN (
                            SELECT le.libro_id, GROUP_CONCAT(e2.nome SEPARATOR ' ') AS editori_sec
                            FROM libri_editori le
                            JOIN editori e2 ON e2.id = le.editore_id
                            WHERE le.libro_id IN ({$ph})
                            GROUP BY le.libro_id
                        ) ex ON ex.libro_id = l.id"
                    : '';
                $junctionField = $hasJunction ? 'ex.editori_sec,' : '';

                // Raw columns may be stored HTML-entity-encoded (e.g.
                // `L&#039;orologio`, `Q&amp;A`), which FULLTEXT tokenizes wrong.
                // Decode the common entities on the FINAL concatenated value — the
                // IDENTICAL REPLACE chain lives in migrate_0.7.31.sql's backfill so
                // runtime and backfill produce the same content. &amp; is decoded
                // OUTERMOST (last) so `&amp;lt;` does not double-decode.
                $sql = "UPDATE libri l
                    LEFT JOIN (
                            SELECT la.libro_id, GROUP_CONCAT(CONCAT_WS(' ', a.nome, a.pseudonimo) SEPARATOR ' ') AS autori
                            FROM libri_autori la
                            JOIN autori a ON a.id = la.autore_id
                            WHERE la.libro_id IN ({$ph})
                            GROUP BY la.libro_id
                        ) ax ON ax.libro_id = l.id
                    LEFT JOIN editori e ON e.id = l.editore_id
                    {$junctionJoin}
                    SET l.search_index = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                            CONCAT_WS(' ',
                                l.titolo, l.sottotitolo, ax.autori, e.nome, {$junctionField}
                                l.isbn10, l.isbn13, l.ean, {$setIsbnField} l.parole_chiave,
                                COALESCE(l.descrizione_plain, l.descrizione))
                        , '&#039;', ''''), '&#39;', ''''), '&quot;', '\"'), '&lt;', '<'), '&gt;', '>'), '&nbsp;', ' '), '&amp;', '&')
                    WHERE l.id IN ({$ph}) AND l.deleted_at IS NULL";

                $stmt = $db->prepare($sql);
                if ($stmt === false) {
                    continue;
                }
                // Bind the chunk's ids once per IN(...): author subquery,
                // [junction subquery], then the outer WHERE — same order as the SQL.
                $bind = $chunk;                          // author subquery
                if ($hasJunction) {
                    $bind = array_merge($bind, $chunk);  // junction subquery
                }
                $bind = array_merge($bind, $chunk);      // outer WHERE
                $stmt->bind_param(str_repeat('i', count($bind)), ...$bind);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            // The search index is a derived cache — never let a rebuild failure
            // break the surrounding save. Log and move on.
            SecureLogger::warning('SearchIndexBuilder::rebuildMany failed', [
                'count' => count($ids),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Books per batch UPDATE — keeps the IN(...) placeholder count bounded. */
    private const REBUILD_CHUNK = 500;

    /**
     * Build the WHERE fragment for a user book search against a FULLTEXT
     * column (typically `l.search_index`).
     *
     * Tokens that MySQL can index safely are folded into a single BOOLEAN-mode
     * AGAINST string as `+token*` (prefix, AND semantics — every word must
     * match). Stopwords, tokens shorter than innodb_ft_min_token_size and terms
     * with punctuation that the FULLTEXT parser would split (`C++`, `Q&A`,
     * `L'orologio`) fall back to a `LIKE '%token%'` filter on the same column.
     * All parts are ANDed together, preserving the original "every word must
     * match somewhere" behaviour without letting unindexable required terms zero
     * out otherwise valid results.
     *
     * The column collation folds accents (`haffner` finds `Häffner`). A quoted
     * group (`"haffner"`, `"thomas mann"`, unclosed quote = closed) is matched
     * with its exact spelling and as a phrase instead — see ExactSearch (#501).
     *
     * UPGRADE-WINDOW SAFETY: when the `search_index` column does not exist yet
     * (new PHP deployed but the admin has not run the 0.7.31 DB migration),
     * MATCH/LIKE on it would 500 every catalog search + autocomplete/preview
     * (1191 "Can't find FULLTEXT index" / 1054 "Unknown column"). In that case
     * we fall back to a LIKE-of-OR chain over the REAL columns (titolo,
     * sottotitolo, isbn10, isbn13, ean) so search keeps working until the
     * migration runs.
     *
     * @return array{sql:string, params:array<int,string>, types:string}|null
     *   null when the query yields no usable token (caller should add no
     *   condition and return all rows).
     */
    public static function buildSearchCondition(\mysqli $db, string $column, string $searchQuery): ?array
    {
        $searchQuery = trim($searchQuery);
        if ($searchQuery === '') {
            return null;
        }

        $filter = self::catalogueFilter($searchQuery);
        if ($filter !== null && preg_match('/^(?:([a-zA-Z_][a-zA-Z_0-9]*)\.)?search_index$/D', $column, $alias)) {
            [$kind, $value] = $filter;
            $prefix = ($alias[1] ?? 'libri') . '.';
            $params = [$value];
            if ($kind === 'series') {
                $sql = "{$prefix}collana = ?";
                if (SchemaInfo::hasTable($db, 'libri_collane') && SchemaInfo::hasTable($db, 'collane')) {
                    $sql .= " OR EXISTS (SELECT 1 FROM libri_collane sf JOIN collane sn ON sn.id = sf.collana_id
                        WHERE sf.libro_id = {$prefix}id AND sn.nome = ?)";
                    $params[] = $value;
                }
            } elseif ($kind === 'role') {
                $sql = "EXISTS (SELECT 1 FROM libri_autori rf WHERE rf.libro_id = {$prefix}id AND rf.ruolo = ?)";
            } elseif (SchemaInfo::hasTable($db, 'sedi')) {
                $sql = "EXISTS (SELECT 1 FROM copie bf JOIN sedi bn ON bn.id = bf.sede_id
                    WHERE bf.libro_id = {$prefix}id AND bn.is_active = 1 AND (bn.nome = ? OR bn.codice = ?))";
                $params[] = $value;
            } else {
                return ['sql' => '0 = 1', 'types' => '', 'params' => []];
            }
            return ['sql' => '(' . $sql . ')', 'types' => str_repeat('s', count($params)), 'params' => $params];
        }

        // Pre-migration: the denormalized FULLTEXT column is not there yet.
        // Match on the real columns instead so search does not 500.
        if (!self::columnExists($db)) {
            return self::buildLegacyCondition($db, $column, $searchQuery);
        }

        $booleanTerms = [];
        $parts = [];
        $params = [];
        $types = '';

        foreach (self::searchTerms($searchQuery) as ['term' => $wordBase, 'exact' => $exact]) {
            if ($exact) {
                // Quoted term (#501): FULLTEXT still narrows the rows — every
                // indexable word must start a word, accent-folded, the same
                // prefix rule an unquoted word follows — and the binary-collation
                // LIKE then keeps only the exact spelling/phrase. Without the
                // `*`, "haff" would demand the whole word "haff" and find
                // nothing while the autocomplete above it lists Haffner.
                foreach (self::fulltextTokens($wordBase) as $token) {
                    if (self::fulltextTermForWord($token) !== null) {
                        $booleanTerms[] = '+' . $token . '*';
                    }
                }
                $parts[] = ExactSearch::likeSql($column, true);
                $params[] = self::likePattern($wordBase);
                $types .= 's';
                continue;
            }
            $fulltextTerm = self::fulltextTermForWord($wordBase);
            if ($fulltextTerm !== null) {
                $booleanTerms[] = '+' . $fulltextTerm . '*';
            } else {
                $parts[] = "{$column} LIKE ? ESCAPE '\\\\'";
                $params[] = self::likePattern($wordBase);
                $types .= 's';
            }
        }

        // MATCH goes first so its parameter aligns before the short-token LIKEs.
        if (!empty($booleanTerms)) {
            array_unshift($parts, "MATCH({$column}) AGAINST (? IN BOOLEAN MODE)");
            array_unshift($params, implode(' ', $booleanTerms));
            $types = 's' . $types;
        }

        if (empty($parts)) {
            return null;
        }

        return self::includeIdentifiers($db, $column, $searchQuery, $parts, $params, $types);
    }

    /**
     * Pre-migration fallback: the `search_index` column does not exist yet, so
     * build the condition over the real book columns plus author/publisher
     * subqueries. For each word we emit an OR-of-LIKE, ANDed across words (every
     * word must match somewhere), mirroring the normal path's semantics and
     * returning the same {sql,params,types} shape so callers bind generically.
     *
     * The table alias is derived from $column: the part before '.', e.g. 'l'
     * from 'l.search_index' (empty when there is no dot).
     *
     * @return array{sql:string, params:array<int,string>, types:string}|null
     */
    private static function buildLegacyCondition(\mysqli $db, string $column, string $searchQuery): ?array
    {
        $dot = strpos($column, '.');
        $prefix = $dot === false ? '' : substr($column, 0, $dot + 1);
        $descExpr = self::descriptionExpr($db, $prefix);

        $parts = [];
        $params = [];
        $types = '';

        $hasJunction = SchemaInfo::hasLibriEditori($db);
        $hasSetIsbn = SharedIsbn::available($db);

        foreach (self::searchTerms($searchQuery) as ['term' => $wordBase, 'exact' => $exact]) {
            $like = self::likePattern($wordBase);
            // A quoted term must also START a word, as on the FULLTEXT path
            // (`+token*`): "haffner" in quotes must not answer for Schaffner.
            // The exact LIKE keeps the spelling, the REGEXP the word start;
            // both compare the lowered value under the binary collation.
            // `_` is a word character for the InnoDB FULLTEXT parser too, so
            // "haffner" must not start a word after it (x_haffner).
            $wordStart = '(^|[^[:alnum:]_])' . preg_quote(mb_strtolower($wordBase, 'UTF-8'));
            $exprCount = 0;
            $m = static function (string $expr) use ($exact, &$exprCount): string {
                $exprCount++;
                return $exact
                    ? '(' . ExactSearch::likeSql($expr, true) . " AND LOWER({$expr}) COLLATE utf8mb4_bin REGEXP ?)"
                    : ExactSearch::likeSql($expr, false);
            };
            $bookIdExpr = $prefix . 'id';
            $publisherIdExpr = $prefix . 'editore_id';
            $parts[] = '(' . $m("{$prefix}titolo")
                . ' OR ' . $m("{$prefix}sottotitolo")
                . ' OR ' . $m($descExpr)
                . ' OR ' . $m("{$prefix}parole_chiave")
                . ' OR ' . $m("{$prefix}isbn10")
                . ' OR ' . $m("{$prefix}isbn13")
                . ' OR ' . $m("{$prefix}ean")
                . ($hasSetIsbn ? ' OR ' . $m("{$prefix}isbn_set") : '')
                . " OR EXISTS (SELECT 1 FROM libri_autori la JOIN autori a ON la.autore_id = a.id WHERE la.libro_id = {$bookIdExpr} AND " . $m("CONCAT_WS(' ', a.nome, a.pseudonimo)") . ')'
                . " OR EXISTS (SELECT 1 FROM editori e WHERE e.id = {$publisherIdExpr} AND " . $m('e.nome') . ')'
                . ($hasJunction
                    ? " OR EXISTS (SELECT 1 FROM libri_editori le JOIN editori e2 ON e2.id = le.editore_id WHERE le.libro_id = {$bookIdExpr} AND " . $m('e2.nome') . ')'
                    : '')
                . ')';
            for ($i = 0; $i < $exprCount; $i++) {
                $params[] = $like;
                $types .= 's';
                if ($exact) {
                    $params[] = $wordStart;
                    $types .= 's';
                }
            }
        }

        if (empty($parts)) {
            return null;
        }

        return self::includeIdentifiers($db, $column, $searchQuery, $parts, $params, $types);
    }

    /**
     * Weighted relevance ORDER BY so a term that appears in the title or author
     * outranks one that only lives in the description. The FULLTEXT WHERE
     * (buildSearchCondition) decides WHICH rows qualify; this decides their
     * order. Per query word a hit scores: ISBN/EAN 120, title 100, author 60,
     * subtitle 40, publisher 25, keywords 10, description 3 — summed across
     * words — then rows are ordered by that score DESC with title ASC as the
     * tie-break.
     *
     * When using `sql` directly in ORDER BY, append the returned params after
     * the WHERE params. When selecting `score_sql AS relevance_score` (needed
     * for cursor pagination), its placeholders occur in SELECT and these params
     * must instead precede the WHERE params.
     *
     * Terms are always capped at ExactSearch::MAX_FILTER_TERMS (the same terms
     * buildSearchCondition() filters on, see searchTerms()), so a full catalog
     * search ranks every term it filters on. `$maxWords` can only lower that cap:
     * public AJAX callers pass their own, tighter one. Normalization/filtering
     * happens before the cap so ignored wildcard-only tokens cannot consume the
     * whole budget or produce an empty SQL expression.
     *
     * @return array{sql: string, score_sql: string, params: list<string>, types: string}
     */
    public static function buildRelevanceOrder(
        \mysqli $db,
        string $searchQuery,
        string $prefix = 'l.',
        ?int $maxWords = null
    ): array
    {
        $words = self::searchTerms($searchQuery);
        $maxWords = min($maxWords ?? ExactSearch::MAX_FILTER_TERMS, ExactSearch::MAX_FILTER_TERMS);
        $words = array_slice($words, 0, max(0, $maxWords));
        if ($words === []) {
            return ['sql' => "{$prefix}titolo ASC", 'score_sql' => '0', 'params' => [], 'types' => ''];
        }

        $titleExpr = self::decodedSearchExpr("{$prefix}titolo");
        $subtitleExpr = self::decodedSearchExpr("{$prefix}sottotitolo");
        $keywordsExpr = self::decodedSearchExpr("{$prefix}parole_chiave");
        $descExpr = self::decodedSearchExpr(self::descriptionExpr($db, $prefix));
        $hasJunction = SchemaInfo::hasLibriEditori($db);
        $hasSetIsbn = SharedIsbn::available($db);
        $volumes = SharedIsbn::volumeIds($db, [$searchQuery]);
        $terms = [];
        $params = [];
        $types = '';

        foreach ($words as ['term' => $word, 'exact' => $exact]) {
            $like = self::likePattern($word);
            // A quoted term (#501) scores only on its exact spelling, matching
            // the rows buildSearchCondition admitted.
            $m = static fn(string $expr): string => ExactSearch::likeSql($expr, $exact);

            $terms[] = '(CASE WHEN (' . $m("{$prefix}isbn10")
                . ' OR ' . $m("{$prefix}isbn13")
                . ' OR ' . $m("{$prefix}ean")
                . ($hasSetIsbn ? ' OR ' . $m("{$prefix}isbn_set") : '')
                . ($volumes !== [] ? " OR {$prefix}id IN (" . implode(',', $volumes) . ')' : '') . ') THEN 120 ELSE 0 END)';
            $codes = $hasSetIsbn ? 4 : 3;
            array_push($params, ...array_fill(0, $codes, $like));
            $types .= str_repeat('s', $codes);

            $terms[] = "(CASE WHEN " . $m($titleExpr) . " THEN 100 ELSE 0 END)";
            $params[] = $like;
            $types .= 's';

            $authorExpr = self::decodedSearchExpr("CONCAT_WS(' ', a_rel.nome, a_rel.pseudonimo)");
            $terms[] = "(CASE WHEN EXISTS (SELECT 1 FROM libri_autori la_rel"
                . " JOIN autori a_rel ON a_rel.id = la_rel.autore_id"
                . " WHERE la_rel.libro_id = {$prefix}id"
                . " AND " . $m($authorExpr) . ") THEN 60 ELSE 0 END)";
            $params[] = $like;
            $types .= 's';

            $terms[] = "(CASE WHEN " . $m($subtitleExpr) . " THEN 40 ELSE 0 END)";
            $params[] = $like;
            $types .= 's';

            $publisherExpr = self::decodedSearchExpr('e_rel.nome');
            $publisherMatch = "EXISTS (SELECT 1 FROM editori e_rel"
                . " WHERE e_rel.id = {$prefix}editore_id"
                . " AND " . $m($publisherExpr) . ")";
            $publisherParams = 1;
            if ($hasJunction) {
                $publisher2Expr = self::decodedSearchExpr('e2_rel.nome');
                $publisherMatch .= " OR EXISTS (SELECT 1 FROM libri_editori le_rel"
                    . " JOIN editori e2_rel ON e2_rel.id = le_rel.editore_id"
                    . " WHERE le_rel.libro_id = {$prefix}id"
                    . " AND " . $m($publisher2Expr) . ")";
                $publisherParams++;
            }
            $terms[] = "(CASE WHEN ({$publisherMatch}) THEN 25 ELSE 0 END)";
            for ($i = 0; $i < $publisherParams; $i++) {
                $params[] = $like;
                $types .= 's';
            }

            $terms[] = "(CASE WHEN " . $m($keywordsExpr) . " THEN 10 ELSE 0 END)";
            $params[] = $like;
            $types .= 's';

            $terms[] = "(CASE WHEN " . $m($descExpr) . " THEN 3 ELSE 0 END)";
            $params[] = $like;
            $types .= 's';
        }

        $scoreSql = '(' . implode(' + ', $terms) . ')';
        $sql = "{$scoreSql} DESC, {$prefix}titolo ASC";

        return ['sql' => $sql, 'score_sql' => $scoreSql, 'params' => $params, 'types' => $types];
    }

    /**
     * Return a single safe FULLTEXT token for a raw user word, or null when
     * FULLTEXT would ignore/split it and the caller should use LIKE instead.
     */
    private static function fulltextTermForWord(string $word): ?string
    {
        $tokens = self::fulltextTokens($word);
        if (count($tokens) !== 1) {
            return null;
        }

        $token = $tokens[0];
        if (mb_strlen($token, 'UTF-8') < 3) {
            return null;
        }

        if (self::isDefaultFulltextStopword($token)) {
            return null;
        }

        return $token;
    }

    /**
     * Approximate MySQL/InnoDB's word tokenization for deciding whether a user
     * term is safe to require in BOOLEAN MODE.
     *
     * @return list<string>
     */
    private static function fulltextTokens(string $word): array
    {
        // Every token, not only a lone one: a quoted phrase needs each of its
        // words (fulltextTermForWord() still rejects a multi-token word).
        if (!preg_match_all('/[\p{L}\p{N}_]+/u', $word, $matches)) {
            return [];
        }
        return array_values(array_filter($matches[0], static fn(string $token): bool => $token !== ''));
    }

    private static function isDefaultFulltextStopword(string $token): bool
    {
        static $stopwords = [
            'a' => true, 'about' => true, 'an' => true, 'are' => true,
            'as' => true, 'at' => true, 'be' => true, 'by' => true,
            'com' => true, 'de' => true, 'en' => true, 'for' => true,
            'from' => true, 'how' => true, 'i' => true, 'in' => true,
            'is' => true, 'it' => true, 'la' => true, 'of' => true,
            'on' => true, 'or' => true, 'that' => true, 'the' => true,
            'this' => true, 'to' => true, 'was' => true, 'what' => true,
            'when' => true, 'where' => true, 'who' => true, 'will' => true,
            'with' => true, 'und' => true, 'www' => true,
        ];

        return isset($stopwords[mb_strtolower($token, 'UTF-8')]);
    }

    private static function likePattern(string $term): string
    {
        return ExactSearch::likePattern($term);
    }

    /**
     * Apply the same common HTML-entity decoding used while materializing
     * `search_index`. Ranking compares the source fields directly, so without
     * this expression a decoded WHERE match such as `Q&A` against stored
     * `Q&amp;A` would receive no field weight.
     */
    private static function decodedSearchExpr(string $expression): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE("
            . "{$expression}, '&#039;', CHAR(39)), '&#39;', CHAR(39)), '&quot;', CHAR(34)),"
            . " '&lt;', '<'), '&gt;', '>'), '&nbsp;', ' '), '&amp;', '&')";
    }

    /**
     * Most characters of a query the builder will tokenize. Callers cap the
     * user-facing box far lower (200); this only bounds the tokenizer itself.
     */
    private const MAX_QUERY_CHARS = 1000;

    /**
     * Split a raw user query into search terms: quoted groups become one exact
     * term (#501, see ExactSearch), other words are tolerant terms with a
     * trailing '*' stripped (the wildcard the FULLTEXT boolean path adds
     * itself). Shared by buildSearchCondition (the WHERE), the legacy fallback
     * and buildRelevanceOrder (the ORDER BY) so all paths tokenize identically
     * and ranking never diverges from the rows the WHERE admitted.
     *
     * Normalized, de-duplicated query terms, at most ExactSearch::MAX_FILTER_TERMS.
     *
     * Every term becomes its own predicate (a LIKE '%x%' when FULLTEXT cannot
     * take it) and its own relevance block, re-run in the count, page and facet
     * queries, so the list is bounded HERE, once, for every caller: one URL of
     * "e e e …" used to become thousands of unindexed LIKEs. Repeats add nothing
     * to the result set and only multiplied the cost, so they are dropped first;
     * terms past the cap are ignored (search narrows, it never errors).
     *
     * @return list<array{term: string, exact: bool}>
     */
    private static function searchTerms(string $searchQuery): array
    {
        $searchQuery = mb_substr(trim($searchQuery), 0, self::MAX_QUERY_CHARS, 'UTF-8');
        $terms = [];
        $seen = [];
        foreach (ExactSearch::tokenize(trim($searchQuery)) as $term) {
            $value = $term['exact'] ? $term['term'] : trim(rtrim($term['term'], '*'));
            if ($value === '') {
                continue;
            }
            $key = ($term['exact'] ? 'x:' : 'w:') . mb_strtolower($value, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $terms[] = ['term' => $value, 'exact' => $term['exact']];
            if (count($terms) >= ExactSearch::MAX_FILTER_TERMS) {
                break;
            }
        }
        return $terms;
    }

    private static ?bool $hasDescrizionePlain = null;

    private static function descriptionExpr(\mysqli $db, string $prefix): string
    {
        if (self::$hasDescrizionePlain === null) {
            try {
                $res = $db->query("SHOW COLUMNS FROM libri LIKE 'descrizione_plain'");
                self::$hasDescrizionePlain = $res !== false && $res->num_rows > 0;
                if ($res instanceof \mysqli_result) {
                    $res->free();
                }
            } catch (\Throwable $e) {
                self::$hasDescrizionePlain = false;
            }
        }

        return self::$hasDescrizionePlain
            ? "COALESCE(NULLIF({$prefix}descrizione_plain, ''), {$prefix}descrizione)"
            : "{$prefix}descrizione";
    }

    /** @var bool|null */
    private static $columnExists = null;

    private static function columnExists(\mysqli $db): bool
    {
        if (self::$columnExists === null) {
            try {
                $res = $db->query("SHOW COLUMNS FROM libri LIKE 'search_index'");
                self::$columnExists = $res !== false && $res->num_rows > 0;
                if ($res instanceof \mysqli_result) {
                    $res->free();
                }
            } catch (\Throwable $e) {
                self::$columnExists = false;
            }
        }
        return self::$columnExists;
    }
}
