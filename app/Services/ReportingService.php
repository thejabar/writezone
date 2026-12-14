<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\DomainEvent;
use App\Services\EventStore;
use Core\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * WZ-39 / WZ-38 Stage 7: reporting.
 *
 * A report is what a user says; it is not a moderation decision. Reporting is
 * therefore deliberately narrow: it records that this user reported this subject
 * for this reason, and it refuses to say anything else.
 *
 * The rules the schema and the service enforce together:
 *
 *   - One report per (subject, reporter, reason). The UNIQUE key is what makes
 *     that true, not a SELECT: ten users disagreeing is ten reports, but one
 *     user submitting the same reason twice is one, because a second identical
 *     row tells a moderator nothing the first did not.
 *   - A user cannot report themselves. Reporting your own writ to trigger your
 *     own queue entry is a spam route into the moderation pipeline.
 *   - A subject that does not exist is refused. A polymorphic subject has no
 *     foreign key, so the service - not the schema - is what validates it.
 *   - Restriction is not a reporting concern. Reporting never restricts; that is
 *     ModerationService's action, with its own audit.
 */
final class ReportingService
{
    public const SPAM = 'spam';
    public const HARASSMENT = 'harassment';
    public const MISINFORMATION = 'misinformation';
    public const HATE = 'hate';
    public const VIOLENCE = 'violence';
    public const OTHER = 'other';

    /** @var string[] */
    public const REASONS = [
        self::SPAM,
        self::HARASSMENT,
        self::MISINFORMATION,
        self::HATE,
        self::VIOLENCE,
        self::OTHER,
    ];

    /**
     * Reportable subjects and who owns each. The owner is used for one check
     * only: nobody reports themselves.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private const SUBJECTS = [
        'writ' => ['writs', 'user_id'],
        'comment' => ['comments', 'user_id'],
        'discussion' => ['discussions', 'author_id'],
        'question' => ['questions', 'author_id'],
        'answer' => ['answers', 'author_id'],
        'community' => ['communities', 'owner_id'],
    ];

    /**
     * Record a report. Returns the report id, or the existing one when this user
     * already reported this subject for this reason.
     */
    public static function report(
        string $subjectType,
        int $subjectId,
        int $reporterId,
        string $reason,
        string $detail = ''
    ): ?int {
        self::assertSubject($subjectType);
        self::assertReason($reason);

        $pdo = Connection::getInstance();

        $ownerId = self::ownerId($subjectType, $subjectId);
        if ($ownerId === null) {
            throw new RuntimeException(
                'Reported subject does not exist: ' . $subjectType . ' ' . $subjectId . '.'
            );
        }
        if ($ownerId === $reporterId) {
            throw new InvalidArgumentException('A user cannot report their own content.');
        }

        try {
            $pdo->prepare(
                'INSERT INTO reports
                    (subject_type, subject_id, reporter_id, reason, detail)
                 VALUES
                    (:st, :si, :r, :ra, :d)'
            )->execute([
                ':st' => $subjectType,
                ':si' => $subjectId,
                ':r' => $reporterId,
                ':ra' => $reason,
                ':d' => $detail === '' ? null : substr($detail, 0, 1000),
            ]);
            $id = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            // The unique key is the duplicate protection; the driver error code is
            // a string on this driver, so compare loosely and accept the SQLSTATE.
            $driverCode = (string) ($e->errorInfo[1] ?? '');
            if ($driverCode === '1062' || $e->getCode() === '23000'
                || str_contains($e->getMessage(), 'Duplicate entry')) {
                return self::existingId($subjectType, $subjectId, $reporterId, $reason);
            }
            throw $e;
        }

        self::recordEvent($subjectType, $subjectId, $reporterId, $reason, $id);

        return $id;
    }

    /**
     * How many open reports exist per reason for a subject.
     *
     * @return array<string,int>
     */
    public static function countsFor(string $subjectType, int $subjectId): array
    {
        self::assertSubject($subjectType);
        $stmt = Connection::getInstance()->prepare(
            "SELECT reason, COUNT(*) AS total
             FROM reports
             WHERE subject_type = :t AND subject_id = :i AND status = 'open'
             GROUP BY reason"
        );
        $stmt->execute([':t' => $subjectType, ':i' => $subjectId]);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $counts[(string) $row['reason']] = (int) $row['total'];
        }
        return $counts;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function forSubject(string $subjectType, int $subjectId, int $limit = 50): array
    {
        self::assertSubject($subjectType);
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, reporter_id, reason, detail, status, created_at
             FROM reports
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

    public static function ownerId(string $subjectType, int $subjectId): ?int
    {
        if (! isset(self::SUBJECTS[$subjectType])) {
            return null;
        }
        [$table, $column] = self::SUBJECTS[$subjectType];
        // Both values come from the closed map above, never from user input, so
        // they are safe to inline into the SQL text.
        $sql = sprintf('SELECT %s FROM %s WHERE id = :id LIMIT 1', $column, $table);
        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute([':id' => $subjectId]);
        $id = $stmt->fetchColumn();
        return is_numeric($id) ? (int) $id : null;
    }

    private static function recordEvent(
        string $subjectType,
        int $subjectId,
        int $reporterId,
        string $reason,
        int $reportId
    ): void {
        $ownerId = self::ownerId($subjectType, $subjectId);

        (new EventStore())->record(new DomainEvent(
            DomainEvents::MODERATION_ACTION,
            [
                'event' => 'report.filed',
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'reason' => $reason,
                'report_id' => $reportId,
                'reporter_id' => $reporterId,
            ]
        ), [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'actor_id' => $reporterId,
            // The content owner is told a report was filed about their content,
            // which is the only notification this event produces.
            'recipient_id' => $ownerId,
            'dedupe_key' => 'report:' . $subjectType . ':' . $subjectId . ':' . $reporterId . ':' . $reason,
        ]);
    }

    private static function existingId(
        string $subjectType,
        int $subjectId,
        int $reporterId,
        string $reason
    ): ?int {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id FROM reports
             WHERE subject_type = :t AND subject_id = :i AND reporter_id = :r AND reason = :ra
             LIMIT 1'
        );
        $stmt->execute([
            ':t' => $subjectType, ':i' => $subjectId, ':r' => $reporterId, ':ra' => $reason,
        ]);
        $id = $stmt->fetchColumn();
        return is_numeric($id) ? (int) $id : null;
    }

    private static function assertSubject(string $subjectType): void
    {
        if (! isset(self::SUBJECTS[$subjectType])) {
            throw new InvalidArgumentException('Unsupported report subject: ' . $subjectType . '.');
        }
    }

    private static function assertReason(string $reason): void
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Unsupported report reason: ' . $reason . '.');
        }
    }
}