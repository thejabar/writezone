<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Follow;
use Core\Database\Connection;
use PDO;

/**
 * WZ-AZ-29 / batch 6 (BT6-01, WP-17 / T-13): the analytics boundary.
 *
 * The S-domain register gap was precise: "domain_events is a durable, queryable
 * event log with a claim protocol; no analytics surface reads it." This service
 * is that reader. Two reads, each with its own authorisation and privacy
 * posture, both reading the durable event log and the count tables rather than
 * inventing a parallel store:
 *
 *   - creatorMetrics(): the signed-in creator's OWN performance. Owner-scoped by
 *     construction (the caller passes the authenticated user's own id), so it is
 *     privacy-safe by design - a creator sees their own contributions, audience
 *     and activity, never anyone else's. This is the surface the
 *     creator_analytics.enabled switch governs.
 *
 *   - platformMetrics(): aggregate platform health. Counts and event-log
 *     aggregates ONLY - no user-private data crosses this boundary (the privacy
 *     control the register requires: "analytics expose no user-private data
 *     beyond policy"). Role-authorised upstream by the platform.admin.access
 *     permission (the existing `admin` middleware).
 *
 * No duplicate service: there was no analytics service before; this is the one.
 * It composes the existing authoritative count queries (ProfileService, Follow,
 * ReactionService, EventStore) rather than re-deriving visibility rules - the
 * contribution counts already exclude restricted/inaccessible content, so an
 * analytics count can never leak content the viewer may not see.
 */
