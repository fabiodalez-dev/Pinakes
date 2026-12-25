<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\BookRepository;
use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class PublicApiController
{
    /**
     * Search books by EAN, ISBN-13, ISBN-10, or Author
     *
     * Query parameters:
     * - ean: Search by EAN code
     * - isbn13: Search by ISBN-13
     * - isbn10: Search by ISBN-10
     * - author: Search by author name (partial match)
     *
     * Returns complete book data including author, publisher, loan status, reviews, etc.
     */
    public function searchBooks(Request $request, Response $response, mysqli $db): Response
    {
        $queryParams = $request->getQueryParams();

        $ean = isset($queryParams['ean']) ? trim((string)$queryParams['ean']) : null;
        $isbn13 = isset($queryParams['isbn13']) ? trim((string)$queryParams['isbn13']) : null;
        $isbn10 = isset($queryParams['isbn10']) ? trim((string)$queryParams['isbn10']) : null;
        $author = isset($queryParams['author']) ? trim((string)$queryParams['author']) : null;

        // Validate that at least one parameter is provided
        if ($ean === null && $isbn13 === null && $isbn10 === null && $author === null) {
            return $this->jsonError(__('At least one search parameter is required (ean, isbn13, isbn10, or author)'), 400, $response);
        }

        try {
            $books = $this->findBooks($db, $ean, $isbn13, $isbn10, $author);

            // Get API key data from request attributes (set by middleware)
            $apiKeyData = $request->getAttribute('api_key_data');

            return $this->jsonSuccess([
                'results' => $books,
                'count' => count($books),
                'api_key_name' => $apiKeyData['name'] ?? 'Unknown'
            ], $response);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Public API error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return $this->jsonError(__('Internal server error'), 500, $response);
        }
    }

    /**
     * Find books based on search criteria
     */
    private function findBooks(mysqli $db, ?string $ean, ?string $isbn13, ?string $isbn10, ?string $author): array
    {
        $conditions = [];
        $params = [];
        $types = '';

        // Build WHERE conditions
        if ($ean !== null && $ean !== '') {
            $conditions[] = 'l.ean = ?';
            $params[] = $ean;
            $types .= 's';
        }

        if ($isbn13 !== null && $isbn13 !== '') {
            $conditions[] = 'l.isbn13 = ?';
            $params[] = $isbn13;
            $types .= 's';
        }

        if ($isbn10 !== null && $isbn10 !== '') {
            $conditions[] = 'l.isbn10 = ?';
            $params[] = $isbn10;
            $types .= 's';
        }

        // The answer is a list: a code that is the ISBN of a multi-volume set
        // returns its volumes, each with the code in isbn_set (#427).
        if (\App\Support\SharedIsbn::available($db)) {
            $setCodes = array_values(array_unique(array_filter(array_map(\App\Support\SharedIsbn::canonical(...), [$ean, $isbn13, $isbn10]))));
            if ($setCodes !== []) {
                $conditions[] = 'l.isbn_set IN (' . implode(',', array_fill(0, count($setCodes), '?')) . ')';
                array_push($params, ...$setCodes);
                $types .= str_repeat('s', count($setCodes));
            }
        }

        // Quoted value = exact spelling, accents included (#501).
        $authorCond = ($author !== null && $author !== '')
            ? \App\Support\ExactSearch::filterCondition(['a.nome', 'a.pseudonimo'], $author)
            : null;
        if ($authorCond !== null) {
            $conditions[] = 'EXISTS (
                SELECT 1 FROM libri_autori la
                JOIN autori a ON la.autore_id = a.id
                WHERE la.libro_id = l.id
                AND la.ruolo IN (\'principale\', \'co-autore\')
                AND ' . $authorCond['sql'] . '
            )';
            array_push($params, ...$authorCond['params']);
            $types .= $authorCond['types'];
        }

        if (empty($conditions)) {
            return [];
        }

        $whereClause = '(' . implode(' OR ', $conditions) . ') AND l.deleted_at IS NULL AND ' . \App\Support\BookVisibility::catalogue($db, 'l');

        // Main query to get books with all related data.
        // CI-SOFT-DELETE-EXEMPT: $whereClause above unconditionally ends with l.deleted_at IS NULL.
        $sql = "
            SELECT
                l.id,
                l.titolo,
                l.sottotitolo,
                l.isbn10,
                l.isbn13,
                l.ean,
                " . \App\Support\SharedIsbn::select($db) . ",
                l.issn,
                l.data_acquisizione,
                l.data_pubblicazione,
                l.tipo_acquisizione,
                l.copertina_url,
                l.descrizione,
                l.parole_chiave,
                l.formato,
                l.tipo_media,
                l.peso,
                l.dimensioni,
                l.prezzo,
                l.numero_pagine,
                l.traduttore,
                l.illustratore,
                l.curatore,
                l.collana,
                l.numero_serie,
                l.copie_totali,
                l.copie_disponibili,
                l.numero_inventario,
                l.classificazione_dewey,
                l.file_url,
                l.audio_url,
                l.collocazione,
                l.stato,
                l.created_at,
                l.updated_at,
                e.id AS editore_id,
                e.nome AS editore_nome,
                e.indirizzo AS editore_indirizzo,
                e.sito_web AS editore_sito_web,
                g.id AS genere_id,
                g.nome AS genere_nome,
                g.parent_id AS genere_parent_id,
                gp.nome AS genere_parent_nome
            FROM libri l
            LEFT JOIN editori e ON l.editore_id = e.id
            LEFT JOIN generi g ON l.genere_id = g.id
            LEFT JOIN generi gp ON g.parent_id = gp.id
            WHERE {$whereClause}
            LIMIT 50
        ";

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('Failed to prepare statement: ' . $db->error);
        }

        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }

        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        $bookIds = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
            $bookIds[] = (int) $row['id'];
        }
        $stmt->close();

        if ($bookIds === []) {
            return [];
        }

        // Everything related to the page of books is loaded in one statement
        // per collection, whatever the number of books. Asking per book meant
        // about five statements each — up to 251 for one request, the table
        // probe for `recensioni` included once per book.
        $authorsByBook = $this->getAuthorsForBooks($db, $bookIds);
        $loanByBook = $this->getLoanStatusForBooks($db, $bookIds);
        $reviewsByBook = $this->getReviewsForBooks($db, $bookIds);
        $reservationsByBook = $this->getReservationsCountForBooks($db, $bookIds);

        $books = [];
        foreach ($rows as $row) {
            $bookId = (int)$row['id'];
            $authors = $authorsByBook[$bookId] ?? [];
            $loanStatus = $loanByBook[$bookId] ?? null;
            $reviews = $reviewsByBook[$bookId] ?? [];
            $reservationsCount = $reservationsByBook[$bookId] ?? 0;

            $books[] = [
                'id' => $bookId,
                'titolo' => $row['titolo'],
                'sottotitolo' => $row['sottotitolo'],
                'isbn10' => $row['isbn10'],
                'isbn13' => $row['isbn13'],
                'ean' => $row['ean'],
                'issn' => $row['issn'],
                'data_acquisizione' => $row['data_acquisizione'],
                'data_pubblicazione' => $row['data_pubblicazione'],
                'tipo_acquisizione' => $row['tipo_acquisizione'],
                'copertina_url' => $row['copertina_url'],
                'descrizione' => $row['descrizione'],
                'parole_chiave' => $row['parole_chiave'],
                'formato' => $row['formato'],
                'tipo_media' => $row['tipo_media'] ?? 'libro',
                'peso' => $row['peso'] !== null ? (float)$row['peso'] : null,
                'dimensioni' => $row['dimensioni'],
                'prezzo' => $row['prezzo'] !== null ? (float)$row['prezzo'] : null,
                'numero_pagine' => $row['numero_pagine'] !== null ? (int)$row['numero_pagine'] : null,
                'traduttore' => $row['traduttore'],
                'illustratore' => $row['illustratore'],
                'curatore' => $row['curatore'],
                'collana' => $row['collana'],
                'numero_serie' => $row['numero_serie'],
                'copie_totali' => (int)$row['copie_totali'],
                'copie_disponibili' => (int)$row['copie_disponibili'],
                'numero_inventario' => $row['numero_inventario'],
                'classificazione_dewey' => $row['classificazione_dewey'],
                // note_varie is deliberately absent: internal notes are shown only on
                // the admin book page, never to an API-key holder.
                // Only files anyone may open (issue #480): the API key names no reader. A link
                // to another site follows its attachment's visibility on this record.
                'file_url' => \App\Support\DigitalAccess::anonymousUrl($row['file_url'], $db, $bookId, true),
                'audio_url' => \App\Support\DigitalAccess::anonymousUrl($row['audio_url'], $db, $bookId, true),
                'collocazione' => $row['collocazione'],
                'stato' => $row['stato'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'editore' => $row['editore_id'] !== null ? [
                    'id' => (int)$row['editore_id'],
                    'nome' => $row['editore_nome'],
                    'indirizzo' => $row['editore_indirizzo'],
                    'sito_web' => $row['editore_sito_web']
                ] : null,
                'genere' => $row['genere_id'] !== null ? [
                    'id' => (int)$row['genere_id'],
                    'nome' => $row['genere_nome'],
                    'parent_id' => $row['genere_parent_id'] !== null ? (int)$row['genere_parent_id'] : null,
                    'parent_nome' => $row['genere_parent_nome']
                ] : null,
                'autori' => $authors,
                'prestito' => $loanStatus,
                'recensioni' => $reviews,
                'prenotazioni_attive' => $reservationsCount
                // Only on a volume of a multi-volume set (#427): every other answer keeps its keys.
            ] + ($row['isbn_set'] !== null ? ['isbn_set' => $row['isbn_set']] : []);
        }

        return $books;
    }

    /**
     * `?, ?, …` and the matching bind types for a list of book ids.
     *
     * @param list<int> $bookIds
     * @return array{0: string, 1: string}
     */
    private function idList(array $bookIds): array
    {
        return [implode(',', array_fill(0, count($bookIds), '?')), str_repeat('i', count($bookIds))];
    }

    /**
     * Authors of every book of the page, in the order one book's authors were
     * always returned: by role, then credit order, then name.
     *
     * @param list<int> $bookIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function getAuthorsForBooks(mysqli $db, array $bookIds): array
    {
        [$marks, $types] = $this->idList($bookIds);
        $sql = "
            SELECT la.libro_id, a.id, a.nome, a.pseudonimo, a.biografia, a.data_nascita, a.data_morte,
                   a.`nazionalità` AS nazionalita, la.ruolo
            FROM libri_autori la
            JOIN autori a ON la.autore_id = a.id
            WHERE la.libro_id IN ({$marks})
            ORDER BY la.libro_id, CASE la.ruolo
                WHEN 'principale' THEN 1 WHEN 'co-autore' THEN 2
                WHEN 'traduttore' THEN 3 WHEN 'illustratore' THEN 4
                WHEN 'curatore' THEN 5 WHEN 'colorista' THEN 6 ELSE 7 END,
                la.ordine_credito, a.nome
        ";

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$bookIds);
        $stmt->execute();
        $result = $stmt->get_result();

        $byBook = [];
        while ($row = $result->fetch_assoc()) {
            $byBook[(int) $row['libro_id']][] = [
                'id' => (int)$row['id'],
                'nome' => $row['nome'],
                'display_name' => \App\Support\AuthorName::display($row),
                'pseudonimo' => $row['pseudonimo'],
                'ruolo' => $row['ruolo'],
                'biografia' => $row['biografia'],
                'data_nascita' => $row['data_nascita'],
                'data_morte' => $row['data_morte'],
                'nazionalita' => $row['nazionalita']
            ];
        }

        $stmt->close();

        return $byBook;
    }

    /**
     * The current loan of every book of the page: the latest active one.
     *
     * @param list<int> $bookIds
     * @return array<int, array<string, mixed>>
     */
    private function getLoanStatusForBooks(mysqli $db, array $bookIds): array
    {
        [$marks, $types] = $this->idList($bookIds);
        // Public payload: expose only availability / due-date, never the
        // borrower's identity. This endpoint is reachable by any API key
        // holder, so returning the patron's name/email would leak PII
        // (CWE-863). The JOIN on utenti is therefore intentionally dropped.
        $sql = "
            SELECT
                p.libro_id,
                p.id,
                p.data_prestito,
                p.data_scadenza,
                p.data_restituzione,
                p.stato,
                p.attivo
            FROM prestiti p
            WHERE p.libro_id IN ({$marks}) AND p.attivo = 1
            ORDER BY p.libro_id, p.data_prestito DESC, p.id DESC
        ";

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$bookIds);
        $stmt->execute();
        $result = $stmt->get_result();

        $byBook = [];
        while ($row = $result->fetch_assoc()) {
            $bookId = (int) $row['libro_id'];
            if (isset($byBook[$bookId])) {
                continue; // only the latest active loan of each book
            }
            $byBook[$bookId] = [
                'id' => (int)$row['id'],
                'data_prestito' => $row['data_prestito'],
                'data_scadenza' => $row['data_scadenza'],
                'data_restituzione' => $row['data_restituzione'],
                'stato' => $row['stato'],
                'attivo' => (bool)$row['attivo']
            ];
        }
        $stmt->close();

        return $byBook;
    }

    /**
     * Approved reviews of every book of the page, newest first.
     *
     * @param list<int> $bookIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function getReviewsForBooks(mysqli $db, array $bookIds): array
    {
        // The table belongs to an optional feature: probed once per request.
        if (!\App\Support\SchemaInfo::hasTable($db, 'recensioni')) {
            return [];
        }

        [$marks, $types] = $this->idList($bookIds);
        $sql = "
            SELECT
                r.libro_id,
                r.id,
                r.stelle,
                r.titolo AS titolo_recensione,
                r.descrizione,
                r.created_at,
                u.nome AS utente_nome,
                u.cognome AS utente_cognome
            FROM recensioni r
            JOIN utenti u ON r.utente_id = u.id
            WHERE r.libro_id IN ({$marks}) AND r.stato = 'approvata'
            ORDER BY r.libro_id, r.created_at DESC
        ";

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$bookIds);
        $stmt->execute();
        $result = $stmt->get_result();

        $byBook = [];
        while ($row = $result->fetch_assoc()) {
            $byBook[(int) $row['libro_id']][] = [
                'id' => (int)$row['id'],
                'stelle' => $row['stelle'] !== null ? (int)$row['stelle'] : null,
                'voto' => $row['stelle'] !== null ? (int)$row['stelle'] : null,
                'titolo' => $row['titolo_recensione'] ?? '',
                'descrizione' => $row['descrizione'] ?? '',
                'testo' => $row['descrizione'] ?? '',
                'created_at' => $row['created_at'],
                // The reviewer's display name is public on the book page; the
                // internal account id is not, so it is not handed to API-key
                // holders either.
                'utente' => [
                    'nome' => $row['utente_nome'],
                    'cognome' => $row['utente_cognome']
                ]
            ];
        }

        $stmt->close();

        return $byBook;
    }

    /**
     * Active reservations of every book of the page.
     *
     * @param list<int> $bookIds
     * @return array<int, int>
     */
    private function getReservationsCountForBooks(mysqli $db, array $bookIds): array
    {
        [$marks, $types] = $this->idList($bookIds);
        $sql = "SELECT libro_id, COUNT(*) as count FROM prenotazioni WHERE libro_id IN ({$marks}) AND stato = 'attiva' GROUP BY libro_id";

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$bookIds);
        $stmt->execute();
        $result = $stmt->get_result();

        $byBook = [];
        while ($row = $result->fetch_assoc()) {
            $byBook[(int) $row['libro_id']] = (int) $row['count'];
        }
        $stmt->close();

        return $byBook;
    }

    /**
     * Return JSON success response
     */
    private function jsonSuccess(array $data, Response $response): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus(200);
    }

    /**
     * Return JSON error response
     */
    private function jsonError(string $message, int $statusCode, Response $response): Response
    {
        $response->getBody()->write(json_encode([
            'error' => $message,
            'status' => $statusCode
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($statusCode);
    }
}
