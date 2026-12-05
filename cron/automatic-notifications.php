<?php
/**
 * Cron job per notifiche automatiche
 *
 * Esegue SOLO invii email automatici per:
 * - Avvisi scadenza prestiti (giorni configurabili, default 3)
 * - Notifiche prestiti scaduti
 * - Disponibilità libri in wishlist
 *
 * NOTE: Per la manutenzione completa (transizioni di stato, scadenze, ecc.)
 * usare full-maintenance.php che chiama MaintenanceService::runAll()
 *
 * Aggiungere a crontab:
 * 0 8-20 * * * /usr/bin/php /path/to/biblioteca/cron/automatic-notifications.php
 *
 */

declare(strict_types=1);

use Dotenv\Dotenv;
use App\Support\NotificationService;
use App\Controllers\ReservationManager;
use App\Support\HookManager;

// Difesa in profondità: sotto Apache la .htaccess root instrada tutto su
// public/, ma su nginx (che la ignora) o con una docroot mal configurata
// questo file sarebbe un trigger web non autenticato del batch di notifiche.
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.");
}

// ============================================================
// PROCESS LOCK - Prevent concurrent cron executions
// ============================================================
$lockFile = __DIR__ . '/../storage/cache/notifications.lock';

// Ensure lock directory exists
$lockDir = dirname($lockFile);
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0755, true);
    if (!is_dir($lockDir)) {
        fwrite(STDERR, "ERROR: Could not create lock directory: $lockDir\n");
        exit(1);
    }
}

$lockHandle = fopen($lockFile, 'c');
if (!$lockHandle) {
    fwrite(STDERR, "ERROR: Could not create lock file: $lockFile\n");
    exit(1);
}

// Try to acquire exclusive lock (non-blocking)
if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "INFO: Another notifications process is already running. Exiting.\n");
    fclose($lockHandle);
    exit(0);
}

// Write PID to lock file for debugging
ftruncate($lockHandle, 0);
fwrite($lockHandle, (string)getmypid());
fflush($lockHandle);

// Register shutdown function to release lock. MAI unlink dopo l'unlock
// (stessa scelta di scripts/maintenance.php): B può aver già aperto lo stesso
// inode e lockarlo dopo il nostro rilascio; se A poi lo cancella, C ricrea il
// file e locka il NUOVO inode → B e C girerebbero in parallelo.
register_shutdown_function(function () use ($lockHandle) {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
});

// ============================================================
// END PROCESS LOCK
// ============================================================

// Include autoloader
require_once __DIR__ . '/../vendor/autoload.php';

// A web install or reinstall is between its .env write (step 2) and the end
// of the wizard: the configured database is the new, empty one, and anything
// this run created in it would break the schema import of step 3.
if (\App\Support\InstallInProgress::active(dirname(__DIR__))) {
    fwrite(STDERR, "INFO: the installer is running (storage/.install_in_progress). Skipping this run.\n");
    exit(0);
}

// Load environment variables from .env file
$dotenv = Dotenv::createImmutable(__DIR__ . '/../');
try {
    $dotenv->safeLoad();  // safeLoad: no .env is OK — container/CLI runs rely on real env vars (getenv fallback in config/settings.php)
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: Failed to load .env file: " . $e->getMessage() . "\n");
    exit(1);
}

// Include settings
$settings = require __DIR__ . '/../config/settings.php';

// Funzione per logging
function logMessage(string $message): void {
    $timestamp = date('Y-m-d H:i:s');
    echo "[{$timestamp}] {$message}\n";
}

