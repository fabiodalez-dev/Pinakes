<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\CuratedPaths;
use App\Support\Csrf;
use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CuratedPathsController
{
    public function manage(Request $request, Response $response, mysqli $db): Response
    {
        $paths = new CuratedPaths($db);
        $query = $request->getQueryParams();
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if ($request->getMethod() === 'POST') {
            $id = $paths->save((array) $request->getParsedBody());
            $response->getBody()->write(json_encode(['id' => $id]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus($id === null ? 422 : 200);
        }
        if (isset($query['q'])) {
            $items = $paths->search(is_string($query['q']) ? $query['q'] : '');
            $response->getBody()->write(json_encode($items, JSON_THROW_ON_ERROR | JSON_HEX_TAG));
            return $response->withHeader('Content-Type', 'application/json');
        }
        $id = (int) filter_var($query['id'] ?? 0, FILTER_VALIDATE_INT);
        $current = $id ? $paths->read($id, true) : null;
        if ($id && !$current) {
            return $response->withStatus(404);
        }
        $all = $paths->listing(true);
        $pageTitle = __('Percorsi tematici');
        $csrfToken = Csrf::ensureToken();
        ob_start();
        require __DIR__ . '/../Views/dashboard/paths.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $response->getBody()->write((string) ob_get_clean());
        return $response;
    }
}
