<?php
/**
 * Application Updater
 *
 * Handles version checking, downloading, and installing updates from GitHub releases.
 * Includes verbose logging to SecureLogger for troubleshooting update issues.
 *
 * Log output: storage/logs/app.log (filter with grep -i "updater")
 */

declare(strict_types=1);

namespace App\Support;

use App\Models\SettingsRepository;
use App\Support\BackupManager;
use App\Support\SecureLogger;
use mysqli;
use Exception;
use ZipArchive;

/**
 * Application Updater
 * Handles version checking, downloading, and installing updates from GitHub releases
 */
class Updater
{
    private mysqli $db;
    private string $repoOwner = 'fabiodalez-dev';
    private string $repoName = 'Pinakes';
    private string $rootPath;
    private string $backupPath;
    private string $tempPath;
    private string $githubToken = '';

    /**
     * Per-instance memo of releases fetched by tag, so a single update run that
     * checks the package + the pre-update patch + the post-install patch hits
     * the GitHub API once instead of three times (matters under the 60 req/h
     * unauthenticated quota on shared hosting). Keyed by normalized version.
     * @var array<string, array<string, mixed>|null>
     */
    private array $releaseByVersionCache = [];

    /**
     * A release version as tagged on GitHub (same rule UpdateController applies
     * before downloading a package).
     */
    public const RELEASE_VERSION_PATTERN = '/^v?\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/D';

    /**
     * Directories copied aside for rollback before an update — and therefore
     * the directories whose size the space preflight has to account for. One
     * list for both, so an addition here can never make the estimate lie.
     */
    private const APP_BACKUP_DIRS = [
        'app', 'config', 'locale', 'public/assets', 'installer', 'vendor',
        // Also replaced by an update (copyDirectory() / updateBundledPlugins()),
        // so a rollback that left them at the new version would run new cron
        // jobs, scripts and plugins against the old app/.
        'cron', 'scripts', 'storage/plugins',
        // Shipped by the release package and overwritten by copyDirectory()
        // as well: the CLI, the Dewey data the classification reads, and the
        // installer copy served from public/.
        'bin', 'data', 'public/installer',
    ];

    /**
     * Single files an update replaces outside APP_BACKUP_DIRS: the two front
     * controllers, and the two .htaccess files the package ships outside a
     * preserved path (the root one routes every request of an installation
     * whose document root is the installation root). version.json is copied
     * aside separately (see backupAppFiles()).
     */
    private const APP_BACKUP_FILES = ['index.php', 'public/index.php', '.htaccess', 'storage/.htaccess'];

    /**
     * Size above which the write probe switches from streaming every byte to
     * touching one byte per filesystem block. Below it the payload is small
     * enough that a dense write costs nothing; above it, streaming the whole
     * requirement through PHP is what would risk a timeout on shared hosting.
     * It is NOT a cap on what the probe may prove — see probeWrite().
     */
    private const SPACE_PROBE_BYTES = 16 * 1024 * 1024;

    /**
     * Stride of the large-size probe: one byte written every N bytes. A hole
     * consumes no quota but a touched block does, so a stride no larger than
     * the filesystem block size allocates the WHOLE range while writing a
     * thousandth of it. 1 KiB is at or below every block size in practice.
     */
    private const SPACE_PROBE_STRIDE = 1024;

    /**
     * Coarse free-space floor for the cheap advisory checks.
     *
     * ONE value, so the constructor's sanity check and the requirements panel
     * cannot drift apart from each other or from the real requirement. It is
     * deliberately NOT the authority on whether an update fits — that is
     * checkFreeSpaceForUpdate(), which measures the tree and proves the
     * quota with a real write. This is only a floor below which nothing is
     * worth attempting.
     */
    private const MIN_FREE_SPACE_BYTES = 200 * 1024 * 1024;

    /**
     * Probe size for the requirements panel, which renders far more often than
     * an update runs. It answers "can this account write at all", not "can it
     * write what the update needs" — that is the gate's question, and the gate
     * keeps the full-size probe.
     */
    private const PANEL_PROBE_BYTES = 1024 * 1024;

    /**
     * Memoised write-probe verdicts for this update run, keyed by the number of
     * bytes asked for. describeWriteFailure() is called once per failing file —
     * inside a bundled-plugin loop that does not re-throw — and must not write a
     * probe onto the very disk it is diagnosing twenty times over.
     * @var array<string, string>
     */
    private array $probeVerdicts = [];

    /** Free-space shortfall seen at construction: advisory, never fatal. */
    private ?string $spaceWarning = null;

    /** Per-instance memo for estimateUpdateSpace(): the walk is not free. */
    private ?int $estimateCache = null;

    /** @var array<string> Files/directories to preserve during update */
    private array $preservePaths = [
        '.env',
        'storage/uploads',
        'storage/digital',
        'storage/plugins',
        'storage/backups',
        'storage/cache',
        'storage/logs',
        'storage/calendar',
        'storage/patron_photos',
        'storage/tmp',
        'storage/sessions',
        'public/uploads',
        'public/.htaccess',
        'public/robots.txt',
        'public/favicon.ico',
        'public/sitemap.xml',
        'CLAUDE.md',
    ];

    /**
     * Directories to skip completely during update.
     * @var array<string>
     */
    private array $skipPaths = [
        '.git',
        'node_modules',
    ];

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        // Migrations and backups run long statements: never under the web
        // request's statement time limit.
        DbStatementTimeout::lift($db);
        $this->rootPath = dirname(__DIR__, 2);
        $this->backupPath = $this->rootPath . '/storage/backups';

        // ALWAYS use storage/tmp - system temp is unreliable on shared hosting
        $storageTmp = $this->rootPath . '/storage/tmp';

        // Ensure all required directories exist with correct permissions
        $requiredDirs = [
            $storageTmp,
            $this->backupPath,
            $this->rootPath . '/storage/logs',
            $this->rootPath . '/storage/cache',
            // #163 — author photos live here; ensure the dir exists on every
            // upgrade so the author form can save uploads even before the first
            // on-demand mkdir in AutoriController.
            $this->rootPath . '/public/uploads/autori',
            // #480 — Digital Library files move here, outside the web root.
            $this->rootPath . '/storage/digital',
        ];

        foreach ($requiredDirs as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            // Try to fix permissions if directory exists but isn't writable
            if (is_dir($dir) && !is_writable($dir)) {
                @chmod($dir, 0775);
            }
        }

        // Clean up old update temp directories to free space
        $this->cleanupOldTempDirs($storageTmp);

        // Always use storage/tmp for maximum compatibility
        $this->tempPath = $storageTmp . '/pinakes_update_' . uniqid('', true);

        // Pre-flight checks
        $issues = [];

        if (!is_writable($storageTmp)) {
            $issues[] = "storage/tmp non scrivibile";
        }
        if (!is_writable($this->backupPath)) {
            $issues[] = "storage/backups non scrivibile";
        }
        if (!class_exists('ZipArchive')) {
            $issues[] = "Estensione ZipArchive non disponibile";
        }
        if (!extension_loaded('curl') && !ini_get('allow_url_fopen')) {
            $issues[] = "Né cURL né allow_url_fopen disponibili";
        }

        // Free space is ADVISORY here, never fatal. Constructing an Updater to
        // INSPECT state (the admin updates page builds one on every render) must
        // not throw over a condition that only matters when installing — an
        // uncaught throw here costs the operator the very page that would tell
        // them what is wrong. checkFreeSpaceForUpdate() is the authority at
        // install time; this only records the shortfall for the panel to show.
        $freeSpace = function_exists('disk_free_space') ? @disk_free_space($this->rootPath) : false;
        if ($freeSpace !== false && $freeSpace < self::MIN_FREE_SPACE_BYTES) {
            $this->spaceWarning = sprintf(
                __('Spazio su disco basso: %1$s disponibili, sotto il minimo di %2$s.'),
                $this->formatBytes((float) $freeSpace),
                $this->formatBytes((float) self::MIN_FREE_SPACE_BYTES)
            );
        }

        // Load GitHub API token from settings (if configured)
        $this->loadGitHubToken();

        $this->debugLog('DEBUG', 'Updater inizializzato', [
            'rootPath' => $this->rootPath,
            'backupPath' => $this->backupPath,
            'tempPath' => $this->tempPath,
            'storageTmp_writable' => is_writable($storageTmp),
            'php_version' => PHP_VERSION,
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'allow_url_fopen' => ini_get('allow_url_fopen'),
            'curl_available' => extension_loaded('curl'),
            'openssl_available' => extension_loaded('openssl'),
            'zip_available' => class_exists('ZipArchive'),
            'free_space_mb' => $freeSpace !== false ? round($freeSpace / 1024 / 1024) : 'unknown',
            'pre_flight_issues' => $issues ?: 'none',
            'space_warning' => $this->spaceWarning ?? 'none'
        ]);