final class AnalyticsService
{
    /**
     * The signed-in creator's own performance metrics.
     *
     * Every figure is the creator's own: contribution counts (which already
     * exclude restricted and inaccessible content via ProfileService's
     * query-level rules), audience (followers / following), engagement received
     * (reactions and bookmarks on their published writs), and their activity in
     * the durable event log (events they caused, by name - the log read the S
     * register asks for).
     *
     * @return array<string,mixed>
     */
    public static function creatorMetrics(int $userId): array
    {
        $pdo = Connection::getInstance();

        $contributions = ProfileService::contributionCounts($userId);

        // Engagement received on the creator's published writs: reactions and
        // bookmarks, scoped to writs the creator owns. Restricted writs are
        // excluded by the same composition every read surface makes, so an
        // engagement count never references content the creator may not see.
        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM reactions r
                 INNER JOIN writs w ON w.id = r.subject_id
                 WHERE r.subject_type = 'writ' AND w.user_id = :u
                   AND w.status = 'published' AND w.visibility = 'public'
                   AND NOT EXISTS (SELECT 1 FROM moderated_subjects ms
                                   WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id AND ms.restricted = 1)
                ) AS reactions_received,
                (SELECT COUNT(*) FROM bookmarks b
                 INNER JOIN writs w ON w.id = b.writ_id
                 WHERE w.user_id = :u2
                   AND w.status = 'published' AND w.visibility = 'public'
                   AND NOT EXISTS (SELECT 1 FROM moderated_subjects ms
                                   WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id AND ms.restricted = 1)
                ) AS bookmarks_received"
        );
        $stmt->execute([':u' => $userId, ':u2' => $userId]);
        $engagement = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // The creator's activity in the durable event log, by event name. This
        // is the event-log read: counts of events the creator caused, bounded
        // and deterministic. No payload, no recipient data - counts only.
        $eventStmt = $pdo->prepare(
            "SELECT name, COUNT(*) AS total
             FROM domain_events
             WHERE actor_id = :u
             GROUP BY name
             ORDER BY total DESC, name ASC"
        );
        $eventStmt->execute([':u' => $userId]);
        $activity = [];
        foreach ($eventStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $activity[(string) $row['name']] = (int) $row['total'];
        }

        return [
            'contributions' => $contributions,
            'followers' => Follow::followersCount($userId),
            'following' => Follow::followingCount($userId),
            'reactions_received' => (int) ($engagement['reactions_received'] ?? 0),
            'bookmarks_received' => (int) ($engagement['bookmarks_received'] ?? 0),
            'event_activity' => $activity,
            'event_activity_total' => array_sum($activity),
        ];
    }

    /**
     * Aggregate platform health - counts and event-log aggregates only.
     *
     * The privacy control is structural: this method returns counts, never rows
     * of user-private data. The event-log read is the S register's ask (the
     * durable log finally has an analytics reader); the queue-health read
     * composes EventStore::stats() (which is already payload-free by contract).
     *
     * @return array<string,mixed>
     */
    public static function platformMetrics(): array
    {
        $pdo = Connection::getInstance();

        $count = static function (string $sql) use ($pdo): int {
            $stmt = $pdo->query($sql);
            return (int) ($stmt ? $stmt->fetchColumn() : 0);
        };

        // Event-log aggregates by name and status (counts only, no payload).
        $byNameStmt = $pdo->query(
            "SELECT name, COUNT(*) AS total FROM domain_events
             GROUP BY name ORDER BY total DESC, name ASC LIMIT 25"
        );
        $eventsByName = [];
        foreach ($byNameStmt ? ($byNameStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
            $eventsByName[(string) $row['name']] = (int) $row['total'];
        }

        return [
            // Queue health from the durable bus (payload-free by contract).
            'event_queue' => (new EventStore())->stats(),
            // Event-log aggregates (the S register's reader).
            'events_total' => $count('SELECT COUNT(*) FROM domain_events'),
            'events_by_name' => $eventsByName,
            // Platform content counts (public, aggregate - no user-private data).
            'writs_published' => $count("SELECT COUNT(*) FROM writs WHERE status = 'published' AND visibility = 'public'"),
            'users_active' => $count("SELECT COUNT(*) FROM users WHERE status = 'active'"),
            'reactions' => $count('SELECT COUNT(*) FROM reactions'),
            'follows' => $count('SELECT COUNT(*) FROM follows'),
            'comments' => $count('SELECT COUNT(*) FROM comments'),
            'communities' => $count('SELECT COUNT(*) FROM communities'),
            'notifications' => $count('SELECT COUNT(*) FROM notifications'),
        ];
    }

    /**
     * WZ-AZ-29 / batch 6 (BT6-10, carried from BT4-08): community-level
     * aggregates for the community's managers.
     *
     * Authorisation is the community's own boundary - assertCanManage (owner
     * or admin role in the community, via CommunityService). A non-manager
     * never reaches the data: the exception is thrown before any read. The
     * privacy control is structural, as with platformMetrics: community-level
     * counts only - no member-private data crosses the boundary.
     *
     * @return array<string,mixed>
     */
    public static function communityMetrics(int $communityId, int $actingUserId): array
    {
        $community = new CommunityService();
        // The community's own authorisation boundary decides access - the
        // exception is thrown before any read happens.
        $community->assertCanManage($communityId, $actingUserId);

        $pdo = Connection::getInstance();

        $one = static function (string $sql, int $id) use ($pdo): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':c' => $id]);
            return (int) ($stmt->fetchColumn() ?: 0);
        };

        // Event-log read: the community's recorded join events (counts only,
        // no payload).
        $eventStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM domain_events
             WHERE name = 'community.joined' AND subject_type = 'community' AND subject_id = :c"
        );
        $eventStmt->execute([':c' => $communityId]);

        return [
            'members_active' => $one(
                "SELECT COUNT(*) FROM community_members
                 WHERE community_id = :c AND status = 'active'",
                $communityId
            ),
            'requests_pending' => $one(
                "SELECT COUNT(*) FROM community_members
                 WHERE community_id = :c AND status = 'requested'",
                $communityId
            ),
            'discussions' => $one(
                "SELECT COUNT(*) FROM discussions
                 WHERE community_id = :c AND status <> 'removed'
                   AND NOT EXISTS (SELECT 1 FROM moderated_subjects ms
                                   WHERE ms.subject_type = 'discussion' AND ms.subject_id = discussions.id AND ms.restricted = 1)",
                $communityId
            ),
            'questions' => $one(
                "SELECT COUNT(*) FROM questions
                 WHERE community_id = :c AND status <> 'removed'
                   AND NOT EXISTS (SELECT 1 FROM moderated_subjects ms
                                   WHERE ms.subject_type = 'question' AND ms.subject_id = questions.id AND ms.restricted = 1)",
                $communityId
            ),
            'join_events' => (int) ($eventStmt->fetchColumn() ?: 0),
        ];
    }
}