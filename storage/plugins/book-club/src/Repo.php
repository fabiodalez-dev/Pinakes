<?php

declare(strict_types=1);

namespace App\Plugins\BookClub;

use App\Support\IsbnFormatter;
use App\Support\SearchIndexBuilder;
use App\Support\SecureLogger;
use App\Support\ContentCache;
use App\Support\DbAtomic;
use mysqli;

// setMemberStatus() purges the affinity lists of a departing member.
require_once __DIR__ . '/AffinityRepo.php';

/**
 * Data access for the Book Club plugin. Hand-written mysqli prepared
 * statements, same style as app/Models/*Repository.
 */
class Repo
{
    /**
     * `editori.nome` intentionally has no UNIQUE constraint because the core
     * catalogue permits homonyms. Serialize Book Club publisher resolution on
     * the database server instead, so separate PHP workers share the same lock.
     */
    private const PUBLISHER_LOCK_TIMEOUT_SECONDS = 10;

    private mysqli $db;

    /**
     * Guards reconcileExternalBooksWithCatalogue() against opening a nested
     * transaction on the same connection: mysqli's begin_transaction()
     * implicitly commits any transaction already in progress. MySQL exposes no
     * portable "am I in a transaction?" flag (@@in_transaction is MariaDB-only),
     * so we track ownership ourselves. Callers on OTHER components must still
     * never invoke reconcile while holding their own transaction — the hook
     * dispatch sites (LibriController, the import controllers) fire it outside
     * any transaction for exactly this reason.
     */
    private bool $ownsReconcileTx = false;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function db(): mysqli
    {
        return $this->db;
    }

    /**
     * @param array<int, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, string $types = '', array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            SecureLogger::error('[BookClub] prepare failed: ' . $this->db->error . ' — ' . $sql);
            return [];
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            SecureLogger::error('[BookClub] execute failed: ' . $stmt->error);
            $stmt->close();
            return [];
        }
        $result = $stmt->get_result();
        $rows = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<string, mixed>|null
     */
    private function row(string $sql, string $types = '', array $params = []): ?array
    {
        $rows = $this->rows($sql, $types, $params);
        return $rows[0] ?? null;
    }

    /**
     * @param array<int, mixed> $params
     */
    private function exec(string $sql, string $types = '', array $params = []): bool
    {
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            SecureLogger::error('[BookClub] prepare failed: ' . $this->db->error . ' — ' . $sql);
            return false;
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $ok = $stmt->execute();
        if (!$ok) {
            SecureLogger::error('[BookClub] execute failed: ' . $stmt->error);
        }
        $stmt->close();
        return $ok;
    }

