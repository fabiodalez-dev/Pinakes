<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class UserDashboardController
{
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        $stats = [
            'libri' => 0,
            'prestiti_in_corso' => 0,
            'preferiti' => 0,
            'storico_prestiti' => 0
        ];
        
        $ultimiArrivi = [];
        $prestitiAttivi = [];

        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        try {
            // Get user stats
            
            // Count total books. This is a PATRON-facing figure, so it counts
            // holdings: a title the library is still looking for is not a book
            // a reader can come and borrow.
            $res = $db->query("SELECT COUNT(*) AS c FROM libri WHERE deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db));
            $stats['libri'] = (int)($res->fetch_assoc()['c'] ?? 0);
            
            // Count user active loans (exclude soft-deleted books)
            $stmt = $db->prepare("SELECT COUNT(*) AS c FROM prestiti p JOIN libri l ON p.libro_id = l.id WHERE p.utente_id = ? AND p.attivo = 1 AND p.stato IN ('in_corso','in_ritardo') AND l.deleted_at IS NULL");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $stats['prestiti_in_corso'] = (int)($res->fetch_assoc()['c'] ?? 0);
            $stmt->close();
            
            // Count user favorites (exclude soft-deleted books). Same
            // predicate as the wishlist page, or the badge says '3 preferiti'
            // over a list of 2 and reads as data loss.
            $stmt = $db->prepare("SELECT COUNT(*) AS c FROM wishlist w JOIN libri l ON w.libro_id = l.id WHERE w.utente_id = ? AND l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l'));
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $stats['preferiti'] = (int)($res->fetch_assoc()['c'] ?? 0);
            $stmt->close();
            
            // Count user loan history (exclude soft-deleted books) — includes
            // cancelled/expired loans, same predicate as the history list below.
            $stmt = $db->prepare("SELECT COUNT(*) AS c FROM prestiti p JOIN libri l ON p.libro_id = l.id WHERE p.utente_id = ? AND p.attivo = 0 AND p.stato IN ('restituito','perso','danneggiato','annullato','scaduto') AND l.deleted_at IS NULL");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $stats['storico_prestiti'] = (int)($res->fetch_assoc()['c'] ?? 0);
            $stmt->close();
            
            // Get recently added books (last 5)
            $stmt = $db->prepare("
                SELECT l.id, l.titolo, l.copertina_url,
                       (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::displaySql('a') . " ORDER BY la.ordine_credito SEPARATOR ', ')
                        FROM libri_autori la
                        JOIN autori a ON la.autore_id = a.id
                        WHERE la.libro_id = l.id
                          AND la.ruolo IN ('principale', 'co-autore')
                        LIMIT 3) AS autore,
                       l.copie_disponibili
                FROM libri l
                WHERE l.deleted_at IS NULL AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                ORDER BY l.created_at DESC
                LIMIT 5
            ");
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $ultimiArrivi[] = $row;
            }
            $stmt->close();
            
            // Get user active loans with book titles
            $stmt = $db->prepare("
                SELECT p.id, p.libro_id, p.copia_id, p.data_scadenza, p.stato,
                       l.titolo AS titolo_libro, l.copertina_url
                FROM prestiti p
                JOIN libri l ON p.libro_id = l.id
                WHERE p.utente_id = ? AND p.attivo = 1 AND p.stato IN ('in_corso','in_ritardo') AND l.deleted_at IS NULL
                ORDER BY p.data_scadenza ASC
                LIMIT 5
            ");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $prestitiAttivi[] = $row + \App\Support\LibraryCalendar::loanDates($db, $row);
            }
            $stmt->close();
            
        } catch (\Throwable $e) {
            error_log('UserDashboard error: ' . $e->getMessage());
        }

        $selectedBook = (int) filter_var($request->getQueryParams()['reading'] ?? 0, FILTER_VALIDATE_INT);
        $diary = new \App\Services\ReaderJournal($db, $userId);
        $journal = $diary->entries($selectedBook);
        $clubPositions = $diary->clubPositions($selectedBook);
        $readerItems = (new \App\Services\ReaderItems($db, $userId))->entries();
        $readerError = !empty($_SESSION['reader_item_error']);
        unset($_SESSION['reader_item_error']);
        $journalError = !empty($_SESSION['journal_error']);
        $journalUnsaved = (array) ($_SESSION['journal_unsaved'] ?? []);
        unset($_SESSION['journal_error'], $_SESSION['journal_unsaved']);

        // Render view
        ob_start();
        require __DIR__ . '/../Views/user_dashboard/index.php';
        $content = ob_get_clean();

        // Use frontend layout
        ob_start();
        $title = __('Dashboard') . ' - ' . __('Biblioteca');
        require __DIR__ . '/../Views/frontend/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response->withHeader('Cache-Control', 'private, no-store');
    }

    public function saveReaderItem(Request $request, Response $response, mysqli $db): Response
    {
        $items = new \App\Services\ReaderItems($db, (int) ($_SESSION['user']['id'] ?? 0));
        $_SESSION['reader_item_error'] = !$items->submit((array) $request->getParsedBody());
        return $response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Location', url(route_path('user_dashboard')) . '#reader-items')->withStatus(303);
    }

    public function saveReading(Request $request, Response $response, mysqli $db): Response
    {
        $params = (array) $request->getParsedBody();
        $reader = (int) ($_SESSION['user']['id'] ?? 0);
        $diary = new \App\Services\ReaderJournal($db, $reader);
        $saved = $diary->save($params);
        $id = (int) filter_var($params['book'] ?? 0, FILTER_VALIDATE_INT);
        $_SESSION['journal_error'] = !$saved;
        // The page is loaded again from the database: hand back what was typed.
        $note = is_string($params['note'] ?? null) ? trim($params['note']) : '';
        unset($_SESSION['journal_unsaved']);
        if (!$saved) {
            $_SESSION['journal_unsaved'] = ['book' => $id, 'conflict' => $diary->conflict, 'note' => mb_substr($note, 0, 20000)];
        }
        $url = url(route_path('user_dashboard')) . '?reading=' . $id . '#reader-journal';
        return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('Location', $url)->withStatus(303);
    }

    public function prenotazioni(Request $request, Response $response, mysqli $db, mixed $container = null): Response
    {
        // Verifica autenticazione
        if (empty($_SESSION['user']['id'])) {
            return $response
                ->withHeader('Location', \App\Support\RouteTranslator::route('login'))
                ->withStatus(302);
        }

        $userId = (int)$_SESSION['user']['id'];
        $pendingRequests = [];
        $activePrestiti = [];
        $items = [];
        $pastPrestiti = [];
        $myReviews = [];

        try {
            // Loan requests waiting for approval
            $stmt = $db->prepare("
                SELECT pr.id, pr.libro_id, pr.data_prestito, pr.data_scadenza, pr.stato, pr.created_at,
                       l.titolo, l.copertina_url
                FROM prestiti pr
                JOIN libri l ON l.id = pr.libro_id
                WHERE pr.utente_id = ? AND pr.stato = 'pendente' AND l.deleted_at IS NULL
                ORDER BY pr.created_at DESC
            ");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $pendingRequests[] = $row;
            }
            $stmt->close();

            // Active loans
            $stmt = $db->prepare("
                SELECT pr.id, pr.libro_id, pr.copia_id, pr.data_prestito, pr.data_scadenza, pr.stato, pr.pickup_deadline,
                       l.titolo, l.copertina_url,
                       EXISTS(SELECT 1 FROM recensioni r WHERE r.libro_id = pr.libro_id AND r.utente_id = ?) AS has_review
                FROM prestiti pr
                JOIN libri l ON l.id = pr.libro_id
                WHERE pr.utente_id = ? AND pr.attivo = 1 AND pr.stato IN ('in_corso', 'in_ritardo', 'da_ritirare', 'prenotato') AND l.deleted_at IS NULL
                ORDER BY pr.data_scadenza ASC
            ");
            $stmt->bind_param('ii', $userId, $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                // The last day to collect a ready loan, as the reader app shows it.
                $row['effective_pickup_deadline'] = $row['stato'] === 'da_ritirare'
                    ? \App\Support\LibraryCalendar::effectivePickupDeadline(
                        $db,
                        $row['pickup_deadline'] !== null ? (string) $row['pickup_deadline'] : null,
                        $row['data_scadenza'] !== null ? (string) $row['data_scadenza'] : null,
                        $row['copia_id'] !== null ? (int) $row['copia_id'] : null
                    )
                    : null;
                $activePrestiti[] = $row + \App\Support\LibraryCalendar::loanDates($db, $row);
            }
            $stmt->close();

            // Active reservations
            $stmt = $db->prepare("
                SELECT p.id, p.libro_id, p.data_prenotazione, p.data_scadenza_prenotazione, p.queue_position, p.stato,
                       l.titolo, l.copertina_url
                FROM prenotazioni p
                JOIN libri l ON l.id = p.libro_id
                WHERE p.utente_id = ? AND p.stato = 'attiva' AND l.deleted_at IS NULL
                ORDER BY p.data_prenotazione DESC
            ");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $items[] = $row;
            }
            $stmt->close();

            // Past loans (completed) — includes cancelled/expired loans, which have
            // no data_restituzione: order on the closing moment (updated_at) so a
            // recent cancellation doesn't sink to the bottom of the list.
            $stmt = $db->prepare("
                SELECT pr.id, pr.libro_id, pr.data_prestito, pr.data_restituzione, pr.stato,
                       l.titolo, l.copertina_url,
                       EXISTS(SELECT 1 FROM recensioni r WHERE r.libro_id = pr.libro_id AND r.utente_id = ?) AS has_review
                FROM prestiti pr
                JOIN libri l ON l.id = pr.libro_id
                WHERE pr.utente_id = ? AND pr.attivo = 0 AND pr.stato IN ('restituito','perso','danneggiato','annullato','scaduto') AND l.deleted_at IS NULL
                ORDER BY COALESCE(pr.data_restituzione, pr.updated_at) DESC, pr.data_prestito DESC
                LIMIT 50
            ");
            $stmt->bind_param('ii', $userId, $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $pastPrestiti[] = $row;
            }
            $stmt->close();

            // User reviews
            $stmt = $db->prepare("
                SELECT r.*, l.titolo AS libro_titolo, l.copertina_url AS libro_copertina
                FROM recensioni r
                JOIN libri l ON l.id = r.libro_id
                WHERE r.utente_id = ? AND l.deleted_at IS NULL
                ORDER BY r.created_at DESC
            ");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $myReviews[] = $row;
            }
            $stmt->close();

        } catch (\Throwable $e) {
            error_log('Prenotazioni error: ' . $e->getMessage());
        }

        // Balance and movements (plan §7): the reader's own ledger, plus the
        // fines accruing today on overdue loans (not written until the return).
        $ledgerBalanceCents = 0;
        $ledgerMovements = [];
        $ledgerAccrued = [];
        try {
            // Fines module off: no balance section at all (the rows stay).
            if (\App\Services\PatronLedger::active($db)) {
                $ledger = \App\Services\PatronLedger::forDb($db);
                $ledgerBalanceCents = $ledger->balanceCents($userId);
                $ledgerMovements = $ledger->movements($userId, 50);
                $ledgerAccrued = $ledger->accruedFines($userId);
            }
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Patron ledger unavailable on the loans page', ['error' => $e->getMessage()]);
        }

        // Render view
        ob_start();
        $title = __('Le Mie Prenotazioni') . ' - ' . __('Biblioteca');
        require __DIR__ . '/../Views/user_dashboard/prenotazioni.php';
        $content = ob_get_clean();

        // Use frontend layout
        ob_start();
        require __DIR__ . '/../Views/frontend/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }
}
