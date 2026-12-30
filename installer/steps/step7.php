<?php
/**
 * Step 7: Installation Complete
 */

// Finalize installation if not already done
if (!isset($_SESSION['installation_finalized'])) {
    try {
        // Load .env and connect to database
        $installer->loadEnvConfig();

        // Populate default settings
        $installer->populateDefaultSettings();

        // Install plugins from ZIP (open-library and z39-server)
        $installedPlugins = $installer->installPluginsFromZip();
        $_SESSION['installed_plugins'] = $installedPlugins;

        // Create .htaccess if missing
        $installer->createHtaccess();

        // Create lock file to prevent re-installation. Without it the site is
        // live (.env exists) but not locked: never report success in that state.
        if (!$installer->createLockFile()) {
            throw new \RuntimeException(__("Impossibile creare il file .installed nella root del progetto. Verifica i permessi di scrittura della cartella."));
        }

        // The install is locked: this session no longer needs its binding.
        $installer->releaseInstallOwnership();

        // Set secure file permissions (no more 777!). Best-effort: the install
        // is already complete and locked, so a failure here is not fatal.
        try {
            $permissionsResult = $installer->setSecurePermissions();
            $_SESSION['permissions_result'] = $permissionsResult;
        } catch (\Throwable $permissionsError) {
            $_SESSION['permissions_result'] = null;
        }

        $_SESSION['installation_finalized'] = true;

    } catch (\Throwable $e) {
        $error = __("Errore durante la finalizzazione:") . " " . $e->getMessage();
    }
} elseif (!$installer->hasLockFile()) {
    // Finalised earlier in this session, but .installed is gone (removed or
    // never persisted): the retry link lands here, so write the lock again.
    if ($installer->createLockFile()) {
        $installer->releaseInstallOwnership();
    } else {
        $error = __("Impossibile creare il file .installed nella root del progetto. Verifica i permessi di scrittura della cartella.");
    }
}

// Never show the success page while the lock file is missing.
if (!isset($error) && !$installer->hasLockFile()) {
    $error = __("Il file .installed non è presente nella root del progetto: l'installazione non è protetta.");
}

if (isset($error)) {
    renderHeader(7, __('Errore durante la finalizzazione'));
    ?>
    <h2 class="step-title"><?= __("Installazione non completata") ?></h2>
    <div class="alert alert-error">
        <i class="fas fa-exclamation-triangle"></i>
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
    </div>
    <p class="step-description">
        <?= __("Correggi il problema indicato e riprova: l'installazione verrà finalizzata solo quando il file .installed sarà stato creato.") ?>
    </p>
    <div style="margin-top: 30px; text-align: center;">
        <a href="index.php?step=7&amp;force" class="btn btn-primary"><?= __("Riprova la finalizzazione") ?></a>
    </div>
    <?php
    renderFooter();
    return;
}

// Get admin info from session
$adminUser = $_SESSION['admin_user'] ?? null;
$appName = $_SESSION['app_settings']['name'] ?? 'Pinakes';
try {
    $schemaSql = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    $schemaTableCount = count(Installer::parseCreateTableNames($schemaSql === false ? '' : $schemaSql));
} catch (\Throwable $e) {
    // The install already succeeded by this final step; an unreadable or
    // unparseable schema.sql here is cosmetic-only (the count on the summary
    // line) and must never fatal the success screen.
    $schemaTableCount = 0;
}

renderHeader(7, __('Installazione Completata'));
?>

<h2 class="step-title">🎉 <?= __("Installazione Completata!") ?></h2>
<p class="step-description">
    <?= __("Pinakes è stato installato con successo ed è pronto per essere utilizzato.") ?>
</p>

<div class="alert alert-success">
    <i class="fas fa-check-circle"></i>
    <strong><?= __("Complimenti!") ?></strong> <?= __("L'installazione è stata completata senza errori.") ?>
</div>

<?php
// Check if vendor/ directory exists (critical for app to run)
$vendorExists = file_exists($baseDir . '/vendor/autoload.php');
?>

