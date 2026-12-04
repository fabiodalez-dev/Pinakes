<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\SettingsRepository;
use App\Support\Updater;
use App\Support\BackupManager;
use App\Support\Csrf;
use App\Support\SecureLogger;
use App\Support\UpdaterPreflightException;
use mysqli;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

class UpdateController
{
    /**
     * Display the update management page
     */
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        // Administrators only, like the menu entry and every action on this
        // page: AdminAuthMiddleware also admits staff, and the page shows the
        // server's paths, the update history and the (masked) GitHub token.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $response->withHeader('Location', url('/admin/dashboard'))->withStatus(302);
        }

        // The constructor refuses to build when a genuinely fatal precondition
        // fails (storage/tmp or storage/backups unwritable, no ZipArchive, no
        // HTTP transport). Letting that escape turns this page — the one place
        // that would name the problem — into a blank 500, which is the opposite
        // of what an operator in trouble needs. Degrade to a page that says what
        // to fix instead.
        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            ob_start();
            ?>
            <div class="max-w-3xl mx-auto mt-10 bg-white dark:bg-gray-800 border border-red-300 dark:border-red-700 rounded-lg shadow p-6">
                <h1 class="text-xl font-semibold text-red-700 dark:text-red-400 mb-3">
                    <?php echo htmlspecialchars(__('Aggiornamenti non disponibili'), ENT_QUOTES, 'UTF-8'); ?>
                </h1>
                <p class="text-gray-700 dark:text-gray-300 mb-4">
                    <?php echo htmlspecialchars(__('Il sistema di aggiornamento non può essere avviato perché una condizione preliminare non è soddisfatta. Correggi quanto indicato qui sotto e ricarica la pagina.'), ENT_QUOTES, 'UTF-8'); ?>
                </p>
                <pre class="bg-gray-100 dark:bg-gray-900 text-sm text-gray-800 dark:text-gray-200 rounded p-4 whitespace-pre-wrap"><?php
                    echo htmlspecialchars($this->updaterUnavailable($e, 'index'), ENT_QUOTES, 'UTF-8');
                ?></pre>
            </div>
            <?php
            $content = ob_get_clean();

            ob_start();
            require __DIR__ . '/../Views/layout.php';
            $html = ob_get_clean();

            $response->getBody()->write($html);
            return $response->withStatus(503);
        }

        // Check for updates
        $updateInfo = $updater->checkForUpdates();
        $requirements = $updater->checkRequirements();
        $history = $updater->getUpdateHistory();
        $changelog = [];

        if ($updateInfo['available'] && $updateInfo['release']) {
            $changelog = $updater->getChangelog($updateInfo['current']);
        }

        $githubTokenMasked = $updater->getGitHubTokenMasked();
        $hasGithubToken = $updater->hasGitHubToken();

        $backupIncludeFiles = (new SettingsRepository($db))
            ->get('backup', 'pre_update_include_files', '0') === '1';

        ob_start();
        require __DIR__ . '/../Views/admin/updates.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /**
     * API: Check for updates
     */
    public function checkUpdates(Request $request, Response $response, mysqli $db): Response
    {
        // Administrators only (AdminAuthMiddleware also admits staff): this
        // feeds the updates page. Staff keep checkAvailable(), which answers
        // with the version numbers alone.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'checkUpdates'),
            ], 503);
        }
        $updateInfo = $updater->checkForUpdates();

        return $this->jsonResponse($response, $updateInfo);
    }

    /**
     * API: Perform the update
     */
    public function performUpdate(Request $request, Response $response, mysqli $db): Response
    {
        // Applies a downloaded release over the app → admin-only (AdminAuthMiddleware
        // also lets staff through, so re-check here, like createBackup/restoreBackup).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        // Verify CSRF token
        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $targetVersion = $data['version'] ?? '';

        if (empty($targetVersion)) {
            return $this->jsonResponse($response, ['error' => __('Versione non specificata')], 400);
        }

        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'performUpdate'),
            ], 503);
        }

        // Check requirements first
        $requirements = $updater->checkRequirements();
        if (!$requirements['met']) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Requisiti di sistema non soddisfatti'),
                'requirements' => $requirements['requirements']
            ], 400);
        }

        // Perform the update
        $this->answerJsonOnFatal();
        // Same identifier the two-step route files its outcome under (#450).
        $updater->setAttemptId((string) ($data['attempt'] ?? ''));
        $result = $updater->performUpdate($targetVersion);

        if ($result['success']) {
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => sprintf(__('Aggiornamento alla versione %s completato'), $targetVersion),
                'backup_path' => basename($result['backup_path'] ?? '')
            ]);
        }

        return $this->jsonResponse($response, [
            'success' => false,
            'error' => $result['error']
        ], 500);
    }

    /**
     * API: Create backup only
     */
    public function createBackup(Request $request, Response $response, mysqli $db): Response
    {
        // Destructive/resource-heavy → admin-only (AdminAuthMiddleware also lets
        // staff through, so re-check here, like restoreBackup/uploadRestore).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        // Verify CSRF token
        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $scope = (($data['scope'] ?? 'full') === 'db') ? 'db' : 'full';
        $result = (new BackupManager($db, dirname(__DIR__, 2)))->createBackup($scope, BackupManager::ORIGIN_MANUAL);

        if ($result['success']) {
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => __('Backup creato con successo'),
                'name' => $result['name']
            ]);
        }

        return $this->jsonResponse($response, [
            'success' => false,
            'error' => $result['error']
        ], 500);
    }

    /**
     * API: Get update history
     */
    public function getHistory(Request $request, Response $response, mysqli $db): Response
    {
        // Administrators only (AdminAuthMiddleware also admits staff): this
        // feeds the updates page. Staff keep checkAvailable(), which answers
        // with the version numbers alone.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'getHistory'),
            ], 503);
        }
        $history = $updater->getUpdateHistory();

        return $this->jsonResponse($response, ['history' => $history]);
    }

    /**
     * API: Check if update is available (for header notification)
     */
    public function checkAvailable(Request $request, Response $response, mysqli $db): Response
    {
        // Any logged-in admin/staff can check
        $userType = $_SESSION['user']['tipo_utente'] ?? '';
        if (!in_array($userType, ['admin', 'staff'], true)) {
            return $this->jsonResponse($response, ['available' => false]);
        }

        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'checkAvailable'),
            ], 503);
        }
        $updateInfo = $updater->checkForUpdates();

        return $this->jsonResponse($response, [
            'available' => $updateInfo['available'],
            'current' => $updateInfo['current'],
            'latest' => $updateInfo['latest']
        ]);
    }

    /**
     * API: Get backup list
     */
    public function getBackups(Request $request, Response $response, mysqli $db): Response
    {
        // Every backup action (create, download, restore, delete) is admin-only;
        // so is the list of recovery points they act on.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $backups = (new BackupManager($db, dirname(__DIR__, 2)))->listBackups();

        return $this->jsonResponse($response, ['backups' => $backups]);
    }

    /**
     * API: Delete a backup
     */
    public function deleteBackup(Request $request, Response $response, mysqli $db): Response
    {
        // Destructive (removes a recovery point) → admin-only re-check.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!\App\Support\Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $backupName = $data['backup'] ?? '';
        if (empty($backupName)) {
            return $this->jsonResponse($response, ['error' => __('Nome backup non specificato')], 400);
        }

        $result = (new BackupManager($db, dirname(__DIR__, 2)))->deleteBackup($backupName);

        if ($result['success']) {
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => __('Backup eliminato con successo')
            ]);
        }

        return $this->jsonResponse($response, [
            'success' => false,
            'error' => $result['error']
        ], 500);
    }

    /**
     * Download a backup file
     */
    public function downloadBackup(Request $request, Response $response, mysqli $db): Response
    {
        // Exfiltrates a full DB+uploads archive → admin-only re-check. The other
        // error branches here already return JSON, so a 403 JSON body is consistent.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $backupName = $request->getQueryParams()['backup'] ?? '';
        if (empty($backupName)) {
            return $this->jsonResponse($response, ['error' => __('Nome backup non specificato')], 400);
        }

        $result = (new BackupManager($db, dirname(__DIR__, 2)))->getDownloadPath($backupName);
        if (!$result['success']) {
            return $this->jsonResponse($response, ['error' => $result['error']], 404);
        }

        // Stream the file instead of loading it into memory — backups can be large.
        $handle = fopen((string) $result['path'], 'rb');
        if ($handle === false) {
            return $this->jsonResponse($response, ['error' => __('Impossibile leggere il file di backup')], 500);
        }
        $size = filesize((string) $result['path']);

        return $response
            ->withBody(new Stream($handle))
            ->withHeader('Content-Type', (string) $result['mime'])
            ->withHeader('Content-Disposition', 'attachment; filename="' . $result['filename'] . '"')
            ->withHeader('Content-Length', (string) ($size === false ? 0 : $size));
    }

    /**
     * Restore a stored backup (database + uploaded files). Destructive →
     * admin-only (AdminAuthMiddleware also lets staff through, so re-check here).
     */
    public function restoreBackup(Request $request, Response $response, mysqli $db): Response
    {
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::validate($data['csrf_token'] ?? '')) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $backupName = $data['backup'] ?? '';
        if (empty($backupName)) {
            return $this->jsonResponse($response, ['error' => __('Nome backup non specificato')], 400);
        }

        $result = (new BackupManager($db, dirname(__DIR__, 2)))->restoreFromBackup((string) $backupName);

        if ($result['success']) {
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => __('Ripristino completato'),
                'safety_backup' => $result['safety_backup'],
            ]);
        }
        return $this->jsonResponse($response, [
            'success' => false,
            'error' => $result['error'],
            'partial' => $result['partial'] ?? false,
            'restored_phase' => $result['restored_phase'] ?? null,
            'safety_backup' => $result['safety_backup'] ?? null,
        ], $this->restoreFailureStatus($result));
    }

    /**
     * Restore from an uploaded backup ZIP. Destructive → admin-only.
     */
    public function uploadRestore(Request $request, Response $response, mysqli $db): Response
    {
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::validate($data['csrf_token'] ?? '')) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $files = $request->getUploadedFiles();
        $upload = $files['backup_file'] ?? null;
        if (!$upload instanceof \Psr\Http\Message\UploadedFileInterface) {
            return $this->jsonResponse($response, ['error' => __('Nessun file caricato')], 400);
        }
        $uploadError = $upload->getError();
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
            return $this->jsonResponse($response, ['error' => __('Il file caricato supera il limite di upload del server (upload_max_filesize = %s). Aumenta upload_max_filesize e post_max_size nella configurazione PHP del server e riprova. Su hosting con php-fpm o CGI le direttive php_value in .htaccess vengono ignorate: modifica php.ini o la configurazione del pool php-fpm.', (string) ini_get('upload_max_filesize'))], 413);
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            return $this->jsonResponse($response, ['error' => __('Nessun file caricato')], 400);
        }

        // Reject an over-cap upload BEFORE moving it to disk, so a 2 GB+ file can't
        // exhaust storage just to be rejected. restoreFromUploadedZip keeps the
        // post-move check as a backstop (getSize() can be null/spoofed).
        $earlySize = $upload->getSize();
        if ($earlySize !== null && $earlySize > BackupManager::MAX_UPLOAD_BYTES) {
            // 413 here for consistency with restoreFailureStatus(), which maps
            // the same BackupManager message to 413 on the post-move check.
            return $this->jsonResponse($response, ['error' => __('File di backup troppo grande')], 413);
        }

        $tmpDir = dirname(__DIR__, 2) . '/storage/tmp';
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        $tmpPath = $tmpDir . '/restore_' . bin2hex(random_bytes(6)) . '.zip';
        try {
            $upload->moveTo($tmpPath);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['error' => __('Impossibile salvare il file caricato')], 500);
        }

        $size = (int) ($upload->getSize() ?? (filesize($tmpPath) ?: 0));
        $result = (new BackupManager($db, dirname(__DIR__, 2)))->restoreFromUploadedZip($tmpPath, $size);
        if (is_file($tmpPath)) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internally-generated storage/tmp path, not user input
            @unlink($tmpPath);
        }

        if ($result['success']) {
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => __('Ripristino completato'),
                'safety_backup' => $result['safety_backup'],
            ]);
        }
        return $this->jsonResponse($response, [
            'success' => false,
            'error' => $result['error'],
            'partial' => $result['partial'] ?? false,
            'restored_phase' => $result['restored_phase'] ?? null,
            'safety_backup' => $result['safety_backup'] ?? null,
        ], $this->restoreFailureStatus($result));
    }

    /**
     * Persist the "include uploaded files in the pre-update backup" setting.
     */
    public function saveBackupSettings(Request $request, Response $response, mysqli $db): Response
    {
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::validate($data['csrf_token'] ?? '')) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $value = (($data['include_files'] ?? '0') === '1') ? '1' : '0';
        (new SettingsRepository($db))->set('backup', 'pre_update_include_files', $value);

        return $this->jsonResponse($response, ['success' => true]);
    }

    /**
     * API: Clear maintenance mode (emergency recovery)
     */
    public function clearMaintenance(Request $request, Response $response): Response
    {
        // Lifting the lock reopens the site over an update or a restore an
        // administrator is running — or over the sticky lock BackupManager leaves
        // after an incomplete restore — so admin-only, like performUpdate.
        // AdminAuthMiddleware also lets staff through: re-check here.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }


        // Verify CSRF token
        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $maintenanceFile = dirname(__DIR__, 2) . '/storage/.maintenance';

        if (file_exists($maintenanceFile)) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- constant internal path (storage/.maintenance), not user input
            if (@unlink($maintenanceFile)) {
                SecureLogger::info('[Updater] Maintenance mode cleared manually by admin user ' . ($_SESSION['user']['id'] ?? 'unknown'));
                return $this->jsonResponse($response, [
                    'success' => true,
                    'message' => __('Modalità manutenzione disattivata')
                ]);
            } else {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'error' => __('Impossibile eliminare il file di manutenzione')
                ], 500);
            }
        }

        return $this->jsonResponse($response, [
            'success' => true,
            'message' => __('La modalità manutenzione non era attiva')
        ]);
    }

    /**
     * API: Get recent updater logs
     */
    /**
     * Number of trailing log lines to return: 200 by default, kept within
     * 1..5000. A negative value used to flip array_slice() into "everything but
     * the first N lines", i.e. nearly the whole log.
     */
    public static function clampLogLines(mixed $raw): int
    {
        if (!is_scalar($raw) || !is_numeric((string) $raw)) {
            return 200;
        }
        return max(1, min(5000, (int) $raw));
    }

    public function getLogs(Request $request, Response $response): Response
    {
        // The application log (error contexts, user ids, IPs) belongs to the
        // admin-only updater surface: re-check, AdminAuthMiddleware admits staff.
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $logFile = dirname(__DIR__, 2) . '/storage/logs/app.log';
        $query = $request->getQueryParams();
        $lines = self::clampLogLines($query['lines'] ?? null);
        $filter = is_string($query['filter'] ?? null) ? $query['filter'] : 'Updater';

        if (!file_exists($logFile)) {
            // No server path in the body: it would disclose the install location.
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('File di log non trovato'),
            ], 404);
        }

        // Read last N lines
        $allLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($allLines === false) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Impossibile leggere il file di log')
            ], 500);
        }

        // Get last lines and filter for Updater entries
        $lastLines = array_slice($allLines, -$lines);
        $filtered = [];

        foreach ($lastLines as $line) {
            if ($filter === '' || stripos($line, $filter) !== false) {
                $filtered[] = $line;
            }
        }

        return $this->jsonResponse($response, [
            'success' => true,
            'total_lines' => count($allLines),
            'filtered_count' => count($filtered),
            'filter' => $filter,
            'logs' => $filtered
        ]);
    }

    /**
     * API: Upload manual update package
     */
    public function uploadUpdate(Request $request, Response $response, mysqli $db): Response
    {
        // Accepts an uploaded update ZIP → admin-only (AdminAuthMiddleware also lets
        // staff through, so re-check here, like createBackup/restoreBackup).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        // Verify CSRF token
        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $uploadedFiles = $request->getUploadedFiles();

        if (!isset($uploadedFiles['update_package'])) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Nessun file caricato')
            ], 400);
        }

        $uploadedFile = $uploadedFiles['update_package'];

        $uploadError = $uploadedFile->getError();
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
            // The package fit under post_max_size (so the body — and the CSRF
            // token — survived and we got here) but exceeds upload_max_filesize.
            // Surface the real cause instead of a generic "upload error".
            // CsrfMiddleware handles the larger post_max_size case.
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Il file caricato supera il limite di upload del server (upload_max_filesize = %s). Aumenta upload_max_filesize e post_max_size nella configurazione PHP del server e riprova. Su hosting con php-fpm o CGI le direttive php_value in .htaccess vengono ignorate: modifica php.ini o la configurazione del pool php-fpm.', (string) ini_get('upload_max_filesize'))
            ], 413);
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Errore durante il caricamento del file')
            ], 400);
        }

        // Validate file type (PSR-7: getClientFilename() can return null)
        $filename = $uploadedFile->getClientFilename();
        if ($filename === null || !str_ends_with(strtolower($filename), '.zip')) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Il file deve essere un archivio ZIP')
            ], 400);
        }

        // Validate file size (max 50MB) (PSR-7: getSize() can return null)
        $size = $uploadedFile->getSize();
        if ($size === null || $size > 50 * 1024 * 1024) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Il file è troppo grande (max 50MB)')
            ], 400);
        }

        try {
            $updater = new Updater($db);
            $result = $updater->saveUploadedPackage($uploadedFile);

            if ($result['success']) {
                // Store path in session to avoid leaking filesystem paths to client
                return $this->jsonResponse($response, [
                    'success' => true,
                    'message' => __('Pacchetto caricato con successo'),
                    'package' => $this->holdPendingPackage($updater, (string) $result['path'], null),
                ]);
            }

            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $result['error']
            ], 500);

        } catch (\Throwable $e) {
            SecureLogger::error('[UpdateController] Upload failed (' . get_class($e) . '): ' . $e->getMessage());
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Errore durante il caricamento del pacchetto')
            ], 500);
        }
    }

    /**
     * API: Download the release package for an automatic update.
     *
     * First of the two requests of an automatic update: the server fetches the
     * release from GitHub, verifies its sha256 and keeps it under storage/tmp;
     * the page then installs it through install-manual, the same request a
     * manual update ends with. Splitting them keeps each request short enough
     * for hosting that cuts long requests off behind a proxy (issue #450).
     */
    public function downloadUpdatePackage(Request $request, Response $response, mysqli $db): Response
    {
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $data = (array) $request->getParsedBody();
        if (!Csrf::validate($data['csrf_token'] ?? '')) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $version = trim((string) ($data['version'] ?? ''));
        if ($version === '' || preg_match(\App\Support\Updater::RELEASE_VERSION_PATTERN, $version) !== 1) {
            return $this->jsonResponse($response, ['error' => __('Versione non specificata')], 400);
        }

        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'downloadUpdatePackage'),
            ], 503);
        }

        $requirements = $updater->checkRequirements();
        if (!$requirements['met']) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Requisiti di sistema non soddisfatti'),
                'requirements' => $requirements['requirements']
            ], 400);
        }

        $this->answerJsonOnFatal();
        $result = $updater->downloadPackageForInstall($version);
        if (!$result['success'] || $result['path'] === null) {
            return $this->jsonResponse($response, ['success' => false, 'error' => $result['error']], 500);
        }

        // The path stays on the server, as for an uploaded package
        return $this->jsonResponse($response, [
            'success' => true,
            'message' => __('Pacchetto scaricato e verificato'),
            'package' => $this->holdPendingPackage($updater, $result['path'], $result['sha256']),
        ]);
    }

    /**
     * Keep a downloaded or uploaded package for the install request, under an
     * opaque id the page sends back. The install request then installs this
     * package and no other: a download in one tab and an upload in another
     * share the session, and without the id the second would take the first's
     * place unnoticed. A package that is replaced is deleted.
     */
    private function holdPendingPackage(Updater $updater, string $path, ?string $sha256): string
    {
        $previous = (string) ($_SESSION['manual_update_path'] ?? '');
        if ($previous !== '' && $previous !== $path) {
            $updater->discardPendingPackage($previous);
        }
        $id = bin2hex(random_bytes(16));
        $_SESSION['manual_update_path'] = $path;
        $_SESSION['manual_update_id'] = $id;
        if ($sha256 !== null) {
            $_SESSION['manual_update_sha256'] = $sha256;
        } else {
            unset($_SESSION['manual_update_sha256']);
        }
        return $id;
    }

    /**
     * A fatal error during an update (memory, a time limit the host enforces)
     * would end the request with an HTML error page or nothing at all, and the
     * page could only say "invalid response". Answer it as JSON with PHP's own
     * message instead, whenever nothing has been sent yet.
     */
    private function answerJsonOnFatal(): void
    {
        register_shutdown_function(static function (): void {
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                return;
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (headers_sent()) {
                return;
            }
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => __('Errore fatale PHP durante l\'aggiornamento') . ': ' . $error['message'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /**
     * API: Install manually uploaded update package
     */
    public function installManualUpdate(Request $request, Response $response, mysqli $db): Response
    {
        // Applies an uploaded update ZIP over the app → admin-only (AdminAuthMiddleware
        // also lets staff through, so re-check here, like createBackup/restoreBackup).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        // Verify CSRF token
        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        // The page names the package it downloaded or uploaded. When another tab
        // has replaced it since, refuse without touching the other one, which
        // its own install request can still take.
        $pendingId = (string) ($_SESSION['manual_update_id'] ?? '');
        $requestedId = (string) ($data['package'] ?? '');
        if (($pendingId !== '' || $requestedId !== '') && !hash_equals($pendingId, $requestedId)) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Il pacchetto in attesa è cambiato in un\'altra scheda: ripeti l\'aggiornamento'),
            ], 409);
        }

        // Retrieve path from session (not from client) to prevent path manipulation
        $tempPath = $_SESSION['manual_update_path'] ?? '';
        $expectedSha256 = (string) ($_SESSION['manual_update_sha256'] ?? '');
        unset($_SESSION['manual_update_path'], $_SESSION['manual_update_id'], $_SESSION['manual_update_sha256']);

        if (empty($tempPath)) {
            return $this->jsonResponse($response, ['error' => __('Path pacchetto non specificato')], 400);
        }

        // Security: validate that temp_path is actually in our temp directory
        $rootPath = dirname(__DIR__, 2);
        $storageTmp = $rootPath . '/storage/tmp';
        $realTempPath = realpath($tempPath);
        $realStorageTmp = realpath($storageTmp);

        if (!$realTempPath || !$realStorageTmp || !str_starts_with($realTempPath, $realStorageTmp . DIRECTORY_SEPARATOR)) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Path pacchetto non valido')
            ], 400);
        }

        // A downloaded package is checked again against the digest it was
        // verified with, right before it is installed
        if ($expectedSha256 !== '') {
            $actualSha256 = (string) @hash_file('sha256', $realTempPath . '/update.zip');
            if (!hash_equals($expectedSha256, $actualSha256)) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'error' => __('Verifica di integrità fallita: l\'archivio scaricato non corrisponde al checksum atteso.'),
                ], 400);
            }
        }

        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'installManualUpdate'),
            ], 503);
        }

        // Check requirements first
        $requirements = $updater->checkRequirements();
        if (!$requirements['met']) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Requisiti di sistema non soddisfatti'),
                'requirements' => $requirements['requirements']
            ], 400);
        }

        // Release the session before the long part. PHP holds the session
        // file locked for the whole request, so the page's status polls
        // (status(), same session) would wait for the install to end: and
        // when a proxy has dropped this request (#450) they are how the page
        // learns the outcome. The package keys removed above are written now;
        // nothing below writes to the session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // The page's own name for this install: it finds the outcome by it
        // when a proxy drops this request (#450). Validated by the Updater.
        $updater->setAttemptId((string) ($data['attempt'] ?? ''));

        // Perform the update from uploaded file (use resolved path to prevent TOCTOU)
        $this->answerJsonOnFatal();
        $result = $updater->performUpdateFromFile($realTempPath);

        if ($result['success']) {
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => __('Aggiornamento completato con successo'),
                'backup_path' => basename($result['backup_path'] ?? '')
            ]);
        }

        return $this->jsonResponse($response, [
            'success' => false,
            'error' => $result['error']
        ], 500);
    }

    /**
     * API: where an update stands, for the page whose install request a proxy
     * cut short (#450). The update itself carries on in PHP after the proxy
     * gives up, so the page asks here until it ends: the installed version,
     * whether the update lock is still held, and the latest attempt logged.
     * Reachable during maintenance (index.php allows /admin/updates). Admin
     * only, like the update it reports on: AdminAuthMiddleware also lets staff
     * through, so the role is checked here.
     */
    public function status(Request $request, Response $response, mysqli $db): Response
    {
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }
        try {
            $updater = new Updater($db);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $this->updaterUnavailable($e, 'status'),
            ], 503);
        }
        return $this->jsonResponse($response, [
            'success' => true,
            'version' => $updater->getCurrentVersion(),
            'running' => $updater->isUpdateRunning(),
            'last' => $updater->lastUpdateAttempt(),
            'outcome' => $updater->lastUpdateOutcome(),
            // This page's own install, by the identifier it sent with it.
            'attempt' => $updater->attemptStatus((string) ($request->getQueryParams()['attempt'] ?? '')),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * API: Save GitHub API token
     */
    public function saveToken(Request $request, Response $response, mysqli $db): Response
    {
        // Persists the GitHub token used by the update-download chain → admin-only
        // (AdminAuthMiddleware also lets staff through, so re-check here, like the
        // other update actions).
        if (($_SESSION['user']['tipo_utente'] ?? '') !== 'admin') {
            return $this->jsonResponse($response, ['error' => __('Operazione riservata agli amministratori')], 403);
        }

        $data = (array) $request->getParsedBody();
        $csrfToken = $data['csrf_token'] ?? '';

        if (!Csrf::validate($csrfToken)) {
            return $this->jsonResponse($response, ['error' => __('Token CSRF non valido')], 403);
        }

        $token = trim((string) ($data['github_token'] ?? ''));

        if ($token !== '' && preg_match('/[[:cntrl:]]/u', $token)) {
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Token GitHub non valido')
            ], 400);
        }

        try {
            $updater = new Updater($db);
            $updater->saveGitHubToken($token);

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => $token !== ''
                    ? __('Token GitHub salvato con successo')
                    : __('Token GitHub rimosso')
            ]);
        } catch (\Throwable $e) {
            SecureLogger::error('saveToken failed (' . get_class($e) . ')');
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => __('Errore nel salvataggio del token')
            ], 500);
        }
    }

    /**
     * Helper: map a failed BackupManager restore result to an HTTP status.
     * User/input errors get a 4xx so clients can tell them apart from server
     * faults; anything unrecognized — and every partial restore (the DB was
     * already replaced, so the failure is server-side by definition) — stays
     * 500. The matched strings are the exact messages BackupManager returns.
     *
     * @param array<string, mixed> $result
     */
    private function restoreFailureStatus(array $result): int
    {
        if (!empty($result['partial'])) {
            return 500;
        }
        return match ((string) ($result['error'] ?? '')) {
            __('Backup non valido per il ripristino'),
            __('Nessun file caricato'),
            __('Archivio di backup non valido') => 400,
            __('File di backup troppo grande') => 413,
            __('Un ripristino o aggiornamento è già in corso. Riprova tra poco.') => 409,
            default => 500,
        };
    }

    /**
     * What to say when the updater cannot be built, after logging why.
     *
     * The full exception always goes to the application log. Only an
     * administrator, and only for a missing host precondition
     * (UpdaterPreflightException, whose message is written for the operator),
     * sees the cause; anyone else, or any unexpected exception, gets a generic
     * message, since a raw exception can carry server paths and internals and
     * some of these endpoints also answer staff.
     */
    private function updaterUnavailable(\Throwable $e, string $action): string
    {
        SecureLogger::error('[UpdateController] ' . $action . ': updater unavailable (' . get_class($e) . '): ' . $e->getMessage());

        if ($e instanceof UpdaterPreflightException && ($_SESSION['user']['tipo_utente'] ?? '') === 'admin') {
            return $e->getMessage();
        }

        return __("Il sistema di aggiornamento non è disponibile. Il dettaglio è nel registro dell'applicazione.");
    }

    /**
     * Helper: Send JSON response
     */
    private function jsonResponse(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
