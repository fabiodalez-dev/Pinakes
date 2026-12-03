<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — migration fragment for accounts suspended
 * BEFORE the upgrade (D1-A3).
 *
 * From this release an account that is suspended, expired or "deleted" loses
 * its signed-in devices, app tokens, calendar feed and (when deleted) its
 * pending reset link. An installation upgraded from an older version still
 * holds those rows for the accounts suspended earlier; the fragment brings
 * them to the same state.
 *
 * The REAL fragment runs against a sandbox seeded with the old state:
 *   1. without the Mobile API tables (plugin never activated): no error;
 *   2. with them: every credential of a non-active account is revoked;
 *   3. nothing of an active account is touched, and an invited (suspended,
 *      not deleted) account keeps its password-setup link;
 *   4. a second run changes nothing (same rows, same revocation times).
 *
 * Run: php tests/flows-d1-auth-migration.unit.php
 */

/** The fragment under test: one place to update when it is merged into migrate_<version>.sql. */
const FLOWS_D1_AUTH_MIGRATION = __DIR__ . '/../installer/database/migrations/pending/migrate_0.9.7-beta.3.sql';

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

// system_settings: the release's single migration file also carries the
// platform section, which writes there.
$sandbox = flowsSandbox('authmig', ['utenti', 'user_sessions', 'system_settings']);
$db = $sandbox['db'];

$runMigration = static function () use ($db): void {
    $sql = (string) file_get_contents(FLOWS_D1_AUTH_MIGRATION);
    $db->multi_query($sql);
    do {
        $result = $db->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
};
$scalar = static fn (string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;

try {
    $db->query('DROP TABLE IF EXISTS mobile_app_tokens');
    $db->query('DROP TABLE IF EXISTS mobile_calendar_tokens');

    $active = flowsUser($db, 'mig-active');
    $suspended = flowsUser($db, 'mig-suspended', 'standard', ['stato' => 'sospeso']);
    $expired = flowsUser($db, 'mig-expired', 'standard', ['stato' => 'scaduto']);
    $future = gmdate('Y-m-d H:i:s', time() + 3600);
    $deleted = flowsUser($db, 'mig-deleted', 'standard', [
        'stato' => 'sospeso', 'note_utente' => "x\n[ELIMINATO IL 2026-10-01 10:00:00]",
        'token_reset_password' => 'deleted-reset', 'data_token_reset' => $future,
    ]);
    $invited = flowsUser($db, 'mig-invited', 'standard', [
        'stato' => 'sospeso', 'token_reset_password' => 'invite-setup', 'data_token_reset' => $future,
    ]);
    $activeWithReset = flowsUser($db, 'mig-active-reset', 'standard', ['token_reset_password' => 'active-reset', 'data_token_reset' => $future]);

    $sActive = flowsSessionRow($db, $active);
    $sSuspended = flowsSessionRow($db, $suspended);
    $sExpired = flowsSessionRow($db, $expired);
    $sDeleted = flowsSessionRow($db, $deleted);

    flowsSection('1. Without the Mobile API tables');
    $runMigration();
    flowsCheck(flowsSessionRevoked($db, $sSuspended) === true && flowsSessionRevoked($db, $sExpired) === true && flowsSessionRevoked($db, $sDeleted) === true,
        '1.1 the devices of suspended, expired and deleted accounts are revoked');
    flowsCheck(flowsSessionRevoked($db, $sActive) === false, '1.2 the device of an active account is untouched');
    flowsCheck(flowsIsNull(flowsUserRow($db, $deleted), 'token_reset_password') && flowsIsNull(flowsUserRow($db, $deleted), 'data_token_reset'),
        '1.3 the reset link of a deleted account is cancelled');
    flowsCheck((flowsUserRow($db, $invited)['token_reset_password'] ?? null) === 'invite-setup', '1.4 a suspended account that was only invited keeps its setup link');
    flowsCheck((flowsUserRow($db, $activeWithReset)['token_reset_password'] ?? null) === 'active-reset', '1.5 an active account keeps its reset link');
    flowsCheck(str_contains((string) (flowsUserRow($db, $deleted)['note_utente'] ?? ''), '[ELIMINATO IL') && (flowsUserRow($db, $deleted)['stato'] ?? '') === 'sospeso',
        '1.6 no other column of the account changes');

    flowsSection('2. With the Mobile API tables');
    $db->query('CREATE TABLE mobile_app_tokens (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, token_hash CHAR(64) NOT NULL, revoked_at DATETIME NULL)');
    $db->query('CREATE TABLE mobile_calendar_tokens (user_id INT NOT NULL PRIMARY KEY, token_hash CHAR(64) NOT NULL, revoked_at DATETIME NULL)');
    $old = '2026-01-01 00:00:00';
    $db->query("INSERT INTO mobile_app_tokens (user_id, token_hash, revoked_at) VALUES
        ({$active}, 'a', NULL), ({$suspended}, 'b', NULL), ({$expired}, 'c', NULL), ({$suspended}, 'd', '{$old}')");
    $db->query("INSERT INTO mobile_calendar_tokens (user_id, token_hash, revoked_at) VALUES ({$active}, 'a', NULL), ({$suspended}, 'b', NULL)");
    $runMigration();
    flowsCheck((int) $scalar("SELECT COUNT(*) FROM mobile_app_tokens WHERE user_id IN ({$suspended}, {$expired}) AND revoked_at IS NULL") === 0,
        '2.1 the app tokens of non-active accounts are revoked');
    flowsCheck($scalar("SELECT revoked_at FROM mobile_app_tokens WHERE token_hash = 'd'") === $old, '2.2 a token revoked earlier keeps its revocation time');
    flowsCheck($scalar("SELECT revoked_at FROM mobile_app_tokens WHERE token_hash = 'a'") === null, '2.3 the app token of an active account is untouched');
    flowsCheck($scalar("SELECT revoked_at FROM mobile_calendar_tokens WHERE user_id = {$suspended}") !== null
        && $scalar("SELECT revoked_at FROM mobile_calendar_tokens WHERE user_id = {$active}") === null,
        '2.4 the calendar feed: revoked for the suspended account, kept for the active one');

    flowsSection('3. Idempotence');
    $snapshot = static fn (): string => json_encode([
        $db->query('SELECT id, is_revoked FROM user_sessions ORDER BY id')->fetch_all(),
        $db->query('SELECT id, revoked_at FROM mobile_app_tokens ORDER BY id')->fetch_all(),
        $db->query('SELECT user_id, revoked_at FROM mobile_calendar_tokens ORDER BY user_id')->fetch_all(),
        $db->query('SELECT id, stato, token_reset_password, data_token_reset, note_utente, updated_at FROM utenti ORDER BY id')->fetch_all(),
    ]);
    $before = $snapshot();
    // Revocation times written by a second run would differ from these.
    $db->query("UPDATE mobile_app_tokens SET revoked_at = '{$old}' WHERE revoked_at IS NOT NULL");
    $db->query("UPDATE mobile_calendar_tokens SET revoked_at = '{$old}' WHERE revoked_at IS NOT NULL");
    $before = $snapshot();
    $runMigration();
    flowsCheck($snapshot() === $before, '3.1 a second run changes no row');
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $sandbox['drop']();
}

flowsFinish();