<?php if (!$vendorExists): ?>
    <!-- CRITICAL: Composer dependencies missing -->
    <div class="alert alert-error" style="margin-top: 20px; border: 3px solid #dc2626;">
        <h4 style="margin-bottom: 15px;">
            <i class="fas fa-exclamation-triangle"></i>
            <strong><?= __("⚠️ AZIONE RICHIESTA: Installazione Dipendenze PHP") ?></strong>
        </h4>
        <p style="font-size: 16px; margin-bottom: 15px;">
            <strong><?= __("L'applicazione NON può funzionare senza questo passaggio!") ?></strong><br>
            <?= __("Il database è stato installato, ma mancano le librerie PHP necessarie per eseguire l'applicazione.") ?>
        </p>
        <p style="margin-bottom: 15px;">
            <strong><?= __("Cosa fare:") ?></strong> <?= __("Devi eseguire") ?> <code
                style="background: #2d3748; color: #fff; padding: 3px 8px; border-radius: 4px;">composer install</code>
            <?= __("sul server tramite SSH.") ?>
        </p>

        <details open style="margin-top: 20px; padding: 15px; background: #2d3748; border-radius: 8px;">
            <summary style="cursor: pointer; color: #fff; font-weight: 600; font-size: 15px; margin-bottom: 15px;">
                <?= __("📋 Istruzioni SSH (Click per espandere/chiudere)") ?>
            </summary>
            <div style="color: #fff;">
                <p style="margin-bottom: 10px; color: #fbbf24;">
                    <strong><?= __("1. Collegati al server via SSH:") ?></strong>
                </p>
                <pre style="background: #1f2937; padding: 15px; border-radius: 5px; overflow-x: auto; margin-bottom: 15px;">ssh tuoutente@biblioteca.fabiodalez.it
        # <?= __("Oppure usa il terminale SSH del tuo hosting (cPanel, Plesk, etc.)") ?></pre>

                <p style="margin-bottom: 10px; color: #fbbf24;">
                    <strong><?= __("2. Vai nella directory dell'applicazione:") ?></strong>
                </p>
                <pre
                    style="background: #1f2937; padding: 15px; border-radius: 5px; overflow-x: auto; margin-bottom: 15px;">cd <?= htmlspecialchars($baseDir) ?></pre>

                <p style="margin-bottom: 10px; color: #fbbf24;">
                    <strong><?= __("3. Installa le dipendenze con Composer:") ?></strong>
                </p>
                <pre style="background: #1f2937; padding: 15px; border-radius: 5px; overflow-x: auto; margin-bottom: 15px;">composer install --no-dev --optimize-autoloader

        # <?= __("Se composer non è installato globalmente:") ?>
        php composer.phar install --no-dev --optimize-autoloader</pre>

                <p style="margin-bottom: 10px; color: #fbbf24;">
                    <strong><?= __("4. Verifica che le dipendenze siano state installate:") ?></strong>
                </p>
                <pre style="background: #1f2937; padding: 15px; border-radius: 5px; overflow-x: auto; margin-bottom: 15px;">ls -la vendor/
        # <?= __("Output atteso: cartella vendor/ con sottocartelle (slim, monolog, etc.)") ?></pre>

                <p style="margin-top: 15px; color: #10b981;">
                    ✅ <strong><?= __("Fatto!") ?></strong>
                    <?= __("Ora puoi ricaricare questa pagina - il warning sparirà se tutto è OK.") ?>
                </p>
            </div>
        </details>

        <div
            style="margin-top: 15px; padding: 15px; background: #fef3c7; border-left: 4px solid #f59e0b; border-radius: 4px;">
            <p style="margin: 0; color: #92400e;">
                <strong><?= __("💡 Non hai accesso SSH?") ?></strong><br>
                <?= __("Contatta il tuo provider di hosting e chiedi di eseguire") ?> <code>composer install --no-dev</code>
                <?= __("nella directory dell'applicazione.") ?>
            </p>
        </div>
    </div>