try {
    logMessage("Starting automatic notifications cron job");

    // Database connection
    $cfg = $settings['db'];
    $db = new mysqli(
        $cfg['hostname'],
        $cfg['username'],
        $cfg['password'],
        $cfg['database'],
        $cfg['port'],
        $cfg['socket'] ?? null  // Use socket from config if set
    );

    if ($db->connect_error) {
        throw new Exception("Database connection failed: " . $db->connect_error);
    }

    $db->set_charset($cfg['charset']);
    \App\Support\DateHelper::synchronizeDatabaseSession($db);

    // Niente SET SESSION time_zone (M9): DateHelper espone ai trigger il giorno
    // applicativo senza alterare la timezone MySQL dell'intera connessione.

    // Bootstrap I18n con il locale di installazione, come fa public/index.php per
    // il web (H4): in CLI il locale resterebbe il default statico it_IT e le email
    // cron uscirebbero in italiano — o fallirebbero del tutto per i template senza
    // default hardcoded — sulle installazioni non italiane.
    try {
        // false is the method's own "could not read them": it does not throw.
        if (!\App\Support\I18n::loadFromDatabase($db)) {
            logMessage("WARNING: Failed to load languages from database: the e-mails use the built-in locales");
        }
    } catch (\Throwable $e) {
        // Fallback ai locale hardcoded se la query fallisce (es. installazione
        // incompleta): stesso comportamento del bootstrap web.
        logMessage("WARNING: Failed to load languages from database: " . $e->getMessage());
    }

    logMessage("Database connected successfully");

    // The same MySQL lock MaintenanceService::runAll() holds for its whole
    // sweep (admin button, login hook, full-maintenance.php). This script
    // sends the same reminders through NotificationService directly: without
    // the lock it could select the loans a running sweep has selected but not
    // flagged yet, and e-mail the same reader twice. Connection-scoped: it is
    // released when this script ends, however it ends.
    // Fail-open like the service: when the lock state cannot be read the
    // notifications still go out (they are flagged row by row).
    try {
        $lockRes = $db->query("SELECT GET_LOCK(CONCAT('pinakes_maintenance_', DATABASE()), 0)");
        $lockRow = $lockRes instanceof mysqli_result ? $lockRes->fetch_row() : null;
        if (is_array($lockRow) && $lockRow[0] !== null && (int) $lockRow[0] !== 1) {
            logMessage("Notifications skipped: a maintenance run is in progress and sends them itself");
            $db->close();
            exit(0);
        }
    } catch (Throwable $lockError) {
        logMessage("WARNING: maintenance lock state unknown: " . $lockError->getMessage());
    }

    // Initialize notification service
    $notificationService = new NotificationService($db);

    // Run all automatic notifications
    $results = $notificationService->runAutomaticNotifications();

    // Log results
    logMessage("Notifications completed:");
    logMessage("- Expiration warnings sent: " . $results['expiration_warnings']);
    logMessage("- Overdue notifications sent: " . $results['overdue_notifications']);
    logMessage("- Loan recalls sent: " . ($results['loan_recalls'] ?? 0));
    logMessage("- Card expiry warnings sent: " . ($results['card_expiry_warnings'] ?? 0));
    logMessage("- Wishlist notifications sent: " . $results['wishlist_notifications']);

    if (!empty($results['errors'])) {
        logMessage("Errors encountered:");
        foreach ($results['errors'] as $error) {
            logMessage("  - " . $error);
        }
    }

    // M4: recupero delle email 'reservation_book_available' il cui invio era
    // fallito (prenotazione già 'completata' + notifica_inviata=0). Fuori da
    // ogni transazione: il metodo invia le email direttamente.
    $retriedNotifications = 0;
    try {
        $reservationManager = new ReservationManager($db);
        $retriedNotifications = $reservationManager->retryUnsentReservationNotifications();
        logMessage("- Reservation availability notifications retried: " . $retriedNotifications);
    } catch (Throwable $e) {
        logMessage("WARNING: retryUnsentReservationNotifications failed: " . $e->getMessage());
    }

    // Retry pickup-ready notices on the same hourly cadence. The persisted
    // claim makes this safe alongside the daily full-maintenance sweep.
    $retriedPickupNotifications = 0;
    try {
        $retriedPickupNotifications = $notificationService->retryUnsentPickupNotifications();
        logMessage("- Pickup-ready notifications retried: " . $retriedPickupNotifications);
    } catch (Throwable $e) {
        logMessage("WARNING: retryUnsentPickupNotifications failed: " . $e->getMessage());
    }

    $retriedQueuedEmails = 0;
    try {
        $retriedQueuedEmails = $notificationService->retryQueuedEmailDeliveries();
        logMessage("- Queued circulation emails retried: " . $retriedQueuedEmails);
    } catch (Throwable $e) {
        logMessage("WARNING: retryQueuedEmailDeliveries failed: " . $e->getMessage());
    }

    $totalSent = $results['expiration_warnings'] + $results['overdue_notifications'] + ($results['loan_recalls'] ?? 0) + $results['wishlist_notifications'] + $retriedNotifications + $retriedPickupNotifications + $retriedQueuedEmails;
    logMessage("Total emails sent: {$totalSent}");

    // Dispatch native mobile push on the same hourly pass as email reminders.
    // The daily full-maintenance job also fires this hook, but relying on 06:00
    // alone misses loans created later in the day and may always land inside a
    // user's quiet-hours window. PushDispatcher deduplicates event keys, so the
    // daily + hourly invocations are safe together.
    try {
        (new HookManager($db))->doAction('mobile_api.dispatch_push');
        logMessage("Mobile push dispatch completed");
    } catch (Throwable $e) {
        logMessage("WARNING: mobile push dispatch failed: " . $e->getMessage());
    }

    // NOTE: Daily maintenance tasks (loan state transitions, expiry handling) are now
    // handled exclusively by full-maintenance.php via MaintenanceService::runAll()
    // This script focuses only on sending notifications.

    $db->close();
    logMessage("Cron job completed successfully");

} catch (Throwable $e) {
    logMessage("ERROR: " . $e->getMessage());
    exit(1);
}
