<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class DashboardController
{
    public function desk(Request $request, Response $response, mysqli $db): Response
    {
        $role = $_SESSION['user']['tipo_utente'] ?? '';
        if (!in_array($role, ['admin', 'staff'], true)) {
            return $response->withStatus(403);
        }
        $desk = new \App\Services\LibraryDesk($db);
        $queues = $desk::queues();
        if ($role === 'admin') {
            $queues['system'] = __('Diagnostica');
        }
        $query = $request->getQueryParams();
        $posted = $request->getMethod() === 'POST';
        $body = (array) $request->getParsedBody();
        $queue = $posted ? 'search' : ($query['queue'] ?? 'pending');
        if (!$posted && (!is_string($queue) || !isset($queues[$queue]))) {
            return $response->withStatus(404);
        }
        $code = $posted && is_string($body['code'] ?? null) ? trim($body['code']) : '';
        $page = max(1, min(1000000, (int) filter_var(($posted ? $body : $query)['page'] ?? 1, FILTER_VALIDATE_INT)));
        $byBranch = in_array($queue, ['pending', 'pickup', 'today', 'overdue', 'returned', 'location', 'label', 'shelves'], true);
        $branch = $byBranch ? max(0, (int) filter_var($query['branch'] ?? 0, FILTER_VALIDATE_INT)) : 0;
        $branches = $byBranch ? $db->query('SELECT id, nome FROM sedi WHERE is_active = 1 ORDER BY nome')->fetch_all(MYSQLI_ASSOC) : [];
        $placement = [];
        $shelves = $levels = [];
        $inventory = false;
        if ($queue === 'shelves') {
            $placement = [
                'shelf' => max(0, (int) filter_var($query['shelf'] ?? 0, FILTER_VALIDATE_INT)),
                'level' => max(0, (int) filter_var($query['level'] ?? 0, FILTER_VALIDATE_INT)),
                'prefix' => is_string($query['prefix'] ?? null) ? mb_substr(trim($query['prefix']), 0, 50) : '',
            ];
            $shelves = $db->query('SELECT id, lettera, nome FROM scaffali ORDER BY ordine, lettera, id')->fetch_all(MYSQLI_ASSOC);
            $levels = $db->query('SELECT m.id, m.scaffale_id, m.numero_livello, sc.lettera, sc.nome FROM mensole m
                JOIN scaffali sc ON sc.id=m.scaffale_id ORDER BY sc.ordine, sc.lettera, m.numero_livello, m.id')->fetch_all(MYSQLI_ASSOC);
            $inventory = \App\Support\Features::enabled('stocktake') && \App\Support\Permissions::can('inventory.manage');
        }
        $checks = $queue === 'system' ? $desk->diagnostics() : [];
        $rows = $queue === 'system' ? [] : $desk->rows($queue, $page, $code, $branch, $placement);
        $hasNext = count($rows) > $desk::PAGE;
        $rows = array_slice($rows, 0, $desk::PAGE);
        $pageTitle = __('Banco e catalogo');
        ob_start();
        require __DIR__ . '/../Views/dashboard/desk.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $response->getBody()->write((string) ob_get_clean());
        return $response->withHeader('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, Response $response, mysqli $db): Response
    {
        if (!in_array($_SESSION['user']['tipo_utente'] ?? '', ['admin', 'staff'], true)) {
            ob_start();
            require __DIR__ . '/../Views/dashboard/permissions.php';
            $content = ob_get_clean();
            ob_start();
            require __DIR__ . '/../Views/layout.php';
            $response->getBody()->write((string) ob_get_clean());
            return $response;
        }
        $stats = ['libri'=>0,'utenti'=>0,'prestiti_in_corso'=>0,'autori'=>0,'prestiti_pendenti'=>0,'pickup_pronti'=>0];
        $lastBooks = $active = $overdue = $pending = $pickupLoans = $scheduledLoans = $reservations = $calendarEvents = [];
        $activityFeed = ['items' => [], 'page' => 1, 'pages' => 1, 'total' => 0];
        $activityOperators = [];
        $activityFilters = ['activity_type' => '', 'activity_operator' => 0, 'activity_q' => ''];

        try {
            $repo = new \App\Models\DashboardStats($db);
            $stats = $repo->counts();
            $lastBooks = $repo->lastBooks();
            $active = $repo->activeLoans();
            $overdue = $repo->overdueLoans();
            $pending = $repo->pendingLoans(6);
            $pickupLoans = $repo->pickupReadyLoans(6);
            $scheduledLoans = $repo->scheduledLoans(6);
            $reservations = $repo->activeReservations(6);
            $calendarEvents = $repo->calendarEvents();
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::error('Dashboard data loading failed: ' . $e->getMessage());
            $_SESSION['error_message'] = __('Alcuni dati della dashboard non sono disponibili. Verifica la connessione al database.');
        }

        // The dashboard route is shared with patrons, but issue #374 defines
        // the activity feed as administrative data. Keep both the query and the
        // rendered section restricted to admin/staff.
        $currentRole = (string) ($_SESSION['user']['tipo_utente'] ?? '');
        $isAdminOrStaff = in_array($currentRole, ['admin', 'staff'], true);
        if ($isAdminOrStaff) {
            $query = $request->getQueryParams();
            $rawType = $query['activity_type'] ?? '';
            $activityType = is_string($rawType) && in_array($rawType, \App\Support\ActivityLog::TYPES, true)
                ? $rawType
                : '';

            $rawOperator = $query['activity_operator'] ?? '';
            $activityOperator = is_scalar($rawOperator)
                && preg_match('/^[1-9]\d*$/D', (string) $rawOperator) === 1
                ? (int) $rawOperator
                : 0;

            $rawPage = $query['activity_page'] ?? 1;
            $activityPage = is_scalar($rawPage)
                && preg_match('/^[1-9]\d*$/D', (string) $rawPage) === 1
                ? (int) $rawPage
                : 1;

            $rawQ = $query['activity_q'] ?? '';
            $activityQ = is_string($rawQ) ? mb_substr(trim($rawQ), 0, 100) : '';

            $activityFilters = [
                'activity_type' => $activityType,
                'activity_operator' => $activityOperator,
                'activity_q' => $activityQ,
            ];
            $activityFeed = \App\Support\ActivityLog::recent(
                $db,
                $activityPage,
                12,
                $activityType !== '' ? $activityType : null,
                $activityOperator > 0 ? $activityOperator : null,
                $activityQ !== '' ? $activityQ : null
            );
            $activityOperators = \App\Support\ActivityLog::operators($db);
        }

        // Operator subscription URL: tokenized per operator, so the feed
        // includes borrower names. The dashboard route is shared with patrons,
        // who only ever get the bare URL (same events, no personal data).
        $operatorId = (int) ($_SESSION['user']['id'] ?? 0);
        $icsUrl = $isAdminOrStaff && $operatorId > 0
            ? (new \App\Support\LoanCalendarLinks($db))->libraryFeedUrl($operatorId)
            : url('/calendar/events.ics');

        ob_start();
        require __DIR__ . '/../Views/dashboard/index.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }
}