<?php else: ?>
    <!-- Composer dependencies OK -->
    <div class="alert alert-success" style="margin-top: 20px; border-left: 4px solid #16a34a;">
        <i class="fas fa-check-circle"></i>
        <strong><?= __("✅ Dipendenze PHP installate correttamente") ?></strong><br>
        <small style="opacity: 0.8;"><?= __("La cartella vendor/ esiste e contiene le librerie necessarie.") ?></small>
    </div>
<?php endif; ?>

<?php
$triggerWarnings = $_SESSION['trigger_warnings'] ?? [];
if (!empty($triggerWarnings)):
    ?>
    <div class="alert alert-warning" style="margin-top: 20px;">
        <h4 style="margin-bottom: 10px;"><i class="fas fa-exclamation-triangle"></i>
            <?= __("Attenzione: Azione Manuale Richiesta") ?></h4>
        <p><?= __("Alcuni trigger del database non sono stati creati. L'installazione è stata completata, ma per garantire la piena integrità dei dati è necessario installarli manualmente.") ?></p>
        <?php foreach ($triggerWarnings as $triggerWarning): ?>
            <p style="margin-top: 10px;"><code><?= htmlspecialchars((string) $triggerWarning, ENT_QUOTES, 'UTF-8') ?></code></p>
        <?php endforeach; ?>
        <p style="margin-top: 10px;"><strong><?= __("Azione richiesta:") ?></strong>
            <?= __("Chiedi al tuo amministratore di database di eseguire i comandi contenuti nel file") ?> <code>installer/database/triggers.sql</code>.</p>
    </div>
<?php endif; ?>
<h3 style="margin-top: 30px; margin-bottom: 15px; color: #2d3748;"><?= __("Riepilogo Installazione") ?></h3>
<ul class="summary-list">
    <li><i class="fas fa-check-circle"></i> <?= __("Database installato (%d tabelle)", $schemaTableCount) ?></li>
    <?php if (empty($triggerWarnings)): ?>
        <li><i class="fas fa-check-circle"></i> <?= __("Trigger database configurati") ?></li>
    <?php else: ?>
        <li><i class="fas fa-exclamation-triangle" style="color: #f59e0b;"></i> <?= __("Trigger database: azione manuale richiesta") ?></li>
    <?php endif; ?>
    <li><i class="fas fa-check-circle"></i> <?= __("Dati essenziali caricati") ?></li>
    <?php if ($adminUser): ?>
        <li><i class="fas fa-check-circle"></i> <?= __("Utente admin creato:") ?>
            <strong><?= htmlspecialchars($adminUser['email']) ?></strong>
        </li>
    <?php endif; ?>
    <li><i class="fas fa-check-circle"></i> <?= __("Applicazione configurata:") ?> <strong><?= htmlspecialchars($appName) ?></strong>
    </li>
    <li><i class="fas fa-check-circle"></i> <?= __("Email configurata") ?></li>
    <?php
    $installedPlugins = $_SESSION['installed_plugins'] ?? [];
    if (!empty($installedPlugins)):
        $successfulPlugins = array_filter($installedPlugins, function ($p) {
            return $p['status'] === 'installed_and_activated';
        });
        $inactivePlugins = array_filter($installedPlugins, function ($p) {
            return $p['status'] === 'installed_inactive';
        });
        ?>
        <li><i class="fas fa-check-circle"></i> <?= __("Plugin installati e attivati:") ?>
            <strong><?= count($successfulPlugins) ?></strong>
            <?php if (!empty($successfulPlugins)): ?>
                (<?= htmlspecialchars(implode(', ', array_column($successfulPlugins, 'name')), ENT_QUOTES, 'UTF-8') ?>)
            <?php endif; ?>
        </li>
        <?php if (!empty($inactivePlugins)): ?>
            <li><i class="fas fa-check-circle"></i> <?= __("Plugin opzionali installati (disattivati):") ?>
                <strong><?= count($inactivePlugins) ?></strong>
                (<?= htmlspecialchars(implode(', ', array_column($inactivePlugins, 'name')), ENT_QUOTES, 'UTF-8') ?>)
            </li>
        <?php endif; ?>
    <?php endif; ?>
    <li><i class="fas fa-check-circle"></i> <?= __("File .htaccess creato") ?></li>
    <li><i class="fas fa-check-circle"></i> <?= __("Lock file creato (installazione protetta)") ?></li>
    <?php
    $permissionsResult = $_SESSION['permissions_result'] ?? null;
    if ($permissionsResult):
    ?>
        <li><i class="fas fa-check-circle"></i> <?= __("Permessi file impostati:") ?>
            <strong><?= (int)$permissionsResult['directories'] ?></strong> <?= __("directory") ?>,
            <strong><?= (int)$permissionsResult['files'] ?></strong> <?= __("file") ?>
            <?php if (!empty($permissionsResult['sensitive_files'])): ?>
                (<?= sprintf(__("%d file sensibili protetti"), (int)$permissionsResult['sensitive_files']) ?>)
            <?php endif; ?>
        </li>
    <?php endif; ?>
