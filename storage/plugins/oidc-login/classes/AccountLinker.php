<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

use App\Controllers\AuthController;
use App\Controllers\UsersController;
use App\Support\DbAtomic;
use App\Support\Log;
use mysqli;

/**
 * Which Pinakes account an identity of the provider signs in.
 *
 * An identity is the pair issuer + subject, never the e-mail address: the
 * address can change hands, the subject cannot. The address is used once at
 * most, for the first sign-in, and only when the administrator turned that on.
 */
final class AccountLinker
{
    private const DUPLICATE_KEY = 1062;

    public function __construct(private readonly mysqli $db)
    {
    }

    /**
     * The account this identity signs in, linking or creating it when the
     * settings allow. Throws OidcException otherwise.
     *
     * @param array<string, mixed> $claims verified claims
     * @return array{user_id: int, how: 'linked'|'email'|'created'}
     */
    public function resolve(string $issuer, array $claims, bool $linkByEmail, bool $createUsers): array
    {
        $subject = (string) $claims['sub'];
        $identity = $this->findBySubject($issuer, $subject);
        if ($identity !== null) {
            $this->refuseWeakLink($identity);
            return ['user_id' => (int) $identity['user_id'], 'how' => 'linked'];
        }
        if (!$linkByEmail && !$createUsers) {
            throw new OidcException(OidcException::NOT_LINKED, 'identity not linked');
        }

        // Only the boolean true: some providers send the text "false", which
        // PHP would take for a yes.
        if (($claims['email_verified'] ?? null) !== true) {
            throw new OidcException(OidcException::EMAIL_UNVERIFIED, 'the provider does not say the address is verified');
        }
        // ASCII only, by FILTER_VALIDATE_EMAIL: no lookalike letters.
        $email = is_string($claims['email'] ?? null) ? trim($claims['email']) : '';
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new OidcException(OidcException::EMAIL_UNVERIFIED, 'no usable address');
        }