        if (!empty($issues)) {
            $this->debugLog('ERROR', 'Pre-flight check fallito', ['issues' => $issues]);
            throw new UpdaterPreflightException(
                __('Controllo pre-aggiornamento fallito') . ': ' . implode(', ', $issues)
            );
        }
    }

    /**
     * Clean up old temporary update directories to free disk space
     */
    private function cleanupOldTempDirs(string $tmpDir): void
    {
        if (!is_dir($tmpDir)) {
            return;
        }

        // Every Updater construction lands here, including the status polls an
        // admin page fires while an update or restore runs. An install slower
        // than the age limit below would lose its rollback copy (and its work
        // dir) under its feet, so nothing is swept while the shared update lock
        // is held.
        if ($this->updateLockHeld()) {
            return;
        }

        $now = time();
        $maxAge = 3600; // 1 hour

        // Update work dirs, pre-update app backups, and downloaded or uploaded
        // packages whose install request never came (tab closed, early return)
        foreach (['pinakes_update_*', 'pinakes_app_backup_*', 'manual_update_*'] as $pattern) {
            $dirs = @glob($tmpDir . '/' . $pattern, GLOB_ONLYDIR);
            if ($dirs === false) {
                continue;
            }
            foreach ($dirs as $dir) {
                $mtime = @filemtime($dir);
                if ($mtime !== false && ($now - $mtime) > $maxAge) {
                    $this->debugLog('DEBUG', 'Pulizia vecchia directory temporanea', ['path' => $dir]);
                    $this->deleteDirectory($dir);
                }
            }
        }
    }

    /**
     * True while another request holds storage/cache/update.lock (an update or
     * a backup restore is running). A missing lock file means nothing runs.
     */
    private function updateLockHeld(): bool
    {
        $lockFile = $this->rootPath . '/storage/cache/update.lock';
        if (!is_file($lockFile)) {
            return false;
        }
        $handle = @fopen($lockFile, 'r');
        if ($handle === false) {
            // Cannot tell: err on the side of keeping the directories.
            return true;
        }
        $free = flock($handle, LOCK_SH | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return !$free;
    }

    /**
     * Load GitHub token from system_settings
     */
    private function loadGitHubToken(): void
    {
        $stmt = $this->db->prepare('SELECT setting_value FROM system_settings WHERE category = ? AND setting_key = ? LIMIT 1');
        if ($stmt === false) {
            return;
        }
        $cat = 'updater';
        $key = 'github_token';
        $stmt->bind_param('ss', $cat, $key);
        if (!$stmt->execute()) {
            $stmt->close();
            return;
        }
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            return;
        }
        $value = $result->fetch_column();
        $stmt->close();

        if (!is_string($value) || $value === '') {
            return;
        }

        $storedValue = $value;
        $token = trim($this->decryptValue($storedValue));
        if ($token === '' || preg_match('/[[:cntrl:]]/u', $token)) {
            SecureLogger::warning('[Updater] Ignoring invalid GitHub token loaded from settings');
            return;
        }

        $this->githubToken = $token;

        // Opportunistic migration: re-encrypt legacy plaintext tokens at rest
        if (!str_starts_with($storedValue, 'ENC:')) {
            try {
                $this->saveGitHubToken($token);
            } catch (\Throwable $e) {
                SecureLogger::warning('[Updater] Failed to migrate legacy plaintext GitHub token');
            }
        }
    }

    /**
     * Encrypt a value for storage (AES-256-GCM)
     */
    private function encryptValue(string $plain): string
    {
        $rawKey = $_ENV['PLUGIN_ENCRYPTION_KEY']
            ?? (getenv('PLUGIN_ENCRYPTION_KEY') ?: null)
            ?? $_ENV['APP_KEY']
            ?? (getenv('APP_KEY') ?: null);

        if ($plain === '') {
            return '';
        }
        if (!$rawKey) {
            throw new Exception(__('Chiave di cifratura non configurata (PLUGIN_ENCRYPTION_KEY o APP_KEY)'));
        }

        try {
            $key = hash('sha256', (string) $rawKey, true);
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

            if ($ciphertext === false) {
                throw new Exception(__('Impossibile cifrare il token GitHub'));
            }

            return 'ENC:' . base64_encode($iv . $tag . $ciphertext);
        } catch (\Throwable $e) {
            SecureLogger::error('[Updater] Token encryption failed: ' . $e->getMessage());
            throw new Exception(__('Impossibile cifrare il token GitHub'));
        }
    }

    /**
     * Decrypt a stored value (backward-compatible with plaintext)
     */
    private function decryptValue(string $stored): string
    {
        if (!str_starts_with($stored, 'ENC:')) {
            return $stored; // plaintext (legacy) — returned as-is
        }

        $rawKey = $_ENV['PLUGIN_ENCRYPTION_KEY']
            ?? (getenv('PLUGIN_ENCRYPTION_KEY') ?: null)
            ?? $_ENV['APP_KEY']
            ?? (getenv('APP_KEY') ?: null);

        if (!$rawKey) {
            SecureLogger::error('[Updater] Encryption key not available, cannot decrypt token');
            return '';
        }

        $payload = base64_decode(substr($stored, 4), true);
        if ($payload === false || strlen($payload) <= 28) {
            return '';
        }

        try {
            $key = hash('sha256', (string) $rawKey, true);
            $iv = substr($payload, 0, 12);
            $tag = substr($payload, 12, 16);
            $ciphertext = substr($payload, 28);

            $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($plain === false) {
                // Authentication/decryption failed (wrong key or tampered tag) — fail closed.
                return '';
            }
            return $plain;
        } catch (\Throwable $e) {
            SecureLogger::error('[Updater] Token decryption failed: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Get GitHub API headers, optionally with Authorization
     * @return array<string>
     */
    private function getGitHubHeaders(string $accept = 'application/vnd.github.v3+json', bool $withAuth = true): array
    {
        $headers = [
            'User-Agent: Pinakes-Updater/1.0',
            'Accept: ' . $accept,
        ];

        if ($withAuth && $this->githubToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->githubToken;
        }

        return $headers;
    }

    /**
     * Whether a URL targets the GitHub API host — the ONLY host that may
     * receive the Authorization bearer token. Release asset / patch
     * downloads use browser_download_url (host github.com, redirecting to the
     * CDN objects.githubusercontent.com); sending the token there would leak it
     * into non-API (CDN) logs, so those requests must stay anonymous. Public
     * release assets don't need auth anyway.
     */
    private function isApiUrl(string $url): bool
    {
        // The scheme is part of the contract: a bearer token sent over plain
        // http:// would leak in transit, so https is required as well as the host.
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $urlHost = parse_url($url, PHP_URL_HOST);
        return is_string($scheme) && strcasecmp($scheme, 'https') === 0
            && is_string($urlHost) && strcasecmp($urlHost, 'api.github.com') === 0;
    }

    /** True for a well-formed lowercase 64-char sha256 hex digest. */
    private function isValidSha256(string $hash): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $hash) === 1;
    }

    /**
     * Fetch a named release asset and verify its sha256 against the GitHub API
     * "digest" field (TLS, api.github.com). Returns a TYPED outcome so the caller
     * can tell a genuinely-absent patch (skip, normal) from a present-but-
     * unverifiable one (block the update):
     *   - 'absent'   : no such asset (or the release lookup failed) → skip
     *   - 'verified' : asset present and sha256 matches the API digest → 'content' set
     *   - 'invalid'  : asset present but unverifiable (no digest / download failed /
     *                  hash mismatch) → caller MUST block the update
     *
     * @return array{status: string, content: ?string}
     */
    private function fetchVerifiedReleaseAsset(string $version, string $assetName): array
    {
        $release = $this->getReleaseByVersion($version);
        if (!is_array($release)) {
            // Release lookup failed (rate-limit/network). We cannot confirm whether a
            // patch is shipped, so treat it as ABSENT (skip) — logged loudly. NOT
            // 'invalid': a transient API failure must not block every update.
            $this->debugLog('WARNING', 'Lookup release fallito durante il fetch patch (skip, possibile rate-limit/network)', [
                'version' => $version,
                'asset'   => $assetName,
            ]);
            return ['status' => 'absent', 'content' => null];
        }

        $asset = null;
        foreach ((array) ($release['assets'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['name'] ?? '') === $assetName) {
                $asset = $candidate;
                break;
            }
        }
        if ($asset === null) {
            return ['status' => 'absent', 'content' => null]; // no such asset — normal (no patch)
        }

        // From here the asset IS present on the release: ANY failure to verify+fetch
        // it is INVALID (a patch is shipped but cannot be trusted) and the caller
        // MUST block the update — never silently skip a present-but-unverifiable patch.
        $url = $asset['browser_download_url'] ?? '';
        if (!is_string($url) || $url === '') {
            $this->debugLog('ERROR', 'Asset patch presente ma senza URL di download', ['asset' => $assetName]);
            return ['status' => 'invalid', 'content' => null];
        }

        // Integrity comes ONLY from the GitHub API "digest" (served over TLS by
        // api.github.com). The ".sha256" sidecar fallback was removed: payload and
        // sidecar would come from the same CDN, so a CDN/MITM attacker could forge
        // both. Every GitHub asset carries an API digest, the only trusted source.
        $expectedHash = null;
        $digest = $asset['digest'] ?? null;
        if (is_string($digest) && stripos($digest, 'sha256:') === 0) {
            $candidate = strtolower(substr($digest, 7));
            $expectedHash = $this->isValidSha256($candidate) ? $candidate : null;
        }
        if ($expectedHash === null) {
            $this->debugLog('ERROR', 'Asset patch presente ma senza digest API valido, rifiutato', ['asset' => $assetName]);
            return ['status' => 'invalid', 'content' => null];
        }

        $content = $this->downloadPatchFile($url); // anonymous (no bearer token)
        if ($content === null) {
            $this->debugLog('ERROR', 'Download di un asset patch presente fallito', ['asset' => $assetName]);
            return ['status' => 'invalid', 'content' => null];
        }

        if (!hash_equals($expectedHash, hash('sha256', $content))) {
            $this->debugLog('ERROR', 'Asset patch digest mismatch, rifiutato', [
                'asset'    => $assetName,
                'expected' => $expectedHash,
            ]);
            return ['status' => 'invalid', 'content' => null];
        }

        return ['status' => 'verified', 'content' => $content];
    }

    /**
     * GET a URL through the HTTP stream wrapper, returning [body, responseHeaders].
     *
     * Reads response headers from stream_get_meta_data()['wrapper_data'] instead
     * of the $http_response_header magic variable, which PHP 8.5 deprecates — the
     * notice fires the moment the engine populates the variable when a function
     * references it, even in an unexecuted branch, and the only notice-free access
     * form (`$http_response_header ?? …`) trips PHPStan's nullCoalesce.variable.
     * wrapper_data carries the same header lines (including redirect hops) on every
     * supported PHP version, with no notice and no static-analysis false positive.
     *
     * Every caller passes a context with 'ignore_errors' => true, so fopen() still
     * returns a handle (and headers) on 4xx/5xx instead of failing, matching the
     * old @file_get_contents behaviour.
     *
     * @param resource $context
     * @return array{0: string|false, 1: array<int, string>}
     */
    private function httpGetWithHeaders(string $url, $context): array
    {
        $handle = @fopen($url, 'rb', false, $context);
        if ($handle === false) {
            return [false, []];
        }
        $wrapperData = stream_get_meta_data($handle)['wrapper_data'] ?? [];
        $body = stream_get_contents($handle);
        fclose($handle);
        return [$body, is_array($wrapperData) ? $wrapperData : []];
    }

    /**
     * Extract final HTTP status code from response headers (handles redirects).
     * @param array<int, string> $headers
     */
    private function extractFinalHttpStatus(array $headers): int
    {
        for ($i = count($headers) - 1; $i >= 0; $i--) {
            if (preg_match('/^HTTP\/\d\.\d\s+(\d+)/', $headers[$i], $m) === 1) {
                return (int) $m[1];
            }
        }
        return 0;
    }

    /**
     * Save GitHub API token to system_settings
     */
    public function saveGitHubToken(string $token): void
    {
        $token = trim($token);
        if ($token !== '' && preg_match('/[[:cntrl:]]/u', $token)) {
            throw new Exception(__('Token GitHub non valido: contiene caratteri di controllo'));
        }

        $stmt = $this->db->prepare(
            'INSERT INTO system_settings (category, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        if ($stmt === false) {
            throw new Exception(__('Errore nel salvataggio del token'));
        }
        try {
            $cat = 'updater';
            $key = 'github_token';
            $encrypted = $token !== '' ? $this->encryptValue($token) : '';
            if ($token !== '' && !str_starts_with($encrypted, 'ENC:')) {
                throw new Exception(__('Impossibile cifrare il token GitHub: salvataggio annullato'));
            }
            $stmt->bind_param('sss', $cat, $key, $encrypted);
            if (!$stmt->execute()) {
                throw new Exception(__('Errore nel salvataggio del token') . ': ' . $this->db->error);
            }
        } finally {
            $stmt->close();
        }

        $this->githubToken = $token;
    }

    /**
     * Get the currently configured GitHub token (masked for display)
     */
    public function getGitHubTokenMasked(): string
    {
        if ($this->githubToken === '') {
            return '';
        }

        $len = strlen($this->githubToken);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return substr($this->githubToken, 0, 4) . str_repeat('*', $len - 8) . substr($this->githubToken, -4);
    }

    /**
     * Check if a GitHub token is configured
     */
    public function hasGitHubToken(): bool
    {
        return $this->githubToken !== '';
    }

    /**
     * Debug logging helper - logs to both SecureLogger and error_log
     */
    private function debugLog(string $level, string $message, array $context = []): void
    {
        $fullMessage = "[Updater DEBUG] [{$level}] {$message}";

        // Only log to error_log in debug mode to avoid noise in production
        if (getenv('APP_DEBUG') === 'true') {
            error_log($fullMessage . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        // Also log to SecureLogger if available
        if (class_exists(SecureLogger::class)) {
            $method = strtolower($level);
            if (method_exists(SecureLogger::class, $method)) {
                SecureLogger::$method($fullMessage, $context);
            } else {
                SecureLogger::info($fullMessage, $context);
            }
        }
    }

    /**
     * Get current installed version
     */
    public function getCurrentVersion(): string
    {
        $versionFile = $this->rootPath . '/version.json';

        $this->debugLog('DEBUG', 'Lettura versione corrente', ['file' => $versionFile]);

        if (!file_exists($versionFile)) {
            $this->debugLog('WARNING', 'File version.json non trovato', ['path' => $versionFile]);
            return '0.0.0';
        }

        $content = file_get_contents($versionFile);
        if ($content === false) {
            $this->debugLog('ERROR', 'Impossibile leggere version.json', [
                'path' => $versionFile,
                'error' => error_get_last()
            ]);
            return '0.0.0';
        }

        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['version'])) {
            $this->debugLog('ERROR', 'version.json non valido', [
                'content' => $content,
                'json_error' => json_last_error_msg()
            ]);
            return '0.0.0';
        }

        $this->debugLog('INFO', 'Versione corrente rilevata', ['version' => $data['version']]);
        return $data['version'];
    }

    /**
     * Check for available updates from GitHub
     * @return array{available: bool, current: string, latest: string, release: array|null, error: string|null}
     */
    public function checkForUpdates(): array
    {
        $currentVersion = $this->getCurrentVersion();

        $this->debugLog('INFO', 'Controllo aggiornamenti in corso', [
            'current_version' => $currentVersion
        ]);

        try {
            $release = $this->getLatestRelease();

            if ($release === null) {
                $this->debugLog('WARNING', 'Nessuna release trovata su GitHub');
                return [
                    'available' => false,
                    'current' => $currentVersion,
                    'latest' => $currentVersion,
                    'release' => null,
                    'error' => __('Impossibile recuperare informazioni sulla release')
                ];
            }

            $latestVersion = ltrim($release['tag_name'], 'v');
            $updateAvailable = version_compare($latestVersion, $currentVersion, '>');

            $this->debugLog('INFO', 'Controllo completato', [
                'current' => $currentVersion,
                'latest' => $latestVersion,
                'update_available' => $updateAvailable,
                'release_name' => $release['name'] ?? 'N/A',
                'published_at' => $release['published_at'] ?? 'N/A'
            ]);

            return [
                'available' => $updateAvailable,
                'current' => $currentVersion,
                'latest' => $latestVersion,
                'release' => $release,
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Errore durante controllo aggiornamenti', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);
            return [
                'available' => false,
                'current' => $currentVersion,
                'latest' => $currentVersion,
                'release' => null,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Whether the release-candidate / prerelease channel is enabled.
     *
     * Hidden from end users by default: RC packages are published on GitHub as
     * *prereleases*, which the `/releases/latest` endpoint excludes natively, so
     * a normal install never sees them. A developer opts into the RC channel
     * via environment, with NO UI surface:
     *
     *   UPDATER_ALLOW_PRERELEASE=1        (1 / true / yes / on — case-insensitive)
     *   # or, equivalently:
     *   UPDATER_CHANNEL=rc                (any value other than "stable")
     *
     * When enabled, getLatestRelease() considers prereleases and getAllReleases()
     * stops filtering them, so the existing check/download/install flow offers the
     * newest RC. When disabled (the default), prereleases are invisible everywhere.
     */
    private function prereleaseChannelEnabled(): bool
    {
        $allow = $_ENV['UPDATER_ALLOW_PRERELEASE']
            ?? (getenv('UPDATER_ALLOW_PRERELEASE') ?: null);
        if (is_string($allow) && in_array(strtolower(trim($allow)), ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        $channel = $_ENV['UPDATER_CHANNEL']
            ?? (getenv('UPDATER_CHANNEL') ?: null);
        if (is_string($channel)) {
            $channel = strtolower(trim($channel));
            if ($channel !== '' && $channel !== 'stable') {
                return true;
            }
        }

        return false;
    }

    /**
     * Get latest release from GitHub API.
     *
     * Default (stable channel): the `/releases/latest` endpoint, which GitHub
     * resolves to the newest published, non-prerelease, non-draft release — so
     * RC packages are skipped without any client-side filtering.
     *
     * RC channel (see {@see self::prereleaseChannelEnabled()}): walk the full
     * release list (newest first) and return the first non-draft entry, which
     * may be a prerelease. This is what lets a developer install an RC.
     */
    private function getLatestRelease(): ?array
    {
        if ($this->prereleaseChannelEnabled()) {
            $this->debugLog('INFO', 'Canale RC attivo: ricerca ultima release incluse le prerelease');

            $release = $this->selectNewestRelease($this->fetchReleasesRaw(15));
            if ($release !== null) {
                $this->debugLog('INFO', 'Release RC selezionata', [
                    'tag_name' => $release['tag_name'],
                    'prerelease' => $release['prerelease'] ?? false,
                ]);
                return $release;
            }

            $this->debugLog('WARNING', 'Canale RC attivo ma nessuna release idonea trovata');
            return null;
        }

        $url = "https://api.github.com/repos/{$this->repoOwner}/{$this->repoName}/releases/latest";

        $this->debugLog('INFO', 'Richiesta GitHub API - latest release', [
            'url' => $url,
            'repo' => "{$this->repoOwner}/{$this->repoName}"
        ]);

        return $this->makeGitHubRequest($url);
    }

    /**
     * Make HTTP request to GitHub API with detailed logging
     */
    private function makeGitHubRequest(string $url, bool $allowAuthRetry = true): ?array
    {
        $this->debugLog('DEBUG', 'Preparazione richiesta HTTP', [
            'url' => $url,
            'method' => 'GET'
        ]);

        $headers = $this->getGitHubHeaders();

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => $headers,
                'timeout' => 30,
                'ignore_errors' => true, // Questo ci permette di leggere anche risposte di errore
                // SECURITY: this request carries the GitHub bearer token. file_get_contents
                // would otherwise follow a 3xx redirect and re-send the Authorization
                // header cross-host (token leak). Disable auto-redirects; a redirect is
                // handled explicitly below as a hard error (api.github.com returns data
                // directly and does not redirect the endpoints we call).
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ]
        ]);

        $this->debugLog('DEBUG', 'Context HTTP creato', [
            'headers_count' => count($headers),
            'authenticated' => $this->githubToken !== '',
            'timeout' => 30
        ]);

        // Fetch body + response headers without the $http_response_header magic
        // variable (deprecated in PHP 8.5) — see httpGetWithHeaders().
        [$response, $responseHeaders] = $this->httpGetWithHeaders($url, $context);

        $this->debugLog('DEBUG', 'Risposta HTTP ricevuta', [
            'response_length' => $response !== false ? strlen($response) : 0,
            'response_headers' => $responseHeaders,
            'response_preview' => $response !== false ? substr($response, 0, 500) : 'FALSE'
        ]);

        if ($response === false) {
            $error = error_get_last();
            $this->debugLog('ERROR', 'Richiesta HTTP fallita', [
                'url' => $url,
                'error' => $error,
                'response_headers' => $responseHeaders
            ]);

            // Prova a capire il problema
            $this->diagnoseConnectionProblem($url);

            throw new Exception(__('Impossibile connettersi a GitHub') . ': ' . ($error['message'] ?? 'Unknown error'));
        }

        // Parse status code from headers
        $statusCode = 0;
        if (!empty($responseHeaders[0])) {
            preg_match('/HTTP\/\d\.\d\s+(\d+)/', $responseHeaders[0], $matches);
            $statusCode = (int)($matches[1] ?? 0);
        }

        $this->debugLog('INFO', 'Status code HTTP', ['status' => $statusCode]);

        // SECURITY: a redirect on this token-bearing request is NOT auto-followed
        // (see context above). The bearer must never leak to a redirect target, so
        // fail closed rather than re-issuing the request to the Location host.
        if ($statusCode >= 300 && $statusCode < 400) {
            $this->debugLog('ERROR', 'Redirect inatteso su richiesta GitHub autenticata (non seguito)', [
                'status_code' => $statusCode,
                'url' => $url,
            ]);
            throw new Exception(__('Risposta GitHub inattesa (redirect) su una richiesta autenticata.'));
        }

        if ($statusCode >= 400) {
            // Retry without token on 401/403 (invalid/revoked token shouldn't block updates)
            if ($allowAuthRetry && $this->githubToken !== '' && in_array($statusCode, [401, 403], true)) {
                $this->debugLog('WARNING', 'Auth GitHub fallita, retry senza token', [
                    'status_code' => $statusCode,
                ]);
                $savedToken = $this->githubToken;
                $this->githubToken = '';
                try {
                    return $this->makeGitHubRequest($url, false);
                } finally {
                    $this->githubToken = $savedToken;
                }
            }

            $this->debugLog('ERROR', 'GitHub API ha restituito errore', [
                'status_code' => $statusCode,
                'response' => $response,
                'url' => $url
            ]);

            // Decodifica errore GitHub
            $errorData = json_decode($response, true);
            $errorMessage = $errorData['message'] ?? 'Unknown GitHub error';

            throw new Exception(__('Impossibile connettersi a GitHub') . " ({$statusCode}): {$errorMessage}");
        }

        $data = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->debugLog('ERROR', 'Errore parsing JSON', [
                'json_error' => json_last_error_msg(),
                'response_preview' => substr($response, 0, 1000)
            ]);
            return null;
        }

        if (!is_array($data) || !isset($data['tag_name'])) {
            $this->debugLog('WARNING', 'Risposta GitHub non contiene tag_name', [
                'keys' => is_array($data) ? array_keys($data) : 'not_array',
                'data_preview' => is_array($data) ? json_encode(array_slice($data, 0, 5)) : 'N/A'
            ]);
            return null;
        }

        $this->debugLog('INFO', 'Release trovata', [
            'tag_name' => $data['tag_name'],
            'name' => $data['name'] ?? 'N/A',
            'assets_count' => count($data['assets'] ?? []),
            'zipball_url' => $data['zipball_url'] ?? 'N/A'
        ]);

        return $data;
    }

    /**
     * Diagnose connection problems
     */
    private function diagnoseConnectionProblem(string $url): void
    {
        $this->debugLog('INFO', '=== DIAGNOSI CONNESSIONE ===');

        // Test DNS
        $host = parse_url($url, PHP_URL_HOST);
        $ip = @gethostbyname($host);
        $this->debugLog('DEBUG', 'DNS lookup', [
            'host' => $host,
            'resolved_ip' => $ip,
            'dns_ok' => ($ip !== $host)
        ]);

        // Test SSL
        if (extension_loaded('openssl')) {
            $sslContext = stream_context_create(['ssl' => ['capture_peer_cert' => true]]);
            $socket = @stream_socket_client(
                "ssl://{$host}:443",
                $errno,
                $errstr,
                10,
                STREAM_CLIENT_CONNECT,
                $sslContext
            );

            if ($socket) {
                $this->debugLog('DEBUG', 'SSL connection OK', ['host' => $host]);
                fclose($socket);
            } else {
                $this->debugLog('ERROR', 'SSL connection FAILED', [
                    'host' => $host,
                    'errno' => $errno,
                    'errstr' => $errstr
                ]);
            }
        } else {
            $this->debugLog('WARNING', 'OpenSSL extension non disponibile');
        }

        // Check if allow_url_fopen is enabled
        $this->debugLog('DEBUG', 'PHP config check', [
            'allow_url_fopen' => ini_get('allow_url_fopen'),
            'default_socket_timeout' => ini_get('default_socket_timeout'),
            'openssl_version' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'N/A'
        ]);

        // Test with cURL if available
        if (extension_loaded('curl')) {
            $this->debugLog('DEBUG', 'Testing with cURL...');
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_HTTPHEADER => $this->getGitHubHeaders(),
                CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_UNRESTRICTED_AUTH => false, // never resend the bearer across a cross-host redirect
            ]);
            $curlResult = curl_exec($ch);
            $curlInfo = curl_getinfo($ch);
            $curlError = curl_error($ch);
            /* curl_close(): no-op since PHP 8.0, deprecated 8.5 */

            $this->debugLog('DEBUG', 'cURL test result', [
                'success' => $curlResult !== false,
                'http_code' => is_array($curlInfo) ? $curlInfo['http_code'] : 0,
                'total_time' => is_array($curlInfo) ? $curlInfo['total_time'] : 0,
                'error' => $curlError ?: 'none'
            ]);
        }
    }

    /**
     * Get all releases for display.
     *
     * On the stable channel (default), prereleases and drafts are filtered out
     * so RC packages never surface in the "what's new" changelog either. On the
     * RC channel ({@see self::prereleaseChannelEnabled()}) the full list — including
     * prereleases — is returned unchanged.
     *
     * @return array<array>
     */
    public function getAllReleases(int $limit = 10): array
    {
        return $this->filterReleasesByChannel($this->fetchReleasesRaw($limit));
    }

    /**
     * Apply the active channel policy to a raw release list (pure — no I/O, so
     * it is unit-testable in isolation): on the stable channel drop prereleases
     * and drafts; on the RC channel keep everything.
     *
     * @param array<array> $releases
     * @return array<array>
     */
    private function filterReleasesByChannel(array $releases): array
    {
        if ($this->prereleaseChannelEnabled()) {
            return array_values($releases);
        }

        return array_values(array_filter(
            $releases,
            static fn(array $r): bool => empty($r['prerelease']) && empty($r['draft'])
        ));
    }

    /**
     * Pick the newest installable release from a raw, newest-first list (pure —
     * no I/O, unit-testable): the first non-draft entry with a tag, prerelease
     * or not. Used by getLatestRelease() on the RC channel.
     *
     * @param array<array> $releases
     * @return array<mixed>|null
     */
    private function selectNewestRelease(array $releases): ?array
    {
        foreach ($releases as $release) {
            if (!empty($release['draft']) || !isset($release['tag_name'])) {
                continue;
            }
            return $release;
        }
        return null;
    }

    /**
     * Fetch the raw release list from the GitHub API (newest first), with no
     * channel filtering. Callers that must see prereleases (the RC-aware
     * getLatestRelease) use this directly; getAllReleases() wraps it with the
     * stable-channel filter.
     *
     * @return array<array>
     */
    private function fetchReleasesRaw(int $limit = 10): array
    {
        $url = "https://api.github.com/repos/{$this->repoOwner}/{$this->repoName}/releases?per_page={$limit}";

        $this->debugLog('INFO', 'Recupero tutte le releases', ['url' => $url, 'limit' => $limit]);

        $response = null;

        // Try cURL first (consistent with other API methods)
        if (extension_loaded('curl')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                // Do not follow redirects on this authenticated API call (api.github.com
                // does not legitimately redirect); a 3xx is rejected as failure below,
                // matching makeGitHubRequest()'s fail-closed redirect stance.
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => 'Pinakes-Updater/1.0',
                CURLOPT_HTTPHEADER => $this->getGitHubHeaders(),
                CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_UNRESTRICTED_AUTH => false, // never resend the bearer across a cross-host redirect
            ]);

            $curlResult = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            /* curl_close(): no-op since PHP 8.0, deprecated 8.5 */

            if ($curlResult !== false && $httpCode >= 200 && $httpCode < 300) {
                $response = $curlResult;
            } elseif (in_array($httpCode, [401, 403], true) && $this->githubToken !== '') {
                // Retry without token on auth failure
                $this->debugLog('WARNING', 'Releases auth fallito, retry senza token', ['http_code' => $httpCode]);
                $retryHeaders = $this->getGitHubHeaders('application/vnd.github.v3+json', false);
                $ch2 = curl_init($url);
                curl_setopt_array($ch2, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS => 0,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_USERAGENT => 'Pinakes-Updater/1.0',
                    CURLOPT_HTTPHEADER => $retryHeaders,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_UNRESTRICTED_AUTH => false, // never resend the bearer across a cross-host redirect
                ]);
                $retryResult = curl_exec($ch2);
                $retryCode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                /* curl_close(): no-op since PHP 8.0, deprecated 8.5 */
                if ($retryResult !== false && $retryCode >= 200 && $retryCode < 300) {
                    $response = $retryResult;
                }
            }
        }

        // Fallback to file_get_contents
        if ($response === null) {
            // SECURITY: this request carries the bearer token (getGitHubHeaders()
            // with auth). Disable redirect-following so the Authorization header is
            // never resent to a redirect target — same fail-closed stance as
            // makeGitHubRequest(). api.github.com does not legitimately redirect.
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => $this->getGitHubHeaders(),
                    'timeout' => 30,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'max_redirects' => 0
                ]
            ]);

            [$response, $responseHeaders] = $this->httpGetWithHeaders($url, $context);

            // Retry without token on auth failure
            $status = $this->extractFinalHttpStatus($responseHeaders);
            if (in_array($status, [401, 403], true) && $this->githubToken !== '') {
                $savedToken = $this->githubToken;
                $this->githubToken = '';
                try {
                    $context = stream_context_create([
                        'http' => [
                            'method' => 'GET',
                            'header' => $this->getGitHubHeaders(),
                            'timeout' => 30,
                            'ignore_errors' => true,
                            'follow_location' => 0,
                            'max_redirects' => 0
                        ]
                    ]);
                    $response = @file_get_contents($url, false, $context);
                } finally {
                    $this->githubToken = $savedToken;
                }
            }
        }

        if (!is_string($response)) {
            $this->debugLog('ERROR', 'Impossibile recuperare releases', [
                'error' => error_get_last()
            ]);
            return [];
        }

        $releases = json_decode($response, true);

        if (!is_array($releases) || !array_is_list($releases)) {
            $this->debugLog('ERROR', 'Risposta releases non valida', [
                'json_error' => json_last_error_msg(),
                'message' => is_array($releases) ? ($releases['message'] ?? 'non-list array') : 'not array'
            ]);
            return [];
        }

        $this->debugLog('INFO', 'Releases recuperate', [
            'count' => count($releases),
            'versions' => array_map(fn($r) => $r['tag_name'] ?? 'unknown', $releases)
        ]);

        return $releases;
    }

    /**
     * Download and extract update package
     * @return array{success: bool, path: string|null, error: string|null}
     */
    public function downloadUpdate(string $version): array
    {
        $this->debugLog('INFO', '=== INIZIO DOWNLOAD UPDATE ===', ['target_version' => $version]);

        try {
            // Get release info
            $this->debugLog('DEBUG', 'Recupero info release per versione', ['version' => $version]);
            $release = $this->getReleaseByVersion($version);

            if ($release === null) {
                $this->debugLog('ERROR', 'Release non trovata', ['version' => $version]);
                throw new Exception(__('Versione non trovata'));
            }

            $this->debugLog('INFO', 'Release trovata', [
                'tag' => $release['tag_name'],
                'name' => $release['name'] ?? 'N/A',
                'assets' => array_map(fn($a) => $a['name'], $release['assets'] ?? [])
            ]);

            [$downloadUrl, $selectedAssetName, $expectedDigest] = $this->releasePackageAsset($release);

            $this->debugLog('INFO', 'URL download selezionato', ['url' => $downloadUrl]);

            // Create temp directory
            if (!is_dir($this->tempPath)) {
                $this->debugLog('DEBUG', 'Creazione directory temporanea', ['path' => $this->tempPath]);
                if (!@mkdir($this->tempPath, 0755, true) && !is_dir($this->tempPath)) {
                    // Describe first: debugLog() writes to disk and would replace
                    // the mkdir error that error_get_last() has to report.
                    $cause = $this->describeWriteFailure($this->tempPath);
                    $this->debugLog('ERROR', 'Impossibile creare directory temporanea', [
                        'path' => $this->tempPath,
                        'error' => $cause
                    ]);
                    throw new Exception(__('Impossibile creare directory temporanea') . ' — ' . $cause);
                }
            }

            $zipPath = $this->tempPath . '/update.zip';
            $this->debugLog('DEBUG', 'Path file ZIP', ['path' => $zipPath]);

            $this->fetchVerifiedPackage($downloadUrl, $selectedAssetName, $expectedDigest, $zipPath);

            // Verify it's a valid zip
            $this->debugLog('DEBUG', 'Verifica integrità ZIP');
            $zip = new ZipArchive();
            $zipOpenResult = $zip->open($zipPath);

            if ($zipOpenResult !== true) {
                $zipErrors = [
                    ZipArchive::ER_EXISTS => 'File already exists',
                    ZipArchive::ER_INCONS => 'Zip archive inconsistent',
                    ZipArchive::ER_INVAL => 'Invalid argument',
                    ZipArchive::ER_MEMORY => 'Malloc failure',
                    ZipArchive::ER_NOENT => 'No such file',
                    ZipArchive::ER_NOZIP => 'Not a zip archive',
                    ZipArchive::ER_OPEN => 'Can\'t open file',
                    ZipArchive::ER_READ => 'Read error',
                    ZipArchive::ER_SEEK => 'Seek error',
                ];

                $this->debugLog('ERROR', 'File ZIP non valido', [
                    'error_code' => $zipOpenResult,
                    'error_message' => $zipErrors[$zipOpenResult] ?? 'Unknown error',
                    'file_size' => filesize($zipPath),
                    'file_first_bytes' => bin2hex(substr(file_get_contents($zipPath), 0, 20))
                ]);
                throw new Exception(__('File di aggiornamento non valido'));
            }

            $this->debugLog('INFO', 'ZIP valido', [
                'num_files' => $zip->numFiles,
                'status' => $zip->status,
                'comment' => $zip->comment ?: 'none'
            ]);

            // List first 10 files in ZIP for debugging
            $zipContents = [];
            for ($i = 0; $i < min(10, $zip->numFiles); $i++) {
                $zipContents[] = $zip->getNameIndex($i);
            }
            $this->debugLog('DEBUG', 'Contenuto ZIP (primi 10 file)', ['files' => $zipContents]);

            // Extract to temp directory - with fallback retry
            $extractPath = $this->tempPath . '/extracted';
            $this->debugLog('DEBUG', 'Estrazione ZIP', ['destination' => $extractPath]);

            // Create extraction directory
            if (!is_dir($extractPath)) {
                @mkdir($extractPath, 0775, true);
            }

            // Bug-hunt #4-3: zip-slip validation parity with the manual-upload
            // path at line ~1488. If the GitHub release URL is ever spoofed /
            // signed against an attacker-controlled key, an entry like
            // `../public/index.php` would silently overwrite production code.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if ($entry === false
                    || self::hasTraversalSegment($entry)
                    || str_starts_with($entry, '/')
                    || str_starts_with($entry, '\\')
                    || preg_match('/^[A-Za-z]:[\\\\\\/]/', $entry)
                ) {
                    $zip->close();
                    throw new Exception(__('Percorso non valido nel pacchetto'));
                }
            }

            $extractSpaceError = $this->extractionSpaceError($zip, $extractPath);
            if ($extractSpaceError !== null) {
                $zip->close();
                throw new Exception($extractSpaceError);
            }

            $extractionSuccess = $zip->extractTo($extractPath);

            // If extraction failed, try fallback to storage/tmp
            if (!$extractionSuccess) {
                $this->debugLog('WARNING', 'Estrazione fallita, tentativo con storage/tmp', [
                    'original_path' => $extractPath,
                    'zip_status' => $zip->status,
                    'last_error' => error_get_last()
                ]);

                // Clean up failed attempt
                if (is_dir($extractPath)) {
                    $this->deleteDirectory($extractPath);
                }

                // Try with storage/tmp instead
                $storageTmp = $this->rootPath . '/storage/tmp';
                if (!is_dir($storageTmp)) {
                    @mkdir($storageTmp, 0775, true);
                }

                $fallbackTempPath = $storageTmp . '/pinakes_update_' . uniqid('', true);
                @mkdir($fallbackTempPath, 0775, true);
                $extractPath = $fallbackTempPath . '/extracted';
                @mkdir($extractPath, 0775, true);

                // Update tempPath for cleanup later
                $this->tempPath = $fallbackTempPath;

                $this->debugLog('DEBUG', 'Retry estrazione con storage/tmp', [
                    'new_temp_path' => $fallbackTempPath,
                    'new_extract_path' => $extractPath
                ]);

                // Move ZIP to new location. On Docker / shared hosting with
                // different mount points, rename() across filesystems fails —
                // fall back to copy+unlink, and verify the copy actually landed.
                $newZipPath = $fallbackTempPath . '/update.zip';
                if (!@rename($zipPath, $newZipPath)) {
                    if (!@copy($zipPath, $newZipPath)) {
                        $err = error_get_last();
                        throw new Exception(sprintf(
                            __('Impossibile spostare il file ZIP nel fallback: %s'),
                            $err['message'] ?? 'unknown'
                        ));
                    }
                    // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                    @unlink($zipPath);
                }
                $zipPath = $newZipPath;

                // Re-open ZIP and extract
                $zip->close();
                $zip = new ZipArchive();
                if ($zip->open($zipPath) !== true) {
                    throw new Exception(__('Impossibile riaprire il file ZIP'));
                }

                $extractSpaceError = $this->extractionSpaceError($zip, $extractPath);
                if ($extractSpaceError !== null) {
                    $zip->close();
                    throw new Exception($extractSpaceError);
                }
                $extractionSuccess = $zip->extractTo($extractPath);
            }

            if (!$extractionSuccess) {
                // Describe FIRST, before anything else in this branch. Two
                // things would otherwise destroy the evidence: $zip->close()
                // flushes the archive and can raise its own error, and
                // debugLog() writes to disk — either replaces the extraction
                // error that error_get_last() has to report. It also has to
                // run before the cleanup below deletes the extraction path and
                // the ZIP, since once they are gone the probe can no longer
                // see the state that produced the failure.
                $cause = $this->describeWriteFailure($extractPath);
                $zipStatus = $zip->status;
                $zip->close();
                $this->debugLog('ERROR', 'Estrazione fallita definitivamente', [
                    'destination' => $extractPath,
                    'zip_status' => $zipStatus,
                    'last_error' => $cause
                ]);
                // Clean up
                if (is_dir($extractPath)) {
                    $this->deleteDirectory($extractPath);
                }
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                @unlink($zipPath);
                throw new Exception(__('Estrazione del pacchetto fallita') . ' — ' . $cause);
            }
            $zip->close();

            $this->debugLog('INFO', 'Estrazione completata', ['path' => $extractPath]);

            // Find the actual content directory (GitHub adds a prefix)
            $dirs = glob($extractPath . '/*', GLOB_ONLYDIR) ?: [];
            $this->debugLog('DEBUG', 'Directory estratte', ['dirs' => $dirs]);

            $contentPath = $this->findSourceDirectory($extractPath);
            if ($contentPath === null) {
                $this->debugLog('ERROR', 'Struttura pacchetto non valida: impossibile trovare directory sorgente', [
                    'extract_path' => $extractPath,
                    'dirs_found' => $dirs
                ]);
                throw new Exception(__('Struttura pacchetto non valida: directory sorgente non trovata'));
            }

            // Verify package structure
            $this->debugLog('DEBUG', 'Verifica struttura pacchetto', ['path' => $contentPath]);
            $requiredFiles = ['version.json', 'app', 'public', 'installer'];
            $foundFiles = [];
            $missingFiles = [];

            foreach ($requiredFiles as $required) {
                if (file_exists($contentPath . '/' . $required)) {
                    $foundFiles[] = $required;
                } else {
                    $missingFiles[] = $required;
                }
            }

            $this->debugLog('INFO', 'Verifica struttura', [
                'found' => $foundFiles,
                'missing' => $missingFiles
            ]);

            if (!empty($missingFiles)) {
                $this->debugLog('ERROR', 'Pacchetto incompleto', ['missing' => $missingFiles]);
            }

            return [
                'success' => true,
                'path' => $contentPath,
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Errore download/estrazione', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            return [
                'success' => false,
                'path' => null,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * The installable package of a release: the "pinakes-*.zip" asset, its
     * download URL and the sha256 digest GitHub computed for it.
     *
     * SECURITY: only that asset is installable. It is the artifact the release
     * workflow builds and that GitHub serves with an API "digest". The git
     * zipball is deliberately NOT a fallback: it has no digest, so its
     * integrity cannot be verified, and it lacks vendor/.
     *
     * @param array<string, mixed> $release
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function releasePackageAsset(array $release): array
    {
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (!is_array($asset) || !isset($asset['name']) || !preg_match('/pinakes.*\.zip$/i', (string) $asset['name'])) {
                continue;
            }
            $url = (string) ($asset['browser_download_url'] ?? '');
            if ($url === '') {
                continue;
            }
            $digest = isset($asset['digest']) && is_string($asset['digest']) ? $asset['digest'] : null;
            $this->debugLog('INFO', 'Trovato asset personalizzato', ['name' => $asset['name'], 'url' => $url, 'digest' => $digest ?? 'N/A']);
            return [$url, (string) $asset['name'], $digest];
        }
        $this->debugLog('ERROR', 'Nessun asset pacchetto verificabile (pinakes-*.zip) nella release', [
            'release' => $release['tag_name'] ?? 'N/A',
            'assets' => array_map(static fn($a) => is_array($a) ? ($a['name'] ?? '?') : '?', (array) ($release['assets'] ?? [])),
        ]);
        throw new Exception(__('La release non contiene un pacchetto installabile verificabile (pinakes-*.zip). Aggiornamento annullato.'));
    }

    /**
     * Download a release package straight to $zipPath and prove it is the one
     * GitHub published: its sha256 must equal the asset's API digest
     * ("sha256:<hex>", served over TLS by api.github.com). Fail-closed: no
     * valid digest, no install.
     *
     * The bytes go to disk as they arrive, never into a PHP string. Holding the
     * 30 MB package in memory, next to the backup the same request had just
     * written, is what an account with a fixed memory limit could not afford.
     */
    private function fetchVerifiedPackage(string $url, string $assetName, ?string $digest, string $zipPath): string
    {
        $expectedHash = null;
        if (is_string($digest) && stripos($digest, 'sha256:') === 0) {
            $candidate = strtolower(substr($digest, 7));
            if ($this->isValidSha256($candidate)) {
                $expectedHash = $candidate;
            }
        }
        if ($expectedHash === null) {
            $this->debugLog('ERROR', 'Nessun digest API valido per il pacchetto, rifiutato', ['asset' => $assetName]);
            throw new Exception(__('Verifica di integrità impossibile: la release non pubblica un digest sha256 valido. Installazione di un pacchetto non verificato rifiutata.'));
        }

        $partPath = $zipPath . '.part';
        $startTime = microtime(true);
        $this->debugLog('INFO', 'Inizio download file...', ['url' => $url]);

        $status = $this->streamToFile($url, $partPath, $this->isApiUrl($url));
        if (in_array($status, [401, 403], true) && $this->githubToken !== '') {
            $this->debugLog('WARNING', 'Download auth fallito, retry senza token', ['http_code' => $status]);
            $status = $this->streamToFile($url, $partPath, false);
        }
        $size = is_file($partPath) ? (int) filesize($partPath) : 0;
        $this->debugLog('INFO', 'Download terminato', [
            'http_code' => $status,
            'size_mb' => round($size / 1048576, 2),
            'time_seconds' => round(microtime(true) - $startTime, 2),
        ]);
        if ($status < 200 || $status >= 400 || $size < 1000) {
            @unlink($partPath);
            throw new Exception(__('Download fallito') . ': HTTP ' . $status . ($size < 1000 ? ' — ' . __('File di aggiornamento non valido (troppo piccolo)') : ''));
        }

        $actualHash = (string) hash_file('sha256', $partPath);
        if (!hash_equals($expectedHash, $actualHash)) {
            @unlink($partPath);
            $this->debugLog('ERROR', 'Digest del pacchetto non corrispondente', ['expected' => $expectedHash, 'actual' => $actualHash]);
            throw new Exception(__('Verifica di integrità fallita: l\'archivio scaricato non corrisponde al checksum atteso.'));
        }
        if (!@rename($partPath, $zipPath)) {
            $cause = $this->describeWriteFailure($zipPath);
            @unlink($partPath);
            throw new Exception(__('Impossibile salvare il file di aggiornamento') . ' — ' . $cause);
        }
        $this->debugLog('INFO', 'Integrità pacchetto verificata (sha256)', ['sha256' => $actualHash, 'path' => $zipPath]);
        return $actualHash;
    }

    /**
     * GET $url into $path, following redirects, writing as the bytes arrive.
     * Returns the final HTTP status (0 when no connection was made). cURL when
     * available, else a PHP stream.
     */
    private function streamToFile(string $url, string $path, bool $withAuth): int
    {
        $headers = $this->getGitHubHeaders('application/octet-stream', $withAuth);
        $out = @fopen($path, 'wb');
        if ($out === false) {
            throw new Exception(__('Impossibile salvare il file di aggiornamento') . ' — ' . $this->describeWriteFailure($path));
        }
        try {
            if (extension_loaded('curl')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_FILE => $out,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 10,
                    CURLOPT_TIMEOUT => 300,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_USERAGENT => 'Pinakes-Updater/1.0',
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_UNRESTRICTED_AUTH => false, // never resend the bearer across a cross-host redirect
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                ]);
                $ok = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($ok !== false) {
                    return $status;
                }
                $curlError = curl_error($ch);
                $this->debugLog('WARNING', 'cURL fallito', ['error' => $curlError, 'errno' => curl_errno($ch), 'http_code' => $status]);
                if ($status > 0) {
                    // The server answered and the transfer broke off (a timeout on a
                    // slow link, a dropped connection): say so, rather than let the
                    // partial file fail the checksum as if it had been tampered with
                    throw new Exception(__('Download fallito') . ': ' . $curlError);
                }
                if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
                    return 0;
                }
                // No connection at all: start the file over and try PHP's own stream
                ftruncate($out, 0);
                rewind($out);
            }
            return $this->streamWithPhp($url, $headers, $out);
        } finally {
            fclose($out);
        }
    }

    /**
     * The PHP-stream half of streamToFile(), for hosts without cURL. A 2xx
     * body that ends before its Content-Length (the server closed the
     * connection), a failed copy or a timeout is a broken-off download.
     *
     * @param list<string> $headers
     * @param resource $out
     */
    private function streamWithPhp(string $url, array $headers, $out): int
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => $headers,
            'timeout' => 300,
            'follow_location' => true,
            'ignore_errors' => true,
        ]]);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            return 0;
        }
        $meta = stream_get_meta_data($in);
        $copied = stream_copy_to_stream($in, $out);
        $timedOut = stream_get_meta_data($in)['timed_out'];
        fclose($in);

        $wrapper = (array) ($meta['wrapper_data'] ?? []);
        $status = $this->extractFinalHttpStatus($wrapper);
        // Content-Length of the last response block: a redirect's own headers come first
        $length = null;
        foreach ($wrapper as $line) {
            if (preg_match('#^HTTP/#i', (string) $line) === 1) {
                $length = null;
            } elseif (preg_match('/^Content-Length:\s*(\d+)\s*$/i', (string) $line, $m) === 1) {
                $length = (int) $m[1];
            }
        }
        if ($status >= 200 && $status < 300
            && ($copied === false || $timedOut || ($length !== null && $copied < $length))) {
            throw new Exception(__('Download fallito') . ': ' . __('trasferimento interrotto'));
        }
        return $status;
    }

    /**
     * Download the package of $version into a fresh directory under
     * storage/tmp, verified, ready for performUpdateFromFile(). The automatic
     * update runs in two requests, download then install, like a manual one:
     * one request that took the backup, the download and the install together
     * could outlast a proxy or FastCGI timeout on shared hosting (issue #450).
     *
     * @return array{success: bool, path: string|null, sha256: string|null, error: string|null}
     */
    public function downloadPackageForInstall(string $version): array
    {
        $this->debugLog('INFO', '=== DOWNLOAD PACCHETTO PER INSTALLAZIONE ===', ['target_version' => $version]);
        $dir = $this->rootPath . '/storage/tmp/manual_update_' . bin2hex(random_bytes(16));
        try {
            $imageBlock = $this->officialImageUpdateBlock();
            if ($imageBlock !== null) {
                throw new Exception($imageBlock);
            }
            $release = $this->getReleaseByVersion($version);
            if ($release === null) {
                throw new Exception(__('Versione non trovata'));
            }
            $packageBytes = $this->releaseAssetBytes($version);
            $spaceError = $this->checkFreeSpaceForUpdate($packageBytes > 0 ? $packageBytes * 4 : 0, null, true);
            if ($spaceError !== null) {
                throw new Exception($spaceError);
            }
            [$url, $assetName, $digest] = $this->releasePackageAsset($release);
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new Exception(__('Impossibile creare directory temporanea') . ' — ' . $this->describeWriteFailure($dir));
            }
            $sha256 = $this->fetchVerifiedPackage($url, $assetName, $digest, $dir . '/update.zip');
            return ['success' => true, 'path' => $dir, 'sha256' => $sha256, 'error' => null];
        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Download pacchetto fallito', ['error' => $e->getMessage()]);
            if (is_dir($dir)) {
                $this->deleteDirectory($dir);
            }
            return ['success' => false, 'path' => null, 'sha256' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Delete a package waiting for its install request, once another download
     * or upload has taken its place. Only a manual_update_* folder directly
     * under storage/tmp is removed.
     */
    public function discardPendingPackage(string $path): void
    {
        $expectedRoot = realpath($this->rootPath . '/storage/tmp');
        $realPath = realpath($path);
        if ($expectedRoot === false || $realPath === false || !is_dir($realPath)
            || dirname($realPath) !== $expectedRoot
            || !str_starts_with(basename($realPath), 'manual_update_')) {
            return;
        }
        $this->debugLog('INFO', 'Pacchetto in attesa sostituito, rimosso', ['path' => $realPath]);
        $this->deleteDirectory($realPath);
    }

    /**
     * Get release by version tag
     */
    protected function getReleaseByVersion(string $version): ?array
    {
        // The version becomes a path segment of the GitHub API URL. Every caller
        // (the legacy /admin/updates/perform body, the version.json of an
        // uploaded package feeding the patch lookups) must be a plain release
        // version, or a value like '1.0.0/../../x' would address another resource.
        if (preg_match(self::RELEASE_VERSION_PATTERN, $version) !== 1) {
            $this->debugLog('WARNING', 'Versione non valida per la ricerca della release', [
                'version' => mb_substr($version, 0, 64),
            ]);
            return null;
        }
        $tag = strpos($version, 'v') === 0 ? $version : 'v' . $version;

        // Memoized: the package download and both patch checks ask for the same
        // tag within one update run — collapse them to a single API call.
        if (array_key_exists($tag, $this->releaseByVersionCache)) {
            return $this->releaseByVersionCache[$tag];
        }

        $url = "https://api.github.com/repos/{$this->repoOwner}/{$this->repoName}/releases/tags/{$tag}";

        $this->debugLog('INFO', 'Recupero release per tag', [
            'version' => $version,
            'tag' => $tag,
            'url' => $url
        ]);

        try {
            $release = $this->makeGitHubRequest($url);
            // Only cache positive results: a transient API error must not pin a
            // null for the rest of the run (a later retry may legitimately succeed).
            if (is_array($release)) {
                $this->releaseByVersionCache[$tag] = $release;
            }
            return $release;
        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Errore recupero release per versione', [
                'version' => $version,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Size in bytes of the installable pinakes-*.zip asset of a release, or 0
     * when it cannot be determined. Used by the early space gate to account for
     * the download and its extraction; getReleaseByVersion() is memoised, so
     * asking here costs no extra GitHub round trip.
     */
    private function releaseAssetBytes(string $version): int
    {
        $release = $this->getReleaseByVersion($version);
        if (!is_array($release) || !isset($release['assets']) || !is_array($release['assets'])) {
            return 0;
        }
        foreach ($release['assets'] as $asset) {
            if (!is_array($asset) || !isset($asset['name']) || !is_string($asset['name'])) {
                continue;
            }
            if (preg_match('/pinakes.*\.zip$/i', $asset['name']) && isset($asset['size'])) {
                $size = (int) $asset['size'];
                return $size > 0 ? $size : 0;
            }
        }
        return 0;
    }

    /**
     * Save uploaded update package to temp directory
     * @return array{success: bool, path: string|null, error: string|null}
     */
    public function saveUploadedPackage(\Psr\Http\Message\UploadedFileInterface $uploadedFile): array
    {
        $this->debugLog('INFO', '=== SALVATAGGIO PACCHETTO MANUALE ===');

        try {
            // Create temp directory for uploaded package
            $uploadTempPath = $this->rootPath . '/storage/tmp/manual_update_' . bin2hex(random_bytes(16));

            if (!@mkdir($uploadTempPath, 0755, true) && !is_dir($uploadTempPath)) {
                throw new Exception(
                    __('Impossibile creare directory temporanea per upload')
                    . ' — ' . $this->describeWriteFailure($uploadTempPath)
                );
            }

            $this->debugLog('DEBUG', 'Directory temporanea creata', ['path' => $uploadTempPath]);

            // Save uploaded file
            $zipPath = $uploadTempPath . '/update.zip';
            $uploadedFile->moveTo($zipPath);

            $this->debugLog('INFO', 'File caricato salvato', [
                'path' => $zipPath,
                'size' => filesize($zipPath)
            ]);

            // Verify it's a valid ZIP
            $zip = new ZipArchive();
            $zipOpenResult = $zip->open($zipPath);

            if ($zipOpenResult !== true) {
                $this->debugLog('ERROR', 'File ZIP non valido', ['error_code' => $zipOpenResult]);
                $this->deleteDirectory($uploadTempPath);
                throw new Exception(__('Il file caricato non è un archivio ZIP valido'));
            }

            $fileCount = $zip->numFiles;
            $zip->close();

            $this->debugLog('INFO', 'Verifica ZIP completata', [
                'file_count' => $fileCount
            ]);

            if ($fileCount === 0) {
                $this->deleteDirectory($uploadTempPath);
                throw new Exception(__('L\'archivio ZIP è vuoto'));
            }

            return [
                'success' => true,
                'path' => $uploadTempPath,
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Errore salvataggio pacchetto', [
                'error' => $e->getMessage()
            ]);
            return [
                'success' => false,
                'path' => null,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Perform update from manually uploaded package
     * This method bypasses GitHub API and uses a local ZIP file
     * @return array{success: bool, error: string|null, backup_path: string|null}
     */
    public function performUpdateFromFile(string $uploadTempPath): array
    {
        // Same refusal as the automatic route: the manual upload is the fallback
        // an operator reaches for next, and it rewrites the same container layer.
        $imageBlock = $this->officialImageUpdateBlock();
        if ($imageBlock !== null) {
            $this->debugLog('INFO', 'Aggiornamento manuale rifiutato: immagine Docker ufficiale');
            return ['success' => false, 'error' => $imageBlock, 'backup_path' => null];
        }

        $lockFile = $this->rootPath . '/storage/cache/update.lock';
        $lockHandle = null;

        // Validate and canonicalize upload path to prevent path traversal
        $expectedRoot = realpath($this->rootPath . '/storage/tmp');
        $realUploadPath = realpath($uploadTempPath);

        if ($expectedRoot === false || $realUploadPath === false ||
            strpos($realUploadPath, $expectedRoot . DIRECTORY_SEPARATOR) !== 0 ||
            !str_starts_with(basename($realUploadPath), 'manual_update_')) {
            $this->debugLog('ERROR', 'Percorso upload non valido', ['path' => $uploadTempPath]);
            return [
                'success' => false,
                'error' => __('Percorso upload non valido'),
                'backup_path' => null
            ];
        }
        $uploadTempPath = $realUploadPath;

        $this->debugLog('INFO', '========================================');
        $this->debugLog('INFO', '=== PERFORM UPDATE FROM FILE - INIZIO ===');
        $this->debugLog('INFO', '========================================', [
            'current_version' => $this->getCurrentVersion(),
            'upload_temp_path' => $uploadTempPath,
            'php_version' => PHP_VERSION
        ]);

        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        // Ownership flag: only the request that actually acquires the update lock
        // (and turns maintenance on) may tear the state down. Set true below,
        // right after flock + enableMaintenanceMode succeed.
        /** @var bool $ownsUpdate Raised to true below, after the lock is held; the handler reads it by reference at shutdown. */
        $ownsUpdate = false;
        register_shutdown_function(function () use ($maintenanceFile, &$ownsUpdate) {
            // Guard: a request rejected because another update already holds the
            // lock (flock failed) must NOT remove the active update's maintenance
            // flag — that would expose the site mid-copy. Only the owner cleans
            // up; the persistent lock inode is governed solely by flock.
            if (!$ownsUpdate) {
                return;
            }
            // The update runs entirely within this request (set_time_limit(0) +
            // ignore_user_abort), so once it ends — success, handled failure or a
            // fatal — maintenance MUST be lifted. Clear the flag UNCONDITIONALLY
            // so a non-fatal early return (or a caught exception that skipped
            // disableMaintenanceMode) can't leave the site stuck until the
            // 30-minute stale sweep. An OS SIGKILL/OOM still bypasses shutdown
            // handlers — the stale-file sweep is the last resort for that.
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                error_log("[Updater DEBUG] FATAL ERROR during manual update: " . json_encode($error));
            }
            if (file_exists($maintenanceFile)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                @unlink($maintenanceFile);
            }
        });

        set_time_limit(0);
        ignore_user_abort(true); // Prevent interruption if user closes browser

        $currentMemory = ini_get('memory_limit');
        if ($currentMemory !== '-1') {
            $memoryBytes = $this->parseMemoryLimit($currentMemory);
            $minMemory = 256 * 1024 * 1024;
            if ($memoryBytes < $minMemory) {
                @ini_set('memory_limit', '256M');
                $this->debugLog('INFO', 'Memory limit aumentato', [
                    'from' => $currentMemory,
                    'to' => '256M'
                ]);
            }
        }

        // Acquire lock
        $lockDir = dirname($lockFile);
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }

        $lockHandle = @fopen($lockFile, 'c');
        if (!$lockHandle) {
            $this->debugLog('ERROR', 'Impossibile creare lock file', ['path' => $lockFile]);
            return [
                'success' => false,
                'error' => __('Impossibile creare il file di lock per l\'aggiornamento'),
                'backup_path' => null
            ];
        }

        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            $this->debugLog('WARNING', 'Aggiornamento già in corso');
            return [
                'success' => false,
                'error' => __('Un altro aggiornamento è già in corso. Riprova più tardi.'),
                'backup_path' => null
            ];
        }

        ftruncate($lockHandle, 0);
        fwrite($lockHandle, (string)getmypid());
        fflush($lockHandle);

        $this->enableMaintenanceMode();
        // We hold the lock and maintenance is on: this request now owns the
        // update state, so its shutdown handler is cleared to tear it down.
        $ownsUpdate = true;

        $backupResult = ['path' => null, 'success' => false, 'error' => null];
        $result = null;

        try {
            // PRE-FLIGHT (issue #422): same early gate as the automatic route.
            // This is the path an operator reaches for AFTER the automatic
            // update failed, so it is the one most likely to run on an account
            // that is already short of room; it had no space check at all
            // before the backup and the extraction.
            $uploadedZip = $uploadTempPath . '/update.zip';
            $uploadedBytes = is_file($uploadedZip) ? (int) filesize($uploadedZip) : 0;
            $spaceError = $this->checkFreeSpaceForUpdate($uploadedBytes > 0 ? $uploadedBytes * 4 : 0, null, true);
            if ($spaceError !== null) {
                $this->debugLog('ERROR', 'Preflight iniziale: spazio insufficiente', ['detail' => $spaceError]);
                throw new Exception($spaceError);
            }

            // Step 1: Backup
            $this->debugLog('INFO', '>>> STEP 1: Creazione backup <<<');
            $backupResult = $this->createBackup();
            if (!$backupResult['success']) {
                throw new Exception(__('Backup fallito') . ': ' . $backupResult['error']);
            }
            $this->debugLog('INFO', 'Backup completato', ['path' => $backupResult['path']]);

            // Step 2: Extract uploaded ZIP
            $this->debugLog('INFO', '>>> STEP 2: Estrazione pacchetto caricato <<<');
            $zipPath = $uploadedZip;

            if (!file_exists($zipPath)) {
                throw new Exception(__('Pacchetto caricato non trovato'));
            }

            $extractPath = $uploadTempPath . '/extracted';
            if (!@mkdir($extractPath, 0755, true) && !is_dir($extractPath)) {
                throw new Exception(
                    __('Impossibile creare directory di estrazione')
                    . ' — ' . $this->describeWriteFailure($extractPath)
                );
            }

            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new Exception(__('Impossibile aprire il pacchetto ZIP'));
            }

            // Validate ZIP entries to prevent Zip Slip vulnerability
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if ($entry === false ||
                    self::hasTraversalSegment($entry) ||
                    str_starts_with($entry, '/') ||
                    str_starts_with($entry, '\\') ||
                    preg_match('/^[A-Za-z]:[\\\\\\/]/', $entry)) {
                    $zip->close();
                    throw new Exception(__('Percorso non valido nel pacchetto'));
                }
            }

            $extractSpaceError = $this->extractionSpaceError($zip, $extractPath);
            if ($extractSpaceError !== null) {
                $zip->close();
                throw new Exception($extractSpaceError);
            }

            if (!$zip->extractTo($extractPath)) {
                // Describe before close(): flushing the archive can raise an
                // error of its own and replace the extraction failure that
                // error_get_last() has to report. An extraction that runs out
                // of room says nothing about the package; say which it was.
                $cause = $this->describeWriteFailure($extractPath);
                $zip->close();
                throw new Exception(
                    __('Estrazione del pacchetto fallita') . ' — ' . $cause
                );
            }
            $zip->close();

            $this->debugLog('INFO', 'Estrazione completata', ['path' => $extractPath]);

            // Find the actual source directory (handle GitHub ZIP structure)
            $sourcePath = $this->findSourceDirectory($extractPath);
            if ($sourcePath === null) {
                throw new Exception(__('Struttura pacchetto non valida'));
            }

            // Detect version from package
            $targetVersion = $this->detectVersionFromPackage($sourcePath);
            $this->debugLog('INFO', 'Versione rilevata dal pacchetto', ['version' => $targetVersion]);

            // Step 2.5: Apply pre-update patch (if available)
            $this->debugLog('INFO', '>>> STEP 2.5: Pre-update patch check <<<');
            $patchResult = $this->applyPreUpdatePatch($targetVersion);
            if (!$patchResult['success']) {
                // A present-but-unverifiable pre-update patch blocks the update.
                throw new Exception($patchResult['error'] ?? __('Patch pre-aggiornamento non verificabile.'));
            }
            if ($patchResult['applied']) {
                $this->debugLog('INFO', 'Pre-update patch applicato', [
                    'patches' => $patchResult['patches']
                ]);
            }

            // Step 3: Install
            $this->debugLog('INFO', '>>> STEP 3: Installazione aggiornamento <<<');
            $installResult = $this->installUpdate($sourcePath, $targetVersion);
            if (!$installResult['success']) {
                throw new Exception(__('Installazione fallita') . ': ' . $installResult['error']);
            }
            $this->debugLog('INFO', 'Installazione completata');

            // Step 4: Apply post-install patch (if available)
            $this->debugLog('INFO', '>>> STEP 4: Post-install patch check <<<');
            $postPatchResult = $this->applyPostInstallPatch($targetVersion);
            $postPatchWarning = null;
            if (!$postPatchResult['success']) {
                // The core update is ALREADY committed at this point (Step 3 copied
                // the files, ran migrations and wrote version.json). A present-but-
                // unverifiable post-install patch was NOT executed (security: never
                // run unverified code — applyPostInstallPatch already declined it),
                // but the update itself succeeded. Throwing here would report
                // "update failed" on a correctly-upgraded install and push the admin
                // to needlessly restore the backup. Record a non-fatal warning instead.
                $postPatchWarning = $postPatchResult['error'] ?? __('Patch post-installazione non verificabile.');
                $this->debugLog('WARNING', 'Post-install patch non verificabile — update mantenuto, patch non eseguita', [
                    'warning' => $postPatchWarning
                ]);
            } elseif ($postPatchResult['applied']) {
                $this->debugLog('INFO', 'Post-install patch applicato', [
                    'patches' => $postPatchResult['patches']
                ]);
            }

            // Cleanup uploaded files
            $this->deleteDirectory($uploadTempPath);

            $result = [
                'success' => true,
                'error' => null,
                'warning' => $postPatchWarning,
                'backup_path' => $backupResult['path']
            ];

            $this->debugLog('INFO', '========================================');
            $this->debugLog('INFO', '=== AGGIORNAMENTO MANUALE COMPLETATO ===');
            $this->debugLog('INFO', '========================================');

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'AGGIORNAMENTO MANUALE FALLITO', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);

            // Cleanup on failure
            if (file_exists($uploadTempPath)) {
                $this->deleteDirectory($uploadTempPath);
            }

            $result = [
                'success' => false,
                'error' => $e->getMessage(),
                'backup_path' => $backupResult['path'] ?? null
            ];
        } finally {
            $this->cleanup();

            // The outcome is written while the lock is still held, so a page
            // whose request a proxy dropped (#450) reads a final answer as
            // soon as it sees the lock free, failures before installUpdate()
            // (space, backup, extraction, package checks) included: those
            // leave no update_logs row of their own.
            $this->recordUpdateOutcome($result ?? ['success' => false, 'error' => null]);

            // Normal cleanup is complete while this request still owns the
            // lock. Disarm the shutdown fallback before releasing it: once
            // another request acquires the lock, this request must never remove
            // that new owner's maintenance flag at shutdown.
            $ownsUpdate = false;

            if (\is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }

            // Keep the lock inode persistent. Its state is the flock, not file
            // existence; unlinking a shared lock file creates an inode race.
        }

        return $result;
    }

    /**
     * Find the source directory in extracted package (handles GitHub ZIP structure)
     */
    private function findSourceDirectory(string $extractPath): ?string
    {
        // Check if root directory already has the expected structure (flat package)
        if (is_dir($extractPath . '/app') && is_dir($extractPath . '/public')) {
            $this->debugLog('DEBUG', 'Source directory trovata (root)', ['path' => $extractPath]);
            return $extractPath;
        }

        // GitHub releases create a top-level directory like "Pinakes-0.4.8" or "fabiodalez-dev-Pinakes-abc123"
        // We need to find it
        $items = @scandir($extractPath);
        if ($items === false) {
            return null;
        }

        $items = array_diff($items, ['.', '..']);

        // If there's only one directory, that's our source
        if (count($items) === 1) {
            $firstItem = $extractPath . '/' . reset($items);
            if (is_dir($firstItem)) {
                $this->debugLog('DEBUG', 'Source directory trovata (single dir)', ['path' => $firstItem]);
                return $firstItem;
            }
        }

        // Look for directory with common patterns
        foreach ($items as $item) {
            $itemPath = $extractPath . '/' . $item;
            if (is_dir($itemPath)) {
                // Check if it looks like a Pinakes directory (has app/, public/, etc.)
                if (is_dir($itemPath . '/app') && is_dir($itemPath . '/public')) {
                    $this->debugLog('DEBUG', 'Source directory trovata (pattern match)', ['path' => $itemPath]);
                    return $itemPath;
                }
            }
        }

        $this->debugLog('ERROR', 'Source directory non trovata', [
            'extract_path' => $extractPath,
            'items' => $items
        ]);
        return null;
    }

    /**
     * Detect version from package by reading version.json, version.txt or composer.json
     */
    private function detectVersionFromPackage(string $sourcePath): string
    {
        // Try version.json first
        $versionJsonFile = $sourcePath . '/version.json';
        if (file_exists($versionJsonFile)) {
            $versionData = json_decode((string)file_get_contents($versionJsonFile), true);
            if (isset($versionData['version']) && !empty($versionData['version'])) {
                return ltrim($versionData['version'], 'v');
            }
        }

        // Try version.txt
        $versionFile = $sourcePath . '/version.txt';
        if (file_exists($versionFile)) {
            $version = trim((string)file_get_contents($versionFile));
            if (!empty($version)) {
                return $version;
            }
        }

        // Try composer.json
        $composerFile = $sourcePath . '/composer.json';
        if (file_exists($composerFile)) {
            $composer = json_decode((string)file_get_contents($composerFile), true);
            if (isset($composer['version'])) {
                return ltrim($composer['version'], 'v');
            }
        }

        // Default to "manual" if can't detect
        return 'manual-' . date('Y-m-d-His');
    }

    /**
     * Create backup before update
     * @return array{success: bool, path: string|null, error: string|null}
     */
    public function createBackup(): array
    {
        $logId = null;

        $this->debugLog('INFO', '=== INIZIO BACKUP ===');

        try {
            // The complete-backup logic lives in BackupManager. The pre-update
            // backup is DB-only by default; the admin can opt into bundling the
            // uploaded files via the backup.pre_update_include_files setting.
            $includeFiles = (new SettingsRepository($this->db))
                ->get('backup', 'pre_update_include_files', '0') === '1';
            $scope = $includeFiles ? 'full' : 'db';

            $this->debugLog('INFO', 'Inizio backup', ['scope' => $scope]);
            $result = (new BackupManager($this->db, $this->rootPath))->createBackup($scope);

            // Record the history row against the actual backup file path (or the
            // backups dir on failure, where path is null).
            $logId = $this->logUpdateStart($this->getCurrentVersion(), 'backup', (string) ($result['path'] ?? $this->backupPath));

            if (!$result['success']) {
                $this->debugLog('ERROR', 'Backup fallito', ['error' => $result['error']]);
                throw new Exception((string) $result['error']);
            }

            $this->logUpdateComplete($logId, true);
            $this->debugLog('INFO', 'Backup completato con successo', ['path' => $result['path']]);

            return [
                'success' => true,
                'path' => $result['path'],
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Errore durante backup', [
                'exception' => get_class($e),
                'message' => $e->getMessage()
            ]);

            if ($logId !== null) {
                $this->logUpdateComplete($logId, false, $e->getMessage());
            }

            return [
                'success' => false,
                'path' => null,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Get list of available backups
     * @return array<array{name: string, path: string, size: int, date: string}>
     */
    public function getBackupList(): array
    {
        $backups = [];

        if (!is_dir($this->backupPath)) {
            return $backups;
        }

        $dirs = glob($this->backupPath . '/update_*', GLOB_ONLYDIR) ?: [];

        foreach ($dirs as $dir) {
            $name = basename($dir);
            $dbFile = $dir . '/database.sql';
            $size = file_exists($dbFile) ? filesize($dbFile) : 0;

            $dateStr = str_replace('update_', '', $name);
            $dateStr = str_replace('_', ' ', $dateStr);

            $backups[] = [
                'name' => $name,
                'path' => $dir,
                'size' => $size,
                'date' => $dateStr,
                'created_at' => filemtime($dir)
            ];
        }

        usort($backups, fn($a, $b) => $b['created_at'] - $a['created_at']);

        return $backups;
    }

    /**
     * Delete a backup
     * @return array{success: bool, error: string|null}
     */
    public function deleteBackup(string $backupName): array
    {
        if ($backupName === '' || $backupName === '.' || preg_match('/[\/\\\\]|\.\./', $backupName)) {
            return ['success' => false, 'error' => __('Nome backup non valido')];
        }

        $backupPath = $this->backupPath . '/' . $backupName;

        if (!is_dir($backupPath)) {
            return ['success' => false, 'error' => __('Backup non trovato')];
        }

        $realBackupPath = realpath($backupPath);
        $realBackupDir = realpath($this->backupPath);

        if ($realBackupPath === false || $realBackupDir === false ||
            !str_starts_with($realBackupPath, $realBackupDir . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'error' => __('Percorso backup non valido')];
        }

        try {
            $this->deleteDirectory($backupPath);
            return ['success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get backup file path for download
     * @return array{success: bool, path: string|null, filename: string|null, error: string|null}
     */
    public function getBackupDownloadPath(string $backupName): array
    {
        if (preg_match('/[\/\\\\]|\.\./', $backupName)) {
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => __('Nome backup non valido')];
        }

        $backupPath = $this->backupPath . '/' . $backupName;
        $dbFile = $backupPath . '/database.sql';

        if (!file_exists($dbFile)) {
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => __('File backup non trovato')];
        }

        $realDbFile = realpath($dbFile);
        $realBackupDir = realpath($this->backupPath);

        if ($realDbFile === false || $realBackupDir === false ||
            !str_starts_with($realDbFile, $realBackupDir . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => __('Percorso backup non valido')];
        }

        return [
            'success' => true,
            'path' => $realDbFile,
            'filename' => $backupName . '.sql',
            'error' => null
        ];
    }

    /**
     * Install update from extracted path
     * @return array{success: bool, error: string|null}
     */
    public function installUpdate(string $sourcePath, string $targetVersion): array
    {
        $appBackupPath = null;
        $logId = null;

        $this->debugLog('INFO', '=== INIZIO INSTALLAZIONE UPDATE ===', [
            'source' => $sourcePath,
            'target_version' => $targetVersion
        ]);

        try {
            $currentVersion = $this->getCurrentVersion();

            // Verify source exists
            if (!is_dir($sourcePath)) {
                $this->debugLog('ERROR', 'Directory sorgente non trovata', ['path' => $sourcePath]);
                throw new Exception(__('Directory sorgente non trovata'));
            }

            // Verify it's a valid Pinakes package
            $requiredPaths = ['version.json', 'app', 'public', 'installer'];
            foreach ($requiredPaths as $required) {
                if (!file_exists($sourcePath . '/' . $required)) {
                    $this->debugLog('ERROR', 'File/directory mancante nel pacchetto', [
                        'missing' => $required,
                        'source' => $sourcePath
                    ]);
                    throw new Exception(sprintf(__('Pacchetto di aggiornamento non valido: manca %s'), $required));
                }
            }

            // PRE-FLIGHT (issue #205): dry-run writability check over the whole
            // package BEFORE touching a single file. checkRequirements() only
            // verifies root/backup/storage, so an unwritable subdirectory (e.g.
            // public/assets on installs where the PHP user cannot create NEW
            // entries there) used to fail MID-COPY, leaving a partially updated
            // install. Fail here instead, listing the exact paths to fix.
            $unwritable = $this->verifyWritableTargets($sourcePath, $this->rootPath);
            if ($unwritable !== []) {
                $this->debugLog('ERROR', 'Preflight: percorsi non scrivibili', ['paths' => $unwritable]);
                throw new Exception($this->unwritablePathsMessage($unwritable));
            }

            // PRE-FLIGHT (issue #422): free space. The next step copies the whole
            // application aside for rollback, so an account that is nearly full
            // fails MID-COPY on whatever file the loop happens to reach — an
            // error naming a file in vendor/ that says nothing about the real
            // cause, which is exactly how a healthy release once looked broken.
            // Refuse here, with the numbers, instead of failing halfway.
            $spaceError = $this->checkFreeSpaceForUpdate(0, $sourcePath);
            if ($spaceError !== null) {
                $this->debugLog('ERROR', 'Preflight: spazio insufficiente', ['detail' => $spaceError]);
                throw new Exception($spaceError);
            }

            // Log update start
            $logId = $this->logUpdateStart($currentVersion, $targetVersion, null);

            // Backup current app files
            $this->debugLog('INFO', 'Backup file applicazione per rollback');
            $appBackupPath = $this->backupAppFiles();

            // Copy files
            $this->debugLog('INFO', 'Copia file aggiornamento');
            $this->copyDirectory($sourcePath, $this->rootPath);

            // Shipped files that live under a preserved directory and must
            // still follow the release (copyDirectory() keeps the old copy).
            $this->healPreservedPackagedFiles($sourcePath);

            // Update bundled plugins (copyDirectory skips storage/plugins via preservePaths)
            $this->debugLog('INFO', 'Aggiornamento plugin bundled');
            $this->updateBundledPlugins($sourcePath);

            // Sync DB rows for bundled plugins that are NEW in this release
            // (no previous row in `plugins`). Without this, the new rows are
            // inserted only on the next HTTP request
            // (public/index.php → loadActivePlugins → autoRegisterBundledPlugins).
            // That meant an admin viewing /admin/plugins right after upgrade
            // saw the old plugin list until a second page load. Run it here
            // so the admin list is correct on first view post-upgrade.
            try {
                // Same constructor shape as config/container.php:163-168. Reusing
                // the inline build keeps the Updater free of the DI container.
                $pluginManager = new PluginManager($this->db, new HookManager($this->db));
                $registered    = $pluginManager->autoRegisterBundledPlugins();
                $this->debugLog('INFO', 'Sync plugin bundled post-install', ['registered' => $registered]);
            } catch (\Throwable $e) {
                $this->debugLog('WARNING', 'Auto-register plugin bundled non riuscito (non bloccante)', [
                    'error' => $e->getMessage(),
                ]);
            }

            // Clean up orphan files
            $this->debugLog('INFO', 'Pulizia file orfani');
            $this->cleanupOrphanFiles($sourcePath);

            // Run database migrations
            $this->debugLog('INFO', 'Esecuzione migrazioni database', [
                'from' => $currentVersion,
                'to' => $targetVersion
            ]);
            $migrationResult = $this->runMigrations($currentVersion, $targetVersion);

            if (!$migrationResult['success']) {
                $this->debugLog('ERROR', 'Migrazione fallita', [
                    'error' => $migrationResult['error'],
                    'executed' => $migrationResult['executed']
                ]);
                throw new Exception($migrationResult['error']);
            }

            $this->debugLog('INFO', 'Migrazioni completate', [
                'executed' => $migrationResult['executed']
            ]);

            // A migration recorded as executed is not proof its statements
            // ran (the 0.3.x updater dropped comment-led statements): add any
            // table or column of schema.sql the database still lacks.
            try {
                $repair = SchemaRepair::repair($this->db, $this->rootPath);
                $this->debugLog('INFO', 'Verifica schema completata', $repair);
            } catch (\Throwable $e) {
                $this->debugLog('WARNING', 'Verifica schema non riuscita (non bloccante)', [
                    'error' => $e->getMessage(),
                ]);
            }

            // Some migrations (e.g. 0.7.20 loan-state cleanup) change occupancy by
            // rewriting prestiti rows directly; re-derive copie.stato and the
            // libri.copie_disponibili/stato display caches so they stay consistent.
            $this->recalculateAfterMigrations();

            // Fix file permissions
            $this->debugLog('INFO', 'Fix permessi file');
            $this->fixPermissions();

            // Mark update as complete
            $this->logUpdateComplete($logId, true);

            // Cleanup app backup (temp files cleanup handled by caller's finally block)
            if ($appBackupPath !== '' && is_dir($appBackupPath)) {
                $this->deleteDirectory($appBackupPath);
            }

            $this->debugLog('INFO', '=== INSTALLAZIONE COMPLETATA CON SUCCESSO ===');

            return [
                'success' => true,
                'error' => null
            ];

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Errore durante installazione', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);

            // Attempt rollback
            if ($appBackupPath !== null && is_dir($appBackupPath)) {
                try {
                    $this->debugLog('WARNING', 'Tentativo rollback', ['backup' => $appBackupPath]);
                    $this->restoreAppFiles($appBackupPath);
                    $this->debugLog('INFO', 'Rollback completato');
                } catch (\Throwable $rollbackError) {
                    $this->debugLog('ERROR', 'Rollback fallito', [
                        'error' => $rollbackError->getMessage()
                    ]);
                }
            }

            if ($logId !== null) {
                $this->logUpdateComplete($logId, false, $e->getMessage());
            }

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Space needed by an update, in bytes: the rollback copy of the directories
     * backupAppFiles() duplicates, plus a margin for the new files landing
     * alongside the old ones during the copy.
     */
    private function estimateUpdateSpace(): int
    {
        if ($this->estimateCache !== null) {
            return $this->estimateCache;
        }
        $total = 0;
        foreach (self::APP_BACKUP_DIRS as $dir) {
            $total += $this->directorySize($this->rootPath . '/' . $dir);
        }
        // 30% margin: the copy writes new files before the old ones are gone,
        // and a partially-fitting update is the failure mode being prevented.
        return $this->estimateCache = (int) ($total * 1.3);
    }

    /**
     * The same figure, cheap enough to put on a page that renders often.
     *
     * estimateUpdateSpace() walks APP_BACKUP_DIRS — around 5.000 files once
     * vendor/ is included. That is a fair price to pay before an update, and the
     * wrong price to pay on every render of the updates panel, which is exactly
     * the page an operator reloads while trying to free space.
     *
     * Cached against the installed version, because the version is what changes
     * when those directories change: an update replaces the tree AND bumps
     * version.json, so the next read after an update misses and recomputes once.
     * A rebuild of public/assets without a version bump would leave the number
     * stale, which is a development scenario, not a production one — and the
     * gate never reads this, it always measures for real.
     */
    private function cachedUpdateSpaceEstimate(): int
    {
        $version = $this->getCurrentVersion();
        $settings = new SettingsRepository($this->db);
        $cached = $settings->get('updater', 'space_estimate', null);

        if (is_string($cached) && $cached !== '') {
            $parts = explode(':', $cached, 2);
            if (count($parts) === 2 && $parts[0] === $version && ctype_digit($parts[1])) {
                return (int) $parts[1];
            }
        }

        $estimate = $this->estimateUpdateSpace();
        $settings->set('updater', 'space_estimate', $version . ':' . $estimate);
        return $estimate;
    }

    /** Size of a directory in bytes; 0 when it does not exist or cannot be read. */
    private function directorySize(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }
        $bytes = 0;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $bytes += (int) $file->getSize();
                }
            }
        } catch (\Throwable $e) {
            $this->debugLog('DEBUG', 'Impossibile misurare directory', ['path' => $path, 'error' => $e->getMessage()]);
        }
        return $bytes;
    }

    /**
     * Refuse the update when the space it needs is not there. Returns the
     * message to show, or null when there is room.
     *
     * Two checks, because neither alone is enough on shared hosting:
     * disk_free_space() sees the FILESYSTEM, which on a cPanel account can
     * report tens of gigabytes free while the account's own quota is exhausted;
     * and a real allocation proves what the account can actually do right now.
     * The allocation is for the WHOLE requirement — proving that 16 MB can be
     * written says nothing about an account with 50 MB of headroom facing a
     * 120 MB update, which is precisely the failure this gate exists to stop.
     *
     * @param int $extraBytes Space the caller knows it is about to consume on
     *        top of the rollback copy (the release ZIP and its extracted tree,
     *        the pre-update backup archive). 0 when there is nothing to add.
     */
    private function checkFreeSpaceForUpdate(int $extraBytes = 0, ?string $sourcePath = null, bool $beforeBackup = false): ?string
    {
        $requirements = $this->installationSpaceRequirements($sourcePath);
        $tmp = $this->rootPath . '/storage/tmp';
        $requirements[$tmp] = ($requirements[$tmp] ?? 0) + $this->estimateUpdateSpace() + max(0, $extraBytes);
        if ($beforeBackup) {
            // The SQL dump and its ZIP coexist. Full backups also include uploads.
            $dumpBytes = 0;
            $result = $this->db->query("SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes
                FROM information_schema.tables WHERE table_schema = DATABASE()");
            if ($result instanceof \mysqli_result) {
                $row = $result->fetch_assoc();
                $dumpBytes = (int) ceil((float) ($row['bytes'] ?? 0) * 1.5);
                $result->free();
            }
            $archiveBytes = max(1024 * 1024, $dumpBytes);
            if ((new SettingsRepository($this->db))->get('backup', 'pre_update_include_files', '0') === '1') {
                // The same roots BackupManager::FILE_ROOTS archives (#480 added storage/digital).
                $archiveBytes += $this->directorySize($this->rootPath . '/public/uploads')
                    + $this->directorySize($this->rootPath . '/storage/uploads/plugins')
                    + $this->directorySize($this->rootPath . '/storage/digital');
            }
            $backup = $this->rootPath . '/storage/backups';
            $requirements[$backup] = ($requirements[$backup] ?? 0) + (int) ceil($archiveBytes * 1.1);
            $systemTmp = sys_get_temp_dir();
            $requirements[$systemTmp] = ($requirements[$systemTmp] ?? 0) + max(1024 * 1024, $dumpBytes);
        }
        return $this->checkSpaceRequirements($requirements);
    }

    /**
     * Budget writes by destination directory, including nested mounts. Before the
     * package is known, walk the installed application; at install time use the
     * actual incoming tree. Budgeting complete files is deliberately conservative.
     * @return array<string, int>
     */
    private function installationSpaceRequirements(?string $sourcePath): array
    {
        $requirements = [$this->rootPath => 4096, $this->rootPath . '/storage/backups' => 4096];
        $trees = $sourcePath !== null ? ['' => $sourcePath] : [];
        if ($sourcePath === null) {
            foreach (self::APP_BACKUP_DIRS as $dir) {
                $trees[$dir] = $this->rootPath . '/' . $dir;
            }
        }
        foreach ($trees as $prefix => $tree) {
            if (!is_dir($tree)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isLink()) {
                    continue;
                }
                $relative = ($prefix === '' ? '' : $prefix . '/')
                    . substr(str_replace('\\', '/', $item->getPathname()), strlen($tree) + 1);
                $target = $this->rootPath . '/' . $relative;
                foreach ($this->skipPaths as $skip) {
                    if (str_starts_with($relative, $skip)) {
                        continue 2;
                    }
                }
                foreach ($this->preservePaths as $preserve) {
                    // Bundled plugin files are installed by updateBundledPlugins().
                    if ($preserve !== 'storage/plugins' && str_starts_with($relative, $preserve) && file_exists($target)) {
                        continue 2;
                    }
                }
                if ($this->isCustomLocalePath($relative) && file_exists($target)) {
                    continue;
                }
                $dir = $item->isDir() ? $target : dirname($target);
                $bytes = $item->isDir() ? 4096 : max(4096, (int) ceil($item->getSize() / 4096) * 4096);
                $requirements[$dir] = ($requirements[$dir] ?? 0) + $bytes;
            }
        }
        return $requirements;
    }

    /**
     * Why an update cannot write where it must: the paths, and on a container
     * the wording that tells the official read-only image from a community
     * image whose code volume is mounted read-only. Shared by the space gate,
     * which runs first, and the #205 writability preflight in installUpdate(),
     * so whichever trips the operator reads the same guidance.
     *
     * @param list<string> $paths paths relative to the installation where they lie inside it
     */
    private function unwritablePathsMessage(array $paths): string
    {
        // isRunningInContainer() only refines the MESSAGE. A community image
        // that mounts the code from a writable volume never lands here, so the
        // wording states the real condition (files not writable) rather than
        // presume "you're on the Docker image".
        if ($this->isRunningInContainer()) {
            return __('I file dell\'applicazione non sono scrivibili dall\'utente del web server e Pinakes gira dentro un container. Sull\'immagine ufficiale (fabiodalez/pinakes) il codice è incluso nell\'immagine e in sola lettura per scelta: aggiorna scaricando la nuova immagine con «docker compose pull && docker compose up -d» (il database e i volumi storage/uploads restano al sicuro). Se usi un\'immagine community che monta il codice da un volume scrivibile questo pulsante funziona normalmente — se vedi questo messaggio quel volume è al momento in sola lettura, controlla il suo mount.');
        }
        return sprintf(
            __('Aggiornamento annullato prima di ogni modifica: il processo PHP non può scrivere in questi percorsi: %s. Correggi i permessi (proprietario/scrittura per l\'utente del web server) e riprova, oppure esegui l\'aggiornamento da riga di comando come proprietario dei file: php scripts/manual-upgrade.php <zip-release>'),
            implode(', ', array_slice($paths, 0, 15)) . (count($paths) > 15 ? ', …' : '')
        );
    }

    /**
     * Aggregate simultaneous writes on each filesystem before probing. Missing
     * directories use their nearest existing ancestor, where mkdir will allocate.
     * @param array<string, int> $requirements
     */
    private function checkSpaceRequirements(array $requirements): ?string
    {
        $volumes = [];
        $unwritable = [];
        foreach ($requirements as $path => $bytes) {
            $dir = $path;
            while (!is_dir($dir) && !file_exists($dir) && dirname($dir) !== $dir) {
                $dir = dirname($dir);
            }
            $stat = @stat($dir);
            if (!is_dir($dir) || !is_writable($dir) || $stat === false) {
                // Keep going: a read-only code tree has many such directories,
                // and the operator needs the whole list, worded as the #205
                // writability preflight words it, not the first path met.
                $root = rtrim(str_replace('\\', '/', $this->rootPath), '/') . '/';
                $normalized = str_replace('\\', '/', $path);
                $unwritable[str_starts_with($normalized, $root) ? substr($normalized, strlen($root)) : $normalized] = true;
                continue;
            }
            $key = (string) $stat['dev'];
            if (!isset($volumes[$key])) {
                $volumes[$key] = ['path' => $dir, 'bytes' => 0];
            }
            $volumes[$key]['bytes'] += max(0, $bytes);
        }
        if ($unwritable !== []) {
            $paths = array_keys($unwritable);
            sort($paths);
            return $this->unwritablePathsMessage($paths);
        }
        // A previous panel/diagnostic probe cannot establish current capacity.
        $this->probeVerdicts = [];
        foreach ($volumes as $volume) {
            $dir = $volume['path'];
            $needed = $volume['bytes'];
            $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
            if (is_float($free) && $free < $needed) {
                return sprintf(
                    __('Spazio su disco insufficiente per aggiornare: servono circa %1$s, disponibili %2$s. Libera spazio (i backup automatici in storage/backups sono i primi candidati) e riprova.'),
                    $this->formatBytes($needed), $this->formatBytes($free)
                ) . ' (' . $dir . ')';
            }
            $verdict = $this->runWriteProbe($needed, $dir);
            if ($verdict === 'unknown') {
                return sprintf(__('Impossibile verificare lo spazio disponibile in %s. Controlla la configurazione del filesystem e riprova.'), $dir);
            }
            if ($verdict === 'unavailable') {
                return sprintf(
                    __('Impossibile usare la directory di lavoro dell\'aggiornamento (%s): non esiste o non è scrivibile dall\'utente del web server. Correggi i permessi e riprova.'), $dir
                );
            }
            if ($verdict === 'nospace') {
                return sprintf(
                    __('Impossibile riservare i %1$s richiesti dall\'aggiornamento: lo spazio disponibile o la quota dell\'account sono esauriti. Libera spazio (i backup automatici in storage/backups sono i primi candidati) e riprova.'),
                    $this->formatBytes($needed)
                ) . ' (' . $dir . ')';
            }
        }
        return null;
    }

    /**
     * Prove a complete write, or report nospace/unavailable/unknown. Large probes
     * require a readable filesystem bound; a small sample never proves a larger
     * requirement. Cached diagnostics are scoped to both path and byte count.
     */
    private function probeWrite(int $bytes, ?string $directory = null): string
    {
        if ($bytes <= 0) {
            return '';
        }
        // checkSpaceRequirements() clears the cache before it probes, so only
        // the panel and the diagnostics reuse a verdict here.
        $key = ($directory ?? $this->rootPath . '/storage/tmp') . ':' . $bytes;
        if (isset($this->probeVerdicts[$key])) {
            return $this->probeVerdicts[$key];
        }

        $verdict = $this->runWriteProbe($bytes, $directory);
        $this->probeVerdicts[$key] = $verdict;
        return $verdict;
    }

    /**
     * The probe itself. Sparse allocation would not do: a hole consumes no
     * quota, and the quota is precisely what this is testing.
     *
     * @return string '' | 'nospace' | 'unavailable' | 'unknown'
     */
    private function runWriteProbe(int $bytes, ?string $directory = null): string
    {
        $dir = $directory ?? $this->rootPath . '/storage/tmp';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return 'unavailable';
        }

        // Self-bounding: when the filesystem itself cannot hold the request
        // there is nothing to prove by writing, and trying would fill the
        // volume before it could answer.
        $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
        if (is_float($free) && $free < $bytes) {
            return 'nospace';
        }
        // Without a filesystem bound, do not attempt an arbitrarily large write
        // or report a small sample as proof of the whole requirement.
        $strided = $bytes > self::SPACE_PROBE_BYTES;
        if ($strided && !is_float($free)) {
            return 'unknown';
        }

        $probe = $dir . '/.space_probe_' . bin2hex(random_bytes(4));
        $handle = @fopen($probe, 'wb');
        if ($handle === false) {
            return 'unavailable';
        }
        $ok = true;
        try {
            if ($strided) {
                // One byte per block: every block in [0, $bytes) is allocated,
                // so the account is charged the whole amount.
                for ($offset = 0; $offset < $bytes; $offset += self::SPACE_PROBE_STRIDE) {
                    if (@fseek($handle, $offset, SEEK_SET) !== 0) {
                        $ok = false;
                        break;
                    }
                    $result = @fwrite($handle, '0');
                    if ($result === false || $result === 0) {
                        $ok = false;
                        break;
                    }
                }
            } else {
                $chunk = str_repeat('0', 1024 * 1024);
                $written = 0;
                while ($written < $bytes) {
                    $slice = $bytes - $written >= strlen($chunk) ? $chunk : substr($chunk, 0, $bytes - $written);
                    $result = @fwrite($handle, $slice);
                    if ($result === false || $result === 0) {
                        $ok = false;
                        break;
                    }
                    $written += $result;
                }
            }
            if ($ok && !@fflush($handle)) {
                $ok = false;
            }
        } catch (\Throwable) {
            $ok = false;
        } finally {
            @fclose($handle);
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- own probe file under storage/tmp, name generated here
            @unlink($probe);
        }
        return $ok ? '' : 'nospace';
    }

    /**
     * Refuse an in-app update on the official Docker image.
     *
     * On that image the upgrade path is to move the container to the new image,
     * not to rewrite the code in place. The reason is not that the files resist
     * — they are chowned to www-data and perfectly writable — but that only HALF
     * of what an update changes survives a container recreate: the schema
     * migrations land in the database volume and persist, while the new code
     * lives in the container layer and is thrown away. Recreating from the old
     * image then runs old code against a migrated schema, silently.
     *
     * Keyed on the official-image marker, NOT on ContainerRuntime::detected().
     * Container-ness is the wrong predicate: community images keep the code in a
     * writable volume where an in-app update is legitimate and survives, and
     * this project has no business refusing theirs. We answer for our image.
     *
     * @return string|null the message to show, or null when the update may run
     */
    private function officialImageUpdateBlock(): ?string
    {
        if (!ContainerRuntime::officialImage()) {
            return null;
        }
        return __('Questa è l\'immagine Docker ufficiale di Pinakes: l\'aggiornamento dall\'applicazione è disattivato di proposito. Il codice verrebbe riscritto solo nel layer del container e andrebbe perso alla prima ricreazione, mentre le migrazioni del database resterebbero applicate — lasciando codice vecchio su uno schema nuovo. Aggiorna spostando il container sulla nuova immagine: "docker compose pull && docker compose up -d".');
    }

    /**
     * Refuse an extraction that provably will not fit, before it writes an entry.
     *
     * The early gate sizes the package from its COMPRESSED bytes, because that is
     * the only figure available before the download. A ZIP is free to expand well
     * past any fixed ratio, so once the archive is open the real number is
     * knowable and cheap: sum it and prove it. Reuses the messages the gate
     * already owns, so this adds no new translation keys.
     *
     * @return string|null the message to show, or null when it fits
     */
    private function extractionSpaceError(ZipArchive $zip, ?string $destination = null): ?string
    {
        $uncompressed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            // statIndex() returns false for an unreadable entry; when it returns
            // an array, 'size' is always present.
            $stat = $zip->statIndex($i);
            if ($stat !== false) {
                $uncompressed += (int) $stat['size'];
            }
        }
        if ($uncompressed <= 0) {
            return null; // nothing measurable: let the extraction proceed
        }

        return $this->checkSpaceRequirements([
            $destination ?? $this->rootPath . '/storage/tmp' => $uncompressed,
        ]);
    }

    /**
     * Why a write to this path failed, in words an operator can act on.
     * Cheapest and most specific first: a broad, side-effecting probe placed
     * first becomes the default answer for everything below it, and on a nearly
     * full volume it would report "no space" for a missing directory.
     */
    private function describeWriteFailure(string $targetPath): string
    {
        // error_get_last() is process-global: capture it BEFORE this function
        // performs any I/O of its own, or the diagnosis overwrites the very
        // error it was called to explain.
        $last = error_get_last();
        $dir = dirname($targetPath);

        if (is_file($targetPath) && !is_writable($targetPath)) {
            return __('il file di destinazione esiste e non è scrivibile');
        }
        if (!is_dir($dir)) {
            return __('la directory di destinazione non esiste');
        }
        if (!is_writable($dir)) {
            return __('la directory di destinazione non è scrivibile');
        }
        // Only a probe that actually ran out of room may claim a space problem;
        // 'unavailable' means the probe could not be created, which says
        // nothing about the failure being described.
        if ($this->probeWrite(1024 * 1024, $dir) === 'nospace') {
            return __('spazio su disco o quota dell\'account esauriti');
        }

        $message = $last === null ? '' : trim($last['message']);
        return $message !== '' ? $message : __('causa sconosciuta');
    }

    /**
     * Backup application files for atomic rollback
     */
    private function backupAppFiles(): string
    {
        $timestamp = date('Y-m-d_His');

        // ALWAYS use storage/tmp for app backup to avoid shared hosting issues
        $storageTmp = $this->rootPath . '/storage/tmp';
        if (!is_dir($storageTmp)) {
            @mkdir($storageTmp, 0775, true);
        }

        $backupPath = $storageTmp . '/pinakes_app_backup_' . $timestamp;

        $this->debugLog('DEBUG', 'Creazione backup app files', ['path' => $backupPath]);

        if (!@mkdir($backupPath, 0755, true) && !is_dir($backupPath)) {
            // Describe first: debugLog() writes to disk and would replace the
            // mkdir error that error_get_last() has to report.
            $cause = $this->describeWriteFailure($backupPath);
            $this->debugLog('ERROR', 'Impossibile creare directory backup app', [
                'path' => $backupPath,
                'error' => $cause
            ]);
            throw new Exception(__('Impossibile creare directory di backup applicazione') . ' — ' . $cause);
        }

        foreach (self::APP_BACKUP_DIRS as $dir) {
            $sourcePath = $this->rootPath . '/' . $dir;
            $destPath = $backupPath . '/' . $dir;

            if (is_dir($sourcePath)) {
                $this->copyDirectoryRecursive($sourcePath, $destPath);
            }
        }

        foreach (self::APP_BACKUP_FILES as $file) {
            $sourceFile = $this->rootPath . '/' . $file;
            if (!is_file($sourceFile)) {
                continue;
            }
            $destFile = $backupPath . '/' . $file;
            $destDir = dirname($destFile);
            if ((!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) || !@copy($sourceFile, $destFile)) {
                // Same rule as version.json below: an incomplete backup is
                // worse than no update.
                throw new Exception(sprintf(
                    __('Errore nella copia del file: %s — %s'),
                    $file,
                    $this->describeWriteFailure($destFile)
                ));
            }
        }

        $versionFile = $this->rootPath . '/version.json';
        if (file_exists($versionFile)) {
            if (!@copy($versionFile, $backupPath . '/version.json')) {
                // Backup must be complete — without version.json the rollback
                // path can't restore the original version correctly. Fail loud.
                $err = error_get_last();
                throw new Exception(sprintf(
                    __('Impossibile backup version.json: %s'),
                    $err['message'] ?? 'unknown'
                ));
            }
        }

        return $backupPath;
    }

    /**
     * Restore application files from backup.
     *
     * Each directory is first copied next to its destination and only then
     * swapped in with two renames. Deleting the destination before copying
     * meant that a copy failing halfway (the full disk that usually caused the
     * rollback in the first place) left the installation with no app/ at all.
     * Now a failed copy leaves the destination exactly as it was.
     *
     * A destination that cannot be renamed (a mount point or a Docker volume:
     * storage/plugins is the usual one) is restored in place instead, see
     * restoreDirectoryInPlace().
     *
     * One failure does not stop the rollback: stopping at the first directory
     * left everything after it (the remaining directories, both front
     * controllers, version.json) at the NEW version next to an old app/. Every
     * item is attempted, and a single exception at the end lists what failed.
     */
    private function restoreAppFiles(string $backupPath): void
    {
        /** @var list<string> $failures */
        $failures = [];

        foreach (self::APP_BACKUP_DIRS as $dir) {
            $sourcePath = $backupPath . '/' . $dir;
            if (!is_dir($sourcePath)) {
                continue;
            }
            try {
                $this->restoreDirectory($sourcePath, $this->rootPath . '/' . $dir);
            } catch (\Throwable $e) {
                $failures[] = $dir . ': ' . $e->getMessage();
                $this->debugLog('ERROR', 'Rollback: directory non ripristinata', ['dir' => $dir, 'error' => $e->getMessage()]);
            }
        }

        foreach (self::APP_BACKUP_FILES as $file) {
            $sourceFile = $backupPath . '/' . $file;
            if (!is_file($sourceFile)) {
                continue;
            }
            $destFile = $this->rootPath . '/' . $file;
            // Copy aside, then rename over: the front controller is never
            // missing or half-written, not even for one request.
            // When the staged copy cannot be written either, overwrite the
            // file directly: a front controller left at the new version next
            // to an old app/ is worse than a write that is not atomic.
            $stagingFile = dirname($destFile) . '/.' . basename($destFile) . '.rollback-' . bin2hex(random_bytes(4));
            $staged = @copy($sourceFile, $stagingFile) && @rename($stagingFile, $destFile);
            if (!$staged) {
                @unlink($stagingFile);
                $staged = @copy($sourceFile, $destFile);
            }
            if (!$staged) {
                $cause = $this->describeWriteFailure($destFile);
                $failures[] = $file . ': ' . $cause;
                $this->debugLog('ERROR', 'Rollback: file non ripristinato', ['file' => $file, 'error' => $cause]);
            }
        }

        $backupVersion = $backupPath . '/version.json';
        if (file_exists($backupVersion)) {
            if (!@copy($backupVersion, $this->rootPath . '/version.json')) {
                // Rollback failing here means the app is left with the new
                // version.json but old code — surface the error instead of
                // silently leaving an inconsistent state.
                $err = error_get_last();
                $failures[] = 'version.json: ' . ($err['message'] ?? 'unknown');
                $this->debugLog('ERROR', 'Rollback: impossibile ripristinare version.json', [
                    'error' => $err['message'] ?? 'unknown',
                ]);
            }
        }

        if ($failures !== []) {
            throw new Exception(implode(' | ', $failures));
        }
    }

    /**
     * Put one directory back from its rollback copy: staged next to the
     * destination and swapped in with rename(), or written in place when the
     * destination cannot be renamed or the staged copy cannot be written.
     * Throws only when the in-place restore fails too.
     */
    private function restoreDirectory(string $sourcePath, string $destPath): void
    {
        // The directory itself is a link (storage/plugins shared between
        // installations, say): a rename would move the link and leave a private
        // copy in its place. Write into the directory it points to.
        if (is_link($destPath)) {
            $this->restoreDirectoryInPlace($sourcePath, $destPath);
            return;
        }

        // Siblings of the destination: same filesystem, so rename() works.
        $suffix = bin2hex(random_bytes(4));
        $sibling = dirname($destPath) . '/.' . basename($destPath);
        $stagingPath = $sibling . '.rollback-' . $suffix;
        $replacedPath = $sibling . '.replaced-' . $suffix;

        try {
            $this->copyDirectoryRecursive($sourcePath, $stagingPath);
        } catch (\Throwable $e) {
            // The staged copy needs room for a SECOND copy of the directory
            // (vendor/ is ~50 MB), which a nearly full disk, the usual reason
            // a rollback runs at all, does not have. Overwriting in place
            // needs almost none: same files, same sizes. Leaving the directory
            // at the new version next to an old app/ is the one outcome that
            // is certainly broken, so fall back instead of giving up.
            $this->deleteDirectory($stagingPath);
            $this->debugLog('WARNING', 'Rollback: copia di staging non riuscita, ripristino sul posto', [
                'dest' => $destPath,
                'error' => $e->getMessage(),
            ]);
            $this->restoreDirectoryInPlace($sourcePath, $destPath);
            return;
        }

        $hadDest = is_dir($destPath);
        $swapped = false;
        if (!$hadDest) {
            $swapped = @rename($stagingPath, $destPath);
        } elseif (@rename($destPath, $replacedPath)) {
            if (@rename($stagingPath, $destPath)) {
                $swapped = true;
                $this->carryOverSymlinks($replacedPath, $destPath);
                $this->deleteDirectory($replacedPath);
            } else {
                // Put the directory back where it was before trying in place.
                @rename($replacedPath, $destPath);
            }
        }

        if (!$swapped) {
            // rename() refused: a mount point or a volume cannot be moved, but
            // it can be written into. The staged copy is useless from here on
            // and takes as much room as the directory itself: delete it FIRST,
            // so the in-place restore (which may have to write back a file the
            // update deleted) has that room on a nearly full disk.
            $this->debugLog('WARNING', 'Rollback: rename non riuscito, ripristino sul posto', ['dest' => $destPath]);
            $this->deleteDirectory($stagingPath);
            $this->restoreDirectoryInPlace($sourcePath, $destPath);
        }
    }

    /**
     * Put back, in a directory just swapped in from the rollback copy, the
     * symbolic links the replaced directory held (a plugin linked into
     * storage/plugins, say). The rollback copy never contains links, so
     * without this a rollback by rename dropped them while one in place
     * (restoreDirectoryInPlace()) kept them. A link is recreated only where
     * the restored tree has nothing at that path and its parent exists; a
     * link that cannot be recreated is logged, it does not fail the rollback.
     */
    private function carryOverSymlinks(string $fromPath, string $toPath): void
    {
        $fromPath = rtrim(str_replace('\\', '/', $fromPath), '/');
        $toPath = rtrim(str_replace('\\', '/', $toPath), '/');
        if (!is_dir($fromPath)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($fromPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            if (!$item->isLink()) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($fromPath) + 1);
            $target = $toPath . '/' . $relative;
            $linkTo = @readlink($item->getPathname());
            if ($linkTo === false || file_exists($target) || is_link($target) || !is_dir(dirname($target))) {
                continue;
            }
            if (!@symlink($linkTo, $target)) {
                $this->debugLog('WARNING', 'Rollback: link simbolico non ripristinato', ['path' => $relative, 'target' => $linkTo]);
            }
        }
    }

    /**
     * Make $destPath equal to $sourcePath without renaming or removing the
     * directory itself: overwrite every file from the rollback copy, then
     * remove what the copy does not contain (files the failed update added).
     * Symbolic links in the destination are left alone: the rollback copy
     * never contains links, so their absence from it says nothing.
     */
    private function restoreDirectoryInPlace(string $sourcePath, string $destPath): void
    {
        $this->copyDirectoryRecursive($sourcePath, $destPath);

        $sourcePath = rtrim(str_replace('\\', '/', $sourcePath), '/');
        $destPath = rtrim(str_replace('\\', '/', $destPath), '/');
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($destPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                continue;
            }
            $path = str_replace('\\', '/', $item->getPathname());
            $counterpart = $sourcePath . substr($path, strlen($destPath));
            if (file_exists($counterpart)) {
                continue;
            }
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path under the installation root, not user input
            $removed = $item->isDir() ? @rmdir($path) : @unlink($path);
            if (!$removed && !$item->isDir()) {
                throw new Exception(sprintf(
                    __('Errore nella copia del file: %s — %s'),
                    substr($path, strlen($destPath) + 1),
                    $this->describeWriteFailure($path)
                ));
            }
        }
    }

    /**
     * True when a relative path has a ".." SEGMENT (a path traversal). Two
     * dots inside a name ("a..b.json", "notes..old.txt") are an ordinary file
     * name: refusing those made a single such file in a plugin's data stop the
     * rollback copy, and with it the whole update, before it began.
     */
    private static function hasTraversalSegment(string $relativePath): bool
    {
        return in_array('..', explode('/', str_replace('\\', '/', $relativePath)), true);
    }

    /**
     * Copy directory recursively with security checks
     */
    private function copyDirectoryRecursive(string $source, string $dest): void
    {
        // Normalize to forward slashes so the code works on Windows too
        // (PHP accepts '/' on all platforms; backslash paths from getPathname()
        // would otherwise break the str_replace prefix-stripping below).
        $source = rtrim(str_replace('\\', '/', $source), '/');
        $dest   = rtrim(str_replace('\\', '/', $dest), '/');

        if (!is_dir($dest)) {
            if (!@mkdir($dest, 0755, true) && !is_dir($dest)) {
                throw new Exception(sprintf(
                    __('Impossibile creare directory: %s — %s'),
                    $dest,
                    $this->describeWriteFailure($dest)
                ));
            }
        }

        $realDest = realpath($dest);
        if ($realDest !== false) {
            $realDest = str_replace('\\', '/', $realDest);
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = str_replace($source . '/', '', str_replace('\\', '/', $item->getPathname()));

            // Security: reject path traversal and null bytes
            if (self::hasTraversalSegment($relativePath) || str_contains($relativePath, "\0")) {
                throw new Exception(sprintf(__('Percorso non valido nel pacchetto: %s'), $relativePath));
            }

            // Security: skip symlinks
            if ($item->isLink()) {
                continue;
            }

            $targetPath = $dest . '/' . $relativePath;

            // Security: verify target stays within dest
            if ($realDest !== false) {
                $parentTarget = realpath(dirname($targetPath));
                if ($parentTarget !== false) {
                    $parentTarget = str_replace('\\', '/', $parentTarget);
                    // Append '/' to prevent prefix-collision: '/var/www/dest2' must not pass when $realDest='/var/www/dest'
                    if ($parentTarget !== $realDest && !str_starts_with($parentTarget, $realDest . '/')) {
                        throw new Exception(sprintf(__('Percorso non valido nel pacchetto: %s'), $relativePath));
                    }
                }
            }

            if ($item->isDir()) {
                if (!is_dir($targetPath)) {
                    if (!@mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
                        // A directory is the FIRST write of any new subtree: on an
                        // exhausted quota it fails before any copy() is reached.
                        throw new Exception(sprintf(
                            __('Impossibile creare directory: %s — %s'),
                            $relativePath,
                            $this->describeWriteFailure($targetPath)
                        ));
                    }
                }
            } else {
                $parentDir = dirname($targetPath);
                if (!is_dir($parentDir)) {
                    if (!@mkdir($parentDir, 0755, true) && !is_dir($parentDir)) {
                        throw new Exception(sprintf(
                            __('Impossibile creare directory: %s — %s'),
                            dirname($relativePath),
                            $this->describeWriteFailure($parentDir)
                        ));
                    }
                }
                if (!@copy(str_replace('\\', '/', $item->getPathname()), $targetPath)) {
                    // The file name alone is misleading: the copy stops at
                    // whatever entry it had reached when the real problem (a
                    // full disk, a read-only target) occurred. Say why.
                    throw new Exception(sprintf(
                        __('Errore nella copia del file: %s — %s'),
                        $relativePath,
                        $this->describeWriteFailure($targetPath)
                    ));
                }
            }
        }
    }

    /**
     * Update bundled plugins from the release package.
     * copyDirectory() skips storage/plugins (preservePaths), so bundled plugins
     * must be updated separately. Only plugins listed in the PACKAGE-SIDE
     * BundledPlugins::LIST are updated — user-installed and premium plugins
     * (scraping-pro) are untouched.
     *
     * IMPORTANT ARCHITECTURAL NOTE: this method deliberately reads the plugin
     * list from the release package (source) rather than from the installed
     * BundledPlugins::LIST (self). Context — historically this code iterated
     * `BundledPlugins::LIST` as it existed *at the old Updater's release*. That
     * meant any new bundled plugin added in v(N+1) was silently skipped when a
     * user upgraded from v(N), because the v(N) Updater running the copy had
     * a shorter list. This first bit us in v0.5.4 (discogs, fc399cb) and again
     * in v0.5.9 (archives — user report from HansUwe52). Reading the list from
     * the new package makes every release self-describing — whatever's in the
     * ZIP gets installed, regardless of which Updater is doing the copy.
     * The old Updater still uses its own code path and would still skip plugins
     * added after it shipped, BUT a single additional upgrade to v(N+2)+ self-heals
     * because by then this smarter code path is already in place.
     */
    private function updateBundledPlugins(string $sourcePath): void
    {
        $sourcePluginsDir = $sourcePath . '/storage/plugins';
        $targetPluginsDir = $this->rootPath . '/storage/plugins';

        if (!is_dir($sourcePluginsDir)) {
            $this->debugLog('DEBUG', 'Nessuna directory plugins nel pacchetto');
            return;
        }

        if (!is_dir($targetPluginsDir)) {
            if (!@mkdir($targetPluginsDir, 0755, true) && !is_dir($targetPluginsDir)) {
                $this->debugLog('ERROR', 'Impossibile creare directory plugins', ['path' => $targetPluginsDir]);
                return;
            }
        }

        $updated = 0;
        /** @var array<int,string> */
        $failed = [];
        $targetPluginsDirReal = realpath($targetPluginsDir);
        if ($targetPluginsDirReal === false) {
            throw new Exception(__('Impossibile risolvere il percorso della directory plugins.'));
        }

        $pluginList = $this->resolvePackageBundledPluginList($sourcePath);
        $this->debugLog('INFO', 'Lista plugin bundled risolta dal pacchetto', [
            'count'  => count($pluginList),
            'source' => $pluginList === BundledPlugins::LIST ? 'fallback:self' : 'package',
            'names'  => array_values($pluginList),
        ]);

        foreach ($pluginList as $pluginName) {
            $pluginSlug = $this->normalizeBundledPluginSlug($pluginName);
            $sourcePluginPath = $sourcePluginsDir . '/' . $pluginSlug;
            if (!is_dir($sourcePluginPath)) {
                $this->debugLog('DEBUG', 'Plugin bundled non presente nel pacchetto', ['plugin' => $pluginSlug]);
                continue;
            }

            $targetPluginPath = $targetPluginsDirReal . '/' . $pluginSlug;
            $stagingPath = $targetPluginsDirReal . '/.' . $pluginSlug . '.tmp-' . bin2hex(random_bytes(4));
            $backupPath = $targetPluginsDirReal . '/.' . $pluginSlug . '.bak-' . bin2hex(random_bytes(4));

            $this->debugLog('INFO', 'Aggiornamento plugin bundled', ['plugin' => $pluginSlug]);

            try {
                $this->copyDirectoryRecursive($sourcePluginPath, $stagingPath);

                if (is_dir($targetPluginPath) && !@rename($targetPluginPath, $backupPath)) {
                    // rename can fail silently on Docker volumes / shared hosting
                    // when source and destination are on different filesystems or
                    // when the webserver user cannot rename a dir it doesn't own.
                    // Raise this to WARNING so ops actually notices in app.log.
                    $renameErr = error_get_last();
                    $this->debugLog('WARNING', 'rename(target → backup) fallito', [
                        'plugin' => $pluginSlug,
                        'target' => $targetPluginPath,
                        'backup' => $backupPath,
                        'php_error' => $renameErr['message'] ?? 'unknown',
                    ]);
                    $this->removeDirectoryTree($stagingPath);
                    throw new Exception(sprintf(__('Impossibile creare il backup del plugin: %s'), $pluginSlug));
                }

                if (!@rename($stagingPath, $targetPluginPath)) {
                    // Rename failed (cross-device link, permission, etc.).
                    // Fallback: copy staging → target directly so the plugin
                    // files land even if atomic rename is unavailable. Docker
                    // volume mounts often have this issue when staging and
                    // target end up on different mount points.
                    $renameErr = error_get_last();
                    $this->debugLog('WARNING', 'rename(staging → target) fallito, fallback a copyDirectoryRecursive', [
                        'plugin' => $pluginSlug,
                        'staging' => $stagingPath,
                        'target' => $targetPluginPath,
                        'php_error' => $renameErr['message'] ?? 'unknown',
                    ]);
                    try {
                        $this->copyDirectoryRecursive($stagingPath, $targetPluginPath);
                        $this->removeDirectoryTree($stagingPath);
                    } catch (\Throwable $copyErr) {
                        $this->debugLog('ERROR', 'Fallback copy fallito dopo rename failure', [
                            'plugin' => $pluginSlug,
                            'error'  => $copyErr->getMessage(),
                        ]);
                        if (is_dir($backupPath) && !rename($backupPath, $targetPluginPath)) {
                            throw new Exception(sprintf(__('Impossibile ripristinare il plugin precedente: %s'), $pluginSlug));
                        }
                        throw new Exception(sprintf(__('Impossibile attivare la nuova versione del plugin: %s'), $pluginSlug));
                    }
                }

                if (is_dir($backupPath)) {
                    try {
                        $this->removeDirectoryTree($backupPath);
                    } catch (\Throwable $cleanupError) {
                        $this->debugLog('WARNING', 'Impossibile rimuovere backup plugin', [
                            'plugin' => $pluginSlug,
                            'backup' => $backupPath,
                            'error' => $cleanupError->getMessage(),
                        ]);
                    }
                }

                // Post-copy sanity check: if the target dir still doesn't
                // exist OR is empty, something went wrong silently.
                if (!is_dir($targetPluginPath) || count(scandir($targetPluginPath) ?: []) <= 2) {
                    $this->debugLog('ERROR', 'Plugin dir mancante o vuota dopo copy', [
                        'plugin' => $pluginSlug,
                        'target' => $targetPluginPath,
                    ]);
                    throw new Exception(sprintf(__('Impossibile attivare la nuova versione del plugin: %s'), $pluginSlug));
                }
            } catch (\Throwable $e) {
                // Clean up partial state + try to restore backup
                if (is_dir($stagingPath)) {
                    try {
                        $this->removeDirectoryTree($stagingPath);
                    } catch (\Throwable $_) { /* best-effort */ }
                }
                if (is_dir($backupPath) && !is_dir($targetPluginPath)) {
                    if (!@rename($backupPath, $targetPluginPath)) {
                        $this->debugLog('ERROR', 'Impossibile ripristinare il plugin dal backup', [
                            'plugin' => $pluginSlug,
                            'backup' => $backupPath,
                            'target' => $targetPluginPath,
                        ]);
                    }
                }
                // IMPORTANT: DO NOT re-throw. A single failing plugin used to
                // abort the whole update process, meaning a permission glitch
                // on one plugin folder would prevent all others from being
                // updated. Log the error at ERROR level and continue with the
                // next plugin so at least the healthy ones land on disk.
                $this->debugLog('ERROR', 'Aggiornamento plugin bundled fallito (continuo con i prossimi)', [
                    'plugin' => $pluginSlug,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
                $failed[] = $pluginSlug;
                continue;
            }

            $updated++;
        }

        $this->debugLog(
            empty($failed) ? 'INFO' : 'WARNING',
            'Plugin bundled aggiornati',
            ['count' => $updated, 'failed' => $failed]
        );
    }

    private function normalizeBundledPluginSlug(string $pluginName): string
    {
        $pluginSlug = trim($pluginName);
        if ($pluginSlug === '' || preg_match('/^[a-z0-9][a-z0-9-]*$/', $pluginSlug) !== 1) {
            throw new Exception(sprintf(__('Slug plugin bundled non valido: %s'), $pluginName));
        }

        return $pluginSlug;
    }

    /**
     * Resolve the bundled-plugin list from the release package itself so that
     * each release is self-describing. Falls back to the currently-installed
     * BundledPlugins::LIST if the package version can't be read — that matches
     * the pre-v0.5.9.2 behaviour and guarantees we never regress to "zero
     * plugins copied".
     *
     * We intentionally do NOT `include` the package's PHP file — executing
     * arbitrary code from an un-installed upgrade is a code-execution vector
     * (and the file's namespace would clash with the self-loaded class). We
     * parse the `public const LIST = [...]` literal with a narrow regex: each
     * entry must be a lowercase slug so any surprise content inside the file
     * can't inject slugs that pass normalizeBundledPluginSlug() elsewhere.
     *
     * @return array<int, string>
     */
    private function resolvePackageBundledPluginList(string $sourcePath): array
    {
        $candidate = $sourcePath . '/app/Support/BundledPlugins.php';
        if (!is_file($candidate) || !is_readable($candidate)) {
            return BundledPlugins::LIST;
        }

        $content = @file_get_contents($candidate);
        if ($content === false || $content === '') {
            return BundledPlugins::LIST;
        }

        if (preg_match('/public\s+const\s+LIST\s*=\s*\[(.*?)\]\s*;/s', $content, $blockMatch) !== 1) {
            $this->debugLog('WARNING', 'BundledPlugins.php nel pacchetto non matcha il pattern atteso — uso fallback', [
                'path' => $candidate,
            ]);
            return BundledPlugins::LIST;
        }

        if (preg_match_all("/'([a-z0-9][a-z0-9-]*)'/", $blockMatch[1], $entryMatches) === false
            || empty($entryMatches[1])
        ) {
            $this->debugLog('WARNING', 'BundledPlugins.php nel pacchetto senza voci riconosciute — uso fallback', [
                'path' => $candidate,
            ]);
            return BundledPlugins::LIST;
        }

        return array_values(array_unique($entryMatches[1]));
    }

    private function removeDirectoryTree(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (!is_dir($path)) {
            throw new Exception(sprintf(__('Percorso plugin non valido: %s'), $path));
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                if (!rmdir($item->getPathname())) {
                    throw new Exception(sprintf(__('Impossibile rimuovere directory: %s'), $item->getPathname()));
                }
            } else {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                if (!unlink($item->getPathname())) {
                    throw new Exception(sprintf(__('Impossibile rimuovere file: %s'), $item->getPathname()));
                }
            }
        }

        if (!rmdir($path)) {
            throw new Exception(sprintf(__('Impossibile rimuovere directory: %s'), $path));
        }
    }

    /** Preserve user-installed locale catalogs while bundled locales keep updating. */
    private function isCustomLocalePath(string $relativePath): bool
    {
        $path = ltrim(str_replace('\\', '/', $relativePath), '/');
        if (preg_match('#^locale/(?:routes_)?([a-z]{2}_[A-Z]{2})\.json$#', $path, $matches) !== 1) {
            return false;
        }
        return !in_array($matches[1], ['it_IT', 'en_US', 'de_DE', 'fr_FR', 'da_DK', 'ru_RU'], true);
    }

    /**
     * Clean up orphan files
     */
    private function cleanupOrphanFiles(string $newSourcePath): void
    {
        $dirsToCheck = ['app', 'config', 'locale', 'installer', 'public/assets'];

        foreach ($dirsToCheck as $dir) {
            $currentDir = $this->rootPath . '/' . $dir;
            $newDir = $newSourcePath . '/' . $dir;

            if (!is_dir($currentDir) || !is_dir($newDir)) {
                continue;
            }

            $this->removeOrphansInDirectory($currentDir, $newDir, $dir);
        }
    }

    /**
     * Remove files in current directory that don't exist in new directory
     */
    private function removeOrphansInDirectory(string $currentDir, string $newDir, string $basePath): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($currentDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = str_replace($currentDir . '/', '', $item->getPathname());
            $newPath = $newDir . '/' . $relativePath;
            $fullRelativePath = $basePath . '/' . $relativePath;

            if ($this->isCustomLocalePath($fullRelativePath)) {
                continue;
            }

            foreach ($this->preservePaths as $preservePath) {
                if (strpos($fullRelativePath, $preservePath) === 0) {
                    continue 2;
                }
            }

            if (!file_exists($newPath)) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                    @unlink($item->getPathname());
                    $this->debugLog('DEBUG', 'Rimosso file orfano', ['path' => $fullRelativePath]);
                }
            }
        }
    }

    /**
     * Dry-run of copyDirectory(): walk the package with the SAME skip/preserve
     * semantics and report every target the PHP process could not write,
     * WITHOUT modifying anything (issue #205).
     *
     * Rules mirror what copy()/mkdir() will actually need:
     *  - new file/dir      → the nearest EXISTING ancestor directory must be writable;
     *  - existing file     → the file itself must be writable (copy() truncates it);
     *  - existing dir      → nothing to create, contents are checked individually;
     *  - preservePaths     → skipped only when the target exists (same as the copy);
     *  - skipPaths, symlinks → never copied, never checked.
     *
     * When $attemptRepair is true (production default) an unwritable path that
     * the PHP user OWNS is self-healed with a chmod u+w before being reported:
     * the common "right owner, missing write bit" case then requires no manual
     * intervention at all. Paths owned by another user cannot be chmod-ed from
     * PHP and are reported for manual fixing (or for the CLI upgrade path).
     *
     * True when the app is running inside a container (Docker/Podman/Kubernetes).
     * This only picks the WORDING of a permission failure that has already
     * happened; it decides nothing. Note that the official image does NOT reach
     * here: its files are chowned to www-data and perfectly writable, and the
     * in-app update is refused earlier and for a different reason — see
     * officialImageUpdateBlock(). What lands here is a hardened deployment (a
     * read-only rootfs, a :ro bind mount, a mismatched uid) or a community image
     * whose code volume is currently read-only. Detection is best-effort across
     * the common signals; a false negative only falls back to the generic
     * permission message, never a wrong action.
     */
    private function isRunningInContainer(): bool
    {
        return ContainerRuntime::detected();
    }

    /**
     * @return array<string> relative paths (deduplicated, sorted) that are not writable
     */
    private function verifyWritableTargets(string $source, string $dest, bool $attemptRepair = true): array
    {
        $source = rtrim(str_replace('\\', '/', $source), '/');
        $dest   = rtrim(str_replace('\\', '/', $dest), '/');

        $failures = [];
        // Self-heal: chmod succeeds only when the PHP process owns the path
        // (or is root), i.e. exactly the cases fixable without a sysadmin.
        $tryRepair = function (string $path) use ($attemptRepair): bool {
            if (!$attemptRepair) {
                return false;
            }
            $perms = @fileperms($path);
            if ($perms === false) {
                return false;
            }
            $new = ($perms & 0777) | 0200 | (is_dir($path) ? 0100 : 0);
            if (!@chmod($path, $new)) {
                return false;
            }
            clearstatcache(true, $path);
            if (is_writable($path)) {
                $this->debugLog('INFO', 'Preflight: permessi auto-riparati (chmod u+w)', ['path' => $path]);
                return true;
            }
            return false;
        };
        // Memoize per-directory verdicts: thousands of files share few parents.
        $dirWritable = [];
        $checkDirWritable = static function (string $dir) use (&$dirWritable, $tryRepair): bool {
            if (!isset($dirWritable[$dir])) {
                $dirWritable[$dir] = is_writable($dir) || $tryRepair($dir);
            }
            return $dirWritable[$dir];
        };
        // For a path that does not exist yet, mkdir/copy will need to create it
        // under the nearest EXISTING ancestor — that is the directory that must
        // be writable.
        $nearestExistingAncestor = static function (string $path) use ($dest): string {
            $dir = dirname($path);
            while ($dir !== '' && $dir !== '/' && !is_dir($dir)) {
                // Never walk above the install root.
                if ($dir === $dest) {
                    break;
                }
                $dir = dirname($dir);
            }
            return $dir;
        };

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = str_replace($source . '/', '', str_replace('\\', '/', $item->getPathname()));

            if (self::hasTraversalSegment($relativePath) || str_contains($relativePath, "\0")) {
                continue; // copyDirectory will reject it; not a permission issue
            }
            if ($item->isLink()) {
                continue;
            }

            $targetPath = $dest . '/' . $relativePath;

            if ($this->isCustomLocalePath($relativePath) && file_exists($targetPath)) {
                continue;
            }

            $skip = false;
            foreach ($this->skipPaths as $skipPath) {
                if (strpos($relativePath, $skipPath) === 0) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            foreach ($this->preservePaths as $preservePath) {
                if (strpos($relativePath, $preservePath) === 0 && file_exists($targetPath)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            if ($item->isDir()) {
                if (!is_dir($targetPath)) {
                    $ancestor = $nearestExistingAncestor($targetPath);
                    if (!$checkDirWritable($ancestor)) {
                        $failures[$relativePath] = true;
                    }
                }
            } elseif (is_link($targetPath)) {
                // File-target symlink: copyDirectory lo SOSTITUISCE (unlink+copy,
                // mai scrittura attraverso il link) → serve la scrivibilità
                // della directory che lo contiene, non del bersaglio del link.
                $parent = dirname($targetPath);
                if (!$checkDirWritable($parent)) {
                    $failures[$relativePath] = true;
                }
            } elseif (file_exists($targetPath)) {
                if (!is_writable($targetPath) && !$tryRepair($targetPath)) {
                    $failures[$relativePath] = true;
                }
            } else {
                $ancestor = $nearestExistingAncestor($targetPath);
                if (!$checkDirWritable($ancestor)) {
                    $failures[dirname($relativePath) === '.' ? $relativePath : dirname($relativePath)] = true;
                }
            }
        }

        $paths = array_keys($failures);
        sort($paths);
        return $paths;
    }

    /**
     * Files the package ships inside a preserved directory (see $preservePaths)
     * that are code, not data, and so must follow the release: copyDirectory()
     * keeps an existing copy, so a changed version would never reach upgraded
     * installs. storage/calendar/.htaccess stopped granting every .ics file
     * (the private calendar included) after 0.9.5.
     *
     * @var list<string>
     */
    private const PACKAGED_FILES_UNDER_PRESERVED_PATHS = [
        'storage/calendar/.htaccess',
    ];

    /**
     * Write the packaged content of PACKAGED_FILES_UNDER_PRESERVED_PATHS over
     * an installed file that is missing or differs, as public/.htaccess is
     * healed after the copy. A symlink in its place is replaced, never written
     * through. Non-fatal: a failure is logged and the update goes on.
     */
    private function healPreservedPackagedFiles(string $sourcePath): void
    {
        foreach (self::PACKAGED_FILES_UNDER_PRESERVED_PATHS as $relative) {
            $packaged = rtrim($sourcePath, '/\\') . '/' . $relative;
            if (!is_file($packaged) || is_link($packaged)) {
                continue;
            }
            $content = @file_get_contents($packaged);
            if ($content === false) {
                $this->debugLog('WARNING', 'Packaged file unreadable, not healed', ['file' => $relative]);
                continue;
            }
            $status = PackagedFileHeal::write($this->rootPath . '/' . $relative, $content);
            match ($status) {
                PackagedFileHeal::UNCHANGED => null,
                PackagedFileHeal::WRITTEN => $this->debugLog('INFO', 'Packaged file healed', ['file' => $relative]),
                PackagedFileHeal::DIR_MISSING => $this->debugLog('WARNING', 'Packaged file not healed: directory missing', ['file' => $relative]),
                PackagedFileHeal::SYMLINK => $this->debugLog('WARNING', 'Packaged file not healed: cannot replace a symlink', ['file' => $relative]),
                default => $this->debugLog('WARNING', 'Packaged file not healed: write failed, restore it from the release by hand', ['file' => $relative]),
            };
        }
    }

    /**
     * Copy directory contents, respecting preserve and skip lists
     */
    private function copyDirectory(string $source, string $dest): void
    {
        // Normalize to forward slashes for Windows compatibility
        $source = rtrim(str_replace('\\', '/', $source), '/');
        $dest   = rtrim(str_replace('\\', '/', $dest), '/');

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relativePath = str_replace($source . '/', '', str_replace('\\', '/', $item->getPathname()));

            if (self::hasTraversalSegment($relativePath) || str_contains($relativePath, "\0")) {
                throw new Exception(sprintf(__('Percorso non valido nel pacchetto: %s'), $relativePath));
            }

            if ($item->isLink()) {
                continue;
            }

            $targetPath = $dest . '/' . $relativePath;

            if ($this->isCustomLocalePath($relativePath) && file_exists($targetPath)) {
                continue;
            }

            $realDest = realpath($dest);
            if ($realDest !== false) {
                $realDest = str_replace('\\', '/', $realDest);
            }
            $parentTarget = realpath(dirname($targetPath));
            if ($parentTarget !== false) {
                $parentTarget = str_replace('\\', '/', $parentTarget);
            }
            if ($parentTarget !== false && $realDest !== false) {
                // FIX F010: prevent prefix-collision (cf. F018). '/var/www/dest2' must not pass when $realDest='/var/www/dest'.
                if ($parentTarget !== $realDest && !str_starts_with($parentTarget, $realDest . '/')) {
                    throw new Exception(sprintf(__('Percorso non valido nel pacchetto: %s'), $relativePath));
                }
            }

            foreach ($this->skipPaths as $skipPath) {
                if (strpos($relativePath, $skipPath) === 0) {
                    continue 2;
                }
            }

            foreach ($this->preservePaths as $preservePath) {
                if (strpos($relativePath, $preservePath) === 0 && file_exists($targetPath)) {
                    continue 2;
                }
            }

            if ($item->isDir()) {
                if (!is_dir($targetPath)) {
                    // Suppressed: an unsuppressed warning prints absolute server
                    // paths into the update response; the throw below is what
                    // stops the update, and it now says why.
                    if (!@mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
                        throw new Exception(sprintf(
                            __('Impossibile creare directory: %s — %s'),
                            $relativePath,
                            $this->describeWriteFailure($targetPath)
                        ));
                    }
                }
            } else {
                $parentDir = dirname($targetPath);
                if (!is_dir($parentDir)) {
                    if (!@mkdir($parentDir, 0755, true) && !is_dir($parentDir)) {
                        throw new Exception(sprintf(
                            __('Impossibile creare directory: %s — %s'),
                            dirname($relativePath),
                            $this->describeWriteFailure($parentDir)
                        ));
                    }
                }
                // Un file di destinazione che è un SYMLINK va sostituito, mai
                // attraversato: copy() scriverebbe ATTRAVERSO il link, quindi un
                // link che punta fuori dalla root permetterebbe all'upgrade di
                // modificare file esterni all'installazione. Lo scolleghiamo e
                // copiamo un file reale al suo posto. (Le DIRECTORY symlink
                // restano permesse di proposito: storage/ o uploads/ montati
                // altrove sono setup legittimi.)
                if (is_link($targetPath)) {
                    if (!@unlink($targetPath)) {
                        // No copy was attempted here: reusing the copy-failure
                        // message misattributed the failure entirely.
                        throw new Exception(sprintf(
                            __('Impossibile sostituire il collegamento simbolico nella destinazione: %s — %s'),
                            $relativePath,
                            $this->describeWriteFailure($targetPath)
                        ));
                    }
                }
                // This copy installs the new release, immediately after
                // backupAppFiles() duplicated the whole tree — the fullest the
                // account gets during an update, and the likeliest moment for a
                // quota to run out. The file name alone is misleading: the loop
                // stops at whatever entry it had reached. Say why.
                if (!@copy(str_replace('\\', '/', $item->getPathname()), $targetPath)) {
                    throw new Exception(sprintf(
                        __('Errore nella copia del file: %s — %s'),
                        $relativePath,
                        $this->describeWriteFailure($targetPath)
                    ));
                }
            }
        }
    }

    /**
     * Single migration-range rule used by the runner and its regression tests.
     * Keeping this decision in production code prevents tests from mirroring a
     * predicate that can silently drift away from runMigrations().
     */
    public static function shouldRunMigration(string $migrationVersion, string $fromVersion, string $toVersion): bool
    {
        return version_compare($migrationVersion, $fromVersion, '>')
            && version_compare($migrationVersion, $toVersion, '<=');
    }

    /**
     * Run database migrations between versions
     * @return array{success: bool, executed: array<string>, error: string|null}
     */
    public function runMigrations(string $fromVersion, string $toVersion): array
    {
        $executed = [];

        $this->debugLog('INFO', 'Inizio migrazioni', [
            'from' => $fromVersion,
            'to' => $toVersion
        ]);

        try {
            $migrationsPath = $this->rootPath . '/installer/database/migrations';

            if (!is_dir($migrationsPath)) {
                $this->debugLog('WARNING', 'Directory migrazioni non trovata', ['path' => $migrationsPath]);
                return ['success' => true, 'executed' => [], 'error' => null];
            }

            $files = glob($migrationsPath . '/migrate_*.sql') ?: [];
            // Sort by semantic version, not lexicographically — string sort
            // of '0.7.10' / '0.7.7' / '0.7.9' places '0.7.10' BEFORE the others
            // because '1' < '7' in lex order. version_compare orders by the
            // numeric segments so migrate_0.7.10.sql correctly runs AFTER
            // migrate_0.7.9.sql (and any future 0.7.12 / 0.8.0 land last).
            usort($files, static function (string $a, string $b): int {
                $extract = static function (string $path): string {
                    return preg_match('/migrate_(.+)\.sql$/', basename($path), $m) === 1
                        ? (string) $m[1] : '';
                };
                return version_compare($extract($a), $extract($b));
            });

            $this->debugLog('DEBUG', 'File migrazioni trovati', [
                'count' => count($files),
                'files' => array_map('basename', $files)
            ]);

            foreach ($files as $file) {
                $filename = basename($file);

                if (preg_match('/migrate_(.+)\.sql$/', $filename, $matches)) {
                    $migrationVersion = $matches[1];

                    $this->debugLog('DEBUG', 'Valutazione migrazione', [
                        'file' => $filename,
                        'migration_version' => $migrationVersion,
                        'from_version' => $fromVersion,
                        'to_version' => $toVersion,
                        'is_newer_than_from' => version_compare($migrationVersion, $fromVersion, '>'),
                        'is_lte_to' => version_compare($migrationVersion, $toVersion, '<=')
                    ]);

                    if (self::shouldRunMigration($migrationVersion, $fromVersion, $toVersion)) {

                        if ($this->isMigrationExecuted($migrationVersion)) {
                            $this->debugLog('DEBUG', 'Migrazione già eseguita, skip', ['version' => $migrationVersion]);
                            continue;
                        }

                        $this->debugLog('INFO', 'Esecuzione migrazione', ['file' => $filename]);

                        $sql = file_get_contents($file);

                        if ($sql !== false && trim($sql) !== '') {
                            // Le migrazioni che contengono trigger/routine usano blocchi
                            // DELIMITER e corpi BEGIN...END con ';' interni: il normale
                            // splitter su ';' li spezzerebbe. In quel caso usa un parser
                            // DELIMITER-aware; altrimenti il percorso standard (invariato).
                            if (preg_match('/^\s*DELIMITER\b/im', $sql) || stripos($sql, 'CREATE TRIGGER') !== false) {
                                $statements = $this->splitSqlWithDelimiters($sql);
                            } else {
                                // Remove comment lines (starting with --)
                                $sqlLines = explode("\n", $sql);
                                $sqlLines = array_filter($sqlLines, fn($line) => !preg_match('/^\s*--/', $line));
                                $sql = implode("\n", $sqlLines);

                                // Split statements respecting quoted strings (handles CSS semicolons)
                                $statements = $this->splitSqlStatements($sql);
                            }

                            $this->debugLog('DEBUG', 'Statement da eseguire', [
                                'count' => count($statements)
                            ]);

                            foreach ($statements as $idx => $statement) {
                                if (!empty(trim($statement))) {
                                    $this->debugLog('DEBUG', 'Esecuzione statement', [
                                        'index' => $idx,
                                        'sql_preview' => substr($statement, 0, 100)
                                    ]);

                                    [$result, $sqlErrno, $sqlError] = $this->queryCapturingError($statement);
                                    if ($result === false) {
                                        // Ignorable MySQL errors for idempotent migrations:
                                        // 1060: Duplicate column name (ADD COLUMN when column exists)
                                        // 1061: Duplicate key name (ADD INDEX when index exists)
                                        // 1050: Table already exists (CREATE TABLE)
                                        // 1091: Can't DROP (column/key doesn't exist)
                                        // 1068: Multiple primary key defined
                                        // 1022: Duplicate key (constraint already exists)
                                        // 1826: Duplicate foreign key constraint
                                        // 1146: Table doesn't exist — only for a DROP, see
                                        //       isIgnorableMigrationError()
                                        $ignorable = self::isIgnorableMigrationError($sqlErrno, $statement);
                                        // I trigger sono difesa-in-profondità: le stesse regole
                                        // sono applicate a livello applicativo. Un loro fallimento
                                        // (es. privilegio TRIGGER mancante) NON deve far fallire la
                                        // migrazione — log e prosegui, come fa l'installer.
                                        $isTriggerStmt = (bool) preg_match('/^\s*(CREATE|DROP)\s+TRIGGER/i', $statement);
                                        if (!$ignorable && !$isTriggerStmt) {
                                            $this->debugLog('ERROR', 'Errore SQL critico', [
                                                'errno' => $sqlErrno,
                                                'error' => $sqlError,
                                                'statement' => $statement
                                            ]);
                                            throw new Exception(
                                                sprintf(__('Errore SQL durante migrazione %s: %s'), $filename, $sqlError)
                                            );
                                        }
                                        if ($isTriggerStmt && !$ignorable) {
                                            $this->debugLog('WARNING', 'Trigger non applicato (non fatale)', [
                                                'errno' => $sqlErrno,
                                                'error' => $sqlError
                                            ]);
                                        } elseif ($ignorable) {
                                            $this->debugLog('DEBUG', 'Errore SQL ignorabile (oggetto già esistente)', [
                                                'errno' => $sqlErrno,
                                                'error' => $sqlError
                                            ]);
                                        }
                                    }
                                }
                            }
                        }

                        $this->recordMigration($migrationVersion, $filename);
                        $executed[] = $filename;
                        $this->debugLog('INFO', 'Migrazione completata', ['file' => $filename]);
                    }
                }
            }

            // Re-apply the canonical loan-integrity triggers now that migrations
            // have succeeded. Trigger bodies use DELIMITER / BEGIN…END blocks that
            // pre-0.7.17 migration runners cannot execute, so they are NOT shipped
            // inside migration files (which run under the *starting* version's
            // runner during an upgrade). Re-applying here — from the freshly
            // installed triggers.sql, with the DELIMITER-aware splitter — keeps
            // upgraded installs' triggers current on every upgrade run by 0.7.17+
            // code. Idempotent and non-fatal.
            $this->reapplyTriggers();

            // 0.7.36's legacy contributor conversion needs PHP row logic and
            // must complete in the same upgrade path as its schema migration.
            // Docker drives this method directly, so doing it here prevents a
            // post-upgrade window where legacy contributors disappear until a
            // later admin login or nightly maintenance run.
            if (version_compare($toVersion, '0.7.36-rc.1', '>=')
                && !ContributorBackfill::run($this->db)
            ) {
                // SQL migrations are already committed and recorded at this
                // point. Failing the whole package install would restore old
                // files over the new schema. Keep the upgrade coherent and let
                // MaintenanceService retry the idempotent conversion.
                $this->debugLog('WARNING', 'Contributor backfill deferred; maintenance will retry');
            }

            // #366 follow-up (0.7.65): legacy da_ritirare rows with a NULL
            // pickup_deadline never expire (the sweep skips NULLs) and survive
            // the 0.7.63 repair when their copy is genuinely free. The
            // backfill MUST run after reapplyTriggers(): a migration SQL file
            // would execute under the starting version's BEFORE UPDATE
            // trigger, whose overlap gate aborts on any update of a copy-bound
            // row; the corrected trigger exempts commitment-neutral edits.
            // Docker upgrades drive this same method, so both paths repair.
            if (version_compare($toVersion, '0.7.65-rc.1', '>=')
                && !PickupDeadlineBackfill::run($this->db)
            ) {
                $this->debugLog('WARNING', 'Pickup deadline backfill failed; it will retry on the next upgrade run');
            }

            // 0.9.0 (plan §7): the migration converts at most 100000 legacy
            // prestiti.sanzione amounts, and the debt block reads only the
            // ledger. Finish the conversion here, after the triggers, so a
            // patron over the threshold is blocked from the first request
            // instead of from the next maintenance run (which stays the
            // retry). Idempotent (penalty:<loan> keys) and non-fatal.
            if (version_compare($toVersion, '0.9.0-rc.1', '>=')) {
                try {
                    if (!\App\Services\PatronLedger::completeLegacyPenaltyBackfill($this->db)) {
                        $this->debugLog('WARNING', 'Legacy penalty backfill deferred; maintenance will retry');
                    }
                } catch (\Throwable $e) {
                    $this->debugLog('WARNING', 'Legacy penalty backfill failed; maintenance will retry', ['error' => $e->getMessage()]);
                }
            }

            // 0.9.7 (flows review): repairs of settings an existing
            // installation already holds, which SQL cannot do. One list,
            // shared with scripts/manual-upgrade.php, see runSettingsBackfills().
            foreach (self::runSettingsBackfills($this->db) as $backfillLabel => $problem) {
                if ($problem !== '') {
                    $this->debugLog('WARNING', $backfillLabel . ' ' . $problem . '; it will retry on the next upgrade run');
                }
            }

            // 0.7.72: the edge-cache privacy block shipped in 0.7.70/0.7.71
            // WITHOUT `CacheLookup on`, so LSWS ignored the app's cache headers
            // and no page was ever served from edge cache — the admin toggle
            // was inert. Heal public/.htaccess in place on upgrade so an install
            // that had LiteSpeed enabled starts caching without a manual re-save.
            // Only touch the file when the operator actually opted in, never in
            // the Apache Docker image, and treat a non-writable file as a
            // deferrable warning (a re-save from the admin UI still heals it).
            // Idempotent: a no-op once CacheLookup is already present.
            if (!LiteSpeedCache::blockedByContainer()
                && filter_var(ConfigStore::get('cache.litespeed_enabled', false), FILTER_VALIDATE_BOOLEAN)
                && !LiteSpeedCache::ensureLookupBypass()
            ) {
                $this->debugLog('WARNING', 'LiteSpeed CacheLookup heal deferred; public/.htaccess not writable');
            }

            // 0.7.87: the Content-Security-Policy used to be a static line in
            // public/.htaccess and now comes from the application, per response
            // and with a nonce. The file is on the preserved list, so on every
            // install that predates the move the old line is still there — and
            // a header set by the web server is the one the browser obeys.
            // Two consequences, the second worse than the first: anything the
            // application has since allowed to be framed is refused (a library
            // reported a Google Maps embed blocked by a policy naming only
            // openstreetmap.org), and `script-src 'unsafe-inline'` with no
            // nonce means the weaker policy the move replaced is still in
            // force, invisibly. Idempotent: a no-op once the line is gone.
            if (!StaleCspHeader::heal()) {
                $this->debugLog('WARNING', 'Stale CSP header left in public/.htaccess; remove the Header set Content-Security-Policy line by hand');
            }

            // 0.8.6 (#480): public/.htaccess is preserved on upgrade, so the shipped
            // private-uploads rules never arrive. Every shape an older version shipped
            // (no private rule, the anchored REQUEST_URI rules that miss a subfolder,
            // the rule without [NC] that /uploads/Digital/… slips past) is brought to
            // the private rule with [NC] before the public one, wherever its lines are
            // still exactly what was shipped. Idempotent; false means the file still
            // serves private uploads from disk: the rewrite failed, or the heal
            // declined a rule the operator edited.
            if (!PrivateUploadsRewriteHeal::heal()) {
                $this->debugLog('WARNING', 'public/.htaccess still lets private uploads be served from disk (#480): put "RewriteRule ^uploads/(digital|archives/documents|storage)/ index.php [NC,QSA,L]" before the public /uploads/ rule, or restore the shipped file');
            }

            return [
                'success' => true,
                'executed' => $executed,
                'error' => null
            ];

        } catch (\Throwable $e) {
            // A data-only migration may explicitly START TRANSACTION so all of
            // its statements remain atomic. If any statement fails before its
            // COMMIT, close that transaction here instead of returning the
            // connection to the updater with partial uncommitted state.
            try {
                $this->db->rollback();
            } catch (\Throwable $rollbackError) {
                // Best effort: preserve the migration error that caused the abort.
            }
            $this->debugLog('ERROR', 'Errore durante migrazioni', [
                'error' => $e->getMessage(),
                'executed_so_far' => $executed
            ]);
            return [
                'success' => false,
                'executed' => $executed,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Re-derive availability caches after migrations that rewrite prestiti rows
     * (e.g. the 0.7.20 loan-state cleanup flips attivo/stato directly, which a
     * bare UPDATE cannot reflect into copie.stato / libri.copie_disponibili).
     * Idempotent and non-fatal — a recalc failure must not abort the upgrade.
     */
    private function recalculateAfterMigrations(): void
    {
        // Schema probes cached earlier in this request (before the migration
        // created the circulation tables) must not survive into the recalc.
        // This runs from the Updater of the release that ships the classes,
        // so they are always there.
        \App\Services\CirculationPolicy::resetSchemaCache();
        \App\Services\PatronLedger::resetSchemaCache();
        try {
            $integrity = new \App\Support\DataIntegrity($this->db);
            $integrity->recalculateAllBookAvailability();
            $this->debugLog('INFO', 'Recalcolo disponibilità post-migrazione completato');
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Recalcolo disponibilità post-migrazione non riuscito (non fatale)', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Repairs of settings an existing installation already holds, run after
     * the migrations by EVERY upgrade path: Updater::runMigrations() (admin
     * panel and Docker) and scripts/manual-upgrade.php. One list, so the two
     * paths cannot drift apart. SQL cannot do these because the values are (or
     * must become) encrypted with the application key:
     *  - the reCAPTCHA secret saved in clear text by earlier releases is
     *    encrypted, as a save of Settings › Contacts now does;
     *  - the SRU server's two switches (server_enabled / enable_server) are
     *    brought to the state the endpoint is actually in, so the admin page
     *    shows it and can turn it off.
     * Not gated on a version: each is a no-op once its state is right.
     * Non-fatal: the migrations are already committed, and each leaves the
     * installation working as it was; the next upgrade run retries.
     *
     * @return array<string, string> label => '' when it completed, otherwise
     *                               why it did not ('deferred' or the error)
     */
    public static function runSettingsBackfills(mysqli $db): array
    {
        $backfills = [
            'reCAPTCHA secret encryption' => static fn (mysqli $db): bool => RecaptchaSecretEncryptionBackfill::run($db),
            'SRU server switch alignment' => static fn (mysqli $db): bool => Z39ServerSwitchBackfill::run($db),
        ];
        $outcome = [];
        foreach ($backfills as $label => $backfill) {
            try {
                $outcome[$label] = $backfill($db) ? '' : 'deferred';
            } catch (\Throwable $e) {
                $outcome[$label] = 'failed: ' . $e->getMessage();
            }
        }
        return $outcome;
    }

    /**
     * Whether a failed migration statement may be skipped: the object it
     * creates is already there, or the object it drops is already gone, so the
     * schema is the one the statement wanted. A missing table (1146) qualifies
     * only for a statement that DROPS something (DROP INDEX ... ON t,
     * ALTER TABLE t DROP ...): an UPDATE, INSERT or ALTER ... ADD on a missing
     * table did not do its work, and recording the migration as run would
     * hide that for good.
     */
    private static function isIgnorableMigrationError(int $errno, string $statement): bool
    {
        if (in_array($errno, [1060, 1061, 1050, 1091, 1068, 1022, 1826], true)) {
            return true;
        }
        if ($errno !== 1146) {
            return false;
        }
        $sql = (string) preg_replace('~^(\s+|--[^\n]*\n|/\*.*?\*/)+~s', '', $statement);
        if (preg_match('/^DROP\s/i', $sql) === 1) {
            return true;
        }
        // ALTER TABLE t DROP ...: every clause must be a DROP.
        if (preg_match('/^ALTER\s+(?:IGNORE\s+)?TABLE\s+[`\w.]+\s+(.*)$/is', $sql, $m) === 1) {
            $clauses = array_map('trim', explode(',', rtrim(trim($m[1]), ';')));
            foreach ($clauses as $clause) {
                if (preg_match('/^DROP\s/i', $clause) !== 1) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Run one statement and hand back its failure instead of throwing it.
     *
     * The application connection reports errors as exceptions
     * (MYSQLI_REPORT_STRICT, config/container.php), so query() never returns
     * false there: every "is this error ignorable?" rule that reads a false
     * result was unreachable, and a duplicate column or a refused trigger
     * aborted the whole upgrade. Both reporting modes end up here in the same
     * shape, with the error taken from the exception when there is one.
     *
     * @return array{0: \mysqli_result|bool, 1: int, 2: string} result (false on failure), errno, error
     */
    private function queryCapturingError(string $statement): array
    {
        try {
            $result = $this->db->query($statement);
        } catch (\mysqli_sql_exception $e) {
            return [false, (int) $e->getCode(), $e->getMessage()];
        }
        if ($result === false) {
            return [false, (int) $this->db->errno, (string) $this->db->error];
        }
        return [$result, 0, ''];
    }

    /**
     * Re-apply installer/database/triggers.sql using the DELIMITER-aware
     * splitter. Called after a successful migration run so that loan-integrity
     * triggers are kept current on upgrades (they cannot live inside migration
     * files because those run under the starting version's non-DELIMITER-aware
     * runner). Idempotent (triggers.sql is DROP + CREATE) and non-fatal — a
     * missing TRIGGER privilege only logs a warning; the same overlap rules are
     * enforced at the application layer.
     */
    private function reapplyTriggers(): void
    {
        $triggersFile = $this->rootPath . '/installer/database/triggers.sql';
        if (!is_file($triggersFile)) {
            $this->debugLog('INFO', 'triggers.sql non trovato — skip re-apply trigger', ['path' => $triggersFile]);
            return;
        }
        $sql = file_get_contents($triggersFile);
        if ($sql === false || trim($sql) === '') {
            return;
        }

        $applied = 0;
        foreach ($this->splitSqlWithDelimiters($sql) as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            [$result, $sqlErrno, $sqlError] = $this->queryCapturingError($statement);
            if ($result !== false) {
                $applied++;
            } else {
                $this->debugLog('WARNING', 'Re-apply trigger non riuscito (non fatale)', [
                    'errno' => $sqlErrno,
                    'error' => $sqlError,
                ]);
            }
        }
        $this->debugLog('INFO', 'Trigger ri-applicati da triggers.sql', ['applied' => $applied]);
    }

    /**
     * Split SQL content into individual statements, respecting quoted strings.
     *
     * This method correctly handles semicolons inside quoted strings (e.g., CSS inline styles
     * like style="padding: 20px; margin: 10px") by only splitting on semicolons that are
     * outside of single-quoted strings.
     *
     * @param string $sql The SQL content to split
     * @return array<string> Array of individual SQL statements
     */
    private function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inString = false;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            // Handle single quotes (SQL string delimiter)
            if ($char === "'") {
                // Check for escaped quote ('')
                if ($inString && $i + 1 < $length && $sql[$i + 1] === "'") {
                    // Escaped quote - add both and skip next
                    $current .= "''";
                    $i++;
                    continue;
                }
                // Toggle string state
                $inString = !$inString;
                $current .= $char;
                continue;
            }

            // Handle semicolon - only split if outside string
            if ($char === ';' && !$inString) {
                $trimmed = trim($current);
                if (!empty($trimmed)) {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $char;
        }

        // Add final statement if any
        $trimmed = trim($current);
        if (!empty($trimmed)) {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    /**
     * Split SQL honoring DELIMITER blocks (CREATE TRIGGER / stored routines whose
     * BEGIN...END bodies contain internal ';'). Strips DEFINER clauses and the
     * DELIMITER directives. Mysqli-friendly: each returned element is a single
     * statement WITHOUT its trailing delimiter, ready for db->query().
     *
     * @return string[]
     */
    private function splitSqlWithDelimiters(string $sql): array
    {
        // Normalize DEFINER so trigger creation works regardless of the creating user
        $sql = preg_replace('/CREATE\s+DEFINER=`[^`]+`@`[^`]+`\s+TRIGGER/i', 'CREATE TRIGGER', $sql) ?? $sql;

        $statements = [];
        $buffer = '';
        $delimiter = ';';

        foreach (explode("\n", $sql) as $line) {
            $trimmed = trim($line);

            // Skip blank and comment-only lines while OUTSIDE a statement buffer
            if ($buffer === '' && ($trimmed === '' || strpos($trimmed, '--') === 0)) {
                continue;
            }

            // DELIMITER directive — switch the active terminator, do not emit it
            if (preg_match('/^DELIMITER\s+(\S+)/i', $trimmed, $m)) {
                $delimiter = $m[1];
                continue;
            }

            $buffer .= $line . "\n";

            // Statement ends when the trimmed line ends with the active delimiter
            if ($trimmed !== '' && substr($trimmed, -strlen($delimiter)) === $delimiter) {
                $stmt = trim($buffer);
                $stmt = substr($stmt, 0, strlen($stmt) - strlen($delimiter));
                $stmt = trim($stmt);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
            }
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * Check if migrations table exists
     */
    private function migrationsTableExists(): bool
    {
        $result = $this->db->query("SHOW TABLES LIKE 'migrations'");
        if ($result === false) {
            return false;
        }
        $exists = $result->num_rows > 0;
        $result->free();
        return $exists;
    }

    /**
     * Check if migration was already executed
     */
    private function isMigrationExecuted(string $version): bool
    {
        if (!$this->migrationsTableExists()) {
            return false;
        }

        $stmt = $this->db->prepare("SELECT id FROM migrations WHERE version = ?");
        if ($stmt === false) {
            throw new Exception(__('Errore preparazione query migrazioni') . ': ' . $this->db->error);
        }
        $stmt->bind_param('s', $version);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new Exception(__('Errore recupero risultati migrazioni') . ': ' . $this->db->error);
        }
        $exists = $result->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    /**
     * Record migration as executed
     */
    private function recordMigration(string $version, string $filename): void
    {
        if (!$this->migrationsTableExists()) {
            $this->createMigrationsTable();
        }

        $result = $this->db->query("SELECT MAX(batch) as max_batch FROM migrations");
        if ($result === false) {
            throw new Exception(__('Errore recupero batch migrazioni') . ': ' . $this->db->error);
        }
        $row = $result->fetch_assoc();
        $batch = ($row['max_batch'] ?? 0) + 1;
        $result->free();

        $stmt = $this->db->prepare("INSERT INTO migrations (version, filename, batch) VALUES (?, ?, ?)");
        if ($stmt === false) {
            throw new Exception(__('Errore preparazione insert migrazione') . ': ' . $this->db->error);
        }
        $stmt->bind_param('ssi', $version, $filename, $batch);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Create migrations table if it doesn't exist
     */
    private function createMigrationsTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS `migrations` (
            `id` int NOT NULL AUTO_INCREMENT,
            `version` varchar(20) NOT NULL,
            `filename` varchar(255) NOT NULL,
            `batch` int NOT NULL DEFAULT '1',
            `executed_at` datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unique_version` (`version`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $result = $this->db->query($sql);
        if ($result === false) {
            throw new Exception(__('Errore creazione tabella migrazioni') . ': ' . $this->db->error);
        }
    }

    /**
     * Log update start
     */
    private function logUpdateStart(string $fromVersion, string $toVersion, ?string $backupPath): int
    {
        try {
            $this->db->query("CREATE TABLE IF NOT EXISTS `update_logs` (
                `id` int NOT NULL AUTO_INCREMENT,
                `from_version` varchar(20) NOT NULL,
                `to_version` varchar(20) NOT NULL,
                `status` enum('started','completed','failed','rolled_back') NOT NULL DEFAULT 'started',
                `backup_path` varchar(500) DEFAULT NULL,
                `error_message` text,
                `started_at` datetime DEFAULT CURRENT_TIMESTAMP,
                `completed_at` datetime DEFAULT NULL,
                `executed_by` int DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $userId = (isset($_SESSION) && isset($_SESSION['user']['id']))
                ? (int) $_SESSION['user']['id']
                : null;

            $stmt = $this->db->prepare("
                INSERT INTO update_logs (from_version, to_version, status, backup_path, executed_by)
                VALUES (?, ?, 'started', ?, ?)
            ");
            if ($stmt === false) {
                return 0;
            }
            $stmt->bind_param('sssi', $fromVersion, $toVersion, $backupPath, $userId);
            $stmt->execute();
            $id = $this->db->insert_id;
            $stmt->close();

            // The page that started this install finds its log row by its
            // attempt identifier (#450). Backups share the table, not the role.
            if ($toVersion !== 'backup' && $id > 0) {
                $this->rememberAttempt(['log_id' => (int) $id]);
            }

            return $id;
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Log update start fallito', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Log update completion
     */
    private function logUpdateComplete(int $logId, bool $success, ?string $error = null): void
    {
        if ($logId <= 0) {
            return;
        }

        try {
            $status = $success ? 'completed' : 'failed';
            $stmt = $this->db->prepare("
                UPDATE update_logs
                SET status = ?, error_message = ?, completed_at = NOW()
                WHERE id = ?
            ");
            if ($stmt) {
                $stmt->bind_param('ssi', $status, $error, $logId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Log update complete fallito', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether an update is running right now: some request holds the update
     * lock. The page asks when the proxy in front of the site dropped its
     * install request (#450) while PHP, with ignore_user_abort, carried on.
     * A shared, non-blocking probe: it never waits and never takes the lock
     * from the update; a lock it cannot even open counts as not running.
     */
    public function isUpdateRunning(): bool
    {
        $lockFile = $this->rootPath . '/storage/cache/update.lock';
        if (!is_file($lockFile)) {
            return false;
        }
        $handle = @fopen($lockFile, 'r');
        if ($handle === false) {
            return false;
        }
        try {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                flock($handle, LOCK_UN);
                return false;
            }
            return true;
        } finally {
            fclose($handle);
        }
    }

    /** The page's identifier for the install it started (see setAttemptId()), or ''. */
    private string $attemptId = '';

    /**
     * Name the install about to run, so its outcome can be told apart from
     * another one. The update page makes the identifier before it sends the
     * request, and finds its own outcome by it when a proxy dropped the
     * request (#450): timestamps cannot tell two administrators' runs apart.
     * Anything but 32 hex characters is ignored.
     */
    public function setAttemptId(string $attemptId): void
    {
        $this->attemptId = preg_match('/^[a-f0-9]{32}$/', $attemptId) === 1 ? $attemptId : '';
    }

    /**
     * Write how the update this request ran ended, for the status endpoint.
     * Atomic (temp file + rename); a write that fails is logged and skipped:
     * the status then falls back to update_logs and the installed version.
     *
     * @param array<string, mixed> $result
     */
    private function recordUpdateOutcome(array $result): void
    {
        $file = $this->rootPath . '/storage/cache/update-outcome.json';
        $payload = json_encode([
            'at' => microtime(true),
            'attempt' => $this->attemptId,
            'success' => !empty($result['success']),
            'error' => (string) ($result['error'] ?? ''),
            'version' => $this->getCurrentVersion(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($payload === false || @file_put_contents($tmp, $payload) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            $this->debugLog('WARNING', 'Esito aggiornamento non registrato', ['file' => $file]);
        }
        $this->rememberAttempt(['outcome' => [
            'success' => !empty($result['success']),
            'error' => (string) ($result['error'] ?? ''),
            'version' => $this->getCurrentVersion(),
        ]]);
    }

    /** Most recent attempts kept in update-attempts.json; older ones drop off. */
    private const ATTEMPTS_KEPT = 10;

    /**
     * Merge $fields into this run's entry of storage/cache/update-attempts.json,
     * the per-attempt record the update page reads (#450): its update_logs row
     * and its outcome, under the identifier the page sent. A single "latest"
     * record cannot tell two administrators' runs apart. Called while the
     * update lock is held, so writers never overlap. Without an identifier
     * there is nothing to file it under; a failed write is logged and skipped.
     *
     * @param array<string, mixed> $fields
     */
    private function rememberAttempt(array $fields): void
    {
        if ($this->attemptId === '') {
            return;
        }
        $file = $this->rootPath . '/storage/cache/update-attempts.json';
        $raw = is_file($file) ? @file_get_contents($file) : '';
        $attempts = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $attempts = is_array($attempts) ? $attempts : [];
        $entry = is_array($attempts[$this->attemptId] ?? null) ? $attempts[$this->attemptId] : [];
        unset($attempts[$this->attemptId]);
        $attempts[$this->attemptId] = array_merge($entry, $fields, ['at' => microtime(true)]);
        $attempts = array_slice($attempts, -self::ATTEMPTS_KEPT, null, true);
        $payload = json_encode($attempts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($payload === false || @file_put_contents($tmp, $payload) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            $this->debugLog('WARNING', 'Tentativo di aggiornamento non registrato', ['file' => $file]);
        }
    }

    /**
     * What is known of one install attempt (see rememberAttempt()): its
     * update_logs row and its outcome, each null until written. Null when the
     * identifier is malformed or unknown.
     *
     * @return array{log:array{id:int,to_version:string,status:string,error:string}|null,outcome:array{success:bool,error:string,version:string}|null}|null
     */
    public function attemptStatus(string $attemptId): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $attemptId) !== 1) {
            return null;
        }
        $raw = @file_get_contents($this->rootPath . '/storage/cache/update-attempts.json');
        $attempts = is_string($raw) ? json_decode($raw, true) : null;
        $entry = is_array($attempts) && is_array($attempts[$attemptId] ?? null) ? $attempts[$attemptId] : null;
        if ($entry === null) {
            return null;
        }
        $outcome = is_array($entry['outcome'] ?? null) ? [
            'success' => !empty($entry['outcome']['success']),
            'error' => (string) ($entry['outcome']['error'] ?? ''),
            'version' => (string) ($entry['outcome']['version'] ?? ''),
        ] : null;
        $log = isset($entry['log_id']) ? $this->updateLogRow((int) $entry['log_id']) : null;
        return ['log' => $log, 'outcome' => $outcome];
    }

    /**
     * One update_logs row by id, or null when it is missing or unreadable.
     *
     * @return array{id:int,to_version:string,status:string,error:string}|null
     */
    private function updateLogRow(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $stmt = $this->db->prepare('SELECT id, to_version, status, error_message FROM update_logs WHERE id = ?');
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
            $stmt->close();
            if (!is_array($row)) {
                return null;
            }
            return [
                'id' => (int) $row['id'],
                'to_version' => (string) $row['to_version'],
                'status' => (string) $row['status'],
                'error' => (string) ($row['error_message'] ?? ''),
            ];
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Lettura riga aggiornamento fallita', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * How the latest update run ended (see recordUpdateOutcome()), or null.
     *
     * @return array{at:float,attempt:string,success:bool,error:string,version:string}|null
     */
    public function lastUpdateOutcome(): ?array
    {
        $raw = @file_get_contents($this->rootPath . '/storage/cache/update-outcome.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['at'])) {
            return null;
        }
        return [
            'at' => (float) $data['at'],
            'attempt' => (string) ($data['attempt'] ?? ''),
            'success' => !empty($data['success']),
            'error' => (string) ($data['error'] ?? ''),
            'version' => (string) ($data['version'] ?? ''),
        ];
    }

    /**
     * The latest update attempt in update_logs (backups excluded), or null
     * when there is none or the table is missing.
     *
     * @return array{id:int,to_version:string,status:string,error:string}|null
     */
    public function lastUpdateAttempt(): ?array
    {
        try {
            $tableCheck = $this->db->query("SHOW TABLES LIKE 'update_logs'");
            if ($tableCheck === false || $tableCheck->num_rows === 0) {
                return null;
            }
            $tableCheck->free();
            $result = $this->db->query("SELECT id, to_version, status, error_message FROM update_logs WHERE to_version <> 'backup' ORDER BY id DESC LIMIT 1");
            $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
            if (!is_array($row)) {
                return null;
            }
            return [
                'id' => (int) $row['id'],
                'to_version' => (string) $row['to_version'],
                'status' => (string) $row['status'],
                'error' => (string) ($row['error_message'] ?? ''),
            ];
        } catch (\Throwable $e) {
            $this->debugLog('WARNING', 'Lettura ultimo aggiornamento fallita', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Get update history
     * @return array<array>
     */
    public function getUpdateHistory(int $limit = 20): array
    {
        // Check if update_logs table exists
        $tableCheck = $this->db->query("SHOW TABLES LIKE 'update_logs'");
        if ($tableCheck === false || $tableCheck->num_rows === 0) {
            return [];
        }
        $tableCheck->free();

        $stmt = $this->db->prepare("
            SELECT ul.*, CONCAT(u.nome, ' ', u.cognome) as executed_by_name
            FROM update_logs ul
            LEFT JOIN utenti u ON ul.executed_by = u.id
            ORDER BY ul.started_at DESC
            LIMIT ?
        ");
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('i', $limit);
        $stmt->execute();
        $result = $stmt->get_result();

        $history = [];
        if ($result !== false) {
            while ($row = $result->fetch_assoc()) {
                $history[] = $row;
            }
        }

        $stmt->close();
        return $history;
    }

    /**
     * Cleanup temporary files
     */
    public function cleanup(): void
    {
        if (is_dir($this->tempPath)) {
            $this->deleteDirectory($this->tempPath);
        }

        $this->disableMaintenanceMode();

        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
    }

    /**
     * Enable maintenance mode
     */
    private function enableMaintenanceMode(): void
    {
        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        $maintenanceDir = dirname($maintenanceFile);
        if (!is_dir($maintenanceDir)) {
            @mkdir($maintenanceDir, 0775, true);
        }
        $written = @file_put_contents($maintenanceFile, json_encode([
            'time' => time(),
            'message' => __('Aggiornamento in corso. Riprova tra qualche minuto.')
        ]), LOCK_EX);
        if ($written === false) {
            // Maintenance mode is a safety switch that blocks normal requests
            // while the update runs. If writing fails, surface a warning —
            // often means storage/ is not writable by the webserver user
            // (common on shared hosting after cPanel permission resets).
            $err = error_get_last();
            $this->debugLog('WARNING', 'Impossibile attivare modalità manutenzione', [
                'file' => $maintenanceFile,
                'error' => $err['message'] ?? 'unknown',
                'hint' => 'Check storage/ permissions (must be writable by webserver user)',
            ]);
        }
    }

    /**
     * Disable maintenance mode
     */
    private function disableMaintenanceMode(): void
    {
        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        if (file_exists($maintenanceFile)) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
            unlink($maintenanceFile);
        }
    }

    /**
     * Recursively delete directory
     */
    private function deleteDirectory(string $dir): void
    {
        if (is_link($dir)) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- removes the link itself, never its target
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }

        $files = @scandir($dir);
        if ($files === false) {
            return;
        }
        $files = array_diff($files, ['.', '..']);

        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            // is_dir() follows symlinks: a link to a directory is removed as a
            // link, never descended into (that would empty its target).
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    /**
     * Fix file and directory permissions
     */
    private function fixPermissions(): void
    {
        $writableDirs = [
            'storage',
            'storage/backups',
            'storage/cache',
            'storage/logs',
            'storage/plugins',
            'storage/uploads',
            'public/uploads',
        ];

        foreach ($writableDirs as $dir) {
            $fullPath = $this->rootPath . '/' . $dir;
            if (is_dir($fullPath)) {
                chmod($fullPath, 0755);

                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($fullPath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($iterator as $item) {
                    if ($item->isDir()) {
                        @chmod($item->getPathname(), 0755);
                    } else {
                        @chmod($item->getPathname(), 0644);
                    }
                }
            }
        }

        // The loop above gives every folder under storage/ 0755, storage/digital
        // included: give it back the group write bits it is created with (0775), which
        // the cron needs when it runs as another user than the web server (#480).
        $digitalDir = DigitalStorage::targetDir($this->rootPath);
        if (is_dir($digitalDir)) {
            try {
                DigitalStorage::ensureDir($digitalDir);
            } catch (\Throwable $e) {
                $this->debugLog('WARNING', 'storage/digital permissions not restored: ' . $e->getMessage());
            }
        }

        $envFile = $this->rootPath . '/.env';
        if (file_exists($envFile)) {
            chmod($envFile, 0600);
        }

        $indexFile = $this->rootPath . '/public/index.php';
        if (file_exists($indexFile)) {
            chmod($indexFile, 0644);
        }

        $appDirs = ['app', 'config', 'installer', 'locale', 'vendor'];
        foreach ($appDirs as $dir) {
            $fullPath = $this->rootPath . '/' . $dir;
            if (is_dir($fullPath)) {
                $this->setReadOnlyPermissions($fullPath);
            }
        }
    }

    /**
     * Set read-only permissions recursively
     */
    private function setReadOnlyPermissions(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        chmod($dir, 0755);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @chmod($item->getPathname(), 0755);
            } else {
                @chmod($item->getPathname(), 0644);
            }
        }
    }

    /**
     * Check system requirements
     * @return array{met: bool, requirements: array<array>}
     */
    public function checkRequirements(): array
    {
        $requirements = [];
        $allMet = true;

        $phpVersion = PHP_VERSION;
        // Must match composer.json's "php": "^8.2" — Composer's generated
        // vendor/composer/platform_check.php fatally exits below 8.2, so a
        // lower floor here would let an 8.1 host pass preflight, install the
        // release, then die at the Composer bootstrap.
        $phpMet = version_compare($phpVersion, '8.2.0', '>=');
        $requirements[] = [
            'name' => 'PHP',
            'required' => '8.2+',
            'current' => $phpVersion,
            'met' => $phpMet
        ];
        if (!$phpMet) $allMet = false;

        $zipMet = class_exists('ZipArchive');
        $requirements[] = [
            'name' => 'ZipArchive',
            'required' => __('Richiesto'),
            'current' => $zipMet ? __('Installato') : __('Non installato'),
            'met' => $zipMet
        ];
        if (!$zipMet) $allMet = false;

        // Label each writable-target with WHAT it is + its full path, not just
        // basename(): a bare "html" (basename of an install root at .../Web/html)
        // told a QNAP user nothing about which directory to fix (#205). The path
        // is admin-only (this runs in the update panel) and is exactly what the
        // operator needs to chown/chmod.
        $writableTargets = [
            [__('Cartella radice'), $this->rootPath],
            [__('Cartella backup'), $this->backupPath],
            [__('Cartella storage'), $this->rootPath . '/storage'],
        ];

        foreach ($writableTargets as [$label, $path]) {
            $writable = is_writable($path);
            $requirements[] = [
                'name' => __('Scrittura') . ' — ' . $label . ' (' . $path . ')',
                'required' => __('Scrivibile'),
                'current' => $writable ? __('Scrivibile') : __('Non scrivibile'),
                'met' => $writable
            ];
            if (!$writable) $allMet = false;
        }

        // A FLOOR, and labelled as one. This is the rollback copy (x1.3), the
        // one part of the requirement cheap enough to compute on every render.
        // The gate in installUpdate() also adds the incoming tree, the package
        // and the pre-update backup, all measured once the release is known, so
        // it can refuse an update this row shows as green. Saying "at least"
        // keeps the row honest instead of presenting the floor as the answer.
        $freeSpace = function_exists('disk_free_space') ? @disk_free_space($this->rootPath) : false;
        $minSpace = max(self::MIN_FREE_SPACE_BYTES, $this->cachedUpdateSpaceEstimate());
        // Unknown is not "full": some hosts disable the function. The gate in
        // installUpdate() proves the space by writing, so it still decides.
        $spaceMet = $freeSpace === false || $freeSpace >= $minSpace;
        $requirements[] = [
            'name' => __('Spazio libero'),
            'required' => sprintf(__('almeno %s'), $this->formatBytes((float) $minSpace)),
            'current' => $freeSpace === false ? __('Non disponibile') : $this->formatBytes($freeSpace),
            'met' => $spaceMet
        ];
        if (!$spaceMet) $allMet = false;

        // disk_free_space() reports the FILESYSTEM. On a cPanel account it can
        // show tens of gigabytes free while the account's own quota is exhausted
        // — the exact condition that made a healthy release look corrupt. Only a
        // real write answers it, so the panel gets its own probe rather than
        // inheriting the filesystem's optimism.
        //
        // A SMALL one, deliberately. The panel asks "can this account write at
        // all?", which one megabyte answers exactly as well as sixteen; the gate
        // keeps the full-size probe because it asks the harder question, "can it
        // write what the update needs?". Sixteen megabytes written and deleted on
        // every render of this page is churn an operator does not need on the
        // very screen they reload while trying to free space.
        $quotaVerdict = $this->probeWrite(self::PANEL_PROBE_BYTES);
        $quotaMet = $quotaVerdict === '';
        $requirements[] = [
            'name' => __('Quota di scrittura'),
            'required' => $this->formatBytes((float) self::PANEL_PROBE_BYTES),
            'current' => match ($quotaVerdict) {
                '' => __('Scrittura riuscita'),
                'nospace' => __('Spazio o quota esauriti'),
                default => __('storage/tmp non utilizzabile'),
            },
            'met' => $quotaMet
        ];
        if (!$quotaMet) $allMet = false;

        if ($this->spaceWarning !== null) {
            $requirements[] = [
                'name' => __('Avviso spazio'),
                'required' => $this->formatBytes((float) self::MIN_FREE_SPACE_BYTES),
                'current' => $this->spaceWarning,
                'met' => false
            ];
        }

        return [
            'met' => $allMet,
            'requirements' => $requirements
        ];
    }

    /**
     * Format bytes to human readable
     */
    private function formatBytes(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }

    /**
     * Get changelog between versions
     */
    public function getChangelog(string $fromVersion): array
    {
        $changelog = [];
        $releases = $this->getAllReleases(20);

        foreach ($releases as $release) {
            $releaseVersion = ltrim($release['tag_name'], 'v');

            if (version_compare($releaseVersion, $fromVersion, '>')) {
                $changelog[] = [
                    'version' => $releaseVersion,
                    'name' => $release['name'] ?? $release['tag_name'],
                    'body' => $release['body'] ?? '',
                    'published_at' => $release['published_at'] ?? null,
                    'prerelease' => $release['prerelease'] ?? false
                ];
            }
        }

        return $changelog;
    }

    /**
     * Perform full update process
     * @return array{success: bool, error: string|null, backup_path: string|null}
     */
    public function performUpdate(string $targetVersion): array
    {
        // Before the lock and before maintenance mode: there is no reason to take
        // the site down for an update that is refused outright.
        $imageBlock = $this->officialImageUpdateBlock();
        if ($imageBlock !== null) {
            $this->debugLog('INFO', 'Aggiornamento in-app rifiutato: immagine Docker ufficiale');
            return ['success' => false, 'error' => $imageBlock, 'backup_path' => null];
        }

        $lockFile = $this->rootPath . '/storage/cache/update.lock';
        $lockHandle = null;

        $this->debugLog('INFO', '========================================');
        $this->debugLog('INFO', '=== PERFORM UPDATE - INIZIO PROCESSO ===');
        $this->debugLog('INFO', '========================================', [
            'current_version' => $this->getCurrentVersion(),
            'target_version' => $targetVersion,
            'php_version' => PHP_VERSION,
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'unknown',
            'document_root' => $_SERVER['DOCUMENT_ROOT'] ?? 'unknown',
            'script_filename' => $_SERVER['SCRIPT_FILENAME'] ?? 'unknown'
        ]);

        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        // Ownership flag — see performUpdateFromFile(): set true only after this
        // request holds the lock and maintenance is on, so a request rejected at
        // flock never tears down the active update's state.
        /** @var bool $ownsUpdate Raised to true below, after the lock is held; the handler reads it by reference at shutdown. */
        $ownsUpdate = false;
        register_shutdown_function(function () use ($maintenanceFile, &$ownsUpdate) {
            if (!$ownsUpdate) {
                return;
            }
            // See performUpdateFromFile(): the update is single-request, so lift
            // maintenance UNCONDITIONALLY when the request ends. Only a fatal is
            // logged; the flag is always cleared so a handled failure can't leave
            // the site stuck. (OS SIGKILL/OOM still needs the stale-file sweep.)
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                error_log("[Updater DEBUG] FATAL ERROR during update: " . json_encode($error));
            }
            if (file_exists($maintenanceFile)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
                @unlink($maintenanceFile);
            }
        });

        set_time_limit(0);
        ignore_user_abort(true); // Prevent interruption if user closes browser

        $currentMemory = ini_get('memory_limit');
        if ($currentMemory !== '-1') {
            $memoryBytes = $this->parseMemoryLimit($currentMemory);
            $minMemory = 256 * 1024 * 1024;
            if ($memoryBytes < $minMemory) {
                @ini_set('memory_limit', '256M');
                $this->debugLog('INFO', 'Memory limit aumentato', [
                    'from' => $currentMemory,
                    'to' => '256M'
                ]);
            }
        }

        // Acquire lock
        $lockDir = dirname($lockFile);
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }

        $lockHandle = @fopen($lockFile, 'c');
        if (!$lockHandle) {
            $this->debugLog('ERROR', 'Impossibile creare lock file', ['path' => $lockFile]);
            return [
                'success' => false,
                'error' => __('Impossibile creare il file di lock per l\'aggiornamento'),
                'backup_path' => null
            ];
        }

        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            $this->debugLog('WARNING', 'Aggiornamento già in corso');
            return [
                'success' => false,
                'error' => __('Un altro aggiornamento è già in corso. Riprova più tardi.'),
                'backup_path' => null
            ];
        }

        ftruncate($lockHandle, 0);
        fwrite($lockHandle, (string)getmypid());
        fflush($lockHandle);

        $this->enableMaintenanceMode();
        // We hold the lock and maintenance is on: this request now owns the
        // update state, so its shutdown handler is cleared to tear it down.
        $ownsUpdate = true;

        $backupResult = ['path' => null, 'success' => false, 'error' => null];
        $result = null;

        try {
            // PRE-FLIGHT (issue #422): refuse BEFORE the first byte is written —
            // and that includes Step 0. applySinglePatch() writes patched files
            // straight over the tree with no rollback of its own, so a quota that
            // runs out mid-patch leaves the application half-patched. Steps 1 and
            // 2 then write the backup archive, the release ZIP and its extracted
            // tree, together as much as the rollback copy the gate in
            // installUpdate() protects. That later gate stays: it re-measures
            // once these steps have consumed their share, which is the only
            // measurement valid there.
            $packageBytes = $this->releaseAssetBytes($targetVersion);
            $spaceError = $this->checkFreeSpaceForUpdate($packageBytes > 0 ? $packageBytes * 4 : 0, null, true);
            if ($spaceError !== null) {
                $this->debugLog('ERROR', 'Preflight iniziale: spazio insufficiente', ['detail' => $spaceError]);
                throw new Exception($spaceError);
            }

            // Step 0: Apply pre-update patch (if available)
            $this->debugLog('INFO', '>>> STEP 0: Pre-update patch check <<<');
            $patchResult = $this->applyPreUpdatePatch($targetVersion);
            if (!$patchResult['success']) {
                // A present-but-unverifiable pre-update patch blocks the update.
                throw new Exception($patchResult['error'] ?? __('Patch pre-aggiornamento non verificabile.'));
            }
            if ($patchResult['applied']) {
                $this->debugLog('INFO', 'Pre-update patch applicato', [
                    'patches' => $patchResult['patches']
                ]);
            }

            // Step 1: Backup
            $this->debugLog('INFO', '>>> STEP 1: Creazione backup <<<');
            $backupResult = $this->createBackup();
            if (!$backupResult['success']) {
                throw new Exception(__('Backup fallito') . ': ' . $backupResult['error']);
            }
            $this->debugLog('INFO', 'Backup completato', ['path' => $backupResult['path']]);

            // Step 2: Download
            $this->debugLog('INFO', '>>> STEP 2: Download aggiornamento <<<');
            $downloadResult = $this->downloadUpdate($targetVersion);
            if (!$downloadResult['success']) {
                throw new Exception(__('Download fallito') . ': ' . $downloadResult['error']);
            }
            $this->debugLog('INFO', 'Download completato', ['path' => $downloadResult['path']]);

            // Step 3: Install
            $this->debugLog('INFO', '>>> STEP 3: Installazione aggiornamento <<<');
            $installResult = $this->installUpdate($downloadResult['path'], $targetVersion);
            if (!$installResult['success']) {
                throw new Exception(__('Installazione fallita') . ': ' . $installResult['error']);
            }
            $this->debugLog('INFO', 'Installazione completata');

            // Step 4: Apply post-install patch (if available)
            $this->debugLog('INFO', '>>> STEP 4: Post-install patch check <<<');
            $postPatchResult = $this->applyPostInstallPatch($targetVersion);
            $postPatchWarning = null;
            if (!$postPatchResult['success']) {
                // The core update is ALREADY committed (Step 3). A present-but-
                // unverifiable post-install patch was NOT executed (security), but
                // the update succeeded — do not report a hard failure on a correctly-
                // upgraded install. Record a non-fatal warning instead of throwing.
                $postPatchWarning = $postPatchResult['error'] ?? __('Patch post-installazione non verificabile.');
                $this->debugLog('WARNING', 'Post-install patch non verificabile — update mantenuto, patch non eseguita', [
                    'warning' => $postPatchWarning
                ]);
            } elseif ($postPatchResult['applied']) {
                $this->debugLog('INFO', 'Post-install patch applicato', [
                    'patches' => $postPatchResult['patches'],
                    'cleanup' => $postPatchResult['cleanup'],
                    'sql' => $postPatchResult['sql']
                ]);
            } else {
                $this->debugLog('INFO', 'Nessun post-install-patch disponibile (OK, normale)');
            }

            $result = [
                'success' => true,
                'error' => null,
                'warning' => $postPatchWarning,
                'backup_path' => $backupResult['path']
            ];

            $this->debugLog('INFO', '========================================');
            $this->debugLog('INFO', '=== AGGIORNAMENTO COMPLETATO CON SUCCESSO ===');
            $this->debugLog('INFO', '========================================');

        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'AGGIORNAMENTO FALLITO', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            $result = [
                'success' => false,
                'error' => $e->getMessage(),
                'backup_path' => $backupResult['path'] ?? null
            ];
        } finally {
            $this->cleanup();

            // As in performUpdateFromFile(): written while the lock is still
            // held, so /admin/updates/status never answers with the outcome of
            // an older run after this one, whichever way it ended.
            $this->recordUpdateOutcome($result ?? ['success' => false, 'error' => null]);

            // See performUpdateFromFile(): disarm the shutdown fallback before
            // releasing the lock, otherwise it can erase a subsequent update's
            // state during this request's shutdown phase.
            $ownsUpdate = false;

            if (\is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }

            // Keep the shared lock inode persistent; only flock ownership is
            // authoritative and is released above.
        }

        return $result;
    }

    /**
     * Parse PHP memory limit string to bytes
     */
    private function parseMemoryLimit(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '' || $limit === '-1') {
            return PHP_INT_MAX;
        }
        $last = strtolower($limit[strlen($limit) - 1]);
        $value = (int) $limit;

        switch ($last) {
            case 'g':
                $value *= 1024 * 1024 * 1024;
                break;
            case 'm':
                $value *= 1024 * 1024;
                break;
            case 'k':
                $value *= 1024;
                break;
        }

        return $value;
    }

    /**
     * Apply pre-update patch from GitHub if available
     *
     * This method downloads and executes a patch file from GitHub releases
     * before the main update process. It allows fixing Updater bugs remotely
     * without requiring users to manually update files.
     *
     * @param string $targetVersion The version being updated to
     * @return array{success: bool, applied: bool, error: string|null, patches: array}
     */
    public function applyPreUpdatePatch(string $targetVersion): array
    {
        $this->debugLog('INFO', '=== PRE-UPDATE PATCH CHECK ===', [
            'current_version' => $this->getCurrentVersion(),
            'target_version' => $targetVersion
        ]);

        $result = [
            'success' => true,
            'applied' => false,
            'error' => null,
            'patches' => []
        ];

        try {
            // SECURITY: the pre-update patch is fetched as a release asset and its
            // sha256 verified against the GitHub API "digest" (TLS, api.github.com).
            // fetchVerifiedReleaseAsset() returns a typed outcome so we can tell an
            // absent patch (skip) from a present-but-unverifiable one (block).
            $patchOutcome = $this->fetchVerifiedReleaseAsset($targetVersion, 'pre-update-patch.php');

            if ($patchOutcome['status'] === 'invalid') {
                // A pre-update patch IS shipped for this update but is corrupt /
                // unverifiable. NEVER silently skip a required patch — block the
                // update (fail-closed) so the user retries rather than installing
                // half-patched.
                $result['success'] = false;
                $result['error'] = __('Patch pre-aggiornamento presente ma non verificabile: aggiornamento interrotto per sicurezza.');
                $this->debugLog('ERROR', 'Pre-update patch INVALIDA → aggiornamento bloccato', [
                    'target_version' => $targetVersion,
                ]);
                return $result;
            }

            $patchContent = $patchOutcome['content'];
            if ($patchOutcome['status'] === 'absent' || $patchContent === null) {
                $this->debugLog('INFO', 'Nessun pre-update-patch verificato disponibile (OK, normale)');
                return $result;
            }

            $this->debugLog('INFO', 'Pre-update-patch scaricato e verificato (sha256)', [
                'size' => strlen($patchContent)
            ]);

            // Save patch to temp file and evaluate
            $tempPatchFile = $this->rootPath . '/storage/tmp/pre-update-patch-' . bin2hex(random_bytes(16)) . '.php';
            if (!is_dir(dirname($tempPatchFile))) {
                @mkdir(dirname($tempPatchFile), 0775, true);
            }

            if (file_put_contents($tempPatchFile, $patchContent) === false) {
                // The patch is PRESENT and digest-verified; if we can't even stage
                // it we must NOT install without it — fail closed (nothing committed
                // yet, the caller aborts and the user retries).
                $this->debugLog('ERROR', 'Impossibile salvare pre-update patch temporanea → fail-closed');
                $result['success'] = false;
                return $result;
            }

            // Execute patch file to get patch definition
            $patchDefinition = require $tempPatchFile;
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
            @unlink($tempPatchFile);

            if (!is_array($patchDefinition)) {
                // Present, verified patch whose definition is malformed — fail closed.
                $this->debugLog('ERROR', 'Pre-update patch definition non valida (non è un array) → fail-closed');
                $result['success'] = false;
                return $result;
            }

            // Check if current version is in target versions
            $currentVersion = $this->getCurrentVersion();
            $targetVersions = $patchDefinition['target_versions'] ?? [];

            $this->debugLog('DEBUG', 'Verifica versione target', [
                'current' => $currentVersion,
                'targets' => $targetVersions
            ]);

            if (!in_array($currentVersion, $targetVersions, true)) {
                $this->debugLog('INFO', 'Versione corrente non richiede patch', [
                    'current' => $currentVersion,
                    'targets' => $targetVersions
                ]);
                return $result;
            }

            // Apply patches
            $patches = $patchDefinition['patches'] ?? [];
            $appliedPatches = [];

            foreach ($patches as $patch) {
                $patchResult = $this->applySinglePatch($patch);
                if ($patchResult['success']) {
                    $appliedPatches[] = [
                        'file' => $patch['file'] ?? 'unknown',
                        'description' => $patch['description'] ?? 'No description'
                    ];
                    $this->debugLog('INFO', 'Patch applicata', [
                        'file' => $patch['file'] ?? 'unknown',
                        'description' => $patch['description'] ?? ''
                    ]);
                } else {
                    $this->debugLog('WARNING', 'Patch fallita', [
                        'file' => $patch['file'] ?? 'unknown',
                        'error' => $patchResult['error']
                    ]);
                }
            }

            $result['applied'] = !empty($appliedPatches);
            $result['patches'] = $appliedPatches;

            $this->debugLog('INFO', '=== PRE-UPDATE PATCH COMPLETATO ===', [
                'patches_applied' => count($appliedPatches)
            ]);

        } catch (\Throwable $e) {
            // A present, digest-verified pre-update patch that errors mid-apply must
            // NOT let the install proceed half-patched — fail closed (nothing is
            // committed yet, so the caller aborts and the user retries cleanly).
            $this->debugLog('ERROR', 'Errore durante pre-update-patch', [
                'exception' => get_class($e),
                'message' => $e->getMessage()
            ]);
            $result['success'] = false;
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Download patch file from URL. Returns null on any non-success outcome —
     * 404 (absent), 403 (rate-limit/forbidden), or transport/cURL error. The
     * caller (fetchVerifiedReleaseAsset) treats a null on a PRESENT asset as
     * 'invalid' (block), so a transient failure is fail-closed by design.
     */
    protected function downloadPatchFile(string $url): ?string
    {
        // Try cURL first
        if (extension_loaded('curl')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => 'Pinakes-Updater/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_UNRESTRICTED_AUTH => false, // never resend the bearer across a cross-host redirect
            ]);

            $content = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            /* curl_close(): no-op since PHP 8.0, deprecated 8.5 */

            if ($httpCode === 404) {
                // File not found - this is normal (no patch needed)
                return null;
            }

            if ($httpCode === 403) {
                // Access denied - log for diagnosis (rate limit or permissions issue)
                $this->debugLog('WARNING', 'Download patch negato (403)', ['url' => $url]);
                return null;
            }

            if ($httpCode >= 200 && $httpCode < 300 && $content !== false) {
                return $content;
            }

            $this->debugLog('DEBUG', 'cURL download fallito', [
                'url' => $url,
                'http_code' => $httpCode,
                'error' => $error
            ]);
        }

        // Fallback to file_get_contents
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => ['User-Agent: Pinakes-Updater/1.0'],
                'timeout' => 30,
                'follow_location' => true,
                'ignore_errors' => true
            ]
        ]);

        [$content, $responseHeaders] = $this->httpGetWithHeaders($url, $context);

        // Check HTTP status from response headers.
        if (!empty($responseHeaders)) {
            foreach ($responseHeaders as $header) {
                if (preg_match('/HTTP\/\d\.\d\s+(\d+)/', $header, $matches)) {
                    $httpCode = (int) $matches[1];
                    if ($httpCode === 404) {
                        return null;
                    }
                    if ($httpCode === 403) {
                        $this->debugLog('WARNING', 'Download patch negato (403)', ['url' => $url]);
                        return null;
                    }
                    break;
                }
            }
        }

        return $content !== false ? $content : null;
    }

    /**
     * Apply a single file patch
     *
     * @param array{file?: string, search?: string, replace?: string, description?: string} $patch
     * @return array{success: bool, error: string|null}
     */
    private function applySinglePatch(array $patch): array
    {
        if (!isset($patch['file'], $patch['search'], $patch['replace'])) {
            return ['success' => false, 'error' => 'Invalid patch definition'];
        }

        $filePath = $this->rootPath . '/' . $patch['file'];

        // Security: ensure path is within root
        $realPath = realpath($filePath);
        $realRoot = realpath($this->rootPath);

        if ($realPath === false) {
            return ['success' => false, 'error' => 'File not found: ' . $patch['file']];
        }

        // Separator-terminated prefix: a sibling such as '<root>-old/x' must not
        // pass as being inside '<root>', and the root itself is never a target.
        if ($realRoot === false || !str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'error' => 'Invalid file path (outside root)'];
        }

        // Read file content
        $content = file_get_contents($realPath);
        if ($content === false) {
            return ['success' => false, 'error' => 'Cannot read file'];
        }

        // Check if search string exists
        $occurrences = substr_count($content, $patch['search']);
        if ($occurrences === 0) {
            // Already patched or different version
            return ['success' => false, 'error' => 'Search string not found (possibly already patched)'];
        }
        if ($occurrences > 1) {
            // Ambiguous patch - search string is not unique
            return ['success' => false, 'error' => 'Search string is not unique (' . $occurrences . ' occurrences)'];
        }

        // Apply replacement
        $newContent = str_replace($patch['search'], $patch['replace'], $content);

        if ($newContent === $content) {
            return ['success' => false, 'error' => 'No changes made'];
        }

        // Write back
        if (file_put_contents($realPath, $newContent) === false) {
            return ['success' => false, 'error' => 'Cannot write file'];
        }

        // Clear opcache for this file
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($realPath, true);
        }

        return ['success' => true, 'error' => null];
    }

    /**
     * Apply post-install patch from GitHub if available
     *
     * This method downloads and executes a patch file from GitHub releases
     * after the update completes. It allows applying hotfixes, cleanup tasks,
     * and SQL queries to the newly installed version.
     *
     * @param string $targetVersion The version that was just installed
     * @return array{success: bool, applied: bool, error: string|null, patches: array, cleanup: array, sql: array}
     */
    public function applyPostInstallPatch(string $targetVersion): array
    {
        $this->debugLog('INFO', '=== POST-INSTALL PATCH CHECK ===', [
            'installed_version' => $targetVersion
        ]);

        $result = [
            'success' => true,
            'applied' => false,
            'error' => null,
            'patches' => [],
            'cleanup' => [],
            'sql' => []
        ];

        try {
            // SECURITY: same hardened path as the pre-update patch — fetch the
            // post-install patch as a release asset and verify its sha256 against
            // the GitHub API "digest" (TLS). Typed outcome: absent → skip,
            // invalid → block (a present-but-unverifiable patch must not be skipped).
            $patchOutcome = $this->fetchVerifiedReleaseAsset($targetVersion, 'post-install-patch.php');

            if ($patchOutcome['status'] === 'invalid') {
                // success=false here means ONLY "a post-install patch is present but
                // its sha256 could not be verified, so it was not executed". The
                // caller treats this as a non-fatal warning because the core update
                // is already committed by the time post-install patches run.
                $result['success'] = false;
                $result['error'] = __('Patch post-installazione presente ma non verificabile: patch non applicata, aggiornamento mantenuto.');
                $this->debugLog('WARNING', 'Post-install patch INVALIDA → patch non applicata (update mantenuto)', [
                    'target_version' => $targetVersion,
                ]);
                return $result;
            }

            $patchContent = $patchOutcome['content'];
            if ($patchOutcome['status'] === 'absent' || $patchContent === null) {
                $this->debugLog('INFO', 'Nessun post-install-patch verificato disponibile (OK, normale)');
                return $result;
            }

            $this->debugLog('INFO', 'Post-install-patch scaricato e verificato (sha256)', [
                'size' => strlen($patchContent)
            ]);

            // Save patch to temp file and evaluate
            $tempPatchFile = $this->rootPath . '/storage/tmp/post-install-patch-' . bin2hex(random_bytes(16)) . '.php';
            if (!is_dir(dirname($tempPatchFile))) {
                @mkdir(dirname($tempPatchFile), 0775, true);
            }

            if (file_put_contents($tempPatchFile, $patchContent) === false) {
                $this->debugLog('ERROR', 'Impossibile salvare patch temporanea');
                return $result;
            }

            // Execute patch file to get patch definition
            $patchDefinition = require $tempPatchFile;
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
            @unlink($tempPatchFile);

            if (!is_array($patchDefinition)) {
                $this->debugLog('WARNING', 'Patch definition non valida (non è un array)');
                return $result;
            }

            $anyApplied = false;

            // 1. Apply file patches
            $patches = $patchDefinition['patches'] ?? [];
            $appliedPatches = [];

            foreach ($patches as $patch) {
                $patchResult = $this->applySinglePatch($patch);
                if ($patchResult['success']) {
                    $appliedPatches[] = [
                        'file' => $patch['file'] ?? 'unknown',
                        'description' => $patch['description'] ?? 'No description'
                    ];
                    $this->debugLog('INFO', 'Patch applicata', [
                        'file' => $patch['file'] ?? 'unknown',
                        'description' => $patch['description'] ?? ''
                    ]);
                    $anyApplied = true;
                } else {
                    $this->debugLog('WARNING', 'Patch fallita', [
                        'file' => $patch['file'] ?? 'unknown',
                        'error' => $patchResult['error']
                    ]);
                }
            }
            $result['patches'] = $appliedPatches;

            // 2. Apply cleanup (file deletion)
            $cleanup = $patchDefinition['cleanup'] ?? [];
            $cleanedFiles = [];

            foreach ($cleanup as $fileToDelete) {
                $cleanupResult = $this->cleanupFile($fileToDelete);
                if ($cleanupResult['success']) {
                    $cleanedFiles[] = $fileToDelete;
                    $this->debugLog('INFO', 'File eliminato', ['file' => $fileToDelete]);
                    $anyApplied = true;
                } else {
                    $this->debugLog('WARNING', 'Cleanup fallito', [
                        'file' => $fileToDelete,
                        'error' => $cleanupResult['error']
                    ]);
                }
            }
            $result['cleanup'] = $cleanedFiles;

            // 3. Apply SQL queries
            $sqlQueries = $patchDefinition['sql'] ?? [];
            $executedSql = [];

            foreach ($sqlQueries as $sql) {
                $sqlResult = $this->executePostInstallSql($sql);
                if ($sqlResult['success']) {
                    $executedSql[] = substr($sql, 0, 100) . (strlen($sql) > 100 ? '...' : '');
                    $this->debugLog('INFO', 'SQL eseguito', ['sql' => substr($sql, 0, 100)]);
                    $anyApplied = true;
                } else {
                    $this->debugLog('WARNING', 'SQL fallito', [
                        'sql' => substr($sql, 0, 100),
                        'error' => $sqlResult['error']
                    ]);
                    // Non-fatal (the update is committed) but it must reach the
                    // caller as a warning. As when this error was thrown (before
                    // queryCapturingError()), the patch stops here: the rest of
                    // its statements may depend on this one, and a patch written
                    // as START TRANSACTION ... COMMIT would otherwise COMMIT the
                    // statements before the failure. A transaction the patch
                    // opened is rolled back. Ignorable errors (1060, 1061...)
                    // count as success above and do not stop the loop.
                    $result['success'] = false;
                    // The first SQL failure is the only one: the loop stops on it.
                    $result['error'] = sprintf(__('Patch post-installazione: SQL non applicato: %s'), (string) $sqlResult['error']);
                    $this->rollbackPostInstallTransaction();
                    break;
                }
            }
            $result['sql'] = $executedSql;

            $result['applied'] = $anyApplied;

            $this->debugLog('INFO', '=== POST-INSTALL PATCH COMPLETATO ===', [
                'patches_applied' => count($appliedPatches),
                'files_cleaned' => count($cleanedFiles),
                'sql_executed' => count($executedSql)
            ]);

        } catch (\Throwable $e) {
            // The core update is already committed, so this is NON-FATAL — but it
            // must surface as a warning at the caller (success=false → warning
            // branch), not be hidden as "no patch applied".
            $this->debugLog('ERROR', 'Errore durante post-install-patch', [
                'exception' => get_class($e),
                'message' => $e->getMessage()
            ]);
            $result['success'] = false;
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Delete a file as part of cleanup
     *
     * @param string $relativePath Path relative to root
     * @return array{success: bool, error: string|null}
     */
    private function cleanupFile(string $relativePath): array
    {
        $filePath = $this->rootPath . '/' . $relativePath;

        // Security: ensure path is within root
        $realPath = realpath($filePath);
        $realRoot = realpath($this->rootPath);

        if ($realPath === false) {
            // File doesn't exist - consider this success (already cleaned)
            return ['success' => true, 'error' => null];
        }

        // Separator-terminated prefix: a sibling such as '<root>-old/x' must not
        // pass as being inside '<root>', and the root itself is never a target.
        if ($realRoot === false || !str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'error' => 'Invalid file path (outside root)'];
        }

        // Don't allow deleting critical files
        // Protect: exact match, files in protected subdirectories,
        // and files with protected basename in any subdirectory (e.g., subdir/.env)
        $protectedPaths = ['.env', 'version.json', 'public/index.php', 'composer.json'];
        $basename = basename($relativePath);
        foreach ($protectedPaths as $protected) {
            $protectedBasename = basename($protected);
            if ($relativePath === $protected ||
                strpos($relativePath, $protected . '/') === 0 ||
                $basename === $protectedBasename) {
                return ['success' => false, 'error' => 'Cannot delete protected file'];
            }
        }

        // Delete file or directory
        if (is_dir($realPath)) {
            $this->deleteDirectory($realPath);
        } else {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
            @unlink($realPath);
        }

        return ['success' => !file_exists($realPath), 'error' => null];
    }

    /**
     * Roll back the transaction a post-install patch opened before one of its
     * statements failed, so no later COMMIT on this connection persists half
     * of the patch. A rollback that fails is logged: the patch is already
     * reported as failed.
     */
    private function rollbackPostInstallTransaction(): void
    {
        try {
            if (DbAtomic::inTransaction($this->db)) {
                $this->db->rollback();
                $this->debugLog('WARNING', 'Patch post-installazione: transazione annullata dopo un errore SQL');
            }
        } catch (\Throwable $e) {
            $this->debugLog('ERROR', 'Patch post-installazione: rollback non riuscito', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Execute a post-install SQL query
     *
     * @param string $sql SQL query to execute
     * @return array{success: bool, error: string|null}
     */
    private function executePostInstallSql(string $sql): array
    {
        $sql = trim($sql);
        if (empty($sql)) {
            return ['success' => true, 'error' => null];
        }

        // Security: block dangerous operations
        $dangerousPatterns = [
            '/\bDROP\s+DATABASE\b/i',
            '/\bTRUNCATE\s+TABLE\s+utenti\b/i',
            '/\bDELETE\s+FROM\s+utenti\s+WHERE\s+1/i',
        ];

        foreach ($dangerousPatterns as $pattern) {
            if (preg_match($pattern, $sql)) {
                return ['success' => false, 'error' => 'Dangerous SQL blocked'];
            }
        }

        [$result, $sqlErrno, $sqlError] = $this->queryCapturingError($sql);

        if ($result === false) {
            // Allow certain ignorable errors (same as migrations)
            if (self::isIgnorableMigrationError($sqlErrno, $sql)) {
                return ['success' => true, 'error' => null];
            }
            return ['success' => false, 'error' => $sqlError];
        }

        return ['success' => true, 'error' => null];
    }

    /**
     * Check and remove stale maintenance file
     */
    public static function checkStaleMaintenanceMode(): void
    {
        $maintenanceFile = dirname(__DIR__, 2) . '/storage/.maintenance';

        if (!file_exists($maintenanceFile)) {
            return;
        }

        $content = @file_get_contents($maintenanceFile);
        if ($content === false) {
            return;
        }

        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['time'])) {
            return;
        }

        $maxAge = 30 * 60;
        if ((time() - $data['time']) > $maxAge) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal updater-controlled path (constant or constructed under storage), not user input
            @unlink($maintenanceFile);
            if (class_exists(SecureLogger::class)) {
                SecureLogger::warning(__('Modalità manutenzione rimossa automaticamente (scaduta)'), [
                    'started' => date('Y-m-d H:i:s', $data['time']),
                    'age_minutes' => round((time() - $data['time']) / 60)
                ]);
            }
        }
    }
}
