-- Pinakes 0.9.7 — flows review: bring existing installations to the state the
-- corrected code now keeps. Data only, no schema change. Every statement is
-- idempotent: a second run matches no row.
--
-- WAITING IN pending/: 0.9.7-beta.2 is already tagged, so this file must not be
-- added to migrate_0.9.7-beta.2.sql. The release commit that bumps version.json
-- moves it up into migrations/, keeping a name that is <= the version being
-- released (migrate_0.9.7-beta.3.sql also runs on the final 0.9.7).
--
-- Two more repairs of this release need the application's encryption key and
-- run from Updater::runMigrations() instead (RecaptchaSecretEncryptionBackfill,
-- Z39ServerSwitchBackfill).

-- ---------------------------------------------------------------------------
-- 1. Accounts
-- ---------------------------------------------------------------------------
-- Accounts that are not active no longer keep credentials that would let them
-- straight back in the day they are reactivated (flows review 0.9.7, D1-A3).
-- From this release, suspending, expiring or "deleting" (kept for its history)
-- an account revokes its signed-in devices, app tokens and calendar feed. This
-- brings the accounts suspended BEFORE the upgrade to the same state. None of
-- these credentials works while the account is not active, so nothing a reader
-- can use today is taken away. Idempotent: a second run matches no row.

