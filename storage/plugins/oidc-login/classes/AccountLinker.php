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
    private const IDENTITY_SQL = 'SELECT i.id, i.user_id, i.issuer, i.linked_by, a.granted_role, u.tipo_utente, u.ruolo_id
          FROM oidc_identities i JOIN utenti u ON u.id = i.user_id LEFT JOIN oidc_accounts a ON a.user_id = i.user_id';

    /**
     * @param \Closure|null $stillValid called first inside every transaction
     *        that links or signs in; throws when the settings the request
     *        started with are no longer in force
     */
    public function __construct(private readonly mysqli $db, private readonly ?\Closure $stillValid = null)
    {
    }

    /**
     * The account this identity signs in, linking or creating it when the
     * settings allow. Throws OidcException otherwise.
     *
     * @param array<string, mixed> $claims verified claims
     * @return array{user_id: int, identity: int, how: 'linked'|'email'|'created'}
     */
    public function resolve(string $issuer, array $claims, bool $linkByEmail, bool $createUsers): array
    {
        $subject = (string) $claims['sub'];
        $identity = $this->findBySubject($issuer, $subject);
        if ($identity !== null) {
            $this->refuseWeakLink($identity);
            return ['user_id' => (int) $identity['user_id'], 'identity' => (int) $identity['id'], 'how' => 'linked'];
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
            return ['user_id' => (int) $identity['user_id'], 'identity' => (int) $identity['id'], 'how' => 'linked'];
        }
    }

    /**
     * Link an identity to the account whose owner is signed in.
     *
     * @param int $unlinks unlinkCount() when the owner asked: "unlink" pressed
     *        meanwhile also withdraws a link that was on its way
     */
    public function linkOwn(int $userId, string $issuer, string $subject, int $unlinks): void
    {
        try {
            DbAtomic::run($this->db, function () use ($userId, $issuer, $subject, $unlinks): void {
                $this->requireValid();
                $account = $this->lock($userId);
                if ($account === null || (int) $account['unlinks'] !== $unlinks) {
                    throw new OidcException(OidcException::STATE, 'the account was unlinked after this link was asked for');
                }
                $identity = $this->findBySubject($issuer, $subject);
                if ($identity !== null && (int) $identity['user_id'] !== $userId) {
                    throw new OidcException(OidcException::IDENTITY_TAKEN, 'identity linked to another account');
                }
                if ($identity === null) {
                    $this->insertIdentity($userId, $issuer, $subject, 'owner');
                    return;
                }
                // The owner confirms a link made by address or at creation.
                $stmt = $this->db->prepare("UPDATE oidc_identities SET linked_by = 'owner', password_mark = (SELECT SHA2(password, 256) FROM utenti WHERE utenti.id = oidc_identities.user_id) WHERE id = ?");
                $id = (int) $identity['id'];
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $stmt->close();
            }, 'OidcLogin::linkOwn');
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() !== self::DUPLICATE_KEY) {
                throw $e;
            }
            $taken = $this->findBySubject($issuer, $subject) !== null;
            throw new OidcException($taken ? OidcException::IDENTITY_TAKEN : OidcException::OTHER_IDENTITY, 'link refused', $e);
        }
    }

    /** How many times the owner has unlinked the account. */
    public function unlinkCount(int $userId): int
    {
        $stmt = $this->db->prepare('SELECT unlinks FROM oidc_accounts WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int) ($row['unlinks'] ?? 0);
    }

    /**
     * Remove the link, whatever the issuer: the button says "unlink", not
     * "unlink from the provider configured today". From then on only the owner
     * can link the account again, never the address alone.
     *
     * A user type given by a group goes away with it, when the setting says
     * that losing the group takes it away: unlinking would otherwise be the
     * way to keep it for good. One transaction, so that a sign-in at the same
     * moment cannot give the type back in between.
     */
    public function unlink(int $userId, bool $removeOnLoss): bool
    {
        $removed = false;
        DbAtomic::run($this->db, function () use ($userId, $removeOnLoss, &$removed): void {
            $account = $this->lock($userId);
            if ($account === null) {
                return;
            }
            $this->settle($userId, $account, [], [], false, $removeOnLoss);
            $stmt = $this->db->prepare('DELETE FROM oidc_identities WHERE user_id = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $removed = $stmt->affected_rows > 0;
            $stmt->close();
            $stmt = $this->db->prepare('UPDATE oidc_accounts SET unlinks = unlinks + 1 WHERE user_id = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
        }, 'OidcLogin::unlink');
        return $removed;
    }

    /**
     * What the profile page has to offer: 'confirm' when a link exists but
     * does not open the account until its owner makes it again (a link by
     * address on an account that has powers now, one that outlived a password
     * reset while the plugin was off, or one with a provider that is no longer
     * the configured one).
     *
     * @return 'none'|'linked'|'confirm'
     */
    public function linkState(int $userId, string $issuer): string
    {
        $stmt = $this->db->prepare(self::IDENTITY_SQL . ' WHERE i.user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $identities = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($identities as $identity) {
            // The settings may lack the final slash of the issuer's own name.
            if (rtrim((string) $identity['issuer'], '/') === rtrim($issuer, '/') && !self::isWeakLink($identity)) {
                return 'linked';
            }
        }
        return $identities === [] ? 'none' : 'confirm';
    }

    /**
     * The last step before the session is opened: bring the user type in line
     * with the groups and make sure the link still stands, on the rows as they
     * are now. An "unlink" that came first wins, even when the same identity
     * was linked again since: that is another link, with another id.
     *
     * @param int $identityId the link resolve() found
     * @param list<string> $groups
     * @param array<string, list<string>> $map
     */
    public function admit(int $userId, int $identityId, array $groups, array $map, bool $allowAdmin, bool $removeOnLoss): void
    {
        DbAtomic::run($this->db, function () use ($userId, $identityId, $groups, $map, $allowAdmin, $removeOnLoss): void {
            $this->requireValid();
            $account = $this->lock($userId);
            $stmt = $this->db->prepare('UPDATE oidc_identities SET last_login_at = NOW(), password_mark = (SELECT SHA2(password, 256) FROM utenti WHERE utenti.id = oidc_identities.user_id) WHERE id = ? AND user_id = ?');
            $stmt->bind_param('ii', $identityId, $userId);
            $stmt->execute();
            $stmt->close();
            // Not affected_rows: it is 0 for a second sign-in in one second.
            $identity = $account === null ? null : $this->findLink($identityId, $userId, true);
            if ($account === null || $identity === null) {
                throw new OidcException(OidcException::NOT_LINKED, 'unlinked during the sign-in');
            }
            // Before the groups change the type: afterwards, powers given by
            // hand since resolve() would pass for the groups' own.
            $this->refuseWeakLink($identity);
            $this->settle($userId, $account, $groups, $map, $allowAdmin, $removeOnLoss);
        }, 'OidcLogin::admit');

        // After the commit: a type that went away stays away even when what
        // is left (a custom role given back) needs the owner's confirmation.
        // The link is read again too: whoever unlinked in the meantime expects
        // no session to be opened from here on.
        $identity = $this->findLink($identityId, $userId);
        if ($identity === null) {
            throw new OidcException(OidcException::NOT_LINKED, 'unlinked during the sign-in');
        }
        $this->refuseWeakLink($identity);
    }

    /**
     * Take back the types given by groups, except those in $stillGiven: the
     * administrator has closed the way they came from (list emptied, provider
     * changed, plugin turned off). All or none: called in the transaction that
     * closes that way, so that a failure leaves both as they were. That
     * transaction has already locked the revision, so no sign-in gives a type
     * after this list is read.
     *
     * @param list<string> $stillGiven
     */
    public function withdrawExcept(array $stillGiven): void
    {
        DbAtomic::run($this->db, function () use ($stillGiven): void {
            // Not a locking read: the user form locks the account first and
            // this table second, the other way round would be a deadlock.
            // lock() reads each row again.
            $rows = $this->db->query('SELECT user_id, granted_role FROM oidc_accounts WHERE granted_role IS NOT NULL ORDER BY user_id')->fetch_all(MYSQLI_ASSOC);
            foreach ($rows as $row) {
                if (in_array($row['granted_role'], $stillGiven, true)) {
                    continue;
                }
                $userId = (int) $row['user_id'];
                $account = $this->lock($userId);
                if ($account !== null && !in_array($account['granted_role'], $stillGiven, true)) {
                    $this->settle($userId, $account, [], [], false, true);
                }
            }
        }, 'OidcLogin::withdrawExcept');
    }

    /**
     * The holder of the account has chosen another type for themselves in the
     * user form, which staff may do. When the power to do so came from a
     * group, so does the choice: it goes away with the group. A choice within
     * what the account had on its own is a person's like any other.
     *
     * @return array{ruolo_id: ?int, accesso_digitale: int}|null the custom role
     *         and the digital access put aside, to be saved with the type of a
     *         reader; null when there is nothing to give back
     */
    public function chosenByHolder(int $userId, string $type): ?array
    {
        $aside = null;
        DbAtomic::run($this->db, function () use ($userId, $type, &$aside): void {
            $account = $this->lock($userId);
            if ($account === null || $account['granted_role'] === null) {
                return;
            }
            $own = (string) ($account['own_role'] ?? 'standard');
            $backToReader = self::isReaderType($type) && !self::isReaderType($account['tipo_utente']);
            if ($backToReader && self::isReaderType($own)) {
                $aside = ['ruolo_id' => $this->existingRole($account['own_ruolo_id']), 'accesso_digitale' => (int) $account['own_digital']];
            }
            if ((GroupRoles::RANK[$type] ?? 0) <= (GroupRoles::RANK[$own] ?? 0)) {
                $this->forgetGrant($userId);
                return;
            }
            $stmt = $this->db->prepare('UPDATE oidc_accounts SET granted_role = ?' . ($backToReader ? ', own_ruolo_id = NULL, own_digital = 0' : '') . ' WHERE user_id = ?');
            $stmt->bind_param('si', $type, $userId);
            $stmt->execute();
            $stmt->close();
        }, 'OidcLogin::chosenByHolder');
        return $aside;
    }

    /**
     * The custom role and the digital access that come back with the type of a
     * reader; null for an account that has nothing put aside.
     *
     * @return array{ruolo_id: ?int, accesso_digitale: int}|null
     */
    public function putAside(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT u.tipo_utente, a.granted_role, a.own_role, a.own_ruolo_id, a.own_digital
            FROM oidc_accounts a JOIN utenti u ON u.id = a.user_id WHERE a.user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || $row['granted_role'] === null || self::isReaderType($row['tipo_utente']) || !self::isReaderType($row['own_role'] ?? 'standard')) {
            return null;
        }
        return ['ruolo_id' => $this->existingRole($row['own_ruolo_id']), 'accesso_digitale' => (int) $row['own_digital']];
    }

    /** An administrator has changed in the user form what putAside() shows. */
    public function replaceAside(int $userId, ?int $roleId, int $digital): void
    {
        DbAtomic::run($this->db, function () use ($userId, $roleId, $digital): void {
            if ($this->lock($userId) === null || $this->putAside($userId) === null) {
                return;
            }
            $stmt = $this->db->prepare('UPDATE oidc_accounts SET own_ruolo_id = ?, own_digital = ? WHERE user_id = ?');
            $stmt->bind_param('iii', $roleId, $digital, $userId);
            $stmt->execute();
            $stmt->close();
        }, 'OidcLogin::replaceAside');
    }

    /** The plugin is being turned off: remember which password each linked account has. */
    public function rememberPasswords(): void
    {
        $this->db->query('UPDATE oidc_identities i JOIN utenti u ON u.id = i.user_id SET i.password_mark = SHA2(u.password, 256)');
    }

    /**
     * The plugin is being turned on again. An account whose password changed
     * in the meantime may have been recovered from somebody who had linked an
     * identity of their own, and nobody could offer to remove it: that link
     * opens nothing until the owner confirms it. Whoever simply changed the
     * password knows it, and confirms from the profile.
     *
     * When the plugin went off without rememberPasswords(), the mark is the one
     * of the last sign-in or of the link: a password changed since is enough.
     */
    public function distrustRecovered(): void
    {
        $this->db->query("UPDATE oidc_identities i JOIN utenti u ON u.id = i.user_id SET i.linked_by = 'unconfirmed'
            WHERE i.password_mark IS NOT NULL AND i.password_mark <> SHA2(u.password, 256)");
    }

    /** The custom role, unless it was deleted while it was put aside. */
    private function existingRole(mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }
        $id = (int) $id;
        $stmt = $this->db->prepare('SELECT id FROM ruoli WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row) ? $id : null;
    }

    /** A librarian has set the type by hand: from now on it is theirs, whatever it is. */
    public function forgetGrant(int $userId): void
    {
        $stmt = $this->db->prepare('UPDATE oidc_accounts SET granted_role = NULL, own_role = NULL, own_ruolo_id = NULL, own_digital = 0 WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }

    private function requireValid(): void
    {
        if ($this->stillValid !== null) {
            ($this->stillValid)();
        }
    }

    /**
     * The account and what the groups did to it, both locked. The user's row
     * comes first, as in the user form, so that the two never wait for each
     * other.
     *
     * @return array<string, mixed>|null
     */
    private function lock(int $userId): ?array
    {
        $rows = [];
        foreach ([
            'SELECT tipo_utente, stato, email_verificata, ruolo_id, accesso_digitale FROM utenti WHERE id = ? FOR UPDATE',
            'INSERT IGNORE INTO oidc_accounts (user_id) VALUES (?)',
            'SELECT granted_role, own_role, own_ruolo_id, own_digital, unlinks FROM oidc_accounts WHERE user_id = ? FOR UPDATE',
        ] as $sql) {
            $stmt = $this->db->prepare($sql);
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result === false ? [] : $result->fetch_assoc();
            $stmt->close();
            if (!is_array($row)) {
                return null;
            }
            $rows += $row;
        }
        return $rows;
    }

    /**
     * Write what GroupRoles::decide() says, on an account locked by lock().
     *
     * @param array<string, mixed> $account
     * @param list<string> $groups
     * @param array<string, list<string>> $map
     */
    private function settle(int $userId, array $account, array $groups, array $map, bool $allowAdmin, bool $removeOnLoss): void
    {
        $current = (string) $account['tipo_utente'];
        $granted = $account['granted_role'] === null ? null : (string) $account['granted_role'];
        $own = $account['own_role'] === null ? null : (string) $account['own_role'];
        $decision = GroupRoles::decide($current, $granted, $own, $groups, $map, $allowAdmin, $removeOnLoss);
        $role = $decision['role'];

        if ($current === 'admin' && $role !== 'admin' && AuthController::canSignIn($account)
            && !UsersController::anotherActiveAdminExists($this->db, $userId)) {
            // Put off, not dropped: the grant stays on record.
            Log::security('login.oidc_last_admin_kept', ['user_id' => $userId]);
            return;
        }
        $ownRoleId = $account['own_ruolo_id'] === null ? null : (int) $account['own_ruolo_id'];
        $ownDigital = (int) $account['own_digital'];
        if ($role !== $current) {
            // As in the user form: a custom role and the digital-only access
            // belong to readers, not to staff and administrators. They are put
            // aside, and come back with the reader's type.
            $wasReader = self::isReaderType($current);
            if (self::isReaderType($role) === $wasReader) {
                $update = $this->db->prepare('UPDATE utenti SET tipo_utente = ? WHERE id = ?');
                $update->bind_param('si', $role, $userId);
            } elseif ($wasReader) {
                $ownRoleId = $account['ruolo_id'] === null ? null : (int) $account['ruolo_id'];
                $ownDigital = (int) $account['accesso_digitale'];
                $update = $this->db->prepare('UPDATE utenti SET tipo_utente = ?, ruolo_id = NULL, accesso_digitale = 0 WHERE id = ?');
                $update->bind_param('si', $role, $userId);
            } else {
                // The custom role may have been deleted meanwhile.
                $update = $this->db->prepare('UPDATE utenti SET tipo_utente = ?, ruolo_id = (SELECT id FROM ruoli WHERE id = ?), accesso_digitale = ? WHERE id = ?');
                $update->bind_param('siii', $role, $ownRoleId, $ownDigital, $userId);
            }
            $update->execute();
            $update->close();
            Log::security('login.oidc_role_changed', ['user_id' => $userId, 'from' => $current, 'to' => $role]);
        }
        if ($decision['granted'] === null || self::isReaderType($role)) {
            [$ownRoleId, $ownDigital] = [null, 0];
        }
        $update = $this->db->prepare('UPDATE oidc_accounts SET granted_role = ?, own_role = ?, own_ruolo_id = ?, own_digital = ? WHERE user_id = ?');
        $update->bind_param('ssiii', $decision['granted'], $decision['own'], $ownRoleId, $ownDigital, $userId);
        $update->execute();
        $update->close();
    }

    /** @return array<string, mixed>|null */
    private function findLink(int $id, int $userId, bool $forUpdate = false): ?array
    {
        $stmt = $this->db->prepare(self::IDENTITY_SQL . ' WHERE i.id = ? AND i.user_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->bind_param('ii', $id, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function findBySubject(string $issuer, string $subject): ?array
    {
        $stmt = $this->db->prepare(self::IDENTITY_SQL . ' WHERE i.issuer = ? AND i.subject = ?');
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
     * came from the provider's own groups is not affected; a custom role never
     * comes from there. Neither is one that outlived a new password set while
     * the plugin was off, see distrustRecovered().
     *
     * @param array<string, mixed> $identity
     */
    private function refuseWeakLink(array $identity): void
    {
        if (self::isWeakLink($identity)) {
            throw new OidcException(OidcException::LINK_REQUIRED, 'the owner has to confirm this link');
        }
    }

    /** @param array<string, mixed> $identity */
    private static function isWeakLink(array $identity): bool
    {
        return $identity['linked_by'] === 'unconfirmed' || ($identity['linked_by'] === 'email' && self::isPrivileged($identity)
            && ($identity['ruolo_id'] !== null || $identity['granted_role'] !== $identity['tipo_utente']));
    }

    private static function isReaderType(mixed $type): bool
    {
        return in_array($type, ['standard', 'premium'], true);
    }

    /** @param array<string, mixed> $account */
    private static function isPrivileged(array $account): bool
    {
        return !self::isReaderType($account['tipo_utente'] ?? null) || ($account['ruolo_id'] ?? null) !== null;
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{user_id: int, identity: int, how: 'email'|'created'}
     */
    private function linkOrCreate(string $issuer, string $subject, string $email, array $claims, bool $linkByEmail, bool $createUsers): array
    {
        $result = null;
        DbAtomic::run($this->db, function () use ($issuer, $subject, $email, $claims, $linkByEmail, $createUsers, &$result): void {
            $this->requireValid();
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
                if ((int) ($this->lock($userId)['unlinks'] ?? 0) > 0) {
                    throw new OidcException(OidcException::NOT_LINKED, 'its owner unlinked this account: only its owner may link it again');
                }
                $identity = $this->insertIdentity($userId, $issuer, $subject, 'email');
                $result = ['user_id' => $userId, 'identity' => $identity, 'how' => 'email'];
                return;
            }
            if (!$createUsers) {
                throw new OidcException(OidcException::NOT_LINKED, 'no account with this address');
            }
            $userId = $this->createUser($email, $claims);
            $identity = $this->insertIdentity($userId, $issuer, $subject, 'created');
            $result = ['user_id' => $userId, 'identity' => $identity, 'how' => 'created'];
        }, 'OidcLogin::linkOrCreate');

        if ($result === null) {
            throw new \LogicException('linkOrCreate finished without a result');
        }
        return $result;
    }

    private function insertIdentity(int $userId, string $issuer, string $subject, string $linkedBy): int
    {
        $stmt = $this->db->prepare('INSERT INTO oidc_identities (user_id, issuer, subject, linked_by, password_mark) SELECT id, ?, ?, ?, SHA2(password, 256) FROM utenti WHERE id = ?');
        $stmt->bind_param('sssi', $issuer, $subject, $linkedBy, $userId);
        $stmt->execute();
        $id = (int) $stmt->insert_id;
        $stmt->close();
        return $id;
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