</ul>

<?php if ($adminUser): ?>
    <div class="alert alert-info" style="margin-top: 30px;">
        <i class="fas fa-info-circle"></i>
        <strong><?= __("Credenziali Admin:") ?></strong><br>
        <?= __("Email:") ?> <strong><?= htmlspecialchars($adminUser['email']) ?></strong><br>
        <?= __("Codice Tessera:") ?> <strong><?= htmlspecialchars($adminUser['codice_tessera']) ?></strong><br>
        <small style="opacity: 0.8;"><?= __("Conserva queste informazioni in un luogo sicuro!") ?></small>
    </div>
<?php endif; ?>

<h3 style="margin-top: 40px; margin-bottom: 15px; color: #2d3748;"><?= __("Prossimi Passi") ?></h3>
<ol style="list-style: decimal; margin-left: 20px; color: #4a5568;">
    <li style="margin-bottom: 10px;"><?= __("Accedi all'area admin con le credenziali sopra indicate") ?></li>
    <li style="margin-bottom: 10px;"><?= __("Configura le impostazioni rimanenti (privacy, contatti, etc.)") ?></li>
    <li style="margin-bottom: 10px;"><?= __("Aggiungi scaffali e mensole per la tua biblioteca") ?></li>
    <li style="margin-bottom: 10px;"><?= __("Inizia ad aggiungere libri al catalogo") ?></li>
    <li style="margin-bottom: 10px;"><?= __("Invita gli utenti a registrarsi") ?></li>
</ol>

<div style="margin-top: 40px; padding: 20px; background: #ecfdf5; border-radius: 8px; border-left: 4px solid #10b981;">
    <h4 style="margin-bottom: 10px; color: #065f46;"><i class="fas fa-shield-alt"></i> <?= __("Sicurezza Automatica") ?></h4>
    <p style="color: #047857; margin-bottom: 0;">
        <?= __("L'accesso alla cartella installer è automaticamente bloccato dopo l'installazione.") ?>
        <?= __("Il file") ?> <code>.installed</code> <?= __("nella root del progetto impedisce qualsiasi accesso non autorizzato.") ?>
    </p>
</div>

<div style="margin-top: 40px; text-align: center;">
    <a href="<?= $installerBasePath ?>/" class="btn btn-primary" style="min-width: 250px; font-size: 16px;">
        <i class="fas fa-sign-in-alt"></i> <?= __("Vai all'Applicazione") ?>
    </a>
</div>

<div style="margin-top: 30px; text-align: center; padding: 20px; background: #f7fafc; border-radius: 8px;">
    <p style="color: #718096; margin-bottom: 10px;">
        <?= __("Grazie per aver scelto Pinakes!") ?>
    </p>
    <p style="color: #a0aec0; font-size: 14px;">
        <?= __("Versione Installer:") ?> 1.0 | <?= __("Data:") ?> <?= date('Y-m-d') ?>
    </p>
</div>

<script>
window.installerTranslations = {
    passwordMismatch: <?= json_encode(__('Le password non corrispondono')) ?>
};
</script>

<?php renderFooter(); ?>
