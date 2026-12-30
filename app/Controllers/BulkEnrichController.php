<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\BulkEnrichmentService;
use App\Support\SecureLogger;
use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class BulkEnrichController
{
    /**
     * Display the bulk enrichment admin page with stats
     */
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        $service = new BulkEnrichmentService($db);
        $stats = $service->getStats();
        $counts = $service->pendingCounts();
        $checkpoints = BulkEnrichmentService::checkpoints($db, (int) ($_SESSION['user']['id'] ?? 0));
        $enabled = $service->isEnabled();

        $pageTitle = __('Arricchimento Massivo');

        ob_start();
        require __DIR__ . '/../Views/admin/bulk-enrich.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * POST: Start a manual batch enrichment (20 books per batch)
     * CSRF validated by CsrfMiddleware
     */
    public function start(Request $request, Response $response, mysqli $db): Response
    {
        // Batch scraping can exceed the default 30s max_execution_time
        // (each book takes ~2-5s for API calls + 1s inter-book rate limit).
        set_time_limit(300);
        // The route marks itself as the top-level HTTP request: release the
        // session lock so the operator's other tabs are not frozen for the
        // whole run (same rule as ScrapeController::byIsbn). In-process
        // callers (Mobile API delegation) do not set the attribute and keep
        // their session open. Nothing below writes $_SESSION.
        if ($request->getAttribute('session.release_lock', false) && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $params = (array) $request->getParsedBody();
        $field = $params['field'] ?? 'standard';
        $after = isset($params['after']) ? filter_var($params['after'], FILTER_VALIDATE_INT) : null;
        if ($after === false || ($after !== null && $after < 0)
            || !is_string($field) || !isset(BulkEnrichmentService::TARGETS[$field])) {
            $response->getBody()->write('{"success":false}');
            return $response->withHeader('Content-Type', 'application/json')->withStatus(422);
        }

        try {
            $service = new BulkEnrichmentService($db, null, null, $field);
            $results = $service->enrichBatch(20, null, $after, (int) ($_SESSION['user']['id'] ?? 0));
            $results['pending'] = $service->pendingCounts();

            $response->getBody()->write(json_encode([
                'success' => true,
                'results' => $results,
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));
        } catch (\App\Services\EnrichmentBusy) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('È già in corso un arricchimento. Riprova tra poco.'),
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
        } catch (\Throwable $e) {
            // Log full details server-side; never leak raw exception messages
            // (may contain DB schema hints, paths, credentials, stack traces).
            SecureLogger::error('BulkEnrichController::start failed', [
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error'   => __('Errore durante l\'arricchimento'),
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(500);
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * POST: Toggle automatic enrichment (cron) on/off
     * CSRF validated by CsrfMiddleware
     *
     * Accepts `enabled` as a string ("1"/"0"/"true"/"false") OR boolean. Using
     * `!empty()` alone would have treated "0" (string) as truthy in a subtle
     * way in older PHP quirks around form-urlencoded booleans — use filter_var
     * with FILTER_VALIDATE_BOOL so "false", "0", "off", "no" disable correctly.
     */
    public function toggle(Request $request, Response $response, mysqli $db): Response
    {
        $data    = (array) $request->getParsedBody();
        $raw     = $data['enabled'] ?? false;
        $enabled = (bool) filter_var($raw, FILTER_VALIDATE_BOOL);

        $service = new BulkEnrichmentService($db);
        if (!$service->setEnabled($enabled)) {
            SecureLogger::error('BulkEnrichController::toggle persist failed', [
                'requested' => $enabled,
            ]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error'   => __('Errore nel salvataggio delle impostazioni.'),
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(500);
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'enabled' => $enabled,
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