        try {
            return $this->linkOrCreate($issuer, $subject, $email, $claims, $linkByEmail, $createUsers);
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() !== self::DUPLICATE_KEY) {
                throw $e;
            }
            // The same person in two tabs: the other one won.
            $identity = $this->findBySubject($issuer, $subject);
            if ($identity === null) {
                throw new OidcException(OidcException::NOT_LINKED, 'the account cannot be linked', $e);
            }
            $this->refuseWeakLink($identity);
            return ['user_id' => (int) $identity['user_id'], 'how' => 'linked'];
        }
    }

    /** Link an identity to the account whose owner is signed in. */
    public function linkOwn(int $userId, string $issuer, string $subject): void
    {
        $identity = $this->findBySubject($issuer, $subject);
        if ($identity !== null && (int) $identity['user_id'] !== $userId) {
            throw new OidcException(OidcException::IDENTITY_TAKEN, 'identity linked to another account');
        }
        if ($identity !== null) {
            // The owner confirms a link made by address or at creation.
            $stmt = $this->db->prepare("UPDATE oidc_identities SET linked_by = 'owner' WHERE id = ?");
            $id = (int) $identity['id'];
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            return;
        }
        try {
            $this->insertIdentity($userId, $issuer, $subject, 'owner');
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() !== self::DUPLICATE_KEY) {
                throw $e;
            }
            $taken = $this->findBySubject($issuer, $subject) !== null;
            throw new OidcException($taken ? OidcException::IDENTITY_TAKEN : OidcException::OTHER_IDENTITY, 'link refused', $e);
        }
    }

    /**
     * Remove the link, whatever the issuer: the button says "unlink", not
     * "unlink from the provider configured today".
     *
     * A user type given by a group goes away first, when the setting says that
     * losing the group takes it away: unlinking would otherwise be the way to
     * keep it for good.
     */
    public function unlink(int $userId, bool $removeOnLoss): bool
    {
        $stmt = $this->db->prepare('SELECT issuer FROM oidc_identities WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $issuers = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'issuer');
        $stmt->close();
        foreach ($issuers as $issuer) {
            $this->applyGroups($userId, (string) $issuer, [], [], false, $removeOnLoss);
        }

        $stmt = $this->db->prepare('DELETE FROM oidc_identities WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $removed = $stmt->affected_rows > 0;
        $stmt->close();
        return $removed;
    }

    public function isLinked(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM oidc_identities WHERE user_id = ? LIMIT 1');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $found;
    }

    /**
     * Bring the user type in line with the groups. Called for an account that
     * is allowed in, before its session is opened.
     *
     * @param list<string> $groups
     * @param array<string, list<string>> $map
     */
    public function applyGroups(int $userId, string $issuer, array $groups, array $map, bool $allowAdmin, bool $removeOnLoss): void
    {
        DbAtomic::run($this->db, function () use ($userId, $issuer, $groups, $map, $allowAdmin, $removeOnLoss): void {
            $stmt = $this->db->prepare(
                'SELECT u.tipo_utente, u.stato, u.email_verificata, i.id AS identity_id, i.managed_role
                   FROM utenti u JOIN oidc_identities i ON i.user_id = u.id AND i.issuer = ?
                  WHERE u.id = ? FOR UPDATE'
            );
            $stmt->bind_param('si', $issuer, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_array($row)) {
                return;
            }
            $current = (string) $row['tipo_utente'];
            $managed = $row['managed_role'] === null ? null : (string) $row['managed_role'];
            $decision = GroupRoles::decide($current, $managed, $groups, $map, $allowAdmin, $removeOnLoss);

            if ($current === 'admin' && $decision['role'] !== 'admin' && AuthController::canSignIn($row)
                && !UsersController::anotherActiveAdminExists($this->db, $userId)) {
                Log::security('login.oidc_last_admin_kept', ['user_id' => $userId]);
                return;
            }
            if ($decision['role'] !== $current) {
                // As in the user form: a custom role and the digital-only
                // access belong to readers, not to staff and administrators.
                $sql = in_array($decision['role'], ['staff', 'admin'], true)
                    ? 'UPDATE utenti SET tipo_utente = ?, ruolo_id = NULL, accesso_digitale = 0 WHERE id = ?'
                    : 'UPDATE utenti SET tipo_utente = ? WHERE id = ?';
                $update = $this->db->prepare($sql);
                $update->bind_param('si', $decision['role'], $userId);
                $update->execute();
                $update->close();
                Log::security('login.oidc_role_changed', ['user_id' => $userId, 'from' => $current, 'to' => $decision['role']]);
            }
            if ($decision['managed'] !== $managed) {
                $identityId = (int) $row['identity_id'];
                $update = $this->db->prepare('UPDATE oidc_identities SET managed_role = ? WHERE id = ?');
                $update->bind_param('si', $decision['managed'], $identityId);
                $update->execute();
                $update->close();
            }
        }, 'OidcLogin::applyGroups');
    }

    public function touch(string $issuer, string $subject): void
    {
        $stmt = $this->db->prepare('UPDATE oidc_identities SET last_login_at = NOW() WHERE issuer = ? AND subject = ?');
        $stmt->bind_param('ss', $issuer, $subject);
        $stmt->execute();
        $stmt->close();
    }

    /** @return array<string, mixed>|null */
    private function findBySubject(string $issuer, string $subject): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT i.id, i.user_id, i.linked_by, i.managed_role, u.tipo_utente, u.ruolo_id
               FROM oidc_identities i JOIN utenti u ON u.id = i.user_id
              WHERE i.issuer = ? AND i.subject = ?'
        );
        $stmt->bind_param('ss', $issuer, $subject);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row) ? $row : null;
    }

    /**
     * A link made by address alone was allowed because the account was an
     * ordinary reader's. If a librarian has given it powers since, the link is
     * no longer enough: the owner must confirm it while signed in. A type that
     * came from the provider's own groups is not affected.
     *
     * @param array<string, mixed> $identity
     */
    private function refuseWeakLink(array $identity): void
    {
        if ($identity['linked_by'] === 'email' && self::isPrivileged($identity)
            && $identity['managed_role'] !== $identity['tipo_utente']) {
            throw new OidcException(OidcException::LINK_REQUIRED, 'linked by address, the account has powers since');
        }
    }

    /** @param array<string, mixed> $account */
    private static function isPrivileged(array $account): bool
    {
        return !in_array($account['tipo_utente'] ?? null, ['standard', 'premium'], true) || ($account['ruolo_id'] ?? null) !== null;
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{user_id: int, how: 'email'|'created'}
     */
    private function linkOrCreate(string $issuer, string $subject, string $email, array $claims, bool $linkByEmail, bool $createUsers): array
    {
        $result = null;
        DbAtomic::run($this->db, function () use ($issuer, $subject, $email, $claims, $linkByEmail, $createUsers, &$result): void {
            $stmt = $this->db->prepare('SELECT id, email, email_verificata, tipo_utente, ruolo_id FROM utenti WHERE email = ? LIMIT 1 FOR UPDATE');
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $account = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (is_array($account)) {
                // The column's collation takes "è" for "e": compare the bytes.
                $sameAddress = strcasecmp((string) $account['email'], $email) === 0;
                if (!$linkByEmail || !$sameAddress || (int) $account['email_verificata'] !== 1 || self::isPrivileged($account)) {
                    throw new OidcException(OidcException::NOT_LINKED, 'an account with this address exists and may only be linked by its owner');
                }
                $userId = (int) $account['id'];
                $this->insertIdentity($userId, $issuer, $subject, 'email');
                $result = ['user_id' => $userId, 'how' => 'email'];
                return;
            }
            if (!$createUsers) {
                throw new OidcException(OidcException::NOT_LINKED, 'no account with this address');
            }
            $userId = $this->createUser($email, $claims);
            $this->insertIdentity($userId, $issuer, $subject, 'created');
            $result = ['user_id' => $userId, 'how' => 'created'];
        }, 'OidcLogin::linkOrCreate');

        if ($result === null) {
            throw new \LogicException('linkOrCreate finished without a result');
        }
        return $result;
    }

    private function insertIdentity(int $userId, string $issuer, string $subject, string $linkedBy): void
    {
        $stmt = $this->db->prepare('INSERT INTO oidc_identities (user_id, issuer, subject, linked_by) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('isss', $userId, $issuer, $subject, $linkedBy);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * An ordinary reader, waiting for approval when registrations do. The
     * password is random and told to nobody: "forgot password" sets a real one.
     *
     * @param array<string, mixed> $claims
     */
    private function createUser(string $email, array $claims): int
    {
        $first = self::name($claims['given_name'] ?? null);
        $last = self::name($claims['family_name'] ?? null);
        if ($first === '') {
            $first = self::name($claims['name'] ?? null) ?: self::name($claims['preferred_username'] ?? null) ?: self::name(strstr($email, '@', true));
            $last = '';
        }
        $needsApproval = (bool) \App\Support\ConfigStore::get('registration.require_admin_approval', true);
        $state = $needsApproval ? 'sospeso' : 'attivo';
        $password = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $card = 'T' . strtoupper(bin2hex(random_bytes(5)));
        $expiry = \App\Support\PatronTypeAssignment::automaticCardExpiry($this->db, null) ?? gmdate('Y-m-d', strtotime('+5 years'));
        $locale = \App\Support\I18n::normalizeLocaleCode(\App\Support\I18n::getInstallationLocale());

        $stmt = $this->db->prepare(
            "INSERT INTO utenti (nome, cognome, email, password, codice_tessera, stato, tipo_utente, locale, email_verificata, data_scadenza_tessera)
             VALUES (?, ?, ?, ?, ?, ?, 'standard', ?, 1, ?)"
        );
        $stmt->bind_param('ssssssss', $first, $last, $email, $password, $card, $state, $locale, $expiry);
        $stmt->execute();
        $userId = (int) $stmt->insert_id;
        $stmt->close();
        return $userId;
    }

    private static function name(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value)), 0, 100, 'UTF-8');
    }
}
