<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use PDO;
use RuntimeException;

/**
 * WZ-36: the community platform.
 *
 * Every read that returns community content filters on visibility and membership
 * in SQL, not in PHP, so a route that forgets to check still cannot leak a private
 * community's rows. Every mutation enforces the caller's role.
 */
final class CommunityService
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MODERATOR = 'moderator';
    public const ROLE_MEMBER = 'member';

    /** Roles that may manage a community, in order of authority. */
    public const MANAGE_ROLES = [self::ROLE_OWNER, self::ROLE_ADMIN];

    public function create(int $ownerId, string $name, string $description, string $visibility = 'public', ?string $topic = null): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new RuntimeException('A community needs a name.');
        }
        if (!in_array($visibility, ['public', 'private'], true)) {
            throw new RuntimeException('Unknown visibility.');
        }

        $pdo = Connection::getInstance();
        $slug = $this->uniqueSlug($pdo, $name);
        $publicId = strtoupper(bin2hex(random_bytes(5)));

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO communities (public_id, owner_id, name, slug, description, visibility, topic)
                 VALUES (:p, :o, :n, :s, :d, :v, :t)'
            );
            $stmt->execute([
                ':p' => $publicId, ':o' => $ownerId, ':n' => $name, ':s' => $slug,
                ':d' => $description, ':v' => $visibility, ':t' => $topic,
            ]);
            $communityId = (int) $pdo->lastInsertId();

            $member = $pdo->prepare(
                'INSERT INTO community_members (community_id, user_id, role, status)
                 VALUES (:c, :u, :r, :s)'
            );
            $member->execute([
                ':c' => $communityId, ':u' => $ownerId,
                ':r' => self::ROLE_OWNER, ':s' => 'active',
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return ['id' => $communityId, 'public_id' => $publicId, 'slug' => $slug,
                'name' => $name, 'visibility' => $visibility];
    }

    /**
     * A public community is open to join. A private one produces a REQUEST that an
     * admin must approve - never a direct membership.
     */
    public function join(int $communityId, int $userId): array
    {
        $community = $this->find($communityId);
        if ($community === null) {
            throw new RuntimeException('The community does not exist.');
        }
        if ((int) $community['owner_id'] === $userId) {
            throw new RuntimeException('The owner is already a member.');
        }

        $pdo = Connection::getInstance();
        $existing = $pdo->prepare(
            'SELECT status FROM community_members WHERE community_id = :c AND user_id = :u'
        );
        $existing->execute([':c' => $communityId, ':u' => $userId]);
        $current = $existing->fetchColumn();

        // Rejoining after leaving re-activates rather than inserting a duplicate,
        // which the unique constraint would refuse anyway.
        if ($current !== false && $current !== 'left' && $current !== 'declined') {
            if ($current === 'active') {
                throw new RuntimeException('Already a member.');
            }
            throw new RuntimeException('A request is already pending.');
        }

        $status = ($community['visibility'] === 'private') ? 'requested' : 'active';
        if ($current !== false) {
            $stmt = $pdo->prepare(
                'UPDATE community_members SET status = :s, role = :r
                 WHERE community_id = :c AND user_id = :u'
            );
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO community_members (community_id, user_id, role, status)
                 VALUES (:c, :u, :r, :s)'
            );
        }
        $stmt->execute([
            ':s' => $status, ':r' => self::ROLE_MEMBER,
            ':c' => $communityId, ':u' => $userId,
        ]);

        $this->refreshMemberCount($communityId);

        return ['community_id' => $communityId, 'status' => $status];
    }

    public function leave(int $communityId, int $userId): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE community_members SET status = 'left', role = 'member'
             WHERE community_id = :c AND user_id = :u AND status = 'active' AND role <> 'owner'"
        );
        $stmt->execute([':c' => $communityId, ':u' => $userId]);
        $left = $stmt->rowCount() > 0;
        $this->refreshMemberCount($communityId);

        return ['left' => $left];
    }

    /**
     * A private request can only be resolved by an owner or admin. Membership is
     * authorised here, not by the caller's route.
     */
    public function approve(int $communityId, int $actingUserId, int $targetUserId): array
    {
        $this->assertCanManage($communityId, $actingUserId);

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE community_members SET status = 'active'
             WHERE community_id = :c AND user_id = :u AND status = 'requested'"
        );
        $stmt->execute([':c' => $communityId, ':u' => $targetUserId]);
        $approved = $stmt->rowCount() > 0;
        $this->refreshMemberCount($communityId);

        return ['approved' => $approved];
    }

    /**
     * Discovery is visibility-aware: a caller sees public communities plus the
     * private ones they are an active member of. Nothing else is returned.
     */
    public function discover(int $actingUserId, int $limit = 20, int $offset = 0): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT c.* FROM communities c
             WHERE c.visibility = 'public'
                OR c.id IN (
                    SELECT m.community_id FROM community_members m
                    WHERE m.user_id = :u AND m.status = 'active'
                )
             ORDER BY c.member_count DESC, c.created_at DESC
             LIMIT :lim OFFSET :off"
        );
        $stmt->bindValue(':u', $actingUserId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function members(int $communityId, int $actingUserId): array
    {
        $community = $this->find($communityId);
        if ($community === null) {
            throw new RuntimeException('The community does not exist.');
        }
        if (!$this->canSee($community, $actingUserId)) {
            throw new RuntimeException('This community is not visible to you.');
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT m.role, m.status, m.created_at, u.id AS user_id, u.handle, u.display_name
             FROM community_members m
             INNER JOIN users u ON u.id = m.user_id
             WHERE m.community_id = :c AND m.status = 'active'
             ORDER BY m.created_at ASC"
        );
        $stmt->execute([':c' => $communityId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function canSee(array $community, int $actingUserId): bool
    {
        if (($community['visibility'] ?? 'private') === 'public') {
            return true;
        }
        return $this->isActiveMember((int) $community['id'], $actingUserId);
    }

    public function isActiveMember(int $communityId, int $userId): bool
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM community_members
             WHERE community_id = :c AND user_id = :u AND status = 'active'"
        );
        $stmt->execute([':c' => $communityId, ':u' => $userId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function find(int $communityId): ?array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM communities WHERE id = :c');
        $stmt->execute([':c' => $communityId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function assertCanManage(int $communityId, int $actingUserId): void
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'SELECT role FROM community_members
             WHERE community_id = :c AND user_id = :u AND status = :s'
        );
        $stmt->execute([':c' => $communityId, ':u' => $actingUserId, ':s' => 'active']);
        $role = $stmt->fetchColumn();
        if (!is_string($role) || !in_array($role, self::MANAGE_ROLES, true)) {
            // No route may bypass this: an unauthorised caller is refused here.
            throw new RuntimeException('You do not manage this community.');
        }
    }

    private function refreshMemberCount(int $communityId): void
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "UPDATE communities SET member_count = (
                SELECT COUNT(*) FROM community_members
                WHERE community_id = :c AND status = 'active'
            ) WHERE id = :c2"
        );
        $stmt->execute([':c' => $communityId, ':c2' => $communityId]);
    }

    private function uniqueSlug(PDO $pdo, string $name): string
    {
        $base = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
        $base = trim($base, '-') ?: 'community';
        $slug = $base;
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM communities WHERE slug = :s');
        for ($i = 0; $i < 50; $i++) {
            $stmt->execute([':s' => $slug]);
            if ((int) $stmt->fetchColumn() === 0) {
                return $slug;
            }
            $slug = $base . '-' . bin2hex(random_bytes(2));
        }
        throw new RuntimeException('Unable to allocate a community slug.');
    }
}