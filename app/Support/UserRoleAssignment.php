<?php
declare(strict_types=1);

namespace App\Support;

final class UserRoleAssignment
{
    /** Return values to bind in the SAME user INSERT/UPDATE, after validation. */
    public static function fromSubmission(array $data, ?array $original, \mysqli $db): array
    {
        if (!self::isSubmitted($data)) {
            return [$original['ruolo_id'] ?? null, (int) ($original['accesso_digitale'] ?? 0)];
        }
        $value = $data['ruolo_id'] ?? '';
        if (!is_scalar($value) || ($value !== '' && !ctype_digit((string) $value))) {
            throw new \InvalidArgumentException(__('Ruolo non valido.'));
        }
        $id = (int) $value;
        if ($id > 0) {
            $stmt = $db->prepare('SELECT id FROM ruoli WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $exists = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if (!$exists) { throw new \InvalidArgumentException(__('Ruolo non valido.')); }
        }
        return [$id > 0 ? $id : null, ($data['accesso_digitale'] ?? '') === '1' ? 1 : 0];
    }

    /** Whether the form had the custom role and the digital access, which only administrators see. */
    public static function isSubmitted(array $data): bool
    {
        return ($_SESSION['user']['tipo_utente'] ?? '') === 'admin' && isset($data['permissions_present']);
    }

    /**
     * A person has chosen the type of this account while oidc-login is off, or
     * gone: it cannot record that the type is no longer the one a group gave,
     * and would take it back once on again. Its table may not exist. Call it in
     * the transaction of the edit, after PluginManager::holdsAllFor().
     */
    public static function forgetGivenType(\mysqli $db, int $userId): void
    {
        $on = $db->query("SELECT 1 FROM plugins WHERE name = 'oidc-login' AND is_active = 1 LOCK IN SHARE MODE")->num_rows > 0;
        if ($on || $db->query("SHOW TABLES LIKE 'oidc\\_accounts'")->num_rows === 0) {
            return;
        }
        $stmt = $db->prepare('UPDATE oidc_accounts SET granted_role = NULL, own_role = NULL, own_ruolo_id = NULL, own_digital = 0 WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }

    /** A user manager cannot reset operator passwords or edit their own privileges. */
    public static function canEdit(array $target): bool
    {
        if (($_SESSION['user']['tipo_utente'] ?? '') === 'admin') { return true; }
        if (($_SESSION['user']['tipo_utente'] ?? '') === 'staff') {
            return (int) ($target['id'] ?? 0) === (int) ($_SESSION['user']['id'] ?? 0);
        }
        return Permissions::can('users.manage')
            && in_array($target['tipo_utente'] ?? '', ['standard', 'premium'], true)
            && empty($target['ruolo_id']) && empty($target['accesso_digitale']);
    }
}
