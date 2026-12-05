<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\RouteTranslator;
use App\Support\NotificationService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UserWishlistController
{
    public function page(Request $request, Response $response, mysqli $db, mixed $container = null): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withHeader('Location', RouteTranslator::route('login'))->withStatus(302);
        }
        $uid = (int) $user['id'];
        // A favourite is HIDDEN, never deleted, while the book is flagged as a
        // request: manage('received') clears the flag when the donation arrives,
        // and the entry — plus its availability notification — must come back.
        // The main author (a translator or editor is never shown as one): shown on the card, and what book_url() needs for the
        // canonical /author/title/id address (without it the slug fell back to "autore").
        $sql = "SELECT l.id, l.titolo, l.copertina_url, l.copie_disponibili, e.nome AS editore,
                       (SELECT a.nome FROM libri_autori la JOIN autori a ON a.id = la.autore_id
                         WHERE la.libro_id = l.id AND la.ruolo IN ('principale','co-autore')
                         ORDER BY la.ruolo = 'principale' DESC, la.ordine_credito IS NULL, la.ordine_credito, a.id
                         LIMIT 1) AS autore
                FROM wishlist w JOIN libri l ON l.id=w.libro_id LEFT JOIN editori e ON e.id = l.editore_id
                WHERE w.utente_id=? AND l.deleted_at IS NULL
                  AND " . \App\Support\BookVisibility::catalogue($db, 'l') . "
                ORDER BY w.id DESC";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $items = [];
        while ($r = $res->fetch_assoc()) {
            $items[] = $r;
        }
        $stmt->close();

        // Enhance items with actual availability check and next availability date
        $notificationService = new NotificationService($db);
        foreach ($items as &$item) {
            $bookId = (int) $item['id'];
            // Check actual physical copy availability (considering reservations and loans)
            $item['has_actual_copy'] = $notificationService->hasActualAvailableCopy($bookId);
            // Get next availability date if not currently available
            if (!$item['has_actual_copy']) {
                $item['next_available'] = $notificationService->getNextAvailabilityDate($bookId);
            } else {
                $item['next_available'] = null;
            }
        }
        unset($item);

        $title = __('I miei preferiti') . ' - ' . __('Biblioteca');
        ob_start();
        require __DIR__ . '/../Views/profile/wishlist.php';
        $content = ob_get_clean();
        // The layout goes into the response body, not straight to the client:
        // echoed, the page left before the global middlewares could put the
        // Content-Security-Policy and the security headers on the response.
        ob_start();
        require __DIR__ . '/../Views/frontend/layout.php';
        $response->getBody()->write((string) ob_get_clean());
        return $response;
    }
    public function status(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            $response->getBody()->write(json_encode(['favorite' => false]));
            return $response->withHeader('Content-Type', 'application/json');
        }
        $q = $request->getQueryParams();
        $libroId = (int) ($q['libro_id'] ?? 0);
        $fav = false;
        if ($libroId > 0) {
            // Same predicate as the listing, so the heart icon can never
            // disagree with what the list shows.
            $stmt = $db->prepare('SELECT 1 FROM wishlist w
                JOIN libri l ON l.id = w.libro_id AND l.deleted_at IS NULL
                    AND ' . \App\Support\BookVisibility::catalogue($db, 'l') . '
                WHERE w.utente_id = ? AND w.libro_id = ? LIMIT 1');
            $uid = (int) $user['id'];
            $stmt->bind_param('ii', $uid, $libroId);
            $stmt->execute();
            $fav = (bool) $stmt->get_result()->num_rows;
            $stmt->close();
        }
        $response->getBody()->write(json_encode(['favorite' => $fav]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function toggle(Request $request, Response $response, mysqli $db): Response
    {
        $user = $_SESSION['user'] ?? null;
        if (!$user || empty($user['id'])) {
            return $response->withStatus(401);
        }
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $libroId = (int) ($data['libro_id'] ?? 0);
        if ($libroId <= 0) {
            return $response->withStatus(422);
        }
        $uid = (int) $user['id'];

        // SECURITY: Fix race condition using atomic DELETE + affected_rows check
        // First attempt to delete - if affected_rows > 0, item existed and was removed
        //
        // The DELETE refuses exactly one case: a live book currently flagged as
        // a request. status() and list() hide that favourite, so the heart
        // renders empty and the reader's intent when clicking it is ADD — while
        // an unscoped DELETE would read the very same click as REMOVE and
        // destroy the hidden row for good. Skipping it means nothing is removed,
        // the insert path below runs, and that path answers "not found" for a
        // book the library does not hold: the click does nothing, and the
        // favourite comes back on its own once the donation arrives and the
        // flag clears.
        //
        // Every other row stays removable, a favourite pointing at a
        // soft-deleted book included: guarding on the book being live would
        // strand that row, because the insert path's existence check fails on
        // the same condition and the endpoint could only ever answer 404 for
        // it. Without the desiderata column delisted() is 0=1, so the guard
        // never blocks anything.
        //
        // The mobile twin at mobile-api ActionsController::removeWishlist()
        // deliberately stays unscoped: it is an explicit remove, not a toggle,
        // so deleting is what the caller asked for either way.
        $stmt = $db->prepare(
            'DELETE FROM wishlist
              WHERE utente_id = ? AND libro_id = ?
                AND NOT EXISTS (SELECT 1 FROM libri l
                                 WHERE l.id = ?
                                   AND l.deleted_at IS NULL
                                   AND ' . \App\Support\BookVisibility::delisted($db, 'l') . ')'
        );
        $stmt->bind_param('iii', $uid, $libroId, $libroId);
        $stmt->execute();
        $deleted = $stmt->affected_rows > 0;
        $stmt->close();

        if ($deleted) {
            // Item was removed
            $payload = ['favorite' => false];
        } else {
            // Validate book exists and is not soft-deleted before inserting.
            // A desiderata is a book the library does not own: its public page
            // 404s, so a favourite pointing at it would be a dead entry.
            $checkStmt = $db->prepare('SELECT id FROM libri WHERE id = ? AND deleted_at IS NULL AND ' . \App\Support\BookVisibility::catalogue($db));
            $checkStmt->bind_param('i', $libroId);
            $checkStmt->execute();
            $bookExists = $checkStmt->get_result()->num_rows > 0;
            $checkStmt->close();

            if (!$bookExists) {
                $response->getBody()->write(json_encode(['error' => true, 'message' => __('Libro non trovato')]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }

            // Item didn't exist, insert it (use IGNORE to handle concurrent inserts)
            $stmt = $db->prepare('INSERT IGNORE INTO wishlist (utente_id, libro_id) VALUES (?, ?)');
            $stmt->bind_param('ii', $uid, $libroId);
            $stmt->execute();
            $stmt->close();
            // Whether inserted or already existed (concurrent insert), it's now a favorite
            $payload = ['favorite' => true];
        }
        $response->getBody()->write(json_encode($payload));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
