<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use PDO;
use RuntimeException;

/**
 * WZ-37 Stage 1: the discussion engine.
 *
 * Visibility is enforced in SQL on every read: a community discussion is only
 * visible to active members of that community, so a leaked route cannot expose it.
 * Ownership is enforced on every mutation.
 */
final class DiscussionService
{
    public const MAX_DEPTH = 6;

    public function create(
        int $authorId,
        string $title,
        string $body,
        ?int $communityId = null,
        ?int $writId = null,
        string $visibility = 'public'
    ): array {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw new RuntimeException('A discussion needs a title and a body.');
        }
        if (!in_array($visibility, ['public', 'community', 'private'], true)) {
            throw new RuntimeException('Unknown visibility.');
        }
        // A community discussion must be visible to the community that owns it.
        if ($communityId !== null && $visibility === 'private') {
            throw new RuntimeException('A community discussion cannot be private.');
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO discussions (public_id, author_id, community_id, writ_id, title, body, visibility)
             VALUES (:p, :a, :c, :w, :t, :b, :v)'
        );
        $stmt->execute([
            ':p' => strtoupper(bin2hex(random_bytes(5))),
            ':a' => $authorId, ':c' => $communityId, ':w' => $writId,
            ':t' => $title, ':b' => $body, ':v' => $visibility,
        ]);

        return ['id' => (int) $pdo->lastInsertId(), 'title' => $title];
    }

    /**
     * Reply to a discussion. A reply to a reply sets parent_id and computes its
     * depth from the parent, so depth cannot be forged by the caller and the
     * traversal cannot exceed MAX_DEPTH.
     */
    public function reply(int $discussionId, int $authorId, string $body, ?int $parentId = null): array
    {
        $body = trim($body);
        if ($body === '') {
            throw new RuntimeException('A reply cannot be empty.');
        }

        $discussion = $this->findVisible($discussionId, $authorId);
        if ($discussion === null) {
            throw new RuntimeException('The discussion is not visible to you.');
        }

        $parentDepth = 0;
        if ($parentId !== null) {
            $parent = $this->findReply($parentId);
            if ($parent === null || (int) $parent['discussion_id'] !== $discussionId) {
                throw new RuntimeException('The parent reply does not belong to this discussion.');
            }
            if ((int) $parent['status'] === 1) {
                throw new RuntimeException('The parent reply has been removed.');
            }
            $parentDepth = (int) $parent['depth'];
            if ($parentDepth + 1 > self::MAX_DEPTH) {
                throw new RuntimeException('The reply thread has reached its maximum depth.');
            }
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO discussion_replies (discussion_id, parent_id, author_id, body, depth)
             VALUES (:d, :p, :a, :b, :dp)'
        );
        $stmt->execute([
            ':d' => $discussionId, ':p' => $parentId, ':a' => $authorId,
            ':b' => $body, ':dp' => $parentDepth + 1,
        ]);
        $replyId = (int) $pdo->lastInsertId();

        $pdo->prepare('UPDATE discussions SET reply_count = reply_count + 1 WHERE id = :d')
            ->execute([':d' => $discussionId]);

        return ['id' => $replyId, 'depth' => $parentDepth + 1];
    }

    /**
     * Visibility-aware retrieval. A community discussion requires active membership
     * in that community; a private one requires authorship.
     */
    public function findVisible(int $discussionId, int $actingUserId): ?array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT d.*, u.handle, u.display_name FROM discussions d
             INNER JOIN users u ON u.id = d.author_id
             WHERE d.id = :d AND d.status <> 'removed'
                AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'discussion' AND ms.subject_id = d.id
                      AND ms.restricted = 1
                )
               AND (
                   d.visibility = 'public'
                   OR (d.visibility = 'community' AND d.community_id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active'))
                   OR (d.visibility = 'private' AND d.author_id = :u2)
               )"
        );
        $stmt->execute([':d' => $discussionId, ':u' => $actingUserId, ':u2' => $actingUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function replies(int $discussionId, int $actingUserId, int $limit = 50, int $offset = 0): array
    {
        $discussion = $this->findVisible($discussionId, $actingUserId);
        if ($discussion === null) {
            throw new RuntimeException('The discussion is not visible to you.');
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT r.id, r.parent_id, r.depth, r.body, r.created_at, u.handle, u.display_name
             FROM discussion_replies r
             INNER JOIN users u ON u.id = r.author_id
             WHERE r.discussion_id = :d AND r.status = 'visible'
             ORDER BY r.created_at ASC, r.id ASC
             LIMIT :lim OFFSET :off"
        );
        $stmt->bindValue(':d', $discussionId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function listVisible(int $actingUserId, ?int $communityId, int $limit = 20, int $offset = 0): array
    {
        $pdo = Connection::getInstance();
        $sql = "SELECT d.*, u.handle, u.display_name FROM discussions d
                INNER JOIN users u ON u.id = d.author_id
                WHERE d.status = 'open'
                AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'discussion' AND ms.subject_id = d.id
                      AND ms.restricted = 1
                )
                  AND (
                    d.visibility = 'public'
                    OR (d.visibility = 'community' AND d.community_id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active'))
                    OR d.author_id = :u2
                  )";
        $params = [':u' => $actingUserId, ':u2' => $actingUserId];
        if ($communityId !== null) {
            $sql .= ' AND d.community_id = :c';
            $params[':c'] = $communityId;
        }
        $sql .= ' ORDER BY d.created_at DESC, d.id DESC LIMIT :lim OFFSET :off';
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':u', $actingUserId, PDO::PARAM_INT);
        $stmt->bindValue(':u2', $actingUserId, PDO::PARAM_INT);
        if ($communityId !== null) {
            $stmt->bindValue(':c', $communityId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function edit(int $discussionId, int $authorId, ?string $title, ?string $body): array
    {
        $discussion = $this->findVisible($discussionId, $authorId);
        if ($discussion === null) {
            throw new RuntimeException('The discussion is not visible to you.');
        }
        if ((int) $discussion['author_id'] !== $authorId) {
            throw new RuntimeException('You do not own this discussion.');
        }

        $fields = [];
        $params = [':d' => $discussionId];
        if ($title !== null && trim($title) !== '') {
            $fields[] = 'title = :t';
            $params[':t'] = trim($title);
        }
        if ($body !== null && trim($body) !== '') {
            $fields[] = 'body = :b';
            $params[':b'] = trim($body);
        }
        if ($fields === []) {
            throw new RuntimeException('Nothing to change.');
        }

        $pdo = Connection::getInstance();
        $pdo->prepare('UPDATE discussions SET ' . implode(', ', $fields) . ' WHERE id = :d')
            ->execute($params);

        return ['id' => $discussionId];
    }

    public function archive(int $discussionId, int $authorId): array
    {
        $discussion = $this->findVisible($discussionId, $authorId);
        if ($discussion === null || (int) $discussion['author_id'] !== $authorId) {
            throw new RuntimeException('You do not own this discussion.');
        }
        $pdo = Connection::getInstance();
        $pdo->prepare("UPDATE discussions SET status = 'archived' WHERE id = :d")
            ->execute([':d' => $discussionId]);

        return ['id' => $discussionId, 'status' => 'archived'];
    }

    public function find(int $discussionId): ?array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM discussions WHERE id = :d');
        $stmt->execute([':d' => $discussionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function findReply(int $replyId): ?array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM discussion_replies WHERE id = :r');
        $stmt->execute([':r' => $replyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}