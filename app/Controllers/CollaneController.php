<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\SeriesRepository;
use App\Support\HtmlHelper;
use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CollaneController
{
    /**
     * Check if the collane table exists (may not on partial migration).
     */
    private function hasCollaneTable(mysqli $db): bool
    {
        try {
            $check = $db->query("SHOW TABLES LIKE 'collane'");
            return $check !== false && $check->num_rows > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function nullableCycleOrder(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        // DATA-5 (review): accept 0..65535 to match SMALLINT UNSIGNED schema;
        // negative input (which the validator silently coerced to NULL pre-fix)
        // still returns NULL, so the user-typed 0 lands as 0 instead of being
        // dropped silently.
        $order = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);
        return $order === false ? null : (int) $order;
    }

    /**
     * List all distinct collane with book counts.
     */
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        $seriesRepo = new SeriesRepository($db);
        $supportsHierarchy = $seriesRepo->supportsHierarchy();
        $supportsCompleteFlag = $seriesRepo->supportsCompleteFlag();
        $collane = $seriesRepo->listSeries();

        ob_start();
        require __DIR__ . '/../Views/collane/index.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Show books in a specific collana.
     */
    public function show(Request $request, Response $response, mysqli $db): Response
    {
        $collana = trim((string) ($request->getQueryParams()['nome'] ?? ''));
        if ($collana === '') {
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        $seriesRepo = new SeriesRepository($db);
        $supportsHierarchy = $seriesRepo->supportsHierarchy();
        $supportsCompleteFlag = $seriesRepo->supportsCompleteFlag();

        // Get collana metadata from collane table
        $collanaDesc = '';
        $seriesGroup = '';
        $seriesCycle = '';
        $cycleOrder = null;
        $seriesParent = '';
        $seriesType = 'serie';
        $seriesComplete = false;
        // A series that so far lives only in libri.collana (older data, imports)
        // gets its row here, as before. Any OTHER name must not: this is a GET,
        // and it used to create a series for whatever the URL said.
        $legacyStmt = $db->prepare('SELECT 1 FROM libri WHERE collana = ? AND deleted_at IS NULL LIMIT 1');
        $legacyStmt->bind_param('s', $collana);
        $legacyStmt->execute();
        $usedByBooks = $legacyStmt->get_result()->fetch_row() !== null;
        $legacyStmt->close();
        if ($usedByBooks) {
            $seriesRepo->ensureCollana($collana, [], false);
        }
        $metaRow = $seriesRepo->getSeriesByName($collana);
        if ($metaRow) {
            $collanaDesc = $metaRow['descrizione'] ?? '';
            $seriesGroup = $metaRow['gruppo_serie'] ?? '';
            $seriesCycle = $metaRow['ciclo'] ?? '';
            $cycleOrder = $metaRow['ordine_ciclo'] ?? null;
            $seriesParent = $metaRow['parent_nome'] ?? '';
            $seriesType = $metaRow['tipo'] ?? 'serie';
            $seriesComplete = (int) ($metaRow['is_completa'] ?? 0) === 1;
        }

        $relatedCollane = $seriesRepo->getRelatedSeries($collana);
        $books = $seriesRepo->getBooksForSeries($collana);

        $indexRequested = $request->getMethod() === 'POST' && ($metaRow || $books);
        if ($indexRequested && session_status() === PHP_SESSION_ACTIVE) {
            // The lookup waits for a remote catalogue: release the session lock
            // so the operator's other tabs do not wait with it. The token of
            // the forms on the page has to exist before that.
            \App\Support\Csrf::ensureToken();
            session_write_close();
        }
        $onlineIndex = $indexRequested ? \App\Services\SeriesIndex::lookup($collana, $books) : null;
        $reviews = $onlineIndex ? \App\Services\SeriesIndex::review($db, (int) ($metaRow['id'] ?? 0), $onlineIndex, (array) $request->getParsedBody()) : [];
        $canRequest = $reviews && \App\Services\SeriesIndex::canRequest($db);

        // Check if a multi-volume parent exists for this collana
        $hasParentWork = false;
        $bookIds = array_values(array_filter(array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $books)));
        if ($bookIds !== []) {
            $placeholders = implode(',', array_fill(0, count($bookIds), '?'));
            $stmtParent = $db->prepare("
                SELECT COUNT(*) AS cnt
                  FROM volumi v
                  JOIN libri l ON v.opera_id = l.id AND l.deleted_at IS NULL
                 WHERE v.volume_id IN ($placeholders)
                 LIMIT 1
            ");
            if ($stmtParent) {
                $types = str_repeat('i', count($bookIds));
                $stmtParent->bind_param($types, ...$bookIds);
                $stmtParent->execute();
                $res = $stmtParent->get_result();
                $hasParentWork = ($res->fetch_assoc()['cnt'] ?? 0) > 0;
                $stmtParent->close();
            }
        }

        ob_start();
        require __DIR__ . '/../Views/collane/dettaglio.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Create a new collana (insert into collane table).
     */
    public function create(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody() ?? [];
        $nome = trim((string) ($data['nome'] ?? ''));
        $seriesGroup = $this->nullableString($data['gruppo_serie'] ?? null);
        $seriesCycle = $this->nullableString($data['ciclo'] ?? null);
        $cycleOrder = $this->nullableCycleOrder($data['ordine_ciclo'] ?? null);
        $seriesParent = $this->nullableString($data['serie_padre'] ?? null);
        $seriesType = (new SeriesRepository($db))->normalizeType((string) ($data['tipo_collana'] ?? 'serie'));

        if ($nome === '') {
            $_SESSION['error_message'] = __('Nome collana non valido');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        (new SeriesRepository($db))->ensureCollana($nome, [
            'gruppo_serie' => $seriesGroup,
            'ciclo' => $seriesCycle,
            'ordine_ciclo' => $cycleOrder,
            'parent_nome' => $seriesParent,
            'tipo' => $seriesType,
        ]);

        $_SESSION['success_message'] = sprintf(__('Collana "%s" creata'), $nome);
        return $response->withHeader('Location', url('/admin/series/detail?nome=' . urlencode($nome)))->withStatus(302);
    }

    /**
     * Delete a collana: removes collana value from all books and deletes from collane table.
     */
    public function delete(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody() ?? [];
        $nome = trim((string) ($data['nome'] ?? ''));

        if ($nome === '') {
            $_SESSION['error_message'] = __('Nome collana non valido');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        // CRUD-8 (review): count children before delete so the success
        // message can warn the admin that N descendant series have been
        // re-parented up one level (DATA-1 fix).
        $childCount = 0;
        $repoForCount = new SeriesRepository($db);
        $collanaIdForCount = $repoForCount->findCollanaId($nome);
        if ($collanaIdForCount !== null) {
            $stmtChildren = $db->prepare('SELECT COUNT(*) AS n FROM collane WHERE parent_id = ?');
            if ($stmtChildren) {
                $stmtChildren->bind_param('i', $collanaIdForCount);
                $stmtChildren->execute();
                $row = $stmtChildren->get_result()->fetch_assoc();
                $childCount = (int) ($row['n'] ?? 0);
                $stmtChildren->close();
            }
        }

        $db->begin_transaction();
        try {
            $affected = (new SeriesRepository($db))->deleteSeries($nome);

            $db->commit();
            if ($childCount > 0) {
                $_SESSION['success_message'] = sprintf(
                    __('Collana "%s" eliminata (%d libri aggiornati, %d sotto-serie ricollegate al livello superiore)'),
                    $nome, $affected, $childCount
                );
            } else {
                $_SESSION['success_message'] = sprintf(__('Collana "%s" eliminata (%d libri aggiornati)'), $nome, $affected);
            }
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('CollaneController::delete failed', ['error' => $e->getMessage()]);
            $_SESSION['error_message'] = __('Errore database');
        }
        return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
    }

    /**
     * Save collana description.
     */
    public function saveDescription(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody() ?? [];
        $nome = trim((string) ($data['nome'] ?? ''));
        // CRUD-7 (review): coerce empty descrizione to NULL so DB queries
        // `WHERE descrizione IS NOT NULL` behave consistently with the
        // other nullableString-treated fields.
        $descrizione = $this->nullableString($data['descrizione'] ?? null);
        $seriesGroup = $this->nullableString($data['gruppo_serie'] ?? null);
        $seriesCycle = $this->nullableString($data['ciclo'] ?? null);
        $cycleOrder = $this->nullableCycleOrder($data['ordine_ciclo'] ?? null);
        $seriesParent = $this->nullableString($data['serie_padre'] ?? null);
        $rawSeriesComplete = $data['is_completa'] ?? null;
        $seriesComplete = is_scalar($rawSeriesComplete) && (string) $rawSeriesComplete === '1';
        $seriesRepo = new SeriesRepository($db);
        $seriesType = $seriesRepo->normalizeType((string) ($data['tipo_collana'] ?? 'serie'));

        if ($nome === '') {
            $_SESSION['error_message'] = __('Nome collana non valido');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        if (!$seriesRepo->hasCollaneTable()) {
            $_SESSION['error_message'] = __('Errore database');
            return $response->withHeader('Location', url('/admin/series/detail?nome=' . urlencode($nome)))->withStatus(302);
        }
        $seriesRepo->ensureCollana($nome, [
            'descrizione' => $descrizione,
            'gruppo_serie' => $seriesGroup,
            'ciclo' => $seriesCycle,
            'ordine_ciclo' => $cycleOrder,
            'parent_nome' => $seriesParent,
            'tipo' => $seriesType,
            'is_completa' => $seriesComplete,
        ]);

        $_SESSION['success_message'] = __('Metadati serie salvati');
        return $response->withHeader('Location', url('/admin/series/detail?nome=' . urlencode($nome)))->withStatus(302);
    }

    /**
     * Rename a collana (all books with that collana value).
     */
    public function rename(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody() ?? [];
        $oldName = trim((string) ($data['old_name'] ?? ''));
        $newName = trim((string) ($data['new_name'] ?? ''));

        if ($oldName === '' || $newName === '') {
            $_SESSION['error_message'] = __('Nome collana non valido');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        $db->begin_transaction();
        try {
            $affected = (new SeriesRepository($db))->renameSeries($oldName, $newName);

            $db->commit();
            $_SESSION['success_message'] = sprintf(__('Collana rinominata: %d libri aggiornati'), $affected);
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('CollaneController::rename failed', ['error' => $e->getMessage()]);
            $_SESSION['error_message'] = __('Errore database');
        }

        return $response->withHeader('Location', url('/admin/series/detail?nome=' . urlencode($newName)))->withStatus(302);
    }

    /**
     * Merge two collane (move all books from source to target).
     */
    public function merge(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody() ?? [];
        $source = trim((string) ($data['source'] ?? ''));
        $target = trim((string) ($data['target'] ?? ''));

        if ($source === '' || $target === '' || $source === $target) {
            $_SESSION['error_message'] = __('Parametri non validi per l\'unione');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        $db->begin_transaction();
        try {
            $affected = (new SeriesRepository($db))->mergeSeries($source, $target);

            $db->commit();
            $_SESSION['success_message'] = sprintf(__('Collane unite: %d libri spostati in "%s"'), $affected, $target);
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('CollaneController::merge failed', ['error' => $e->getMessage()]);
            $_SESSION['error_message'] = __('Errore database');
        }

        return $response->withHeader('Location', url('/admin/series/detail?nome=' . urlencode($target)))->withStatus(302);
    }

    /**
     * Update numero_serie for a book (AJAX).
     */
    public function updateOrder(Request $request, Response $response, mysqli $db): Response
    {
        $data = json_decode((string) $request->getBody(), true) ?: [];
        $bookId = (int) ($data['book_id'] ?? 0);
        // SEC1-3 (review): cap to varchar(50) so the column doesn't silently
        // truncate user input; reject control-character-only strings.
        $numero = mb_substr(trim((string) ($data['numero_serie'] ?? '')), 0, 50);
        $numero = preg_replace('/[\x00-\x1F\x7F]+/u', '', $numero) ?? '';

        if ($bookId <= 0) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => __('ID libro non valido')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // CR R8 #5: run the IDOR membership check + the update inside a single
        // transaction with FOR UPDATE on the libri row, so a concurrent rename
        // / removeBook cannot drop the membership between our check and the
        // write — pre-fix that race could land numero_serie on a book that no
        // longer belonged to any series.
        $db->begin_transaction();
        try {
            $checkStmt = $db->prepare(
                'SELECT id FROM libri
                  WHERE id = ?
                    AND deleted_at IS NULL
                    AND (
                        (collana IS NOT NULL AND collana != "")
                        OR EXISTS (SELECT 1 FROM libri_collane lc WHERE lc.libro_id = libri.id)
                    )
                  LIMIT 1
                  FOR UPDATE'
            );
            $exists = false;
            if ($checkStmt) {
                $checkStmt->bind_param('i', $bookId);
                $checkStmt->execute();
                $exists = (bool) $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();
            }
            if (!$exists) {
                $db->rollback();
                $response->getBody()->write(json_encode(['error' => true, 'message' => __('Libro non in collana')], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
            }

            $ok = (new SeriesRepository($db))->updatePrimaryOrder($bookId, $numero === '' ? null : $numero);
            if (!$ok) {
                $db->rollback();
                $response->getBody()->write(json_encode(['error' => true, 'message' => __('Errore database')], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('CollaneController::updateOrder failed', ['error' => $e->getMessage()]);
            $response->getBody()->write(json_encode(['error' => true, 'message' => __('Errore database')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $response->getBody()->write(json_encode(['success' => true], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Bulk assign collana to multiple books (AJAX).
     */
    public function bulkAssign(Request $request, Response $response, mysqli $db): Response
    {
        $data = json_decode((string) $request->getBody(), true) ?: [];
        $bookIds = array_filter(array_map('intval', $data['book_ids'] ?? []), fn($id) => $id > 0);
        $collana = trim((string) ($data['collana'] ?? ''));

        if (empty($bookIds) || $collana === '') {
            $response->getBody()->write(json_encode(['error' => true, 'message' => __('Parametri non validi')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // RACE-6 (review): wrap the bulk loop in a transaction so concurrent
        // mergeSeries / deleteSeries holding FOR UPDATE locks queue this
        // writer instead of racing past it.
        $seriesRepo = new SeriesRepository($db);
        $affected = 0;
        $db->begin_transaction();
        try {
            foreach ($bookIds as $bookId) {
                $seriesRepo->assignPrimarySeries((int) $bookId, $collana);
                $affected++;
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            \App\Support\SecureLogger::error('CollaneController::bulkAssign failed', ['error' => $e->getMessage()]);
            $response->getBody()->write(json_encode(['error' => true, 'message' => __('Errore database')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => sprintf(__('%d libri assegnati alla collana "%s"'), $affected, $collana)
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function removeBook(Request $request, Response $response, mysqli $db): Response
    {
        $data = $request->getParsedBody() ?? [];
        $bookId = (int) ($data['book_id'] ?? 0);
        $collana = trim((string) ($data['collana'] ?? ''));

        if ($bookId <= 0 || $collana === '') {
            $_SESSION['error_message'] = __('Parametri non validi');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        (new SeriesRepository($db))->removeBookFromSeries($bookId, $collana);
        $_SESSION['success_message'] = __('Libro rimosso dalla serie');
        return $response->withHeader('Location', url('/admin/series/detail?nome=' . urlencode($collana)))->withStatus(302);
    }

    /**
     * API: autocomplete suggestions for the book-form series fields.
     *
     * Query params:
     *  - `q`     string the typed text (suggestions returned only for >= 2 chars)
     *  - `field` string which book-form field is asking; one of `collana`,
     *            `serie_padre`, `gruppo_serie`, `ciclo_serie`. Unknown values
     *            fall back to `collana`. The field selects the suggestion source
     *            (table + column) from an internal whitelist — never built from
     *            input — while only the search value and tipo are bound.
     *
     * @return Response JSON array of up to 10 distinct matching names.
     */
    public function searchApi(Request $request, Response $response, mysqli $db): Response
    {
        $params = $request->getQueryParams();
        $q = trim((string) ($params['q'] ?? ''));

        // Each book-form series field suggests from its own existing values (the
        // denormalized libri column) plus, when available, curated collane of the
        // matching tipo — so e.g. the "universe" field proposes existing universes
        // instead of forcing the user to retype them (#179). The column is
        // whitelisted via $fieldMap (never taken from user input) so it can be
        // embedded in the SQL safely; everything else is bound.
        // Each book-form series field maps to one or more (table, column[, tipo])
        // suggestion sources. Tables/columns are whitelisted here (never taken
        // from user input) so they can be embedded in the SQL safely; the query
        // value and any tipo filter are bound. This lets e.g. the "universe"
        // field propose existing universes (collane.nome WHERE tipo='universo')
        // instead of forcing the user to retype them (#179).
        $sources = [
            'collana'      => [['t' => 'collane', 'c' => 'nome',         'tipos' => ['serie']],
                               ['t' => 'libri',   'c' => 'collana',      'tipos' => []]],
            'serie_padre'  => [['t' => 'collane', 'c' => 'nome',         'tipos' => ['universo']]],
            'gruppo_serie' => [['t' => 'collane', 'c' => 'gruppo_serie', 'tipos' => []]],
            'ciclo_serie'  => [['t' => 'collane', 'c' => 'ciclo',        'tipos' => []]],
        ];
        $field = (string) ($params['field'] ?? 'collana');
        if (!isset($sources[$field])) {
            $field = 'collana';
        }

        $results = [];

        // SEC2-1 + SEC1-5 (review): require min 2 chars and escape LIKE
        // wildcards so callers can't broaden the match with `%`/`_` or
        // probe single-char prefixes for enumeration.
        // Each word keeps its own rule (`Mont "Häffner"`): with a quoted word
        // filterCondition() builds one condition per word, so the minimum
        // applies to every word (`"a" b` must not probe single characters).
        // Unquoted input is still one phrase pattern (`%I Meridiani%`), so it
        // is measured as a whole and a one-letter article does not block it.
        $tokens = \App\Support\ExactSearch::tokenize($q);
        $words = in_array(true, array_column($tokens, 'exact'), true)
            ? array_column($tokens, 'term')
            : [\App\Support\ExactSearch::parseFilter($q)['term']];
        $longEnough = $words !== [] && min(array_map('mb_strlen', $words)) >= 2;
        if ($longEnough) {

            $hasCollane = $this->hasCollaneTable($db);
            $sqlParts = [];
            $types = '';
            $binds = [];

            foreach ($sources[$field] as $src) {
                if ($src['t'] === 'collane' && !$hasCollane) {
                    continue; // no collane table — skip its sources
                }
                $col = $src['c'];
                $condition = \App\Support\ExactSearch::filterCondition(["`{$col}`"], $q);
                if ($condition === null) {
                    continue;
                }
                $where = $condition['sql'] . " AND `{$col}` IS NOT NULL AND `{$col}` != ''";
                $types .= $condition['types'];
                array_push($binds, ...$condition['params']);
                if ($src['t'] === 'libri') {
                    $where .= ' AND deleted_at IS NULL';
                }
                if (!empty($src['tipos'])) {
                    $placeholders = implode(',', array_fill(0, count($src['tipos']), '?'));
                    $where .= " AND tipo IN ({$placeholders})";
                    $types .= str_repeat('s', count($src['tipos']));
                    foreach ($src['tipos'] as $t) {
                        $binds[] = $t;
                    }
                }
                $sqlParts[] = "SELECT `{$col}` AS nome FROM {$src['t']} WHERE {$where}";
            }

            if (!empty($sqlParts)) {
                // One suggestion per spelling: accents keep "Brücke" and
                // "Brucke" apart (#501), case does not ("Serie" = "serie", as
                // UNION used to merge them). MIN(nome) keeps the column's
                // tolerant collation, so the list sorts like the rest of the UI;
                // that collation ties "Haffner" with "Häffner", so the binary
                // spelling breaks the tie and the order is the same on every
                // server.
                $sql = 'SELECT MIN(nome) AS nome FROM (' . implode(' UNION ALL ', $sqlParts)
                     . ') AS combined GROUP BY LOWER(nome) COLLATE utf8mb4_bin ORDER BY nome, MIN(nome) COLLATE utf8mb4_bin LIMIT 10';
                $stmt = $db->prepare($sql);
                if ($stmt) {
                    $stmt->bind_param($types, ...$binds);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    while ($row = $res->fetch_assoc()) {
                        $results[] = $row['nome'];
                    }
                    $stmt->close();
                }
            }
        }

        $response->getBody()->write(json_encode($results, JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /** The largest volumi.numero_volume (SMALLINT UNSIGNED). */
    private const MAX_VOLUME_NUMBER = 65535;

    /**
     * The volume number each book of a series gets in a parent work, by the
     * keys of $rows. The number in a series is free text, that of a volume an
     * integer: a whole number stays, "Special", "12bis" or nothing gets the
     * first free one.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, int>
     * @throws \DomainException when no number is left
     */
    public static function volumeNumbers(array $rows): array
    {
        $numbers = array_map(static fn (array $row): ?int => self::wholeNumber($row['numero_serie'] ?? null), $rows);
        $used = array_fill_keys(array_filter($numbers, 'is_int'), true);
        $free = 1;
        foreach ($numbers as $i => $number) {
            if ($number !== null) {
                continue;
            }
            while (isset($used[$free])) {
                $free++;
            }
            if ($free > self::MAX_VOLUME_NUMBER) {
                throw new \DomainException(__('Non ci sono più numeri di volume liberi: la collana ha troppi libri per una sola opera.'));
            }
            $numbers[$i] = $free;
            $used[$free] = true;
        }
        return $numbers;
    }

    /** Whether the book had a number in the series that a volume cannot have. */
    private static function isRenumbered(mixed $seriesNumber): bool
    {
        return trim((string) $seriesNumber) !== '' && self::wholeNumber($seriesNumber) === null;
    }

    private static function wholeNumber(mixed $seriesNumber): ?int
    {
        $digits = preg_match('/^0*([1-9][0-9]{0,4})$/D', trim((string) $seriesNumber), $m) === 1 ? (int) $m[1] : 0;
        return $digits >= 1 && $digits <= self::MAX_VOLUME_NUMBER ? $digits : null;
    }

    /**
     * Create a multi-volume parent work from a collana.
     *
     * @param list<array{book_id: int, series_number: string, volume_number: int}> $renumbered
     *        filled with the books whose number in the series could not be a
     *        volume number, as this creation read and wrote them
     * @param-out list<array{book_id: int, series_number: string, volume_number: int}> $renumbered
     */
    public function createParentWork(Request $request, Response $response, mysqli $db, array &$renumbered = []): Response
    {
        $renumbered = [];
        $data = $request->getParsedBody() ?? [];
        $collana = trim((string) ($data['collana'] ?? ''));
        // SEC1-1 (review): cap parent title length to the libri.titolo column
        // and reject empty input (varchar(255) maximum); pre-fix the field
        // had no length cap and any length string was accepted then truncated.
        $parentTitle = mb_substr(trim((string) ($data['parent_title'] ?? '')), 0, 255);

        if ($collana === '' || $parentTitle === '') {
            $_SESSION['error_message'] = __('Parametri non validi');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        // SEC1-1 (review) + CR R8 #4: require the collana to actually have
        // linkable books before minting a ghost parent record. Count via the
        // legacy varchar OR the M:N libri_collane membership so a series that
        // exists only via the new model is not falsely flagged "empty".
        $countStmt = $db->prepare(
            'SELECT COUNT(DISTINCT l.id) AS n
               FROM libri l
               LEFT JOIN libri_collane lc ON lc.libro_id = l.id
               LEFT JOIN collane c ON c.id = lc.collana_id
              WHERE (l.collana = ? OR c.nome = ?)
                AND l.deleted_at IS NULL'
        );
        if ($countStmt) {
            $countStmt->bind_param('ss', $collana, $collana);
            $countStmt->execute();
            $countRow = $countStmt->get_result()->fetch_assoc();
            $countStmt->close();
            if ((int) ($countRow['n'] ?? 0) < 1) {
                $_SESSION['error_message'] = __('Nessun libro nella collana');
                return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
            }
        }

        // The zero-copy parent row, its series membership, volume links and
        // canonical availability projection are one logical write.
        $parentId = 0;
        $linkedCount = 0;
        $db->begin_transaction();
        try {
            // Zero copies, but is_desiderata defaults to 0, so the parent work
            // IS in the catalogue and IS harvestable — it therefore carries the
            // stamp, or withdrawing it later would emit no OAI-PMH tombstone.
            // "No copies" and "not catalogued" are different facts.
            [$cataloguedCol, $cataloguedVal] = \App\Support\BookVisibility::catalogueBirth($db);
            $stmt = $db->prepare("INSERT INTO libri (titolo, collana, copie_totali, copie_disponibili, created_at, updated_at{$cataloguedCol}) VALUES (?, ?, 0, 0, NOW(), NOW(){$cataloguedVal})");
            if (!$stmt) {
                throw new \RuntimeException('Unable to prepare parent-work insert');
            }
            $stmt->bind_param('ss', $parentTitle, $collana);
            $stmt->execute();
            $parentId = (int) $db->insert_id;
            $stmt->close();

            if ($parentId <= 0) {
                throw new \RuntimeException('Unable to create parent work');
            }

            $seriesRepo = new SeriesRepository($db);
            $seriesRepo->assignPrimarySeries($parentId, $collana);

            // Link all books in the collana as volumes, except those that are
            // volumes of another work already: they would take a number here
            // and then be refused (volumi.volume_id is unique). A work made of
            // books of this series is in the series too: it is no volume here.
            $rows = array_values(array_filter(
                $seriesRepo->getBooksForSeries($collana),
                static fn(array $row): bool => (int) ($row['id'] ?? 0) !== $parentId
            ));
            if ($rows !== []) {
                $ids = implode(',', array_map(static fn(array $row): int => (int) $row['id'], $rows));
                $linked = $db->query("SELECT v.opera_id, v.volume_id FROM volumi v JOIN libri o ON o.id = v.opera_id AND o.deleted_at IS NULL WHERE v.volume_id IN ({$ids})");
                if (!$linked instanceof \mysqli_result) {
                    throw new \RuntimeException('Unable to read the volumes of other works');
                }
                $skipped = [];
                foreach ($linked->fetch_all(MYSQLI_ASSOC) as $link) {
                    $skipped[(int) $link['volume_id']] = true;
                    $skipped[(int) $link['opera_id']] = true;
                }
                $rows = array_values(array_filter($rows, static fn(array $row): bool => !isset($skipped[(int) $row['id']])));
            }
            if ($rows !== []) {
                // Deleting a work keeps its links: they no longer hold the books.
                $ids = implode(',', array_map(static fn(array $row): int => (int) $row['id'], $rows));
                // CI-SOFT-DELETE-EXEMPT: it looks for the deleted works, to drop their links
                $freed = $db->query("DELETE v FROM volumi v JOIN libri o ON o.id = v.opera_id AND o.deleted_at IS NOT NULL WHERE v.volume_id IN ({$ids})");
                if (!$freed) {
                    throw new \RuntimeException('Unable to free the volumes of deleted works');
                }
                $numbers = self::volumeNumbers($rows);
                $stmtInsert = $db->prepare("INSERT IGNORE INTO volumi (opera_id, volume_id, numero_volume) VALUES (?, ?, ?)");
                if (!$stmtInsert) {
                    throw new \RuntimeException('Unable to prepare parent-work volume links');
                }
                foreach ($rows as $i => $row) {
                    $bookId = (int) $row['id'];
                    $num = $numbers[$i];
                    $stmtInsert->bind_param('iii', $parentId, $bookId, $num);
                    $stmtInsert->execute();
                    if ($stmtInsert->affected_rows > 0) {
                        $linkedCount++;
                        if (self::isRenumbered($row['numero_serie'] ?? null)) {
                            $renumbered[] = ['book_id' => $bookId, 'series_number' => trim((string) $row['numero_serie']), 'volume_number' => $num];
                        }
                    }
                }
                $stmtInsert->close();
            }
            if ($linkedCount === 0) {
                throw new \DomainException(sprintf(__('I libri della collana "%s" sono già volumi di un\'altra opera'), $collana));
            }

            if (!(new \App\Support\DataIntegrity($db))->recalculateBookAvailability($parentId, insideTransaction: true)) {
                throw new \RuntimeException('Unable to derive parent-work availability');
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            $renumbered = [];
            \App\Support\SecureLogger::error('CollaneController::createParentWork failed', ['error' => $e->getMessage()]);
            $_SESSION['error_message'] = $e instanceof \DomainException ? $e->getMessage() : __('Errore nella creazione dell\'opera');
            return $response->withHeader('Location', url('/admin/series'))->withStatus(302);
        }

        // Build the new parent book's denormalized search_index — otherwise it
        // stays NULL and the parent work is invisible to catalog search.
        \App\Support\SearchIndexBuilder::rebuild($db, (int) $parentId);
        \App\Support\ContentCache::booksChanged();

        $_SESSION['success_message'] = sprintf(__('Opera "%s" creata con %d volumi'), $parentTitle, $linkedCount);
        if ($renumbered !== []) {
            $changes = array_map(static fn (array $r): string => sprintf('%s → %d', $r['series_number'], $r['volume_number']), $renumbered);
            $_SESSION['success_message'] .= '. ' . sprintf(__('Numeri di volume da controllare: %s'), implode(', ', $changes));
        }
        return $response->withHeader('Location', url('/admin/books/' . $parentId))->withStatus(302);
    }
}
