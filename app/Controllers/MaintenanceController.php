<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\DataIntegrity;
use App\Support\MaintenanceService;

class MaintenanceController
{

    public function integrityReport(Request $request, Response $response, mysqli $db): Response
    {
        $integrity = new DataIntegrity($db);
        $report = $integrity->generateIntegrityReport();

        ob_start();
        $title = "Report Integrità Dati - Pinakes";
        require __DIR__ . '/../Views/admin/integrity_report.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function fixIntegrityIssues(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware

        $integrity = new DataIntegrity($db);

        try {
            // Correggi le inconsistenze
            $fixResult = $integrity->fixDataInconsistencies();

            // Genera report aggiornato
            $report = $integrity->generateIntegrityReport();

            $result = [
                'success' => true,
                'message' => sprintf(__("Correzioni applicate: %d record aggiornati"), $fixResult['fixed']),
                'details' => $fixResult,
                'report' => $report
            ];

        } catch (\Throwable $e) {
            $result = [
                'success' => false,
                'message' => __("Errore durante la correzione:") . ' ' . $e->getMessage(),
                'details' => []
            ];
        }

        $response->getBody()->write(json_encode($result));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function recalculateAvailability(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware

        $integrity = new DataIntegrity($db);

        try {
            $result = $integrity->recalculateAllBookAvailability();

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => sprintf(__("Aggiornate %d righe"), $result['updated']),
                'details' => $result
            ]));

        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Errore durante il ricalcolo:") . ' ' . $e->getMessage()
            ]));
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function performMaintenance(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware

        $integrity = new DataIntegrity($db);
        $results = [];

        try {
            // 1. Run the same circulation lifecycle used by cron: scheduled
            // activations, expirations, overdue transitions, email notifications
            // and ICS. Previously the admin button only repaired counters, so it
            // looked successful while leaving loans/notifications untouched.
            // No timestamp cooldown for an explicit manual run. runAll()'s
            // execution lock rejects concurrent sweeps, while allowing a new
            // run immediately after completion, even within the same second.
            // Data repair below still runs when circulation is already busy.
            $circulation = (new MaintenanceService($db))->runIfNeeded(0);
            $results['circulation'] = $circulation;
            if (($circulation['skipped'] ?? false) === true) {
                $results['circulation_note'] = __("Manutenzione già in corso in un'altra sessione: riprova tra qualche istante.");
            }

            // 2. Correggi inconsistenze. fixDataInconsistencies() già esegue al suo
            // interno recalculateAllBookAvailability() (e ne somma 'updated' in
            // 'fixed'), quindi NON ricalcoliamo una seconda volta qui: sarebbe un
            // secondo lock dell'intera tabella libri per lo stesso click e farebbe
            // doppio-conteggio nel totale.
            $fixResult = $integrity->fixDataInconsistencies();
            $results['fixes'] = $fixResult;
            $results['availability'] = ['updated' => $fixResult['fixed'], 'errors' => $fixResult['errors']];

            // 3. Genera report finale
            $report = $integrity->generateIntegrityReport();
            $results['final_report'] = $report;

            $totalFixed = $fixResult['fixed'];
            $message = sprintf(__("Manutenzione completata: %d record corretti"), $totalFixed);

            if (!empty($report['consistency_issues'])) {
                $issueCount = count($report['consistency_issues']);
                $message .= ", " . sprintf(__("%d problemi rilevati"), $issueCount);
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => $message,
                'results' => $results
            ]));

        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Errore durante la manutenzione:") . ' ' . $e->getMessage(),
                'results' => $results
            ]));
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Crea gli indici di ottimizzazione mancanti
     */
    public function createMissingIndexes(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware

        $integrity = new DataIntegrity($db);

        try {
            $result = $integrity->createMissingIndexes();

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => sprintf(__("%d indici creati con successo"), $result['created']),
                'created' => $result['created'],
                'details' => $result['details'] ?? [],
                'errors' => $result['errors'] ?? []
            ]));

        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Errore durante la creazione degli indici:") . ' ' . $e->getMessage()
            ]));
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Genera lo script SQL per gli indici mancanti
     */
    public function generateIndexesSQL(Request $request, Response $response, mysqli $db): Response
    {
        $integrity = new DataIntegrity($db);
        $sql = $integrity->generateMissingIndexesSQL();

        $response->getBody()->write($sql);
        return $response
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="missing_indexes_' . date('Y-m-d') . '.sql"');
    }

    /**
     * Crea le tabelle di sistema mancanti (update_logs, migrations)
     */
    public function createMissingSystemTables(Request $request, Response $response, mysqli $db): Response
    {
        // CSRF validated by CsrfMiddleware

        $integrity = new DataIntegrity($db);

        try {
            $result = $integrity->createMissingSystemTables();

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => sprintf(__("%d tabelle create con successo"), $result['created']),
                'created' => $result['created'],
                'details' => $result['details'] ?? [],
                'errors' => $result['errors'] ?? []
            ]));

        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Errore durante la creazione delle tabelle:") . ' ' . $e->getMessage()
            ]));
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    /** The .env this installation runs on (a seam: tests point it at a copy). */
    protected function envFilePath(): string
    {
        return __DIR__ . '/../../.env';
    }

    /**
     * Applica un fix specifico alla configurazione .env
     */
    public function applyConfigFix(Request $request, Response $response): Response
    {
        // CSRF validated by CsrfMiddleware

        // Parse JSON body
        $rawBody = (string) $request->getBody();
        $body = json_decode($rawBody, true);

        if (!is_array($body)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Formato richiesta non valido")
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        $issueType = $body['issue_type'] ?? '';
        $fixValue = $body['fix_value'] ?? '';

        // Valida tipo di issue
        $allowedTypes = ['missing_canonical_url', 'empty_canonical_url', 'invalid_canonical_url'];
        if (!in_array($issueType, $allowedTypes, true)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Tipo di issue non valido")
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Valida URL. FILTER_VALIDATE_URL alone accepts any scheme and any
        // character in the path: the value goes into .env as written, so only
        // a plain http(s) origin with an optional base path is allowed (no
        // quotes, $, #, query string or userinfo to quote or to misread).
        if (!is_string($fixValue)
            || filter_var($fixValue, FILTER_VALIDATE_URL) === false
            || preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+(?:/[A-Za-z0-9._~\-/]*)?$#D', $fixValue) !== 1
        ) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("L'URL fornito non è valido")
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        try {
            // Aggiorna il file .env
            $envPath = $this->envFilePath();
            if (!file_exists($envPath)) {
                throw new \Exception(__("File .env non trovato"));
            }

            $envContent = file_get_contents($envPath);
            if ($envContent === false) {
                throw new \Exception(__("Impossibile leggere il file .env"));
            }

            // Cerca e sostituisci APP_CANONICAL_URL
            $pattern = '/^APP_CANONICAL_URL=.*$/m';
            $replacement = 'APP_CANONICAL_URL=' . $fixValue;

            if (preg_match($pattern, $envContent)) {
                // Esiste già, sostituisci
                // A callback, not a replacement string: "$0" or "\1" in the
                // value must never be expanded as backreferences.
                $newContent = preg_replace_callback($pattern, static fn (array $m): string => $replacement, $envContent);
            } else {
                // Non esiste, aggiungi alla fine
                $newContent = rtrim($envContent) . "\n" . $replacement . "\n";
            }

            if (!is_string($newContent) || file_put_contents($envPath, $newContent) === false) {
                throw new \Exception(__("Impossibile scrivere nel file .env"));
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => __("Configurazione aggiornata con successo!")
            ]));

        } catch (\Throwable $e) {
            // The cause (paths, PHP warnings) goes to the log, not to the client.
            \App\Support\SecureLogger::error('[Maintenance] applyConfigFix failed', ['error' => $e->getMessage()]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => __("Impossibile aggiornare il file .env. Controlla i permessi del file e i log.")
            ]));
        }

        return $response->withHeader('Content-Type', 'application/json');
    }
}
