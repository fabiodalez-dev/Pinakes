<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\Log as AppLog;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AutoriApiController
{
    public function list(Request $request, Response $response, mysqli $db): Response
    {
        $q = $request->getQueryParams();
        $draw = (int) ($q['draw'] ?? 0);
        $start  = max(0, (int) ($q['start'] ?? 0));
        $length = max(1, min(500, (int) ($q['length'] ?? 10)));

        $search_text = trim((string) ($q['search_text'] ?? ''));
        $search_nome = trim((string) ($q['search_nome'] ?? ''));
        $search_pseudonimo = trim((string) ($q['search_pseudonimo'] ?? ''));
        $search_sito = trim((string) ($q['search_sito'] ?? ''));
        $search_naz = trim((string) ($q['search_nazionalita'] ?? ''));
        $nascita_from = trim((string) ($q['nascita_from'] ?? ''));
        $nascita_to = trim((string) ($q['nascita_to'] ?? ''));
        $morte_from = trim((string) ($q['morte_from'] ?? ''));
        $morte_to = trim((string) ($q['morte_to'] ?? ''));

        // Se la tabella non esiste (database appena creato/backup parziale) restituiamo payload vuoto
        $tableCheck = $db->query("SHOW TABLES LIKE 'autori'");
        $hasAutoriTable = $tableCheck && $tableCheck->num_rows > 0;
        if ($tableCheck instanceof \mysqli_result) {
            $tableCheck->free();
        }
        if (!$hasAutoriTable) {
            $payload = [
                'draw' => $draw,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => []
            ];
            $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $response->withHeader('Content-Type', 'application/json');
        }

        $colNaz = $this->resolveColumn($db, 'autori', ['nazionalita', 'nazionalità']);

        // Build parameterized query to prevent SQL injection
        $params = [];
        $param_types = '';

        // Rebuild WHERE clause for prepared statement
        $where_prepared = 'WHERE 1=1 ';
        $params_for_where = [];
        $param_types_for_where = '';

        // A value wrapped in quotes matches the exact spelling, accents
        // included (#501): "Haffner" no longer returns Häffner.
        $textFilters = [
            [['a.nome', 'a.pseudonimo', 'a.biografia'], $search_text],
            [['a.nome'], $search_nome],
            [['a.pseudonimo'], $search_pseudonimo],
            [['a.sito_web'], $search_sito],
        ];
        if ($colNaz !== null) {
            $textFilters[] = [["a.`$colNaz`"], $search_naz];
        }
        foreach ($textFilters as [$exprs, $value]) {
            $cond = $value !== '' ? \App\Support\ExactSearch::filterCondition($exprs, $value) : null;
            if ($cond !== null) {
                $where_prepared .= ' AND ' . $cond['sql'] . ' ';
                array_push($params_for_where, ...$cond['params']);
                $param_types_for_where .= $cond['types'];
            }
        }
        if ($nascita_from !== '') {
            $where_prepared .= " AND a.data_nascita >= ? ";
            $params_for_where[] = $nascita_from;
            $param_types_for_where .= 's';
        }
        if ($nascita_to !== '') {
            $where_prepared .= " AND a.data_nascita <= ? ";
            $params_for_where[] = $nascita_to;
            $param_types_for_where .= 's';
        }
        if ($morte_from !== '') {
            $where_prepared .= " AND a.data_morte >= ? ";
            $params_for_where[] = $morte_from;
            $param_types_for_where .= 's';
        }
        if ($morte_to !== '') {
            $where_prepared .= " AND a.data_morte <= ? ";
            $params_for_where[] = $morte_to;
            $param_types_for_where .= 's';
        }

        // Use prepared statement for total count
        $total_sql = 'SELECT COUNT(*) AS c FROM autori a';
        $total_stmt = $db->prepare($total_sql);
        if (!$total_stmt) {
            AppLog::error('autori.total.query_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode(['error' => __('Errore interno del database. Riprova più tardi.')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
        $total_stmt->execute();
        $total_result = $total_stmt->get_result();
        $totalRow = $total_result->fetch_assoc();
        $total = (int) ($totalRow['c'] ?? 0);
        $total_stmt->close();

        // Use prepared statement for filtered count to prevent SQL injection
        $count_sql = "SELECT COUNT(*) AS c FROM autori a $where_prepared";
        $count_stmt = $db->prepare($count_sql);
        if (!$count_stmt) {
            AppLog::error('autori.count.prepare_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode(['error' => __('Errore interno del database. Riprova più tardi.')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        if (!empty($params_for_where)) {
            $count_stmt->bind_param($param_types_for_where, ...$params_for_where);
        }
        $count_stmt->execute();
        $filRes = $count_stmt->get_result();
        $filtered = (int) ($filRes->fetch_assoc()['c'] ?? 0);
        $count_stmt->close();

        // Add WHERE clause parameters for main query
        $params = $params_for_where;
        $param_types = $param_types_for_where;

        // Add LIMIT parameters
        $params[] = $start;
        $params[] = $length;
        $param_types .= 'ii';

        // Handle DataTables ordering
        $orderColumn = 'a.nome';
        $orderDir = 'ASC';

        // Map column index to database column
        $columnMap = [
            0 => 'a.id',           // checkbox (fallback to id)
            1 => 'a.nome',         // Nome
            2 => 'a.pseudonimo',   // Pseudonimo
            3 => $colNaz !== null ? "a.`$colNaz`" : 'a.nome',  // Nazionalità
            4 => 'libri_count',    // N. Libri
            5 => 'a.id'            // Azioni (fallback to id)
        ];

        // Parse order parameter from DataTables
        if (isset($q['order'][0]['column']) && isset($q['order'][0]['dir'])) {
            $colIdx = (int) $q['order'][0]['column'];
            $dir = (is_string($q['order'][0]['dir']) && strtoupper($q['order'][0]['dir']) === 'DESC') ? 'DESC' : 'ASC';

            if (isset($columnMap[$colIdx])) {
                $orderColumn = $columnMap[$colIdx];
                $orderDir = $dir;
            }
        }

        $selectNaz = $colNaz !== null ? "a.`$colNaz` AS nazionalita" : "'' AS nazionalita";
        // The libri_count below is deliberately UNFILTERED by BookVisibility,
        // following the operator-counts rule: /admin/books, DashboardStats and
        // the header quick-stat all count every record, requests (desiderata)
        // among them. Filtering here alone would make the "N. Libri" column
        // disagree with the list an operator reaches by clicking it, by exactly
        // the number of wanted titles, with nothing on screen explaining the gap.
        // The public-facing twin, SearchController::searchAuthorsWithDetails(),
        // is the one that carries the catalogue filter.
        //
        // "Operator surface" is now an enforced audience and not just an
        // intended one: GET /api/autori used to be the one registration in its
        // block chaining no AdminAuthMiddleware while its bulk-delete and
        // bulk-export siblings did, which left this SELECT's biografia,
        // sito_web and life dates readable by anyone (CWE-306). The route
        // carries the middleware now — the fix belonged there, not in this
        // count, because filtering the count would have papered over the
        // exposure while breaking the operator's arithmetic.
        $sql_prepared = "SELECT a.id, a.nome, a.pseudonimo, a.data_nascita, a.data_morte, a.biografia, a.sito_web,
                       $selectNaz,
                       (SELECT COUNT(DISTINCT la.libro_id)
                          FROM libri_autori la
                          JOIN libri l ON l.id = la.libro_id AND l.deleted_at IS NULL
                         WHERE la.autore_id = a.id) AS libri_count
                FROM autori a $where_prepared ORDER BY $orderColumn $orderDir LIMIT ?, ?";

        $stmt = $db->prepare($sql_prepared);
        if (!$stmt) {
            AppLog::error('autori.list.prepare_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode(['error' => __('Errore interno del database. Riprova più tardi.')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $stmt->bind_param($param_types, ...$params);

        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $data[] = $row;
            }
        }
        $stmt->close();
        $payload = [
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $data
        ];
        AppLog::debug('autori.list.result', ['total' => $total, 'filtered' => $filtered, 'rows' => count($data)]);
        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function resolveColumn(mysqli $db, string $table, array $candidates): ?string
    {
        $stmt = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        if (!$stmt) {
            AppLog::warning('autori.resolve_column.prepare_failed', ['table' => $table, 'error' => $db->error]);
            return null;
        }
        $stmt->bind_param('s', $table);
        if (!$stmt->execute()) {
            AppLog::warning('autori.resolve_column.execute_failed', ['table' => $table, 'error' => $stmt->error]);
            $stmt->close();
            return null;
        }
        $stmt->bind_result($columnName);
        while ($stmt->fetch()) {
            foreach ($candidates as $candidate) {
                if ($columnName === $candidate) {
                    $stmt->close();
                    return $columnName;
                }
            }
        }
        $stmt->close();
        return null;
    }

    /**
     * Bulk delete multiple authors
     */
    public function bulkDelete(Request $request, Response $response, mysqli $db): Response
    {
        $body = $request->getParsedBody();
        if (!$body) {
            $body = json_decode((string) $request->getBody(), true);
        }

        // CSRF validated by CsrfMiddleware

        $ids = $body['ids'] ?? [];

        // Validate input
        if (empty($ids) || !is_array($ids)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Nessun autore selezionato')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Filter and sanitize IDs
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
        sort($cleanIds);
        if (empty($cleanIds)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('ID autori non validi')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Build placeholders for IN clause
        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $types = str_repeat('i', count($cleanIds));

        // Snapshot the books linked to these authors BEFORE the DELETE removes
        // the libri_autori rows, so we can rebuild their denormalized
        // search_index (which folds author names) afterwards. Without this the
        // deleted authors' names would linger in search_index.
        $affectedBookIds = [];
        foreach ($cleanIds as $authorId) {
            foreach (\App\Support\SearchIndexBuilder::bookIdsForAuthor($db, (int) $authorId) as $bookId) {
                $affectedBookIds[$bookId] = $bookId;
            }
        }

        $hasFoto = $this->resolveColumn($db, 'autori', ['foto']) !== null;
        $orphanPhotos = [];

        // The check and the delete are one transaction under the authors' locks
        // (taken in id order): a book being credited to one of them waits on
        // the same row, so it either blocks this delete or finds the author gone.
        $db->begin_transaction();

        try {
            $lockStmt = $db->prepare(
                'SELECT id' . ($hasFoto ? ', foto' : '') . " FROM autori WHERE id IN ($placeholders) ORDER BY id FOR UPDATE"
            );
            $lockStmt->bind_param($types, ...$cleanIds);
            $lockStmt->execute();
            foreach ($lockStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $lockedRow) {
                if ((string) ($lockedRow['foto'] ?? '') !== '') {
                    $orphanPhotos[] = (string) $lockedRow['foto'];
                }
            }
            $lockStmt->close();

            // Same rule as the single delete (AutoriController::delete) and the
            // publishers' bulk delete: an author credited on a live book is not
            // deleted. Credits on archived books do not block and go with it.
            $checkStmt = $db->prepare(
                "SELECT 1 FROM libri_autori la
                   JOIN libri l ON l.id = la.libro_id AND l.deleted_at IS NULL
                  WHERE la.autore_id IN ($placeholders)
                  LIMIT 1"
            );
            $checkStmt->bind_param($types, ...$cleanIds);
            $checkStmt->execute();
            $hasLiveBooks = $checkStmt->get_result()->fetch_row() !== null;
            $checkStmt->close();
            if ($hasLiveBooks) {
                $db->rollback();
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => __('Impossibile eliminare: alcuni autori hanno libri associati')
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }

            // Same pre-delete step as AuthorRepository::delete(): linked article
            // credits keep the author's name as text instead of being left to
            // the FK's ON DELETE SET NULL with whatever name they were saved with.
            $articleAuthors = new \App\Services\ArticleAuthorService($db);
            foreach ($cleanIds as $authorId) {
                $articleAuthors->beforeDelete((int) $authorId);
            }

            // Delete author-book relationships first
            $delRelSql = "DELETE FROM libri_autori WHERE autore_id IN ($placeholders)";
            $delRelStmt = $db->prepare($delRelSql);
            if (!$delRelStmt) {
                throw new \Exception('Failed to prepare relationship delete: ' . $db->error);
            }
            $delRelStmt->bind_param($types, ...$cleanIds);
            if (!$delRelStmt->execute()) {
                throw new \Exception('Failed to execute relationship delete: ' . $delRelStmt->error);
            }
            $delRelStmt->close();

            // Delete the authors
            $sql = "DELETE FROM autori WHERE id IN ($placeholders)";
            $stmt = $db->prepare($sql);
            if (!$stmt) {
                throw new \Exception('Failed to prepare author delete: ' . $db->error);
            }

            $stmt->bind_param($types, ...$cleanIds);
            if (!$stmt->execute()) {
                throw new \Exception('Failed to execute author delete: ' . $stmt->error);
            }
            $affected = $stmt->affected_rows;
            $stmt->close();

            // Commit transaction
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            AppLog::error('autori.bulk_delete.transaction_failed', ['error' => $e->getMessage()]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore interno del database')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        // Post-commit maintenance runs outside the rollback try: the deletion is
        // already permanent, so a reindex/invalidation error must not undo it.
        $this->postCommitMaintenance($db, $affectedBookIds);
        // The rows are gone for good: drop their uploaded photos (never throws,
        // and keeps any file another author still points at).
        (new \App\Models\AuthorRepository($db))->unlinkOrphanedPhotos($orphanPhotos);

        AppLog::info('autori.bulk_delete', ['ids' => $cleanIds, 'affected' => $affected]);

        $response->getBody()->write(json_encode([
            'success' => true,
            'affected' => $affected,
            'message' => sprintf(__('%d autori eliminati'), $affected)
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Reindex the affected books and publish the cache generation bump AFTER the
     * bulk-delete transaction has committed. Each step is isolated so an error
     * cannot roll back the committed deletion or turn a successful operation
     * into a 500, and booksChanged() still runs if the reindex fails.
     *
     * @param int[] $affectedBookIds
     */
    private function postCommitMaintenance(mysqli $db, array $affectedBookIds): void
    {
        try {
            // Rebuild every derived author field before publishing the cache
            // generation bump, so a concurrent catalog miss cannot fill the new
            // generation from the old projection during this window.
            \App\Support\SearchIndexBuilder::rebuildMany($db, array_values($affectedBookIds));
        } catch (\Throwable $e) {
            AppLog::error('autori.bulk_delete.reindex_failed', ['error' => $e->getMessage()]);
        }
        try {
            // Public book-detail DTOs embed the linked author rows. This API
            // bypasses AuthorRepository, so invalidate after the commit.
            \App\Support\ContentCache::booksChanged();
        } catch (\Throwable $e) {
            AppLog::error('autori.bulk_delete.cache_invalidation_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Bulk export authors by IDs - server-side export for full data
     */
    public function bulkExport(Request $request, Response $response, mysqli $db): Response
    {
        $body = $request->getParsedBody();
        if (!$body) {
            $body = json_decode((string) $request->getBody(), true);
        }

        // CSRF validated by CsrfMiddleware

        $ids = $body['ids'] ?? [];

        // Validate input
        if (empty($ids) || !is_array($ids)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Nessun autore selezionato')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Filter and sanitize IDs
        $cleanIds = array_filter(array_map('intval', $ids), fn($id) => $id > 0);
        if (empty($cleanIds)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('ID autori non validi')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Resolve nazionalita column
        $colNaz = $this->resolveColumn($db, 'autori', ['nazionalita', 'nazionalità']);
        $selectNaz = $colNaz !== null ? "a.`$colNaz` AS nazionalita" : "'' AS nazionalita";

        // Build placeholders for IN clause
        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $types = str_repeat('i', count($cleanIds));

        $sql = "SELECT a.id, a.nome, a.pseudonimo, a.data_nascita, a.data_morte, a.sito_web,
                       $selectNaz,
                       (SELECT COUNT(DISTINCT la.libro_id)
                          FROM libri_autori la
                          JOIN libri l ON l.id = la.libro_id AND l.deleted_at IS NULL
                         WHERE la.autore_id = a.id) AS libri_count
                FROM autori a
                WHERE a.id IN ($placeholders)
                ORDER BY a.nome ASC";

        $stmt = $db->prepare($sql);
        if (!$stmt) {
            AppLog::error('autori.bulk_export.prepare_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore interno del database')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $stmt->bind_param($types, ...$cleanIds);
        if (!$stmt->execute()) {
            AppLog::error('autori.bulk_export.execute_failed', ['error' => $stmt->error]);
            $stmt->close();
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore durante il recupero dei dati')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $result = $stmt->get_result();
        $data = [];
        while ($row = $result->fetch_assoc()) {
            $data[] = $row;
        }
        $stmt->close();

        AppLog::info('autori.bulk_export', ['ids' => $cleanIds, 'count' => count($data)]);

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
