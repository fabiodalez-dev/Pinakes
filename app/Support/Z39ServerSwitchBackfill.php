<?php
declare(strict_types=1);

namespace App\Support;

use mysqli;

/**
 * Flows review D5-A6: one switch for the Z39.50/SRU server.
 *
 * The plugin grew two settings for the same switch, server_enabled and
 * enable_server. The installer wrote both ('1'), the admin form updated only
 * server_enabled, and the /api/sru endpoint stays up while EITHER is truthy:
 * an install could show the server as "off" in the admin while it was
 * answering. The code now writes both together; this aligns the rows that
 * existing installs already hold.
 *
 * It never changes what the endpoint does today. The state it writes to both
 * keys is the EFFECTIVE one, computed exactly as the endpoint computes it
 * (either key '1' or 'true'). That includes the ambiguous case of an install
 * where the admin unchecked the box and the stale second key kept the server
 * up: the server has been answering ever since, so it stays on — and the admin
 * page now shows it as on, where one save turns it off for real. Switching a
 * running public endpoint off during an upgrade, on a guess, is the riskier
 * reading.
 *
 * PHP, not a SQL migration: server_enabled is stored encrypted (ENC:) once it
 * has been saved from the admin, and SQL cannot read it. Wired by the caller
 * in Updater::runMigrations(), like ContributorBackfill.
 *
 * Idempotent (aligned rows are not rewritten; an install with neither row is
 * left without them) and never throws: a failure is logged and reported with
 * false so the next maintenance pass or upgrade run retries it.
 */
final class Z39ServerSwitchBackfill
{
    public static function run(mysqli $db): bool
    {
        try {
            $stmt = $db->prepare("SELECT id FROM plugins WHERE name = 'z39-server' LIMIT 1");
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_array($row)) {
                return true; // plugin never installed: nothing to align
            }
            $pluginId = (int) $row['id'];

            $manager = new PluginManager($db, new HookManager($db));
            $settings = $manager->getSettings($pluginId);
            $hasServerEnabled = array_key_exists('server_enabled', $settings);
            $hasEnableServer = array_key_exists('enable_server', $settings);
            if (!$hasServerEnabled && !$hasEnableServer) {
                return true; // never configured: the endpoint is off, leave it so
            }

            // A value that cannot be decrypted reads as '' (off). With the key
            // missing or changed for a while, writing that back would turn the
            // server off for good: leave the rows until they can be read.
            $stmt = $db->prepare("SELECT setting_key FROM plugin_settings WHERE plugin_id = ? AND setting_key IN ('server_enabled', 'enable_server') AND setting_value LIKE 'ENC:%'");
            $stmt->bind_param('i', $pluginId);
            $stmt->execute();
            $encrypted = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'setting_key');
            $stmt->close();
            foreach ($encrypted as $key) {
                if (($settings[$key] ?? '') === '') {
                    return false;
                }
            }

            // Same reading as storage/plugins/z39-server/endpoint.php.
            $isOn = static fn (mixed $value): bool => in_array($value, ['1', 'true'], true);
            $effective = $isOn($settings['server_enabled'] ?? null) || $isOn($settings['enable_server'] ?? null);

            $wantServerEnabled = $effective ? 'true' : 'false';
            $wantEnableServer = $effective ? '1' : '0';
            if (($settings['server_enabled'] ?? null) === $wantServerEnabled
                && ($settings['enable_server'] ?? null) === $wantEnableServer
            ) {
                return true; // already aligned
            }

            // Same formats PluginController::updateSettings() writes.
            if (!$manager->setSetting($pluginId, 'server_enabled', $wantServerEnabled, true)
                || !$manager->setSetting($pluginId, 'enable_server', $wantEnableServer, true)
            ) {
                SecureLogger::error('[Z39ServerSwitchBackfill] could not store the aligned switch');
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            SecureLogger::error('[Z39ServerSwitchBackfill] failed', ['error' => $e->getMessage()]);
            return false;
        }
    }
}
