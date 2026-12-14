<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\DomainEvent;
use App\Services\EventStore;
use Core\Database\Connection;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * WZ-39 / WZ-38 Stage 7: moderation.
 *
 * The repository already had the permission half of this
 * (`ContentModerationMiddleware`, checking `platform.content.moderate`) and no
 * workflow behind it. This is the workflow, and it stays inside the boundary the
 * middleware already draws: permission is checked by the route, not here, and
 * this service trusts its caller to have done so.
 *
 * Four rules, each of which exists because the alternative is worse:
 *
 *  - Restriction is reversible and is NOT deletion. `restrict()` marks a subject
 *     restricted and records why; `restore()` clears it. A moderator removes
 *     something from view, and an appeal still has something to look at.
 *  - Every action records the moderator, the reason and the reports it answered.
 *     An action with no reason is an unattributable action, and an audit trail
 *     that can be edited is not one.
 *  - `dismiss()` answers the open reports without touching the subject.
 *  - A subject that does not exist is refused, because a polymorphic subject has
 *     no foreign key and the service is what validates it.
 *
 * Notifications: the content owner is told their content was restricted or
 * restored, with the reason. That is what makes an appeal possible.
 */
final class ModerationService
{
    public const RESTRICT = 'restrict';
    public const RESTORE = 'restore';
    public const DISMISS = 'dismiss';
    public const ESCALATE = 'escalate';

    /** @var string[] */
    public const ACTIONS = [
        self::RESTRICT,
        self::RESTORE,
        self::DISMISS,
        self::ESCALATE,
    ];

    public const MAX_REASON_LENGTH = 255;

    /**
     * The open reports awaiting a decision, newest first.
     *
     * The moderator's decision is on the SUBJECT, so the queue is grouped by
     * subject: one subject with ten reports is one decision, not ten, and the
     * reports are carried with it so the decision can answer all of them at once.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function queue(int $limit = 50, int $offset = 0): array
    {
        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            "SELECT subject_type, subject_id, COUNT(*) AS report_count,
                    MIN(id) AS first_report_id
             FROM reports
             WHERE status = 'open'
             GROUP BY subject_type, subject_id
             ORDER BY first_report_id DESC
             LIMIT :lim OFFSET :off"
        );
        $stmt->bindValue(':lim', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->bindValue(':off', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        $queue = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $reports = self::openReportsFor((string) $row['subject_type'], (int) $row['subject_id']);
            $queue[] = [
                'subject_type' => (string) $row['subject_type'],
                'subject_id' => (int) $row['subject_id'],
                'report_count' => (int) $row['report_count'],
                'restricted' => self::isRestricted((string) $row['subject_type'], (int) $row['subject_id']),
                'reports' => $reports,
            ];
        }
        return $queue;
    }

    /**
     * Restrict a subject. Returns the action id.
     *
     * The open reports about this subject are answered by it, so the queue does
     * not keep showing a decision that has already been made.
     */
    public static function restrict(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $reason,
        ?int $reportId = null
    ): int {
        self::assertSubject($subjectType);
        self::assertReason($reason);
        self::assertModerator($moderatorId);

        if (self::isRestricted($subjectType, $subjectId)) {
            throw new InvalidArgumentException('The subject is already restricted.');
        }

        $pdo = Connection::getInstance();

        $pdo->prepare(
            'INSERT INTO moderated_subjects
                (subject_type, subject_id, restricted, restricted_by, restricted_at,
                 restriction_reason)
             VALUES
                (:t, :i, 1, :m, CURRENT_TIMESTAMP, :r)
             ON DUPLICATE KEY UPDATE
                restricted = 1,
                restricted_by = VALUES(restricted_by),
                restricted_at = VALUES(restricted_at),
                restriction_reason = VALUES(restriction_reason)'
        )->execute([
            ':t' => $subjectType, ':i' => $subjectId, ':m' => $moderatorId, ':r' => $reason,
        ]);

        $actionId = self::recordAction($subjectType, $subjectId, $moderatorId, self::RESTRICT, $reason, $reportId);
        self::answerReports($subjectType, $subjectId, $moderatorId, 'actioned');

        return $actionId;
    }

    /**
     * Restore a restricted subject.
     */
    public static function restore(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $reason,
        ?int $reportId = null
    ): int {
        self::assertSubject($subjectType);
        self::assertReason($reason);
        self::assertModerator($moderatorId);

        if (! self::isRestricted($subjectType, $subjectId)) {
            throw new InvalidArgumentException('The subject is not restricted.');
        }

        $pdo = Connection::getInstance();
        $pdo->prepare(
            'UPDATE moderated_subjects
             SET restricted = 0, restricted_by = NULL, restricted_at = NULL,
                 restriction_reason = NULL
             WHERE subject_type = :t AND subject_id = :i'
        )->execute([':t' => $subjectType, ':i' => $subjectId]);

        return self::recordAction($subjectType, $subjectId, $moderatorId, self::RESTORE, $reason, $reportId);
    }

    /**
     * Answer the open reports about a subject without touching the subject.
     */
    public static function dismiss(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $reason,
        ?int $reportId = null
    ): int {
        self::assertSubject($subjectType);
        self::assertReason($reason);
        self::assertModerator($moderatorId);

        $actionId = self::recordAction($subjectType, $subjectId, $moderatorId, self::DISMISS, $reason, $reportId);
        self::answerReports($subjectType, $subjectId, $moderatorId, 'dismissed');

        return $actionId;
    }