-- Signed-in devices (web sessions, remember-me cookies).
SET @tbl_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_sessions');
SET @sql = IF(@tbl_exists = 1, 'UPDATE user_sessions s JOIN utenti u ON u.id = s.utente_id SET s.is_revoked = 1 WHERE u.stato <> ''attivo'' AND s.is_revoked = 0', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Mobile API tokens (the plugin's table: absent when it was never activated).
SET @tbl_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mobile_app_tokens');
SET @sql = IF(@tbl_exists = 1, 'UPDATE mobile_app_tokens t JOIN utenti u ON u.id = t.user_id SET t.revoked_at = UTC_TIMESTAMP() WHERE u.stato <> ''attivo'' AND t.revoked_at IS NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Personal loans calendar feed (same plugin).
SET @tbl_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mobile_calendar_tokens');
SET @sql = IF(@tbl_exists = 1, 'UPDATE mobile_calendar_tokens t JOIN utenti u ON u.id = t.user_id SET t.revoked_at = NOW() WHERE u.stato <> ''attivo'' AND t.revoked_at IS NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- A pending password-reset link of an account the administrator deleted (kept
-- suspended for its history, marked in the notes by UsersController::delete).
-- Limited to those: a suspended account that was merely invited keeps its
-- password-setup link, which lives in the same column.
UPDATE utenti SET token_reset_password = NULL, data_token_reset = NULL
 WHERE stato = 'sospeso' AND token_reset_password IS NOT NULL AND note_utente LIKE '%[ELIMINATO IL %';

-- ---------------------------------------------------------------------------
-- 2. Catalogue
-- ---------------------------------------------------------------------------
-- A book whose sub-genre is its own genre (flows review 0.9.7, D3-M4).
-- Merging a sub-genre into its parent genre re-pointed libri.sottogenere_id to
-- the parent, leaving books with genere_id = sottogenere_id: the book form then
-- shows a sub-genre that is not one, and filters by sub-genre list the whole
-- genre. From this release the merge clears the sub-genre instead; this brings
-- the rows written by earlier merges to the same state. Archived books too:
-- the value is wrong wherever it is, and a restored book must not bring it
-- back. The genre itself is never touched. Idempotent: a second run matches
-- no row.
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'libri' AND COLUMN_NAME = 'sottogenere_id');
SET @sql = IF(@col_exists = 1, 'UPDATE libri SET sottogenere_id = NULL WHERE sottogenere_id IS NOT NULL AND genere_id = sottogenere_id', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 3. Platform
-- ---------------------------------------------------------------------------
-- Platform (flows review 0.9.7, domain 5).

-- D5-A1. The mail transport chosen in the installer is the one in use.
-- The installer (step 6) and ConfigStore store the driver as email.driver_mode,
-- while the admin Email tab has always stored it twice, as driver_mode and as
-- type. An installation whose Email tab was never saved has driver_mode alone.
-- This creates the missing email.type from driver_mode (smtp stays smtp, every
-- other driver sends through PHP mail) and does nothing else: where a type row
-- already exists it is never rewritten, whatever its value, even when it does
-- not agree with driver_mode. That pair is resolved at run time by
-- EmailService, which reads driver_mode first.
-- Idempotent: after the first run the type row exists and is not matched again.
INSERT INTO system_settings (category, setting_key, setting_value)
SELECT 'email', 'type', IF(LOWER(TRIM(d.setting_value)) = 'smtp', 'smtp', 'mail')
  FROM (SELECT setting_value FROM system_settings WHERE category = 'email' AND setting_key = 'driver_mode' AND TRIM(COALESCE(setting_value, '')) <> '') d
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT id FROM system_settings WHERE category = 'email' AND setting_key = 'type') t);

-- D5-B3. German installations were seeded with the Italian default texts
-- (footer, contact page, privacy page, cookie banner), because there was no
-- German set. A text is replaced only where the installation language is German
-- AND the stored value is still, byte for byte, the Italian default: anything an
-- administrator has edited is not matched. Idempotent: after the first run no
-- row holds the Italian default any more.
SET @pk_german_install = (SELECT COUNT(*) FROM system_settings WHERE category = 'app' AND setting_key = 'locale' AND LOWER(REPLACE(setting_value, '-', '_')) IN ('de_de', 'de'));
UPDATE system_settings SET setting_value = 'Ihr Pinakes-System zum Katalogisieren, Verwalten und Teilen Ihrer Büchersammlung.' WHERE @pk_german_install > 0 AND category = 'app' AND setting_key = 'footer_description' AND setting_value COLLATE utf8mb4_bin = 'Il tuo sistema Pinakes per catalogare, gestire e condividere la tua collezione libraria.';
UPDATE system_settings SET setting_value = 'Kontakt' WHERE @pk_german_install > 0 AND category = 'contacts' AND setting_key = 'page_title' AND setting_value COLLATE utf8mb4_bin = 'Contattaci';
UPDATE system_settings SET setting_value = '<p>Kontaktieren Sie uns bei Fragen jeder Art.</p>' WHERE @pk_german_install > 0 AND category = 'contacts' AND setting_key = 'page_content' AND setting_value COLLATE utf8mb4_bin = '<p>Contattaci per qualsiasi informazione.</p>';
UPDATE system_settings SET setting_value = 'Ihre Daten werden gemäß unserer Datenschutzerklärung geschützt.' WHERE @pk_german_install > 0 AND category = 'contacts' AND setting_key = 'privacy_text' AND setting_value COLLATE utf8mb4_bin = 'I tuoi dati sono protetti secondo la nostra privacy policy.';
UPDATE system_settings SET setting_value = 'Datenschutzerklärung' WHERE @pk_german_install > 0 AND category = 'privacy' AND setting_key = 'page_title' AND setting_value COLLATE utf8mb4_bin = 'Privacy Policy';
UPDATE system_settings SET setting_value = '<p>Ihre Privatsphäre ist uns wichtig.</p>' WHERE @pk_german_install > 0 AND category = 'privacy' AND setting_key = 'page_content' AND setting_value COLLATE utf8mb4_bin = '<p>La tua privacy è importante per noi.</p>';
UPDATE system_settings SET setting_value = 'de' WHERE @pk_german_install > 0 AND category = 'privacy' AND setting_key = 'cookie_banner_language' AND setting_value COLLATE utf8mb4_bin = 'it';
UPDATE system_settings SET setting_value = 'DE' WHERE @pk_german_install > 0 AND category = 'privacy' AND setting_key = 'cookie_banner_country' AND setting_value COLLATE utf8mb4_bin = 'IT';
UPDATE system_settings SET setting_value = '<p>Diese Seite erklärt, wie wir Cookies auf unserer Website verwenden.</p>' WHERE @pk_german_install > 0 AND category = 'privacy' AND setting_key = 'cookie_policy_content' AND setting_value COLLATE utf8mb4_bin = '<p>Questa pagina descrive come utilizziamo i cookie sul nostro sito.</p>';
UPDATE system_settings SET setting_value = '<p>Wir verwenden Cookies, um Ihr Nutzungserlebnis zu verbessern. Wenn Sie diese Website weiter nutzen, stimmen Sie der Verwendung von Cookies zu.</p>' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'banner_description' AND setting_value COLLATE utf8mb4_bin = '<p>Utilizziamo i cookie per migliorare la tua esperienza. Continuando a visitare questo sito, accetti il nostro uso dei cookie.</p>';
UPDATE system_settings SET setting_value = 'Alle akzeptieren' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'accept_all_text' AND setting_value COLLATE utf8mb4_bin = 'Accetta tutti';
UPDATE system_settings SET setting_value = 'Nicht notwendige ablehnen' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'reject_non_essential_text' AND setting_value COLLATE utf8mb4_bin = 'Rifiuta non essenziali';
UPDATE system_settings SET setting_value = 'Auswahl akzeptieren' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'save_selected_text' AND setting_value COLLATE utf8mb4_bin = 'Accetta selezionati';
UPDATE system_settings SET setting_value = 'Einstellungen' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'preferences_button_text' AND setting_value COLLATE utf8mb4_bin = 'Preferenze';
UPDATE system_settings SET setting_value = 'Cookie-Einstellungen anpassen' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'preferences_title' AND setting_value COLLATE utf8mb4_bin = 'Personalizza le tue preferenze sui cookie';
UPDATE system_settings SET setting_value = '<p>Wir respektieren Ihr Recht auf Privatsphäre. Sie können bestimmte Arten von Cookies ablehnen. Ihre Einstellungen gelten für die gesamte Website.</p>' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'preferences_description' AND setting_value COLLATE utf8mb4_bin = '<p>Rispettiamo il tuo diritto alla privacy. Puoi scegliere di non consentire alcuni tipi di cookie. Le tue preferenze si applicheranno all''intero sito web.</p>';
UPDATE system_settings SET setting_value = 'Notwendige Cookies' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'cookie_essential_name' AND setting_value COLLATE utf8mb4_bin = 'Cookie Essenziali';
UPDATE system_settings SET setting_value = 'Diese Cookies sind für den Betrieb der Website erforderlich und können nicht deaktiviert werden.' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'cookie_essential_description' AND setting_value COLLATE utf8mb4_bin = 'Questi cookie sono necessari per il funzionamento del sito e non possono essere disabilitati.';
UPDATE system_settings SET setting_value = 'Analyse-Cookies' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'cookie_analytics_name' AND setting_value COLLATE utf8mb4_bin = 'Cookie Analitici';
UPDATE system_settings SET setting_value = 'Diese Cookies helfen uns zu verstehen, wie Besucher mit der Website interagieren.' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'cookie_analytics_description' AND setting_value COLLATE utf8mb4_bin = 'Questi cookie ci aiutano a capire come i visitatori interagiscono con il sito web.';
UPDATE system_settings SET setting_value = 'Marketing-Cookies' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'cookie_marketing_name' AND setting_value COLLATE utf8mb4_bin = 'Cookie di Marketing';
UPDATE system_settings SET setting_value = 'Diese Cookies werden verwendet, um personalisierte Werbung anzuzeigen.' WHERE @pk_german_install > 0 AND category = 'cookie_banner' AND setting_key = 'cookie_marketing_description' AND setting_value COLLATE utf8mb4_bin = 'Questi cookie vengono utilizzati per fornire annunci personalizzati.';
