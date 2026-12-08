<?php
/**
 * Cron job per manutenzione completa
 * Esegue MaintenanceService::runAll() per copertura completa di tutte le attività:
 * - Attivazione prestiti programmati (prenotato -> da_ritirare)
 * - Aggiornamento prestiti scaduti (in_corso -> in_ritardo)
 * - Scadenza prenotazioni non ritirate (da_ritirare -> scaduto)
 * - Scadenza prenotazioni non utilizzate (prenotato -> scaduto)
 * - Conversione prenotazioni programmate
 * - Generazione calendario ICS
 * - Invio notifiche automatiche
 *
 * Aggiungere a crontab:
 * Esegui ogni giorno alle 6:00:
 * 0 6 * * * /usr/bin/php /path/to/biblioteca/cron/full-maintenance.php
 *
 * Oppure ogni 6 ore per maggiore copertura:
 * 0 0,6,12,18 * * * /usr/bin/php /path/to/biblioteca/cron/full-maintenance.php
 *
 * Se un'altra esecuzione (per esempio il cron delle notifiche, che parte alla
 * stessa ora) tiene il lock, lo script aspetta fino a 10 minuti invece di
 * saltare il giro. --lock-wait=N cambia l'attesa, in secondi (0 = non aspettare).
 *
 */

declare(strict_types=1);

use Dotenv\Dotenv;
use App\Support\MaintenanceService;

// Difesa in profondità: sotto Apache la .htaccess root instrada tutto su
// public/, ma su nginx (che la ignora) o con una docroot mal configurata
// questo file sarebbe un trigger web non autenticato del batch di manutenzione.
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.");
}

// ============================================================
// PROCESS LOCK - Prevent concurrent cron executions
// ============================================================
$lockFile = __DIR__ . '/../storage/cache/full-maintenance.lock';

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
    fwrite(STDERR, "INFO: Another full-maintenance process is already running. Exiting.\n");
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
    logMessage("Starting full maintenance cron job");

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

    // Initialize maintenance service (cron should always run without cooldown)
    $maintenance = new MaintenanceService($db);

    // Run all maintenance tasks
    logMessage("Running all maintenance tasks...");
    // The notifications cron holds the same lock while it sends its e-mails and
    // does none of this work: started in the same minute, it must delay this
    // run, not cancel it.
    $lockWait = 600;
    foreach ($argv ?? [] as $argument) {
        if (preg_match('/^--lock-wait=(\d{1,5})$/', (string) $argument, $match) === 1) {
            $lockWait = (int) $match[1];
        }
    }
    $results = $maintenance->runAll($lockWait);

    // The maintenance lock was still busy after the wait: runAll() did nothing
    // and returned only the skip marker, none of the counters read below. Not a
    // failure: the next run does the work.
    if (!empty($results['skipped'])) {
        logMessage("Maintenance skipped: another maintenance run is in progress (" . $results['reason'] . ")");
        // Monitoring reads the --json block: it gets the skip marker too.
        if (in_array('--json', $argv ?? [], true)) {
            echo "\n--- JSON OUTPUT ---\n";
            echo json_encode($results, JSON_PRETTY_PRINT) . "\n";
        }
        $db->close();
        exit(0);
    }

    // Log detailed results (runAll() returns a fully-populated typed array, so
    // every key is guaranteed present — no null-coalescing needed)
    logMessage("Maintenance completed:");
    logMessage("- Scheduled loans activated (prenotato -> da_ritirare): " . $results['scheduled_loans_activated']);
    logMessage("- Invalid ready pickups repaired (da_ritirare -> prenotato): " . $results['invalid_ready_pickups_repaired']);
    logMessage("- Expired waitlist reservations (prenotazioni -> annullata): " . $results['expired_waitlist_reservations']);
    logMessage("- Scheduled reservations converted: " . $results['reservations_converted']);
    logMessage("- Expired reservations (prenotato -> scaduto): " . $results['expired_reservations']);
    logMessage("- Expired pickups (da_ritirare -> scaduto): " . $results['expired_pickups']);
    logMessage("- Overdue loans updated (in_corso -> in_ritardo): " . $results['overdue_loans_updated']);
    logMessage("- Visitor log rows purged (retention): " . ($results['attendance_purged'] ?? 0));
    logMessage("- Holiday rows added (movable holidays, two years ahead): " . ($results['holiday_rows_added'] ?? 0));

    // Notification results (counts returned at top-level by MaintenanceService::runAll)
    logMessage("Notifications sent:");
    logMessage("  - Expiration warnings: " . $results['expiration_warnings']);
    logMessage("  - Overdue notifications: " . $results['overdue_notifications']);
    logMessage("  - Loan recalls: " . $results['loan_recalls']);
    logMessage("  - Pickup reminders: " . $results['pickup_reminders']);
    logMessage("  - Card expiry warnings: " . $results['card_expiry_warnings']);
    logMessage("  - Wishlist notifications: " . $results['wishlist_notifications']);
    logMessage("  - Reservation availability notifications retried: " . $results['reservation_notifications_retried']);
    logMessage("  - Pickup-ready notifications retried: " . $results['pickup_notifications_retried']);

    if (!empty($results['errors'])) {
        logMessage("Errors encountered during maintenance:");
        foreach ($results['errors'] as $error) {
            logMessage("  - " . $error);
        }
    }

    // ICS calendar generation
    logMessage("- ICS calendar generated: " . ($results['ics_generated'] ? 'Yes' : 'No'));

    // Calculate totals
    $totalActions =
        $results['scheduled_loans_activated'] +
        $results['invalid_ready_pickups_repaired'] +
        $results['expired_waitlist_reservations'] +
        $results['reservations_converted'] +
        $results['expired_reservations'] +
        $results['expired_pickups'] +
        $results['overdue_loans_updated'];

    logMessage("Total database actions: {$totalActions}");

    // Output JSON for programmatic parsing (useful for monitoring)
    if (in_array('--json', $argv ?? [], true)) {
        echo "\n--- JSON OUTPUT ---\n";
        echo json_encode($results, JSON_PRETTY_PRINT) . "\n";
    }

    $db->close();

    // Exit with code 2 if there were non-fatal errors (distinguishes from code 1 = fatal)
    if (!empty($results['errors'])) {
        logMessage("Full maintenance completed with " . count($results['errors']) . " error(s)");
        exit(2);
    }

    logMessage("Full maintenance cron job completed successfully");

} catch (\Throwable $e) {
    // \Throwable, not \Exception: with strict_types a TypeError is an \Error and
    // would otherwise escape the cron's error/cleanup path.
    logMessage("ERROR: " . $e->getMessage());
    if (isset($db) && $db instanceof mysqli) {
        $db->close();
    }
    exit(1);
}
