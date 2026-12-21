<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\HtmlHelper;
use App\Support\Log as AppLog;
use App\Support\ContentCache;

class LibriApiController
{
    public function list(Request $request, Response $response, mysqli $db): Response
    {
        $q = $request->getQueryParams();
        $draw = (int) ($q['draw'] ?? 0);
        $start  = max(0, (int) ($q['start'] ?? 0));
        $length = max(1, min(500, (int) ($q['length'] ?? 10)));
        $search_text = trim((string) ($q['search_text'] ?? ''));
        $search_isbn = trim((string) ($q['search_isbn'] ?? ''));
        $genere_id = (int) ($q['genere_filter'] ?? 0);
        $sottogenere_id = (int) ($q['sottogenere_filter'] ?? 0);
        $editore_id = (int) ($q['editore_filter'] ?? 0);
        $stato = trim((string) ($q['stato_filter'] ?? ''));
        $autore_id = (int) ($q['autore_id'] ?? 0);
        $acq_from = trim((string) ($q['acq_from'] ?? ''));
        $acq_to = trim((string) ($q['acq_to'] ?? ''));
        $pub_from = trim((string) ($q['pub_from'] ?? ''));
        $pub_to = trim((string) ($q['pub_to'] ?? ''));
        $posizione_id = (int) ($q['posizione_id'] ?? 0);
        $anno_from = trim((string) ($q['anno_from'] ?? ''));
        $anno_to = trim((string) ($q['anno_to'] ?? ''));
        $collana = trim((string) ($q['collana'] ?? ''));
        $tipo_media = trim((string) ($q['tipo_media'] ?? ''));
        $fornitore_id = (int) ($q['fornitore_filter'] ?? 0);
        // #558: 'catalogue' keeps the books the library holds, 'wanted' keeps
        // the titles it is looking for. Anything else lists both.
        // A withdrawn book (is_desiderata = 1 with catalogued_at set) counts as
        // wanted on purpose: staff re-flag it as a request, and the desiderata
        // plugin then lists it, counts it (wantedCount()) and takes offers for
        // it. Splitting it out with BookVisibility::everCatalogued() would make
        // this list disagree with the plugin's own.
        $desiderata = trim((string) ($q['desiderata_filter'] ?? ''));

        // Build WHERE clause with prepared statement parameters
        $where = 'WHERE l.deleted_at IS NULL ';
        $params = [];
        $types = '';

        if ($search_text !== '') {
            $searchCondition = \App\Support\SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', $search_text);
            if ($searchCondition !== null) {
                $where .= ' AND ' . $searchCondition['sql'] . ' ';
                $params = array_merge($params, $searchCondition['params']);
                $types .= $searchCondition['types'];
            }
        }
        if ($search_isbn !== '') {
            $isbn = \App\Support\ExactSearch::filterCondition(['l.isbn10', 'l.isbn13', 'l.ean'], $search_isbn);
            if ($isbn !== null) {
                $where .= ' AND ' . $isbn['sql'];
                array_push($params, ...$isbn['params']);
                $types .= $isbn['types'];
            }
        }
        if ($genere_id) {
            // Search both genere_id and sottogenere_id, plus children of the selected genre
            // This handles: root genre → shows all books under its children,
            // L2 genre → exact match + books with this as sub-genre,
            // L3 sub-genre → match on sottogenere_id
            $where .= ' AND (l.genere_id = ? OR l.sottogenere_id = ? OR l.genere_id IN (SELECT id FROM generi WHERE parent_id = ?))';
            $params[] = $genere_id;
            $params[] = $genere_id;
            $params[] = $genere_id;
            $types .= 'iii';
        }
        if ($sottogenere_id) {
            $where .= ' AND l.sottogenere_id = ?';
            $params[] = $sottogenere_id;
            $types .= 'i';
        }
        if ($editore_id) {
            // Match books where the publisher is primary or a secondary one in
            // the multi-publisher junction (issue #143). Gate the junction
            // subquery on table existence (pre-migration safety).
            if (\App\Support\SchemaInfo::hasLibriEditori($db)) {
                $where .= ' AND (l.editore_id = ? OR EXISTS (SELECT 1 FROM libri_editori le WHERE le.libro_id = l.id AND le.editore_id = ?))';
                $params[] = $editore_id;
                $params[] = $editore_id;
                $types .= 'ii';
            } else {
                $where .= ' AND l.editore_id = ?';
                $params[] = $editore_id;
                $types .= 'i';
            }
        }
        if ($stato !== '') {
            $where .= " AND l.stato = ?";
            $params[] = $stato;
            $types .= 's';
        }
        if ($autore_id) {
            $where .= ' AND EXISTS (SELECT 1 FROM libri_autori la WHERE la.libro_id=l.id AND la.autore_id=?)';
            $params[] = $autore_id;
            $types .= 'i';
        }
        // Date range filters
        if ($acq_from !== '') {
            $where .= " AND l.data_acquisizione >= ?";
            $params[] = $acq_from;
            $types .= 's';
        }
        if ($acq_to !== '') {
            $where .= " AND l.data_acquisizione <= ?";
            $params[] = $acq_to;
            $types .= 's';
        }
        // data_pubblicazione if column exists
        $hasPub = $this->hasColumn($db, 'data_pubblicazione');
        if ($hasPub && $pub_from !== '') {
            $where .= " AND l.data_pubblicazione >= ?";
            $params[] = $pub_from;
            $types .= 's';
        }
        if ($hasPub && $pub_to !== '') {
            $where .= " AND l.data_pubblicazione <= ?";
            $params[] = $pub_to;
            $types .= 's';
        }
        if ($posizione_id) {
            $where .= ' AND l.posizione_id = ?';
            $params[] = $posizione_id;
            $types .= 'i';
        }
        // Year range filters for anno_pubblicazione
        if ($anno_from !== '') {
            $where .= " AND l.anno_pubblicazione >= ?";
            $params[] = (int) $anno_from;
            $types .= 'i';
        }
        if ($anno_to !== '') {
            $where .= " AND l.anno_pubblicazione <= ?";
            $params[] = (int) $anno_to;
            $types .= 'i';
        }
        if ($collana !== '') {
            $series = \App\Support\ExactSearch::filterCondition(['l.collana'], $collana);
            if ($series !== null) {
                $where .= ' AND ' . $series['sql'];
                array_push($params, ...$series['params']);
                $types .= $series['types'];
            }
        }
        if ($tipo_media !== '' && $this->hasColumn($db, 'tipo_media')) {
            if ($tipo_media === 'libro') {
                // On upgraded installs, legacy rows have NULL/empty tipo_media.
                // Treat them as books (the default) so the "Libro" filter
                // doesn't hide them until a backfill job has run.
                $where .= " AND (l.tipo_media = ? OR l.tipo_media IS NULL OR l.tipo_media = '')";
                $params[] = $tipo_media;
                $types  .= 's';
            } else {
                $where .= " AND l.tipo_media = ?";
                $params[] = $tipo_media;
                $types  .= 's';
            }
        }

        // Suppliers module off: the filter is ignored like the hidden field.
        if ($fornitore_id > 0 && \App\Support\Features::enabled('suppliers') && $this->hasColumn($db, 'fornitore_id')) {
            $where .= ' AND l.fornitore_id = ?';
            $params[] = $fornitore_id;
            $types .= 'i';
        }

        if ($desiderata !== '' && \App\Support\BookVisibility::hasDesiderata($db)) {
            if ($desiderata === 'catalogue') {
                $where .= ' AND l.is_desiderata = 0';
            } elseif ($desiderata === 'wanted') {
                $where .= ' AND l.is_desiderata = 1';
            }
        } elseif ($desiderata === 'wanted') {
            // No column (or it cannot be confirmed): no book is wanted. Answering
            // with the whole catalogue would put held books under "Only wanted",
            // where a bulk action could pick them up.
            $where .= ' AND 1 = 0';
        }

        $orderBy = 'ORDER BY ' . self::orderByClause($q);

        // Count total records with prepared statement (excluding soft-deleted)
        $total_sql = 'SELECT COUNT(*) AS c FROM libri l WHERE l.deleted_at IS NULL';
        $total_stmt = $db->prepare($total_sql);
        if (!$total_stmt) {
            AppLog::error('libri.total.prepare_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode(['error' => __('Errore interno del database. Riprova più tardi.')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $total_stmt->execute();
        $total_res = $total_stmt->get_result();
        $total = (int) ($total_res->fetch_assoc()['c'] ?? 0);

        // Use prepared statement for filtered count
        // CI-SOFT-DELETE-EXEMPT: $where is initialized above with WHERE l.deleted_at IS NULL and cannot be replaced.
        $count_sql = 'SELECT COUNT(*) AS c FROM libri l ' . $where;
        $count_stmt = $db->prepare($count_sql);
        if (!$count_stmt) {
            AppLog::error('libri.count.prepare_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode(['error' => __('Errore interno del database. Riprova più tardi.')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        if (!empty($params)) {
            $count_stmt->bind_param($types, ...$params);
        }
        $count_stmt->execute();
        $filRes = $count_stmt->get_result();
        $filtered = (int) ($filRes->fetch_assoc()['c'] ?? 0);
        $count_stmt->close();

        $orderAuthors = $this->hasTableColumn($db, 'libri_autori', 'ordine_credito') ? 'la.ordine_credito, a.nome' : 'a.nome';
        $authorLabelExpr = $this->hasTableColumn($db, 'autori', 'cognome')
            ? "CONCAT(a.nome, ' ', a.cognome)"
            : \App\Support\AuthorName::displaySql('a');
        // CI-SOFT-DELETE-EXEMPT: the immutable $where prefix injects l.deleted_at IS NULL into this exact list query.
        $sql = "SELECT l.*, e.nome AS editore_nome,
                g.nome AS genere_nome,
                COALESCE(s.nome, 'N/D') AS collocazione_nome,
                COALESCE(
                  CONCAT(
                    COALESCE(s.codice, s.nome, 'N/D'),
                    ' - Livello ', COALESCE(m.numero_livello, 'N/D'),
                    ' - Pos ', LPAD(COALESCE(l.posizione_progressiva, p.ordine), 2, '0')
                  ),
                  'N/D'
                ) AS posizione_scaffale,
                COALESCE(l.posizione_progressiva, p.ordine) AS posizione_progressiva_val,
                s.codice AS scaffale_codice,
                s.id AS scaffale_id_ref,
                m.id AS mensola_id_ref,
                m.numero_livello AS mensola_livello,
                (
                  SELECT GROUP_CONCAT($authorLabelExpr SEPARATOR ', ')
                  FROM libri_autori la
                  JOIN autori a ON la.autore_id = a.id
                  WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
                  ORDER BY $orderAuthors
                ) AS autori,
                (
                  SELECT GROUP_CONCAT(la.autore_id ORDER BY $orderAuthors SEPARATOR ',')
                  FROM libri_autori la
                  JOIN autori a ON la.autore_id = a.id
                  WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
                ) AS autori_order_key
                FROM libri l
                LEFT JOIN editori e ON l.editore_id=e.id
                LEFT JOIN generi g ON l.genere_id=g.id
                LEFT JOIN posizioni p ON l.posizione_id=p.id
                LEFT JOIN mensole m ON m.id = COALESCE(l.mensola_id, p.mensola_id)
                LEFT JOIN scaffali s ON s.id = COALESCE(l.scaffale_id, p.scaffale_id)
                $where $orderBy LIMIT ?, ?";

        // Add LIMIT parameters
        $params[] = $start;
        $params[] = $length;
        $types .= 'ii';

        $stmt = $db->prepare($sql);
        if (!$stmt) {
            AppLog::error('libri.list.prepare_failed', ['error' => $db->error]);
            $response->getBody()->write(json_encode(['error' => __('Errore interno del database. Riprova più tardi.')], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                // Decode HTML entities in text fields
                $row['titolo'] = HtmlHelper::decode($row['titolo'] ?? '');
                $row['sottotitolo'] = HtmlHelper::decode($row['sottotitolo'] ?? '');
                $row['editore_nome'] = HtmlHelper::decode($row['editore_nome'] ?? '');
                $row['autori'] = HtmlHelper::decode($row['autori'] ?? '');
                $row['ean'] = HtmlHelper::decode($row['ean'] ?? '');
                $row['genere_nome'] = HtmlHelper::decode($row['genere_nome'] ?? '');
                $row['sottogenere_nome'] = HtmlHelper::decode($row['sottogenere_nome'] ?? '');
                $row['collocazione_nome'] = HtmlHelper::decode($row['collocazione_nome'] ?? 'N/D');
                $row['posizione_scaffale'] = HtmlHelper::decode($row['posizione_scaffale'] ?? 'N/D');
                $row['collocazione'] = HtmlHelper::decode($row['collocazione'] ?? '');
                // The Series column escapes on output, like the book page: stored entities are decoded first.
                $row['collana'] = HtmlHelper::decode($row['collana'] ?? '');
                $row['numero_serie'] = HtmlHelper::decode($row['numero_serie'] ?? '');
                $row['posizione_progressiva_val'] = (int) ($row['posizione_progressiva_val'] ?? 0);

                // Ensure a valid cover URL is present (fallback to legacy 'copertina')
                $cover = (string) ($row['copertina_url'] ?? '');
                if ($cover === '' && !empty($row['copertina'])) {
                    $cover = (string) $row['copertina'];
                }
                // Convert relative cover URLs to absolute (handles base path, protocol-relative, etc.)
                if ($cover !== '') {
                    $cover = HtmlHelper::absoluteUrl($cover);
                }
                $row['copertina_url'] = $cover;

                // Format publication year if available
                if (!empty($row['anno_pubblicazione'])) {
                    $row['anno_pubblicazione_formatted'] = (string) $row['anno_pubblicazione'];
                } else if (!empty($row['data_pubblicazione'])) {
                    $timestamp = strtotime($row['data_pubblicazione']);
                    if ($timestamp !== false) {
                        $row['anno_pubblicazione_formatted'] = date('Y', $timestamp);
                    }
                }

                // Create genre display string
                $genreDisplay = [];
                if (!empty($row['genere_nome'])) {
                    $genreDisplay[] = $row['genere_nome'];
                }
                if (!empty($row['sottogenere_nome'])) {
                    $genreDisplay[] = $row['sottogenere_nome'];
                }
                $row['genere_display'] = implode(' / ', $genreDisplay);

                // Use the already formatted position
                $row['posizione_display'] = $row['collocazione'] !== ''
                    ? $row['collocazione']
                    : $row['posizione_scaffale'];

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
        AppLog::debug('libri.list.result', ['total' => $total, 'filtered' => $filtered, 'rows' => count($data)]);
        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * The ORDER BY of the books list, from the DataTables sort request.
     *
     * The list asks by column NAME: a column the user hides in the column menu
     * (#558) leaves the table, and from then on a position no longer says
     * which column it is. A request without names (an older page still open,
     * or another caller) keeps the positions of the original nine columns.
     * Anything unknown sorts by title. The direction is ASC unless the request
     * says DESC, so nothing from the request reaches the SQL as text.
     *
     * @param array<string, mixed> $q
     */
    public static function orderByClause(array $q): string
    {
        $order = is_array($q['order'] ?? null) ? ($q['order'][0] ?? null) : null;
        $order = is_array($order) ? $order : [];
        $dir = (isset($order['dir']) && is_string($order['dir']) && strtoupper(trim($order['dir'])) === 'DESC') ? 'DESC' : 'ASC';

        $name = '';
        // DataTables sends order[0][name] even when the column has no name, as
        // an empty string: only a non-empty one decides, so a page opened
        // before the columns had names still sorts by the position it clicked.
        if (isset($order['name']) && is_string($order['name']) && $order['name'] !== '') {
            $name = $order['name'];
        } elseif (isset($order['column']) && is_numeric($order['column'])) {
            $column = (int) $order['column'];
            $columns = is_array($q['columns'] ?? null) ? $q['columns'] : [];
            $sent = $columns[$column]['name'] ?? '';
            $name = is_string($sent) && $sent !== ''
                ? $sent
                : ([4 => 'title', 5 => 'genre', 6 => 'position', 7 => 'year'][$column] ?? '');
        }

        return match ($name) {
            'genre' => "g.nome {$dir}",
            // The position sorts by shelf, level and place, each in the same direction.
            'position' => "s.codice {$dir}, m.numero_livello {$dir}, COALESCE(l.posizione_progressiva, p.ordine) {$dir}",
            'year' => "l.anno_pubblicazione {$dir}",
            'copies' => "l.copie_disponibili {$dir}, l.copie_totali {$dir}",
            // Books without a series go last whatever the direction; inside a
            // series, number 2 comes before number 10.
            'series' => "(l.collana IS NULL OR l.collana = '') ASC, l.collana {$dir}, "
                . "CAST(l.numero_serie AS UNSIGNED) {$dir}, l.numero_serie {$dir}",
            default => "l.titolo {$dir}",
        };
    }

    /**
     * Readers (standard/premium) browse the catalogue proper, exactly like the
     * other reader-facing browse paths: wanted titles stay out. Staff keep the
     * full list they already see in the admin.
     */
    private function readerBrowsePredicate(mysqli $db): string
    {
        $role = (string) ($_SESSION['user']['tipo_utente'] ?? '');
        if (in_array($role, ['admin', 'staff'], true)) {
            return '1=1';
        }
        return \App\Support\BookVisibility::catalogue($db, 'l');
    }

    public function getByAuthor(Request $request, Response $response, mysqli $db, int $authorId): Response
    {
        $sql = "SELECT l.id, l.titolo, l.isbn10, l.isbn13, l.data_acquisizione, l.stato,
                       e.nome AS editore_nome,
                       (
                         SELECT GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . " SEPARATOR ', ')
                         FROM libri_autori la
                         JOIN autori a ON la.autore_id = a.id
                         WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
                       ) AS autori
                FROM libri l
                LEFT JOIN editori e ON l.editore_id = e.id
                INNER JOIN libri_autori la ON l.id = la.libro_id
                WHERE la.autore_id = ? AND l.deleted_at IS NULL
                  AND " . $this->readerBrowsePredicate($db) . "
                GROUP BY l.id
                ORDER BY l.titolo ASC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $authorId);
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        while ($row = $res->fetch_assoc()) {
            // Decode HTML entities
            $row['titolo'] = HtmlHelper::decode($row['titolo'] ?? '');
            $row['editore_nome'] = HtmlHelper::decode($row['editore_nome'] ?? '');
            $row['autori'] = HtmlHelper::decode($row['autori'] ?? '');
            $data[] = $row;
        }

        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function getByPublisher(Request $request, Response $response, mysqli $db, int $publisherId): Response
    {
        $hasJunction = \App\Support\SchemaInfo::hasLibriEditori($db);
        $exists = $hasJunction
            ? " OR EXISTS (SELECT 1 FROM libri_editori le WHERE le.libro_id = l.id AND le.editore_id = ?)"
            : "";
        $sql = "SELECT l.id, l.titolo, l.isbn10, l.isbn13, l.data_acquisizione, l.stato,
                       (
                         SELECT GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . " SEPARATOR ', ')
                         FROM libri_autori la
                         JOIN autori a ON la.autore_id = a.id
                         WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
                       ) AS autori
                FROM libri l
                WHERE (l.editore_id = ?{$exists})
                      AND l.deleted_at IS NULL
                      AND " . $this->readerBrowsePredicate($db) . "
                ORDER BY l.titolo ASC";
        $stmt = $db->prepare($sql);
        if ($hasJunction) {
            $stmt->bind_param('ii', $publisherId, $publisherId);
        } else {
            $stmt->bind_param('i', $publisherId);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        while ($row = $res->fetch_assoc()) {
            // Decode HTML entities
            $row['titolo'] = HtmlHelper::decode($row['titolo'] ?? '');
            $row['autori'] = HtmlHelper::decode($row['autori'] ?? '');
            $data[] = $row;
        }

        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private ?array $colCache = null;
    private function hasColumn(mysqli $db, string $name): bool
    {
        if ($this->colCache === null) {
            $this->colCache = [];
            $stmt = $db->prepare('SHOW COLUMNS FROM libri');
            if ($stmt) {
                $stmt->execute();
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $this->colCache[$r['Field']] = true;
                }
                $stmt->close();
            }
        }
        return isset($this->colCache[$name]);
    }

    /**
     * Get books by genre for carousel display
     */
    public function byGenre(Request $request, Response $response, mysqli $db): Response
    {
        $genreId = (int) ($request->getQueryParams()['genre_id'] ?? 0);
        // At least one: a negative LIMIT is a SQL error, not an empty page.
        $limit = max(1, min(20, (int) ($request->getQueryParams()['limit'] ?? 15)));

        if ($genreId <= 0) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('ID genere non valido')
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Query per ottenere libri del genere
        $authorLabelExpr = $this->hasTableColumn($db, 'autori', 'cognome')
            ? "TRIM(CONCAT(a.nome, ' ', COALESCE(a.cognome, '')))"
            : \App\Support\AuthorName::displaySql('a');
        $sql = "
            SELECT
                l.id,
                l.titolo,
                l.sottotitolo,
                l.copertina_url,
                l.anno_pubblicazione,
                l.stato,
                GROUP_CONCAT(DISTINCT {$authorLabelExpr} SEPARATOR ', ') AS autori
            FROM libri l
            LEFT JOIN libri_autori la ON l.id = la.libro_id AND la.ruolo IN ('principale','co-autore')
            LEFT JOIN autori a ON la.autore_id = a.id
            WHERE l.genere_id = ? AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
            GROUP BY l.id
            ORDER BY l.created_at DESC
            LIMIT ?
        ";

        $stmt = $db->prepare($sql);
        $stmt->bind_param('ii', $genreId, $limit);
        $stmt->execute();
        $result = $stmt->get_result();

        $books = [];
        while ($row = $result->fetch_assoc()) {
            $books[] = [
                'id' => (int) $row['id'],
                'titolo' => $row['titolo'],
                'sottotitolo' => $row['sottotitolo'],
                'copertina_url' => $row['copertina_url'],
                'anno_pubblicazione' => $row['anno_pubblicazione'],
                'stato' => $row['stato'],
                'autori' => $row['autori']
            ];
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'books' => $books,
            'count' => count($books)
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Compatibility endpoint retained for older admin clients.
     *
     * Book status is derived from physical copies, loans and reservations. It
     * must never be accepted as a user-authored field: fabricating "prestato" or
     * "prenotato" would create no matching commitment, while marking a title
     * "perso"/"danneggiato" would leave its actual copies lendable.
     */
    public function bulkStatus(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware
        $response->getBody()->write(json_encode([
            'success' => false,
            'code' => 'derived_book_state',
            'error' => __('Lo stato del libro è calcolato automaticamente. Modifica lo stato delle singole copie dalla scheda del libro.')
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(409)->withHeader('Content-Type', 'application/json');
    }

    /**
     * Bulk delete multiple books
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
                'error' => __('Nessun libro selezionato')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Filter and sanitize IDs
        $cleanIds = array_filter(array_map('intval', $ids), fn($id) => $id > 0);
        if (empty($cleanIds)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('ID libri non validi')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        $cleanIds = array_values(array_unique($cleanIds));
        sort($cleanIds);
        $in = implode(',', $cleanIds);

        // The check and the archive run under the locks of the titles, taken
        // in id order: a loan or a reservation being created for one of them
        // waits on the same row, so it either blocks this delete or finds the
        // title gone. The rule itself is the single delete's.
        $snapshots = [];
        $blocking = [];
        $affected = 0;
        $db->begin_transaction();
        try {
            $lock = $db->prepare("SELECT id FROM libri WHERE id IN ({$in}) AND deleted_at IS NULL ORDER BY id FOR UPDATE");
            $lock->execute();
            $liveIds = array_map(static fn (array $row): int => (int) $row[0], $lock->get_result()->fetch_all(MYSQLI_NUM));
            $lock->close();

            // Only the titles still live: one archived by an earlier delete
            // may still carry a commitment, and it must not refuse the others.
            $blocking = \App\Support\DataIntegrity::booksBlockingDeletion($db, $liveIds, true);
            if ($blocking === [] && $liveIds !== []) {
                foreach ($liveIds as $liveId) {
                    $snapshots[$liveId] = \App\Support\ActivityLog::loadBookSnapshot($db, $liveId);
                }
                // Soft-delete: set deleted_at and nullify unique-indexed columns
                // to avoid unique constraint violations on future inserts.
                // Related records are kept for history/integrity (same as single delete).
                $stmt = $db->prepare('UPDATE libri SET deleted_at = NOW(), isbn10 = NULL, isbn13 = NULL, ean = NULL, scaffale_id = NULL, mensola_id = NULL, posizione_id = NULL, posizione_progressiva = NULL, collocazione = NULL WHERE id IN (' . implode(',', $liveIds) . ') AND deleted_at IS NULL');
                $stmt->execute();
                $affected = $stmt->affected_rows;
                $stmt->close();
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            AppLog::error('libri.bulk_delete.failed', ['error' => $e->getMessage()]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore interno del database')
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        if ($blocking !== []) {
            // Name the titles: "some books" leaves the operator to open a
            // whole selection one by one to find them.
            $titles = [];
            $listed = [];
            foreach ($blocking as $blockingId => $blockingTitle) {
                $listed[] = ['id' => $blockingId, 'title' => $blockingTitle];
                $titles[] = '«' . ($blockingTitle !== '' ? $blockingTitle : '#' . $blockingId) . '»';
            }
            $shown = array_slice($titles, 0, 10);
            $names = implode(', ', $shown) . (count($titles) > count($shown) ? ' (+' . (count($titles) - count($shown)) . ')' : '');
            $response->getBody()->write(json_encode([
                'success' => false,
                'code' => 'books_in_use',
                'blocking' => $listed,
                'error' => sprintf(__('Impossibile eliminare: questi libri hanno prestiti o prenotazioni attive: %s'), $names)
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        if ($affected > 0) {
            ContentCache::booksChanged();
            // Same activity event as the single delete, one per title.
            foreach ($snapshots as $deletedId => $snapshot) {
                \App\Support\ActivityLog::recordBookEvent(
                    $db,
                    $deletedId,
                    'cancellazione',
                    'edit',
                    'book.deleted',
                    $snapshot,
                    [],
                    bookTitle: (string) ($snapshot['titolo'] ?? ''),
                    source: 'manual'
                );
            }
        }

        AppLog::info('libri.bulk_delete', ['ids' => $cleanIds, 'affected' => $affected]);

        $response->getBody()->write(json_encode([
            'success' => true,
            'affected' => $affected,
            'message' => sprintf(__('%d libri eliminati'), $affected)
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Set one field on the selected books (issue #380).
     *
     * Same authorisation as editing a book one at a time — this is that same
     * operation repeated, not a new privilege. All the semantics live in
     * {@see \App\Support\BulkFieldEditor}; here we only read the request and
     * turn its two exception types into the two answers the UI needs: 400 for
     * something the operator can fix, 500 for a database failure.
     */
    public function bulkEdit(Request $request, Response $response, mysqli $db): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || $body === []) {
            $decoded = json_decode((string) $request->getBody(), true);
            $body = is_array($decoded) ? $decoded : [];
        }

        // CSRF validated by CsrfMiddleware

        $ids = $body['ids'] ?? [];
        if (!is_array($ids) || $ids === []) {
            return $this->bulkEditError($response, __('Nessun libro selezionato'), 400);
        }

        $field = is_string($body['field'] ?? null) ? $body['field'] : '';
        $mode = is_string($body['mode'] ?? null) ? $body['mode'] : '';
        // A picker submits an id, a free-text box a name: both arrive as a
        // string and BulkFieldEditor decides what the field accepts.
        $value = is_scalar($body['value'] ?? null) ? (string) $body['value'] : '';

        try {
            $result = \App\Support\BulkFieldEditor::apply(
                $db,
                array_values($ids),
                $field,
                $value,
                $mode,
                isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null
            );
        } catch (\InvalidArgumentException $e) {
            return $this->bulkEditError($response, $e->getMessage(), 400);
        } catch (\Throwable $e) {
            AppLog::error('libri.bulk_edit.failed', [
                'field' => $field,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);
            return $this->bulkEditError($response, __('Errore interno del database'), 500);
        }

        AppLog::info('libri.bulk_edit', [
            'field' => $result['field'],
            'mode' => $result['mode'],
            'changed' => $result['changed'],
            'unchanged' => $result['unchanged'],
            'missing' => $result['missing'],
        ]);

        // "Unchanged" is a real outcome, not a failure: the value was already
        // there, or ADD found a genre already set. Say so instead of claiming
        // an update that did not happen.
        $message = sprintf(__('%d libri aggiornati'), $result['changed']);
        if ($result['unchanged'] > 0) {
            $message .= ' · ' . sprintf(__('%d già a posto'), $result['unchanged']);
        }
        if ($result['missing'] > 0) {
            $message .= ' · ' . sprintf(__('%d non più disponibili'), $result['missing']);
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'changed' => $result['changed'],
            'unchanged' => $result['unchanged'],
            'missing' => $result['missing'],
            'created' => $result['created'],
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function bulkEditError(Response $response, string $error, int $status): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => $error,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    private array $tableColCache = [];
    private function hasTableColumn(mysqli $db, string $table, string $name): bool
    {
        // Whitelist di tabelle valide per prevenire SQL injection
        $validTables = [
            'libri',
            'autori',
            'libri_autori',
            'editori',
            'generi',
            'utenti',
            'prestiti',
            'prenotazioni',
            'posizioni',
            'scaffali',
            'mensole'
        ];

        if (!in_array($table, $validTables, true)) {
            AppLog::warning('hasTableColumn.invalid_table', ['table' => $table]);
            return false;
        }

        if (!isset($this->tableColCache[$table])) {
            $this->tableColCache[$table] = [];
            // Usa query safe con INFORMATION_SCHEMA
            $stmt = $db->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            if ($stmt) {
                $stmt->bind_param('s', $table);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $this->tableColCache[$table][$r['COLUMN_NAME']] = true;
                }
                $stmt->close();
            }
        }
        return isset($this->tableColCache[$table][$name]);
    }
}