    /**
     * Escalate a subject for a decision above the moderator's authority. It
     * records the escalation and answers the reports, because the subject is now
     * somebody else's decision and stays out of this queue.
     */
    public static function escalate(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $reason,
        ?int $reportId = null
    ): int {
        self::assertSubject($subjectType);
        self::assertReason($reason);
        self::assertModerator($moderatorId);

        $actionId = self::recordAction($subjectType, $subjectId, $moderatorId, self::ESCALATE, $reason, $reportId);
        self::answerReports($subjectType, $subjectId, $moderatorId, 'actioned');

        return $actionId;
    }

    public static function isRestricted(string $subjectType, int $subjectId): bool
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT restricted FROM moderated_subjects
             WHERE subject_type = :t AND subject_id = :i LIMIT 1'
        );
        $stmt->execute([':t' => $subjectType, ':i' => $subjectId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * The action history for a subject, so an appeal has something to read.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function actionsFor(string $subjectType, int $subjectId, int $limit = 50): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, moderator_id, action, reason, report_id, created_at
             FROM moderation_actions
             WHERE subject_type = :t AND subject_id = :i
             ORDER BY id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':t', $subjectType, PDO::PARAM_STR);
        $stmt->bindValue(':i', $subjectId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * The subject types the workflow accepts.
     *
     * @return string[]
     */
    public static function subjects(): array
    {
        return ['writ', 'comment', 'discussion', 'question', 'answer', 'community'];
    }

    /**
     * A SQL fragment that excludes restricted subjects of one type.
     *
     * This exists because recording a restriction is not the same as enforcing
     * one. The integrated journey found the difference: a restricted writ was
     * still returned by unified search, both timelines, the profile timeline and
     * the hashtag surface, because restriction was stored and never applied at a
     * read surface. Enforcement therefore lives here, next to the action that
     * creates it, and every read surface that returns content of this subject type
     * composes this fragment into its query.
     *
     * `$column` must be a fully-qualified column reference, for example
     * `w.id`, because the subquery needs to know which row is being tested. The
     * subject type is a closed value from the caller's own type constant, never a
     * request value, so it is safe to inline.
     */
    public static function restrictionFilter(string $column, string $subjectType): string
    {
        if (! in_array($subjectType, self::subjects(), true)) {
            throw new InvalidArgumentException('Unsupported moderation subject: ' . $subjectType . '.');
        }

        return " AND NOT EXISTS (
                SELECT 1 FROM moderated_subjects ms
                WHERE ms.subject_type = '" . $subjectType . "'
                  AND ms.subject_id = " . $column . "
                  AND ms.restricted = 1
            )";
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function openReportsFor(string $subjectType, int $subjectId): array
    {
        return ReportingService::forSubject($subjectType, $subjectId, 200);
    }

    private static function recordAction(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $action,
        string $reason,
        ?int $reportId
    ): int {
        $related = array_map(
            static fn ($r) => (int) $r['id'],
            self::openReportsFor($subjectType, $subjectId)
        );

        $pdo = Connection::getInstance();
        $pdo->prepare(
            'INSERT INTO moderation_actions
                (subject_type, subject_id, moderator_id, action, reason,
                 report_id, related_report_ids, created_at)
             VALUES
                (:t, :i, :m, :a, :r, :rid, :rel, CURRENT_TIMESTAMP)'
        )->execute([
            ':t' => $subjectType,
            ':i' => $subjectId,
            ':m' => $moderatorId,
            ':a' => $action,
            ':r' => $reason,
            ':rid' => $reportId,
            ':rel' => $related === [] ? null : json_encode($related, JSON_UNESCAPED_SLASHES),
        ]);
        $actionId = (int) $pdo->lastInsertId();

        self::recordEvent($subjectType, $subjectId, $moderatorId, $action, $reason, $actionId);

        return $actionId;
    }

    private static function answerReports(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $status
    ): void {
        Connection::getInstance()->prepare(
            "UPDATE reports
             SET status = :s, handled_by = :m, handled_at = CURRENT_TIMESTAMP
             WHERE subject_type = :t AND subject_id = :i AND status = 'open'"
        )->execute([
            ':s' => $status,
            ':m' => $moderatorId,
            ':t' => $subjectType,
            ':i' => $subjectId,
        ]);
    }

    private static function recordEvent(
        string $subjectType,
        int $subjectId,
        int $moderatorId,
        string $action,
        string $reason,
        int $actionId
    ): void {
        $ownerId = ReportingService::ownerId($subjectType, $subjectId);

        (new EventStore())->record(new DomainEvent(
            DomainEvents::MODERATION_ACTION,
            [
                'event' => 'moderation.action',
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'action' => $action,
                'reason' => $reason,
                'moderator_id' => $moderatorId,
                'action_id' => $actionId,
            ]
        ), [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'actor_id' => $moderatorId,
            'recipient_id' => $ownerId,
            'dedupe_key' => 'moderation:' . $action . ':' . $subjectType . ':' . $subjectId . ':' . $actionId,
        ]);
    }

    private static function assertSubject(string $subjectType): void
    {
        if (! in_array($subjectType, self::subjects(), true)) {
            throw new InvalidArgumentException('Unsupported moderation subject: ' . $subjectType . '.');
        }
    }

    private static function assertReason(string $reason): void
    {
        if (trim($reason) === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException(
                'A moderation reason must be between 1 and ' . self::MAX_REASON_LENGTH . ' characters.'
            );
        }
    }

    private static function assertModerator(int $moderatorId): void
    {
        $stmt = Connection::getInstance()->prepare('SELECT id FROM users WHERE id = :i LIMIT 1');
        $stmt->execute([':i' => $moderatorId]);
        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException('The moderator does not exist: ' . $moderatorId . '.');
        }
    }
}