    /**
     * @param array<int, mixed> $params
     */
    private function execAffected(string $sql, string $types = '', array $params = []): ?int
    {
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            SecureLogger::error('[BookClub] prepare failed: ' . $this->db->error . ' - ' . $sql);
            return null;
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            SecureLogger::error('[BookClub] execute failed: ' . $stmt->error);
            $stmt->close();
            return null;
        }
        $affected = $stmt->affected_rows;
        $stmt->close();
        return $affected;
    }

    /**
     * @return list<string>
     */
    private function externalAuthorNames(?string $value): array
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/\s*[|;]\s*/u', $raw) ?: [];
        $names = [];
        foreach ($parts as $part) {
            $name = trim($part);
            if ($name === '') {
                continue;
            }
            $name = mb_substr($name, 0, 255, 'UTF-8');
            $key = mb_strtolower($name, 'UTF-8');
            $names[$key] = $name;
        }
        return array_values($names);
    }

    private function findOrCreateAuthor(string $name): int
    {
        // External catalog feeds provide canonical names. Deliberately do not
        // match against pseudonyms: that could merge two different people.
        $authors = new \App\Models\AuthorRepository($this->db);
        return $authors->findByCanonicalName($name) ?? $authors->create(['nome' => $name]);
    }

    private function attachExternalAuthors(int $libroId, ?string $authors): void
    {
        $order = 1;
        foreach ($this->externalAuthorNames($authors) as $name) {
            $authorId = $this->findOrCreateAuthor($name);
            if (!$this->exec(
                "INSERT INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito) VALUES (?, ?, 'principale', ?)",
                'iii',
                [$libroId, $authorId, $order]
            )) {
                throw new \RuntimeException('author link failed');
            }
            $order++;
        }
    }

    private function findOrCreatePublisher(?string $name): ?int
    {
        $name = mb_substr(trim((string) $name), 0, 255, 'UTF-8');
        if ($name === '') {
            return null;
        }

        $lockName = $this->scopedPublisherLockName();
        $this->acquirePublisherLock($lockName);
        try {
            // Exact spelling first when the collation also admits "Haffner" for "Häffner" (#501).
            $sel = $this->db->prepare('SELECT id FROM editori WHERE nome = ? ORDER BY ' . \App\Support\ExactSearch::exactFirstSql('nome') . ', id ASC LIMIT 1');
            if ($sel === false) {
                throw new \RuntimeException('publisher lookup prepare failed');
            }
            $sel->bind_param('ss', $name, $name);
            if (!$sel->execute()) {
                $err = $sel->error;
                $sel->close();
                throw new \RuntimeException('publisher lookup failed: ' . $err);
            }
            $selResult = $sel->get_result();
            $sel->close();
            if ($selResult === false) {
                throw new \RuntimeException('publisher lookup get_result failed');
            }
            $row = $selResult->fetch_assoc();
            if ($row !== null) {
                return (int) $row['id'];
            }

            $ins = $this->db->prepare('INSERT INTO editori (nome) VALUES (?)');
            if ($ins === false) {
                throw new \RuntimeException('publisher insert prepare failed');
            }
            $ins->bind_param('s', $name);
            if (!$ins->execute()) {
                $err = $ins->error;
                $ins->close();
                throw new \RuntimeException('publisher insert failed: ' . $err);
            }
            $publisherId = $ins->insert_id;
            $ins->close();

            if ($publisherId <= 0) {
                throw new \RuntimeException('publisher insert returned no id');
            }
            return $publisherId;
        } finally {
            $this->releasePublisherLock($lockName);
        }
    }

    /**
     * Schema-scoped, length-bounded advisory-lock name for publisher creation.
     * Hashing the schema through a PHP md5 keeps the name within MySQL's 64-char
     * GET_LOCK limit for ANY database name (a raw CONCAT(?, ':', DATABASE())
     * overflows past a ~35-char schema) and needs no server-side MD5():
     * 'pinakes-bc-pub:' + 32 hex = 47 chars, always bounded. Acquire and release
     * must build the exact same name.
     */
    private function scopedPublisherLockName(): string
    {
        $dbName = '';
        $res = $this->db->query('SELECT DATABASE()');
        if ($res instanceof \mysqli_result) {
            $dbName = (string) ($res->fetch_row()[0] ?? '');
            $res->free();
        }
        return 'pinakes-bc-pub:' . md5($dbName);
    }

    private function acquirePublisherLock(string $lockName): void
    {
        $timeout = self::PUBLISHER_LOCK_TIMEOUT_SECONDS;
        // GET_LOCK is server-wide, not per-database — the name is schema-scoped
        // and length-bounded in PHP (see scopedPublisherLockName) so independent
        // Pinakes installs sharing one MySQL server don't serialize each other's
        // imports without risking MySQL's 64-char lock-name limit.
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, ?) AS acquired');
        if ($stmt === false) {
            throw new \RuntimeException('publisher lock prepare failed');
        }
        $stmt->bind_param('si', $lockName, $timeout);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('publisher lock failed: ' . $err);
        }
        $result = $stmt->get_result();
        $stmt->close();
        if ($result === false) {
            throw new \RuntimeException('publisher lock get_result failed');
        }
        $row = $result->fetch_assoc();
        if ((int) ($row['acquired'] ?? 0) !== 1) {
            throw new \RuntimeException('publisher lock timed out');
        }
    }

    private function releasePublisherLock(string $lockName): void
    {
        $stmt = null;
        try {
            $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?) AS released');
            if ($stmt === false) {
                throw new \RuntimeException('publisher lock release prepare failed: ' . $this->db->error);
            }
            $stmt->bind_param('s', $lockName);
            if (!$stmt->execute()) {
                throw new \RuntimeException('publisher lock release failed: ' . $stmt->error);
            }
            $result = $stmt->get_result();
            if ($result === false) {
                throw new \RuntimeException('publisher lock release get_result failed: ' . $this->db->error);
            }
            $row = $result->fetch_assoc();
            if ((int) ($row['released'] ?? 0) !== 1) {
                SecureLogger::error('[BookClub] publisher lock was not owned by this connection');
            }
        } catch (\Throwable $e) {
            // A broken connection releases its advisory locks server-side. This
            // is finally-block housekeeping and must never mask the publisher
            // lookup/insert exception that is already propagating.
            SecureLogger::error('[BookClub] publisher lock release failed: ' . $e->getMessage());
        } finally {
            if ($stmt instanceof \mysqli_stmt) {
                try {
                    $stmt->close();
                } catch (\Throwable $closeError) {
                    // best-effort cleanup on a possibly broken connection
                }
            }
        }
    }

    private function attachPrimaryPublisher(int $libroId, ?int $publisherId): void
    {
        if ($publisherId === null || $publisherId <= 0) {
            return;
        }
        if (!$this->exec(
            'INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE ordine = 0',
            'ii',
            [$libroId, $publisherId]
        )) {
            throw new \RuntimeException('publisher link failed');
        }
    }

    // ------------------------------------------------------------------
    // Clubs
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     * @phpstan-impure reads the current row: a write in between changes the answer
     */
    public function clubById(int $id): ?array
    {
        $club = $this->row('SELECT * FROM bookclub_clubs WHERE id = ? AND deleted_at IS NULL', 'i', [$id]);
        return $club === null ? null : $this->hydrateClub($club);
    }

    /** @return array<string, mixed>|null */
    public function clubBySlug(string $slug): ?array
    {
        $club = $this->row('SELECT * FROM bookclub_clubs WHERE slug = ? AND deleted_at IS NULL', 's', [$slug]);
        return $club === null ? null : $this->hydrateClub($club);
    }

    /** @param array<string, mixed> $club
     *  @return array<string, mixed> */
    private function hydrateClub(array $club): array
    {
        $settings = json_decode((string) ($club['settings'] ?? ''), true);
        $club['settings'] = is_array($settings) ? $settings : [];
        return $club;
    }

    /**
     * Clubs visible in the public directory: hidden clubs never appear;
     * inactive clubs appear only in the admin area.
     *
     * @return list<array<string, mixed>>
     */
    public function listVisibleClubs(): array
    {
        return $this->rows(
            "SELECT c.*, (SELECT COUNT(*) FROM bookclub_members m
                           WHERE m.club_id = c.id AND m.status = 'active') AS member_count
               FROM bookclub_clubs c
              WHERE c.deleted_at IS NULL AND c.is_active = 1 AND c.privacy <> 'hidden'
              ORDER BY c.name ASC"
        );
    }

    /** @return list<array<string, mixed>> */
    public function listAllClubs(): array
    {
        return $this->rows(
            "SELECT c.*, (SELECT COUNT(*) FROM bookclub_members m
                           WHERE m.club_id = c.id AND m.status = 'active') AS member_count
               FROM bookclub_clubs c
              WHERE c.deleted_at IS NULL
              ORDER BY c.name ASC"
        );
    }

    /** @return list<array<string, mixed>> */
    public function listClubsForUser(int $userId): array
    {
        return $this->rows(
            "SELECT c.*, m.status AS member_status, r.slug AS role_slug, r.name AS role_name
               FROM bookclub_members m
               JOIN bookclub_clubs c ON c.id = m.club_id AND c.deleted_at IS NULL AND c.is_active = 1
               JOIN bookclub_roles r ON r.id = m.role_id
              WHERE m.user_id = ? AND m.status IN ('active','pending')
              ORDER BY c.name ASC",
            'i',
            [$userId]
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createClub(array $data, int $createdBy): ?int
    {
        $slug = $this->uniqueSlug((string) $data['name']);
        $settings = json_encode($data['settings'] ?? [], JSON_UNESCAPED_UNICODE);
        $icsToken = bin2hex(random_bytes(16));
        $ok = $this->exec(
            'INSERT INTO bookclub_clubs (slug, name, description, rules, color, privacy, max_members, settings, ics_token, created_by, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'ssssssissii',
            [
                $slug,
                (string) $data['name'],
                (string) ($data['description'] ?? ''),
                (string) ($data['rules'] ?? ''),
                (string) ($data['color'] ?? '#4f46e5'),
                (string) ($data['privacy'] ?? 'public'),
                $data['max_members'] !== null ? (int) $data['max_members'] : null,
                $settings === false ? '{}' : $settings,
                $icsToken,
                $createdBy,
                (int) ($data['is_active'] ?? 1),
            ]
        );
        if (!$ok) {
            return null;
        }
        $clubId = (int) $this->db->insert_id;

        // Every club gets its own editable copy of the default workflow.
        $template = $this->row('SELECT states FROM bookclub_workflows WHERE club_id IS NULL ORDER BY id ASC LIMIT 1');
        $states = $template['states'] ?? json_encode(BookClubPlugin::defaultWorkflowStates(), JSON_UNESCAPED_UNICODE);
        $this->exec(
            'INSERT INTO bookclub_workflows (club_id, name, states) VALUES (?, ?, ?)',
            'iss',
            [$clubId, (string) $data['name'], (string) $states]
        );
        $workflowId = (int) $this->db->insert_id;
        $this->exec('UPDATE bookclub_clubs SET workflow_id = ? WHERE id = ?', 'ii', [$workflowId, $clubId]);

        return $clubId;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateClub(int $clubId, array $data): bool
    {
        $settings = json_encode($data['settings'] ?? [], JSON_UNESCAPED_UNICODE);
        return $this->exec(
            'UPDATE bookclub_clubs
                SET name = ?, description = ?, rules = ?, color = ?, privacy = ?, max_members = ?, settings = ?, is_active = ?
              WHERE id = ? AND deleted_at IS NULL',
            'sssssisii',
            [
                (string) $data['name'],
                (string) ($data['description'] ?? ''),
                (string) ($data['rules'] ?? ''),
                (string) ($data['color'] ?? '#4f46e5'),
                (string) ($data['privacy'] ?? 'public'),
                $data['max_members'] !== null ? (int) $data['max_members'] : null,
                $settings === false ? '{}' : $settings,
                (int) ($data['is_active'] ?? 1),
                $clubId,
            ]
        );
    }

    public function softDeleteClub(int $clubId): bool
    {
        return $this->exec('UPDATE bookclub_clubs SET deleted_at = NOW() WHERE id = ?', 'i', [$clubId]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = slugify_text($name);
        if ($base === '') {
            $base = 'club';
        }
        $slug = $base;
        $i = 2;
        while ($this->row('SELECT id FROM bookclub_clubs WHERE slug = ?', 's', [$slug]) !== null) {
            $slug = $base . '-' . $i;
            $i++;
        }
        return $slug;
    }

    // ------------------------------------------------------------------
    // Roles & members
    // ------------------------------------------------------------------

    public function roleIdBySlug(string $slug): ?int
    {
        $row = $this->row('SELECT id FROM bookclub_roles WHERE club_id IS NULL AND slug = ?', 's', [$slug]);
        return $row === null ? null : (int) $row['id'];
    }

    /** @return list<array<string, mixed>> */
    public function systemRoles(): array
    {
        return $this->rows('SELECT id, slug, name FROM bookclub_roles WHERE club_id IS NULL AND is_system = 1 ORDER BY id ASC');
    }

    /** @return array<string, mixed>|null */
    public function memberRow(int $clubId, int $userId): ?array
    {
        return $this->row(
            'SELECT m.*, r.slug AS role_slug, r.name AS role_name
               FROM bookclub_members m
               JOIN bookclub_roles r ON r.id = m.role_id
              WHERE m.club_id = ? AND m.user_id = ?',
            'ii',
            [$clubId, $userId]
        );
    }

    /** True if $userId is an ACTIVE member of the club (used to validate a
     *  manager-chosen "proposed_by"). */
    public function isActiveMember(int $clubId, int $userId): bool
    {
        return $this->row(
            "SELECT 1 FROM bookclub_members WHERE club_id = ? AND user_id = ? AND status = 'active'",
            'ii',
            [$clubId, $userId]
        ) !== null;
    }

    /** Display label for a user, used when a manager acts on their behalf. */
    public function userLabel(int $userId): ?string
    {
        $user = $this->row('SELECT nome, cognome, email FROM utenti WHERE id = ?', 'i', [$userId]);
        if ($user === null) {
            return null;
        }
        $name = trim((string) ($user['nome'] ?? '') . ' ' . (string) ($user['cognome'] ?? ''));
        return $name !== '' ? $name : (string) ($user['email'] ?? '');
    }

    /** @return list<array<string, mixed>> */
    public function listMembers(int $clubId, ?string $status = null): array
    {
        $sql = "SELECT m.*, r.slug AS role_slug, r.name AS role_name,
                       u.nome, u.cognome, u.email
                  FROM bookclub_members m
                  JOIN bookclub_roles r ON r.id = m.role_id
                  JOIN utenti u ON u.id = m.user_id
                 WHERE m.club_id = ?";
        if ($status !== null) {
            return $this->rows($sql . ' AND m.status = ? ORDER BY u.cognome, u.nome', 'is', [$clubId, $status]);
        }
        return $this->rows($sql . " ORDER BY FIELD(m.status,'pending','active','suspended','left','banned'), u.cognome, u.nome", 'i', [$clubId]);
    }

    public function countActiveMembers(int $clubId): int
    {
        $row = $this->row("SELECT COUNT(*) AS n FROM bookclub_members WHERE club_id = ? AND status = 'active'", 'i', [$clubId]);
        return (int) ($row['n'] ?? 0);
    }

    /**
     * Create a membership, or update an existing one that is not settled. A
     * previously-left row is reused, so the UNIQUE(club_id, user_id) key never
     * blocks a re-join.
     *
     * Join requests and accepted invitations check the member's state first and
     * then call this, so a concurrent change can land in between. The decision
     * is therefore taken by the database, in this one statement: a row that is
     * already active, suspended or banned keeps its status, role and inviter.
     * Otherwise a late join could demote an active member to pending without
     * rotating the club's calendar token (the old URL would keep working), or
     * lift a suspension. Changing a settled membership goes through
     * setMemberStatus(), which locks the row and rotates the token. Only an
     * explicit admin action passes $overrideSettled to replace one directly.
     */
    public function upsertMember(int $clubId, int $userId, int $roleId, string $status, ?int $invitedBy = null, bool $overrideSettled = false): bool
    {
        if ($overrideSettled) {
            return $this->exec(
                'INSERT INTO bookclub_members (club_id, user_id, role_id, status, invited_by)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), status = VALUES(status), invited_by = VALUES(invited_by)',
                'iiisi',
                [$clubId, $userId, $roleId, $status, $invitedBy]
            );
        }

        // MySQL evaluates the assignments left to right and each one sees the
        // columns already updated, so status is assigned LAST: role_id and
        // invited_by must test the row's previous status.
        return $this->exec(
            "INSERT INTO bookclub_members (club_id, user_id, role_id, status, invited_by)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                role_id = IF(status IN ('active', 'suspended', 'banned'), role_id, VALUES(role_id)),
                invited_by = IF(status IN ('active', 'suspended', 'banned'), invited_by, VALUES(invited_by)),
                status = IF(status IN ('active', 'suspended', 'banned'), status, VALUES(status))",
            'iiisi',
            [$clubId, $userId, $roleId, $status, $invitedBy]
        );
    }

    /**
     * upsertMember() for a self-service join or an accepted invitation, then
     * the status the row actually has: upsertMember() keeps a settled row
     * (active, suspended, banned) and still succeeds, so a ban or suspension
     * that lands between the caller's pre-check and the write leaves the row
     * as it was. Callers report, notify and consume the invitation from what
     * this returns, never from what they asked for. Null when the write or the
     * read-back failed.
     */
    public function joinMember(int $clubId, int $userId, int $roleId, string $status, ?int $invitedBy = null): ?string
    {
        // The contract is "null on failure": a driver that raises on a SQL error
        // (mysqli in exception mode) must not turn it into an exception in the
        // controllers, which answer a null with their error message and redirect.
        try {
            if (!$this->upsertMember($clubId, $userId, $roleId, $status, $invitedBy)) {
                return null;
            }
            $row = $this->memberRow($clubId, $userId);
            return $row !== null ? (string) $row['status'] : null;
        } catch (\Throwable $e) {
            SecureLogger::error('[BookClub] joinMember failed', [
                'club_id' => $clubId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Change a membership's status. When an ACTIVE member stops being one
     * (left, suspended, banned, back to pending), the club-wide ics_token is
     * rotated, retiring the value the old club-wide feed URLs disclosed to
     * that member. The URLs shown today are per person and are not derived
     * from ics_token (MeetingController::feedToken()): the feed itself refuses
     * a member who lost access on the next request, and the rotation leaves
     * every other member's subscription working. Rejecting a pending request
     * does not rotate — a pending requester never saw any URL.
     *
     * The previous status is read with SELECT ... FOR UPDATE, and the status
     * change and the token rotation run in ONE transaction: every status
     * change (activation included) goes through here, so a concurrent
     * activation cannot slip between the read and the write and leave a
     * member who just lost access with a valid token, and a failed rotation
     * rolls the status change back and returns false instead of committing a
     * revocation that left the old URL working (a retry would then find the
     * member already non-active and never rotate). Inside a caller's
     * transaction it works under a SAVEPOINT, so a failure undoes only this
     * change and the caller's transaction stays open (never a nested
     * begin_transaction(), which would commit it implicitly).
     *
     * $onlyFrom, when given, makes the change conditional on the status read
     * under the lock (e.g. approving a request only while it is still
     * pending, leaving only while still active or pending, so a concurrent
     * suspension is not overwritten); a mismatch changes nothing and returns
     * false.
     *
     * @param list<string>|null $onlyFrom
     */
    public function setMemberStatus(int $memberId, string $status, ?array $onlyFrom = null): bool
    {
        $nested = DbAtomic::inTransaction($this->db);
        $savepoint = 'bookclub_member_status_' . bin2hex(random_bytes(6));
        try {
            $opened = $nested
                ? $this->db->query("SAVEPOINT {$savepoint}") !== false
                : $this->db->begin_transaction();
        } catch (\Throwable $e) {
            $opened = false;
        }
        if (!$opened) {
            SecureLogger::error('[BookClub] setMemberStatus: could not open a transaction', ['member_id' => $memberId]);
            return false;
        }

        $changed = false;
        try {
            $before = $this->row('SELECT club_id, user_id, status FROM bookclub_members WHERE id = ? FOR UPDATE', 'i', [$memberId]);
            if ($before !== null && ($onlyFrom === null || in_array($before['status'], $onlyFrom, true))) {
                if (!$this->exec('UPDATE bookclub_members SET status = ? WHERE id = ?', 'si', [$status, $memberId])) {
                    throw new \RuntimeException('member status update failed');
                }
                if ($status !== 'active' && $before['status'] === 'active'
                    && !$this->rotateIcsToken((int) $before['club_id'])) {
                    throw new \RuntimeException('calendar token rotation failed');
                }
                // Leaving, a suspension or a ban takes the member out of the
                // affinity lists at once (pairs + opt-in), not at the next
                // daily recompute, in this same transaction.
                if (in_array($status, AffinityRepo::PURGING_STATUSES, true)
                    && !(new AffinityRepo($this->db))->purgeMember((int) $before['club_id'], (int) $before['user_id'])) {
                    throw new \RuntimeException('affinity purge failed');
                }
                $changed = true;
            }
            if ($changed) {
                if ($nested) {
                    $this->db->query("RELEASE SAVEPOINT {$savepoint}");
                } elseif (!$this->db->commit()) {
                    throw new \RuntimeException('commit failed');
                }
            } else {
                $this->rollbackMemberStatus($nested, $savepoint);
            }
            return $changed;
        } catch (\Throwable $e) {
            $this->rollbackMemberStatus($nested, $savepoint);
            SecureLogger::error('[BookClub] setMemberStatus rolled back', [
                'member_id' => $memberId,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function rollbackMemberStatus(bool $nested, string $savepoint): void
    {
        try {
            if ($nested) {
                $this->db->query("ROLLBACK TO SAVEPOINT {$savepoint}");
                $this->db->query("RELEASE SAVEPOINT {$savepoint}");
            } else {
                $this->db->rollback();
            }
        } catch (\Throwable $e) {
            SecureLogger::error('[BookClub] setMemberStatus rollback failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether $userId may read the club's members-only calendar feed now: an
     * 'attivo' account that is an active member of the club, or a Pinakes
     * administrator or Staff account (who see the club page as managers).
     * False on any lookup failure.
     */
    public function feedViewerAllowed(int $clubId, int $userId): bool
    {
        try {
            return $this->row(
                "SELECT 1 AS ok
                   FROM utenti u
                   LEFT JOIN bookclub_members m ON m.club_id = ? AND m.user_id = u.id AND m.status = 'active'
                  WHERE u.id = ? AND u.stato = 'attivo'
                    AND (u.tipo_utente IN ('admin', 'staff') OR m.id IS NOT NULL)
                  LIMIT 1",
                'ii',
                [$clubId, $userId]
            ) !== null;
        } catch (\Throwable $e) {
            SecureLogger::error('[BookClub] feed viewer lookup failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /** Issue a new calendar token for the club; every previously shared iCal URL stops working. */
    public function rotateIcsToken(int $clubId): bool
    {
        return $this->exec('UPDATE bookclub_clubs SET ics_token = ? WHERE id = ?', 'si', [bin2hex(random_bytes(16)), $clubId]);
    }

    public function setMemberRole(int $memberId, int $roleId): bool
    {
        return $this->exec('UPDATE bookclub_members SET role_id = ? WHERE id = ?', 'ii', [$roleId, $memberId]);
    }

    /** @return array<string, mixed>|null */
    public function memberById(int $memberId): ?array
    {
        return $this->row(
            'SELECT m.*, r.slug AS role_slug FROM bookclub_members m JOIN bookclub_roles r ON r.id = m.role_id WHERE m.id = ?',
            'i',
            [$memberId]
        );
    }

    /** @return array<string, mixed>|null */
    public function findUserByEmail(string $email): ?array
    {
        return $this->row('SELECT id, nome, cognome, email, locale FROM utenti WHERE email = ?', 's', [$email]);
    }

    // ------------------------------------------------------------------
    // Invitations
    // ------------------------------------------------------------------

    public function createInvitation(int $clubId, string $email, ?int $roleId, int $invitedBy, int $ttlDays = 14): ?string
    {
        $token = bin2hex(random_bytes(32));
        $ok = $this->exec(
            'INSERT INTO bookclub_invitations (club_id, email, token, role_id, invited_by, expires_at)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))',
            'issiii',
            [$clubId, $email, $token, $roleId, $invitedBy, $ttlDays]
        );
        return $ok ? $token : null;
    }

    /** @return array<string, mixed>|null */
    public function pendingInvitationByToken(string $token): ?array
    {
        return $this->row(
            'SELECT * FROM bookclub_invitations
              WHERE token = ? AND accepted_at IS NULL AND expires_at > NOW()',
            's',
            [$token]
        );
    }

    public function markInvitationAccepted(int $invitationId): bool
    {
        return $this->exec('UPDATE bookclub_invitations SET accepted_at = NOW() WHERE id = ?', 'i', [$invitationId]);
    }

    // ------------------------------------------------------------------
    // Workflow
    // ------------------------------------------------------------------

    /**
     * Ordered workflow states for a club, falling back to the shipped
     * default when the club row predates the workflow table or the JSON is
     * corrupt.
     *
     * @param array<string, mixed> $club
     * @return list<array{key: string, label: string, color: string, flags: array<string, bool>}>
     */
    public function workflowStates(array $club): array
    {
        $states = null;
        if (!empty($club['workflow_id'])) {
            $row = $this->row('SELECT states FROM bookclub_workflows WHERE id = ?', 'i', [(int) $club['workflow_id']]);
            if ($row !== null) {
                $decoded = json_decode((string) $row['states'], true);
                if (is_array($decoded) && $decoded !== []) {
                    $states = $decoded;
                }
            }
        }
        if ($states === null) {
            $states = BookClubPlugin::defaultWorkflowStates();
        }
        $out = [];
        foreach ($states as $state) {
            if (!is_array($state) || !isset($state['key'])) {
                continue;
            }
            $out[] = [
                'key' => (string) $state['key'],
                'label' => (string) ($state['label'] ?? $state['key']),
                'color' => (string) ($state['color'] ?? '#6b7280'),
                'flags' => is_array($state['flags'] ?? null) ? $state['flags'] : [],
            ];
        }
        return $out;
    }

    /**
     * @param list<array{key: string, label: string, color: string, flags: array<string, bool>}> $states
     */
    public function saveWorkflowStates(array $club, array $states): bool
    {
        $json = json_encode($states, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        if (!empty($club['workflow_id'])) {
            return $this->exec('UPDATE bookclub_workflows SET states = ? WHERE id = ?', 'si', [$json, (int) $club['workflow_id']]);
        }
        $ok = $this->exec(
            'INSERT INTO bookclub_workflows (club_id, name, states) VALUES (?, ?, ?)',
            'iss',
            [(int) $club['id'], (string) $club['name'], $json]
        );
        if ($ok) {
            $this->exec('UPDATE bookclub_clubs SET workflow_id = ? WHERE id = ?', 'ii', [(int) $this->db->insert_id, (int) $club['id']]);
        }
        return $ok;
    }

    /** @param list<array{key: string, label: string, color: string, flags: array<string, bool>}> $states */
    public static function stateByKey(array $states, string $key): ?array
    {
        foreach ($states as $state) {
            if ($state['key'] === $key) {
                return $state;
            }
        }
        return null;
    }

    /**
     * First state of the workflow — where proposals land and where poll
     * losers return.
     *
     * @param list<array{key: string, label: string, color: string, flags: array<string, bool>}> $states
     */
    public static function entryStateKey(array $states): string
    {
        return $states[0]['key'] ?? 'proposed';
    }

    /**
     * The state books sit in while a poll is running: the one flagged
     * `voting`, else the key literally named 'voting', else the entry state.
     *
     * @param list<array{key: string, label: string, color: string, flags: array<string, bool>}> $states
     */
    public static function votingStateKey(array $states): string
    {
        foreach ($states as $state) {
            if (!empty($state['flags']['voting'])) {
                return $state['key'];
            }
        }
        return self::stateByKey($states, 'voting') !== null ? 'voting' : self::entryStateKey($states);
    }

    /**
     * State immediately after $key in the ordered list (poll winners advance
     * here); null when $key is the last state or unknown.
     *
     * @param list<array{key: string, label: string, color: string, flags: array<string, bool>}> $states
     */
    public static function nextStateKey(array $states, string $key): ?string
    {
        foreach ($states as $i => $state) {
            if ($state['key'] === $key) {
                return $states[$i + 1]['key'] ?? null;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Club books
    // ------------------------------------------------------------------

    /**
     * A club book is EITHER a catalogue book (cb.libro_id → libri) OR an
     * external proposal (cb.external_book_id → bookclub_external_books, a book
     * not in the library). Both are LEFT JOINed and the display fields are
     * COALESCEd so one SELECT serves both; is_external tells them apart.
     *
     * A club's reading list deliberately does NOT hide a book the library has
     * flagged as wanted rather than held.
     *
     * The filter that used to live here put `is_desiderata = 0` on the JOIN
     * condition over `libri`, which cannot express "blank the title, keep the
     * row": on a LEFT JOIN it nulls the whole `l.*` projection, and the
     * "(l.id IS NOT NULL OR cb.external_book_id IS NOT NULL)" guard below —
     * written to hide a DELETED book — then read that as a missing row and
     * dropped the entry, so clubBook() answered null and every route keyed on
     * it 404d. On the sibling repositories' INNER JOINs the row simply vanished.
     *
     * Nor was there anything to protect: `/desiderata` is registered without
     * auth middleware and publishes the whole wish list — titles, authors,
     * publishers, covers — to anonymous visitors by design. A club showing the
     * title of a book its members chose to read discloses nothing that feature
     * does not already publish itself, and the members still need to see what
     * they are reading.
     */
    private function bookSelect(): string { return "SELECT cb.*,
                       COALESCE(l.titolo, ext.titolo) AS titolo,
                       COALESCE(l.copertina_url, ext.copertina_url) AS copertina_url,
                       COALESCE(l.anno_pubblicazione, ext.anno) AS anno_pubblicazione,
                       COALESCE(
                           (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::DISPLAY_SQL_A . "
                                                ORDER BY la.ordine_credito SEPARATOR ', ')
                              FROM libri_autori la JOIN autori a ON a.id = la.autore_id
                             WHERE la.libro_id = l.id
                               AND la.ruolo IN ('principale', 'co-autore')),
                           ext.autori
                       ) AS autori,
                       (cb.external_book_id IS NOT NULL) AS is_external,
                       ext.isbn AS external_isbn,
                       up.nome AS proposer_nome, up.cognome AS proposer_cognome
                  FROM bookclub_books cb
                  LEFT JOIN libri l ON l.id = cb.libro_id AND l.deleted_at IS NULL
                  LEFT JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
                  LEFT JOIN utenti up ON up.id = cb.proposed_by"; }

    // Guard shared by the list methods: keep the old behaviour of hiding a
    // catalogue book whose libri row is missing/soft-deleted, while still
    // showing external proposals (which have no libri row by design).
    private const BOOK_PRESENT = ' (l.id IS NOT NULL OR cb.external_book_id IS NOT NULL) ';

    /** @return list<array<string, mixed>> */
    public function clubBooks(int $clubId): array
    {
        return $this->rows(
            $this->bookSelect() . ' WHERE cb.club_id = ? AND' . self::BOOK_PRESENT . 'ORDER BY cb.position ASC, cb.created_at DESC',
            'i',
            [$clubId]
        );
    }

    /** @return array<string, mixed>|null */
    public function clubBook(int $clubBookId): ?array
    {
        return $this->row($this->bookSelect() . ' WHERE cb.id = ? AND' . self::BOOK_PRESENT, 'i', [$clubBookId]);
    }

    public function bookAlreadyInClub(int $clubId, int $libroId): bool
    {
        return $this->row('SELECT id FROM bookclub_books WHERE club_id = ? AND libro_id = ?', 'ii', [$clubId, $libroId]) !== null;
    }

    public function countOpenProposalsBy(int $clubId, int $userId, string $entryState): int
    {
        $pending = BookClubPlugin::STATE_PENDING;
        $row = $this->row(
            'SELECT COUNT(*) AS n FROM bookclub_books
              WHERE club_id = ? AND proposed_by = ? AND state IN (?, ?)',
            'iiss',
            [$clubId, $userId, $entryState, $pending]
        );
        return (int) ($row['n'] ?? 0);
    }

    public function createClubBook(int $clubId, int $libroId, string $state, ?int $proposedBy, string $motivation): ?int
    {
        $ok = $this->exec(
            'INSERT INTO bookclub_books (club_id, libro_id, state, proposed_by, motivation) VALUES (?, ?, ?, ?, ?)',
            'iisis',
            [$clubId, $libroId, $state, $proposedBy, $motivation]
        );
        return $ok ? (int) $this->db->insert_id : null;
    }

    /**
     * Propose a book that is NOT in the catalogue. The metadata lives in
     * bookclub_external_books (never in `libri`); the bookclub_books row points
     * at it via external_book_id. Returns the new club-book id, or null.
     *
     * @param array{titolo:string, autori?:?string, isbn?:?string, anno?:?string, editore?:?string} $data
     */
    public function proposeExternalBook(int $clubId, array $data, string $state, ?int $proposedBy, string $motivation): ?int
    {
        $titolo = trim((string) $data['titolo']);
        if ($titolo === '') {
            return null;
        }
        $autori  = isset($data['autori']) && trim((string) $data['autori']) !== '' ? trim((string) $data['autori']) : null;
        $isbn    = isset($data['isbn']) && trim((string) $data['isbn']) !== '' ? trim((string) $data['isbn']) : null;
        $anno    = isset($data['anno']) && trim((string) $data['anno']) !== '' ? trim((string) $data['anno']) : null;
        $editore = isset($data['editore']) && trim((string) $data['editore']) !== '' ? trim((string) $data['editore']) : null;

        $ok = $this->exec(
            'INSERT INTO bookclub_external_books (club_id, titolo, autori, isbn, anno, editore, proposed_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'isssssi',
            [$clubId, $titolo, $autori, $isbn, $anno, $editore, $proposedBy]
        );
        if (!$ok) {
            return null;
        }
        $externalId = (int) $this->db->insert_id;

        $ok2 = $this->exec(
            'INSERT INTO bookclub_books (club_id, external_book_id, state, proposed_by, motivation) VALUES (?, ?, ?, ?, ?)',
            'iisis',
            [$clubId, $externalId, $state, $proposedBy, $motivation]
        );
        if (!$ok2) {
            // Roll back the orphaned external row (best-effort; CASCADE-safe).
            $this->exec('DELETE FROM bookclub_external_books WHERE id = ?', 'i', [$externalId]);
            return null;
        }
        return (int) $this->db->insert_id;
    }

    /**
     * Resolve an active catalogue row by its normalized ISBN. The row lock is
     * important: once acquisition decides to reuse a book, a concurrent soft
     * delete must not turn that link into an immediately hidden club entry.
     */
    private function activeCatalogueBookIdByIsbn(?string $isbn13, ?string $isbn10): ?int
    {
        if ($isbn13 === null && $isbn10 === null) {
            return null;
        }
        // ORDER BY id keeps the pick deterministic when the core catalogue
        // legitimately holds more than one active book with the same ISBN
        // (homonym editions): always link to the oldest matching row.
        $row = $this->row(
            'SELECT id FROM libri
              WHERE deleted_at IS NULL
                AND ((isbn13 IS NOT NULL AND isbn13 = ?)
                  OR (isbn10 IS NOT NULL AND isbn10 = ?))
              ORDER BY id ASC
              LIMIT 1
              FOR UPDATE',
            'ss',
            [$isbn13, $isbn10]
        );
        return $row !== null ? (int) $row['id'] : null;
    }

    /**
     * Drop the derived ISBN form when an archived book already holds it.
     * Called after activeCatalogueBookIdByIsbn() found no active match.
     *
     * @return array{0:?string,1:?string}
     */
    private function withoutArchivedDerivedIsbn(string $proposalIsbn, ?string $isbn13, ?string $isbn10): array
    {
        $ownLength = strlen((string) preg_replace('/[^0-9Xx]/', '', $proposalIsbn));
        $derivedColumn = $ownLength === 10 ? 'isbn13' : ($ownLength === 13 ? 'isbn10' : null);
        $derived = $derivedColumn === 'isbn13' ? $isbn13 : ($derivedColumn === 'isbn10' ? $isbn10 : null);
        if ($derivedColumn === null || $derived === null) {
            return [$isbn13, $isbn10];
        }
        // CI-SOFT-DELETE-EXEMPT: a unique-key probe, not a read for display;
        // the archived rows are exactly the ones that can collide.
        // @include-soft-deleted (tests/code-quality.spec.js, check 5).
        $taken = $this->row("SELECT id FROM libri WHERE {$derivedColumn} = ? AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE", 's', [$derived]);
        if ($taken === null) {
            return [$isbn13, $isbn10];
        }
        return $derivedColumn === 'isbn13' ? [null, $isbn10] : [$isbn13, null];
    }

    /** @return array{0:?string,1:?string} */
    private function normalizedIsbnParts(?string $isbn): array
    {
        // Use both checksum-valid variants: an ISBN-10 proposal must find a
        // catalogue record carrying only its ISBN-13, and vice versa. 979
        // publications have no ISBN-10 and retain only the 13-digit key.
        $variants = IsbnFormatter::bookVariants($isbn ?? '');
        return [$variants['isbn13'] ?? null, $variants['isbn10'] ?? null];
    }

    /**
     * Repoint one external club-book to an existing catalogue book. Callers
     * hold a transaction and the external rows' locks. Refuse to merge two
     * club-book records: poll options, votes and reading history may already
     * refer to either id, so silently choosing one would lose information.
     */
    private function linkExternalBookToCatalogue(int $clubId, int $clubBookId, int $externalId, int $libroId): bool
    {
        $duplicate = $this->row(
            'SELECT id FROM bookclub_books
              WHERE club_id = ? AND libro_id = ? AND id <> ?
              LIMIT 1
              FOR UPDATE',
            'iii',
            [$clubId, $libroId, $clubBookId]
        );
        if ($duplicate !== null) {
            return false;
        }

        $bookRows = $this->execAffected(
            'UPDATE bookclub_books SET libro_id = ?, external_book_id = NULL WHERE id = ? AND external_book_id = ?',
            'iii',
            [$libroId, $clubBookId, $externalId]
        );
        if ($bookRows !== 1) {
            throw new \RuntimeException('catalog acquisition club-book repoint failed');
        }
        $externalRows = $this->execAffected(
            'UPDATE bookclub_external_books SET acquired_libro_id = ? WHERE id = ? AND acquired_libro_id IS NULL',
            'ii',
            [$libroId, $externalId]
        );
        if ($externalRows !== 1) {
            throw new \RuntimeException('catalog acquisition external stamp failed');
        }
        return true;
    }

    /**
     * Reconcile external proposals after their book has been entered manually
     * in the catalogue. This never creates catalogue data: it only links an
     * exact normalized ISBN-10/ISBN-13 match. The transaction and row locks
     * make it safe to call from hooks, maintenance, and explicit POST actions.
     * Returns the number of proposals linked.
     */
    public function reconcileExternalBooksWithCatalogue(int $clubId): int
    {
        // Reuse an in-flight reconcile transaction instead of nesting a new one
        // (begin_transaction() would implicitly commit the outer one).
        $ownsTx = !$this->ownsReconcileTx;
        if ($ownsTx) {
            $this->db->begin_transaction();
            $this->ownsReconcileTx = true;
        }
        try {
            $candidates = $this->rows(
                "SELECT cb.id AS club_book_id, cb.external_book_id, ext.isbn
                   FROM bookclub_books cb
                   JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
                  WHERE cb.club_id = ?
                    AND cb.external_book_id IS NOT NULL
                    AND ext.acquired_libro_id IS NULL
                    AND ext.isbn IS NOT NULL
                    AND TRIM(ext.isbn) <> ''
                  FOR UPDATE",
                'i',
                [$clubId]
            );

            $reconciled = 0;
            foreach ($candidates as $candidate) {
                [$isbn13, $isbn10] = $this->normalizedIsbnParts((string) $candidate['isbn']);
                $libroId = $this->activeCatalogueBookIdByIsbn($isbn13, $isbn10);
                if ($libroId === null) {
                    continue;
                }
                if ($this->linkExternalBookToCatalogue(
                    $clubId,
                    (int) $candidate['club_book_id'],
                    (int) $candidate['external_book_id'],
                    $libroId
                )) {
                    $reconciled++;
                }
            }

            if ($ownsTx) {
                $this->db->commit();
                $this->ownsReconcileTx = false;
            }
            return $reconciled;
        } catch (\Throwable $e) {
            if ($ownsTx) {
                $this->db->rollback();
                $this->ownsReconcileTx = false;
                SecureLogger::error('[BookClub] automatic external reconciliation rolled back: ' . $e->getMessage());
                return 0;
            }
            // Nested call reusing a caller's transaction: propagate so the owner
            // rolls back instead of committing partial state (swallowing here and
            // returning 0 would hide the failure from the transaction owner).
            throw $e;
        }
    }

    /**
     * Targeted reconciliation for the core `book.save.after` hook. Only clubs
     * with an unresolved external proposal matching the saved book's ISBN are
     * swept; the regular per-club transaction rechecks the catalogue row and
     * protects every mutation with locks.
     */
    public function reconcileExternalBooksForCatalogueBook(int $libroId): int
    {
        if ($libroId <= 0) {
            return 0;
        }

        // Cheap guard: this fires on EVERY catalogue save (via book.save.after).
        // When no club has an outstanding external proposal to reconcile — the
        // common case — skip the book lookup and the candidate scan entirely.
        if ($this->row(
            "SELECT 1 FROM bookclub_external_books
              WHERE acquired_libro_id IS NULL AND isbn IS NOT NULL AND TRIM(isbn) <> ''
              LIMIT 1"
        ) === null) {
            return 0;
        }

        $book = $this->row(
            'SELECT isbn13, isbn10 FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1',
            'i',
            [$libroId]
        );
        if ($book === null) {
            return 0;
        }

        [$bookIsbn13] = $this->normalizedIsbnParts(
            isset($book['isbn13']) ? (string) $book['isbn13'] : null
        );
        [, $bookIsbn10] = $this->normalizedIsbnParts(
            isset($book['isbn10']) ? (string) $book['isbn10'] : null
        );
        if ($bookIsbn13 === null && $bookIsbn10 === null) {
            return 0;
        }

        $clubIds = [];
        foreach ($this->rows(
            "SELECT DISTINCT cb.club_id, ext.isbn
               FROM bookclub_books cb
               JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
              WHERE cb.external_book_id IS NOT NULL
                AND ext.acquired_libro_id IS NULL
                AND ext.isbn IS NOT NULL
                AND TRIM(ext.isbn) <> ''"
        ) as $candidate) {
            [$candidateIsbn13, $candidateIsbn10] = $this->normalizedIsbnParts((string) $candidate['isbn']);
            if (($bookIsbn13 !== null && $candidateIsbn13 === $bookIsbn13)
                || ($bookIsbn10 !== null && $candidateIsbn10 === $bookIsbn10)) {
                $clubIds[(int) $candidate['club_id']] = true;
            }
        }

        $reconciled = 0;
        foreach (array_keys($clubIds) as $clubId) {
            $reconciled += $this->reconcileExternalBooksWithCatalogue((int) $clubId);
        }
        return $reconciled;
    }

    /**
     * Maintenance backfill for catalogue imports and integrations that bypass
     * the normal book-save hook. Clubs are processed in separate transactions
     * so one conflicting proposal cannot roll back the whole scheduled sweep.
     */
    public function reconcileAllExternalBooksWithCatalogue(): int
    {
        $clubIds = $this->rows(
            "SELECT DISTINCT cb.club_id
               FROM bookclub_books cb
               JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
              WHERE cb.external_book_id IS NOT NULL
                AND ext.acquired_libro_id IS NULL
                AND ext.isbn IS NOT NULL
                AND TRIM(ext.isbn) <> ''"
        );

        $reconciled = 0;
        foreach ($clubIds as $row) {
            $reconciled += $this->reconcileExternalBooksWithCatalogue((int) $row['club_id']);
        }
        return $reconciled;
    }

    /**
     * Acquire an external proposal into the catalogue. If a non-deleted
     * catalogue book already has the same normalized ISBN (the manager entered
     * the purchase manually), reuse it instead of violating libri's unique ISBN
     * keys; otherwise create the real `libri` row from the proposal's metadata.
     * Either way, repoint the club-book to that libro_id and stamp the external
     * row. Returns the new/reused libro_id, or null on failure. On a refuse-to-
     * merge (this club already links another proposal to that book) it returns
     * null and sets $reason='already_linked' so the caller can show a specific
     * message rather than a generic error.
     */
    public function acquireExternalBook(int $clubBookId, ?string &$reason = null): ?int
    {
        $reason = null;
        $this->db->begin_transaction();
        try {
            $row = $this->row(
                'SELECT cb.club_id, cb.external_book_id, ext.titolo, ext.autori, ext.isbn, ext.anno, ext.editore, ext.copertina_url
                   FROM bookclub_books cb
                   JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
                  WHERE cb.id = ? AND cb.external_book_id IS NOT NULL
                  FOR UPDATE',
                'i',
                [$clubBookId]
            );
            if ($row === null || trim((string) $row['titolo']) === '') {
                $this->db->rollback();
                return null;
            }
            $extId  = (int) $row['external_book_id'];
            $titolo = (string) $row['titolo'];
            $anno   = ($row['anno'] !== null && $row['anno'] !== '') ? (int) $row['anno'] : null;
            [$isbn13, $isbn10] = $this->normalizedIsbnParts(
                $row['isbn'] !== null ? (string) $row['isbn'] : null
            );
            $cover  = ($row['copertina_url'] !== null && $row['copertina_url'] !== '') ? substr((string) $row['copertina_url'], 0, 255) : null;
            // If the manager already entered the purchase in Pinakes, reuse the
            // active ISBN match instead of violating libri's unique ISBN keys.
            $existingId = $this->activeCatalogueBookIdByIsbn($isbn13, $isbn10);

            if ($existingId !== null) {
                // Link to the existing catalogue row: it already has its copies,
                // authors and publisher, so create nothing new.
                $libroId = $existingId;
            } else {
                // The variant derived from the proposal's ISBN can belong to an
                // archived book (one deleted before ISBNs were cleared on
                // delete). Never link or revive it, and never let the unique
                // key fail the acquisition: store only the proposal's own form.
                [$isbn13, $isbn10] = $this->withoutArchivedDerivedIsbn((string) ($row['isbn'] ?? ''), $isbn13, $isbn10);
                $libroId = $this->createCatalogueBookFromExternal($row, $titolo, $anno, $isbn13, $isbn10, $cover);
            }

            if (!$this->linkExternalBookToCatalogue((int) $row['club_id'], $clubBookId, $extId, $libroId)) {
                // Refuse-to-merge: this club already has another proposal linked
                // to the same catalogue book. Not a retryable failure — signal
                // the specific reason so the caller can tell the manager instead
                // of showing a generic error.
                $reason = 'already_linked';
                $this->db->rollback();
                return null;
            }

            $this->db->commit();
            ContentCache::booksChanged();
            return $libroId;
        } catch (\Throwable $e) {
            $this->db->rollback();
            SecureLogger::error('[BookClub] external acquisition rolled back: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Create the real `libri` row (+ publisher, authors, search index, one
     * physical copy) for an acquired external proposal. Runs INSIDE
     * acquireExternalBook's transaction — it never commits/rolls back — and
     * throws on any failure so the caller's catch rolls the whole acquisition
     * back. Extracted from acquireExternalBook to keep its complexity in check.
     *
     * @param array<string, mixed> $row the joined bookclub_books + external row
     */
    private function createCatalogueBookFromExternal(
        array $row,
        string $titolo,
        ?int $anno,
        ?string $isbn13,
        ?string $isbn10,
        ?string $cover
    ): int {
        $publisherId = $this->findOrCreatePublisher(isset($row['editore']) ? (string) $row['editore'] : null);

        // This method promotes an external club title INTO the catalogue, so
        // the row is born catalogued and carries the stamp. The fragments are
        // raw SQL (NOW(), no placeholder), so the bind type strings below are
        // unaffected. See BookVisibility::catalogueBirth().
        [$cataloguedCol, $cataloguedVal] = \App\Support\BookVisibility::catalogueBirth($this->db);

        // Only `titolo` is mandatory in `libri`; everything else is optional.
        $inserted = $publisherId !== null
            ? $this->exec(
                "INSERT INTO libri (titolo, anno_pubblicazione, isbn13, isbn10, copertina_url, editore_id{$cataloguedCol}) VALUES (?, ?, ?, ?, ?, ?{$cataloguedVal})",
                'sisssi',
                [$titolo, $anno, $isbn13, $isbn10, $cover, $publisherId]
            )
            : $this->exec(
                "INSERT INTO libri (titolo, anno_pubblicazione, isbn13, isbn10, copertina_url{$cataloguedCol}) VALUES (?, ?, ?, ?, ?{$cataloguedVal})",
                'sisss',
                [$titolo, $anno, $isbn13, $isbn10, $cover]
            );
        if (!$inserted) {
            throw new \RuntimeException('catalog insert failed');
        }
        $libroId = (int) $this->db->insert_id;
        $this->attachExternalAuthors($libroId, isset($row['autori']) ? (string) $row['autori'] : null);
        $this->attachPrimaryPublisher($libroId, $publisherId);
        SearchIndexBuilder::rebuild($this->db, $libroId);

        // Give the acquired book one physical copy, matching how the normal
        // catalogue-creation flow (LibriController) seeds copies. `libri`
        // defaults copie_totali/copie_disponibili to 1, so WITHOUT a matching
        // `copie` row the book would claim one available copy but have none
        // to lend — and the per-copy features (labels, loan/return by code)
        // would find nothing. Inventory number LIB-{id}, same as a single
        // manually-created copy; the whole thing is inside this transaction.
        if (!$this->exec(
            "INSERT INTO copie (libro_id, numero_inventario, stato) VALUES (?, ?, 'disponibile')",
            'is',
            [$libroId, 'LIB-' . $libroId]
        )) {
            throw new \RuntimeException('catalog copy creation failed');
        }

        if (!(new \App\Support\DataIntegrity($this->db))->recalculateBookAvailability($libroId, insideTransaction: true)) {
            throw new \RuntimeException('catalog availability derivation failed');
        }

        return $libroId;
    }

    public function changeBookState(int $clubBookId, string $fromState, string $toState, ?int $changedBy): bool
    {
        $ok = $this->exec('UPDATE bookclub_books SET state = ? WHERE id = ?', 'si', [$toState, $clubBookId]);
        if ($ok) {
            $this->exec(
                'INSERT INTO bookclub_book_state_log (club_book_id, from_state, to_state, changed_by) VALUES (?, ?, ?, ?)',
                'issi',
                [$clubBookId, $fromState, $toState, $changedBy]
            );
            if (function_exists('do_action')) {
                do_action('bookclub.book.state_changed', $clubBookId, $fromState, $toState);
            }
        }
        return $ok;
    }

    public function setBookReadingDates(int $clubBookId, ?string $starts, ?string $ends): bool
    {
        return $this->exec(
            'UPDATE bookclub_books SET reading_starts = ?, reading_ends = ? WHERE id = ?',
            'ssi',
            [$starts, $ends, $clubBookId]
        );
    }

    /**
     * Catalog autocomplete for the proposal form.
     *
     * @return list<array<string, mixed>>
     */
    public function searchCatalog(string $q, int $limit = 10): array
    {
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        return $this->rows(
            "SELECT l.id, l.titolo, l.numero_serie, l.anno_pubblicazione, l.copertina_url,
                    (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::DISPLAY_SQL_A . " SEPARATOR ', ')
                       FROM libri_autori la JOIN autori a ON a.id = la.autore_id
                      WHERE la.libro_id = l.id
                        AND la.ruolo IN ('principale', 'co-autore')) AS autori
               FROM libri l
              WHERE l.deleted_at IS NULL
                AND (l.titolo LIKE ? OR l.isbn13 LIKE ? OR l.isbn10 LIKE ? OR " . \App\Support\SharedIsbn::column($this->db) . " LIKE ?)
              ORDER BY l.titolo ASC
              LIMIT ?",
            'ssssi',
            [$like, $like, $like, $like, max(1, min(25, $limit))]
        );
    }

    /** @return list<int> club_book ids that are options of a still-open poll */
    public function bookIdsInOpenPolls(int $clubId): array
    {
        $rows = $this->rows(
            "SELECT DISTINCT o.club_book_id
               FROM bookclub_poll_options o
               JOIN bookclub_polls p ON p.id = o.poll_id
              WHERE p.club_id = ? AND p.status = 'open'",
            'i',
            [$clubId]
        );
        return array_map(static fn(array $r): int => (int) $r['club_book_id'], $rows);
    }

    /**
     * Books allowed into a NEW poll: their state must be the entry state or
     * carry the `votable` flag (so books already in voting, currently being
     * read or archived stay out), and they must not be options of another
     * open poll — double-booking corrupts the post-close transitions.
     *
     * @param array<string, mixed> $club hydrated club row
     * @param list<array<string, mixed>> $books rows from clubBooks()
     * @return list<array<string, mixed>>
     */
    public function pollEligibleBooks(array $club, array $books): array
    {
        $states = $this->workflowStates($club);
        $allowedStates = [self::entryStateKey($states) => true];
        foreach ($states as $state) {
            if (!empty($state['flags']['votable'])) {
                $allowedStates[$state['key']] = true;
            }
        }
        $inOpenPoll = array_flip($this->bookIdsInOpenPolls((int) $club['id']));
        return array_values(array_filter(
            $books,
            static fn(array $b): bool =>
                isset($allowedStates[(string) $b['state']]) && !isset($inOpenPoll[(int) $b['id']])
        ));
    }

    /** @return array<string, mixed>|null */
    public function searchCatalogById(int $libroId): ?array
    {
        return $this->row('SELECT id, titolo FROM libri WHERE id = ? AND deleted_at IS NULL', 'i', [$libroId]);
    }

    public function deleteClubBook(int $clubBookId): bool
    {
        $this->db->begin_transaction();
        try {
            // Serialize removal with acquireExternalBook(), which locks the same
            // club-book row before repointing an external proposal to `libri`.
            $row = $this->row(
                'SELECT external_book_id FROM bookclub_books WHERE id = ? FOR UPDATE',
                'i',
                [$clubBookId]
            );
            if ($row === null) {
                $this->db->rollback();
                return false;
            }

            $externalId = (int) ($row['external_book_id'] ?? 0);
            if ($this->execAffected('DELETE FROM bookclub_books WHERE id = ?', 'i', [$clubBookId]) !== 1) {
                throw new \RuntimeException('club-book delete failed');
            }
            if ($externalId > 0 && $this->execAffected(
                'DELETE FROM bookclub_external_books WHERE id = ? AND acquired_libro_id IS NULL',
                'i',
                [$externalId]
            ) !== 1) {
                throw new \RuntimeException('external-book cleanup failed');
            }

            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->db->rollback();
            SecureLogger::error('[BookClub] club-book removal rolled back: ' . $e->getMessage());
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Polls
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function poll(int $pollId): ?array
    {
        return $this->row(
            "SELECT *,
                    (status = 'open' AND closes_at IS NOT NULL AND closes_at <= NOW()) AS deadline_passed
               FROM bookclub_polls WHERE id = ?",
            'i',
            [$pollId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function clubPolls(int $clubId): array
    {
        return $this->rows(
            "SELECT p.*,
                    (SELECT COUNT(DISTINCT v.user_id) FROM bookclub_votes v WHERE v.poll_id = p.id) AS voter_count,
                    (p.status = 'open' AND p.closes_at IS NOT NULL AND p.closes_at <= NOW()) AS deadline_passed
               FROM bookclub_polls p
              WHERE p.club_id = ?
              ORDER BY FIELD(p.status,'open','closed'), p.created_at DESC",
            'i',
            [$clubId]
        );
    }

    /**
     * Proposals still in the workflow entry state that never won a closed poll.
     * This includes both recorded poll losers and older/pre-Pinakes proposals
     * entered without a synthetic poll. Open-poll books are normally in the
     * voting state and therefore stay out until their poll closes.
     *
     * @return list<array<string, mixed>>
     */
    public function neverChosenProposals(int $clubId, string $entryState): array
    {
        return $this->rows(
            "SELECT cb.id AS club_book_id,
                    cb.state,
                    cb.created_at AS proposed_at,
                    COALESCE(l.titolo, ext.titolo) AS titolo,
                    COALESCE(l.copertina_url, ext.copertina_url) AS copertina_url,
                    (cb.external_book_id IS NOT NULL) AS is_external,
                    cb.libro_id,
                    COALESCE(
                        (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::DISPLAY_SQL_A . " SEPARATOR ', ')
                           FROM libri_autori la JOIN autori a ON a.id = la.autore_id
                          WHERE la.libro_id = l.id
                            AND la.ruolo IN ('principale', 'co-autore')),
                        ext.autori
                    ) AS autori,
                    COUNT(DISTINCT p.id) AS times_in_poll,
                    MAX(COALESCE(p.closed_at, p.closes_at, p.created_at)) AS last_poll_at
               FROM bookclub_books cb
               LEFT JOIN bookclub_poll_options o ON o.club_book_id = cb.id
               LEFT JOIN bookclub_polls p ON p.id = o.poll_id AND p.club_id = ? AND p.status = 'closed'
               LEFT JOIN libri l ON l.id = cb.libro_id AND l.deleted_at IS NULL
               LEFT JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
              WHERE cb.club_id = ?
                AND cb.state = ?
                AND (l.id IS NOT NULL OR cb.external_book_id IS NOT NULL)
                AND cb.id NOT IN (
                    SELECT winner_club_book_id
                      FROM bookclub_polls
                     WHERE club_id = ? AND status = 'closed' AND winner_club_book_id IS NOT NULL
                    )
              GROUP BY cb.id, cb.state, cb.created_at, titolo, copertina_url, is_external, cb.libro_id, autori
              ORDER BY COALESCE(
                    MAX(COALESCE(p.closed_at, p.closes_at, p.created_at)),
                    cb.created_at
              ) DESC",
            'iisi',
            [$clubId, $clubId, $entryState, $clubId]
        );
    }

    /**
     * Options with book info and aggregated score.
     *
     * @return list<array<string, mixed>>
     */
    public function pollOptions(int $pollId): array
    {
        return $this->rows(
            "SELECT o.id, o.club_book_id, cb.state, cb.created_at AS proposed_at,
                    COALESCE(l.titolo, ext.titolo) AS titolo,
                    COALESCE(l.copertina_url, ext.copertina_url) AS copertina_url,
                    COALESCE(
                        (SELECT GROUP_CONCAT(" . \App\Support\AuthorName::DISPLAY_SQL_A . " SEPARATOR ', ')
                           FROM libri_autori la JOIN autori a ON a.id = la.autore_id
                          WHERE la.libro_id = l.id
                            AND la.ruolo IN ('principale', 'co-autore')),
                        ext.autori
                    ) AS autori,
                    (cb.external_book_id IS NOT NULL) AS is_external,
                    ext.isbn AS external_isbn,
                    COALESCE(SUM(v.value), 0) AS score,
                    COUNT(v.id) AS vote_count
               FROM bookclub_poll_options o
               JOIN bookclub_books cb ON cb.id = o.club_book_id
               LEFT JOIN libri l ON l.id = cb.libro_id AND l.deleted_at IS NULL
               LEFT JOIN bookclub_external_books ext ON ext.id = cb.external_book_id
               LEFT JOIN bookclub_votes v ON v.option_id = o.id
              WHERE o.poll_id = ?
                AND (l.id IS NOT NULL OR cb.external_book_id IS NOT NULL)
              GROUP BY o.id, o.club_book_id, cb.state, cb.created_at, l.titolo, l.copertina_url, l.id,
                       ext.titolo, ext.copertina_url, ext.autori, cb.external_book_id, ext.isbn
              ORDER BY score DESC, cb.created_at ASC, o.id ASC",
            'i',
            [$pollId]
        );
    }

    public function createPoll(int $clubId, string $title, string $description, string $mode, int $votesPerMember, string $anonymity, ?string $closesAt, int $createdBy): ?int
    {
        $ok = $this->exec(
            'INSERT INTO bookclub_polls (club_id, title, description, mode, votes_per_member, anonymity, closes_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            'isssissi',
            [$clubId, $title, $description, $mode, $votesPerMember, $anonymity, $closesAt, $createdBy]
        );
        return $ok ? (int) $this->db->insert_id : null;
    }

    public function addPollOption(int $pollId, int $clubBookId): bool
    {
        return $this->exec(
            'INSERT IGNORE INTO bookclub_poll_options (poll_id, club_book_id) VALUES (?, ?)',
            'ii',
            [$pollId, $clubBookId]
        );
    }

    /** @return list<int> option ids the user already voted for */
    public function userVotes(int $pollId, int $userId): array
    {
        $rows = $this->rows('SELECT option_id FROM bookclub_votes WHERE poll_id = ? AND user_id = ?', 'ii', [$pollId, $userId]);
        return array_map(static fn(array $r): int => (int) $r['option_id'], $rows);
    }

    public function clearUserVotes(int $pollId, int $userId): bool
    {
        return $this->exec('DELETE FROM bookclub_votes WHERE poll_id = ? AND user_id = ?', 'ii', [$pollId, $userId]);
    }

    public function castVote(int $pollId, int $optionId, int $userId, float $value = 1.0): bool
    {
        return $this->exec(
            'INSERT INTO bookclub_votes (poll_id, option_id, user_id, value) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value)',
            'iiid',
            [$pollId, $optionId, $userId, $value]
        );
    }

    /**
     * Voters per option — only exposed for public polls.
     *
     * @return array<int, list<string>> option_id → display names
     */
    public function pollVoters(int $pollId): array
    {
        $rows = $this->rows(
            'SELECT v.option_id, u.nome, u.cognome
               FROM bookclub_votes v JOIN utenti u ON u.id = v.user_id
              WHERE v.poll_id = ?
              ORDER BY u.cognome, u.nome',
            'i',
            [$pollId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['option_id']][] = trim((string) $row['nome'] . ' ' . (string) $row['cognome']);
        }
        return $out;
    }

    public function closePoll(int $pollId, ?int $winnerClubBookId): bool
    {
        // Idempotency guard: return true ONLY when this call actually flipped the
        // row open → closed. exec() returns true even when the WHERE status='open'
        // clause matches nothing, so two concurrent resolvePoll() readers could both
        // pass the `if (!closePoll(...))` gate and double-run transitionBooks() + the
        // poll.closed hook. Checking affected_rows makes the loser see false → 'noop'.
        $stmt = $this->db->prepare(
            "UPDATE bookclub_polls SET status = 'closed', closed_at = NOW(), winner_club_book_id = ? WHERE id = ? AND status = 'open'"
        );
        if ($stmt === false) {
            SecureLogger::error('[BookClub] closePoll prepare failed: ' . $this->db->error);
            return false;
        }
        $stmt->bind_param('ii', $winnerClubBookId, $pollId);
        if (!$stmt->execute()) {
            SecureLogger::error('[BookClub] closePoll execute failed: ' . $stmt->error);
            $stmt->close();
            return false;
        }
        $affected = $stmt->affected_rows;
        $stmt->close();
        return $affected > 0;
    }

    /** @return list<array<string, mixed>> */
    public function expiredOpenPolls(): array
    {
        return $this->rows(
            "SELECT * FROM bookclub_polls WHERE status = 'open' AND closes_at IS NOT NULL AND closes_at <= NOW()"
        );
    }

    /**
     * Use the database clock for deadline checks. PHP and MySQL may run in
     * different timezones on shared hosting, while closes_at is persisted and
     * compared consistently by MySQL throughout the maintenance path.
     */
    public function pollDeadlinePassed(int $pollId): bool
    {
        return $this->row(
            "SELECT id FROM bookclub_polls
              WHERE id = ? AND closes_at IS NOT NULL AND closes_at <= NOW()
              LIMIT 1",
            'i',
            [$pollId]
        ) !== null;
    }

    // ------------------------------------------------------------------
    // Meetings
    // ------------------------------------------------------------------

    private function meetingSelect(): string { return "SELECT mt.*, COALESCE(l.titolo, ext.titolo) AS book_title,
                       (SELECT COUNT(*) FROM bookclub_meeting_rsvps r WHERE r.meeting_id = mt.id AND r.response = 'yes') AS yes_count,
                       (SELECT COUNT(*) FROM bookclub_meeting_rsvps r WHERE r.meeting_id = mt.id AND r.response = 'maybe') AS maybe_count
                  FROM bookclub_meetings mt
                  LEFT JOIN bookclub_books cb ON cb.id = mt.club_book_id
                  LEFT JOIN libri l ON l.id = cb.libro_id AND l.deleted_at IS NULL
                  LEFT JOIN bookclub_external_books ext ON ext.id = cb.external_book_id"; }

    /** @return list<array<string, mixed>> */
    public function clubMeetings(int $clubId): array
    {
        return $this->rows(
            $this->meetingSelect() . ' WHERE mt.club_id = ? ORDER BY mt.starts_at DESC',
            'i',
            [$clubId]
        );
    }

    /** @return array<string, mixed>|null */
    public function meeting(int $meetingId): ?array
    {
        return $this->row($this->meetingSelect() . ' WHERE mt.id = ?', 'i', [$meetingId]);
    }

    /** @return array<string, mixed>|null */
    public function nextMeeting(int $clubId): ?array
    {
        return $this->row(
            $this->meetingSelect() . " WHERE mt.club_id = ? AND mt.status = 'scheduled' AND mt.starts_at >= NOW()
              ORDER BY mt.starts_at ASC LIMIT 1",
            'i',
            [$clubId]
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createMeeting(int $clubId, array $data, int $createdBy): ?int
    {
        $ok = $this->exec(
            'INSERT INTO bookclub_meetings (club_id, club_book_id, title, agenda, starts_at, ends_at, kind, location, video_url, seats, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iisssssssii',
            [
                $clubId,
                $data['club_book_id'] !== null ? (int) $data['club_book_id'] : null,
                (string) $data['title'],
                (string) ($data['agenda'] ?? ''),
                (string) $data['starts_at'],
                $data['ends_at'] !== null ? (string) $data['ends_at'] : null,
                (string) ($data['kind'] ?? 'in_person'),
                (string) ($data['location'] ?? ''),
                (string) ($data['video_url'] ?? ''),
                $data['seats'] !== null ? (int) $data['seats'] : null,
                $createdBy,
            ]
        );
        return $ok ? (int) $this->db->insert_id : null;
    }

    /**
     * Update an existing meeting's editable fields. Scoped by club_id so a
     * crafted meetingId from another club can never be edited through a club's
     * own form. Status/minutes have their own setters and are not touched here.
     *
     * @param array<string, mixed> $data
     */
    public function updateMeeting(int $meetingId, int $clubId, array $data): bool
    {
        return $this->exec(
            'UPDATE bookclub_meetings
                SET club_book_id = ?, title = ?, agenda = ?, starts_at = ?, ends_at = ?,
                    kind = ?, location = ?, video_url = ?, seats = ?
              WHERE id = ? AND club_id = ?',
            'isssssssiii',
            [
                $data['club_book_id'] !== null ? (int) $data['club_book_id'] : null,
                (string) $data['title'],
                (string) ($data['agenda'] ?? ''),
                (string) $data['starts_at'],
                $data['ends_at'] !== null ? (string) $data['ends_at'] : null,
                (string) ($data['kind'] ?? 'in_person'),
                (string) ($data['location'] ?? ''),
                (string) ($data['video_url'] ?? ''),
                $data['seats'] !== null ? (int) $data['seats'] : null,
                $meetingId,
                $clubId,
            ]
        );
    }

    public function setMeetingStatus(int $meetingId, string $status): bool
    {
        return $this->exec('UPDATE bookclub_meetings SET status = ? WHERE id = ?', 'si', [$status, $meetingId]);
    }

    public function setMeetingMinutes(int $meetingId, string $minutes): bool
    {
        return $this->exec('UPDATE bookclub_meetings SET minutes = ? WHERE id = ?', 'si', [$minutes, $meetingId]);
    }

    /** @return array<string, mixed>|null */
    public function userRsvp(int $meetingId, int $userId): ?array
    {
        return $this->row('SELECT * FROM bookclub_meeting_rsvps WHERE meeting_id = ? AND user_id = ?', 'ii', [$meetingId, $userId]);
    }

    public function setRsvp(int $meetingId, int $userId, string $response): bool
    {
        return $this->exec(
            'INSERT INTO bookclub_meeting_rsvps (meeting_id, user_id, response) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE response = VALUES(response)',
            'iis',
            [$meetingId, $userId, $response]
        );
    }

    /** @return list<array<string, mixed>> meetings needing a reminder (starting within $hours, not yet reminded) */
    public function meetingsNeedingReminder(int $hours = 24): array
    {
        return $this->rows(
            "SELECT mt.* FROM bookclub_meetings mt
              WHERE mt.status = 'scheduled' AND mt.reminder_sent_at IS NULL
                AND mt.starts_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL ? HOUR)",
            'i',
            [$hours]
        );
    }

    public function markReminderSent(int $meetingId): bool
    {
        return $this->exec('UPDATE bookclub_meetings SET reminder_sent_at = NOW() WHERE id = ?', 'i', [$meetingId]);
    }

    /** @return list<array<string, mixed>> active members with email + locale */
    public function activeMemberEmails(int $clubId): array
    {
        return $this->rows(
            "SELECT u.id, u.nome, u.cognome, u.email, u.locale
               FROM bookclub_members m JOIN utenti u ON u.id = m.user_id
              WHERE m.club_id = ? AND m.status = 'active' AND u.email IS NOT NULL AND u.email <> ''",
            'i',
            [$clubId]
        );
    }

    /**
     * Active owner/moderator members with a usable email — the people who
     * moderate THIS club. Notified alongside the Pinakes admins so a club
     * owner who isn't a Pinakes admin still hears about join requests/proposals.
     *
     * @return list<array<string, mixed>>
     */
    public function clubManagerEmails(int $clubId): array
    {
        return $this->rows(
            "SELECT u.nome, u.cognome, u.email, u.locale
               FROM bookclub_members m
               JOIN bookclub_roles r ON r.id = m.role_id
               JOIN utenti u ON u.id = m.user_id
              WHERE m.club_id = ? AND m.status = 'active'
                AND r.slug IN ('owner','moderator')
                AND u.email IS NOT NULL AND u.email <> ''",
            'i',
            [$clubId]
        );
    }

    // ------------------------------------------------------------------
    // Dashboard
    // ------------------------------------------------------------------

    /**
     * Per-club snapshot for /my/book-clubs: current books (states flagged
     * `current`), next meeting, open polls.
     *
     * @param array<string, mixed> $club
     * @return array{current_books: list<array<string, mixed>>, next_meeting: array<string, mixed>|null, open_polls: list<array<string, mixed>>}
     */
    public function clubSnapshot(array $club): array
    {
        $states = $this->workflowStates($club);
        $currentKeys = [];
        foreach ($states as $state) {
            if (!empty($state['flags']['current'])) {
                $currentKeys[] = $state['key'];
            }
        }
        $currentBooks = [];
        if ($currentKeys !== []) {
            $placeholders = implode(',', array_fill(0, count($currentKeys), '?'));
            $types = 'i' . str_repeat('s', count($currentKeys));
            $currentBooks = $this->rows(
                $this->bookSelect() . " WHERE cb.club_id = ? AND cb.state IN ($placeholders)
                  ORDER BY cb.position ASC, cb.updated_at DESC LIMIT 5",
                $types,
                array_merge([(int) $club['id']], $currentKeys)
            );
        }
        $openPolls = $this->rows(
            "SELECT id, title, closes_at FROM bookclub_polls
              WHERE club_id = ? AND status = 'open'
                AND (closes_at IS NULL OR closes_at > NOW())
              ORDER BY created_at DESC",
            'i',
            [(int) $club['id']]
        );
        return [
            'current_books' => $currentBooks,
            'next_meeting' => $this->nextMeeting((int) $club['id']),
            'open_polls' => $openPolls,
        ];
    }
}
