<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\DomainEvent;
use Core\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * WZ-38 Stage 3: reactions on content.
 *
 * One reaction per user per subject, and the rule the schema enforces is
 * exactly that: reacting with the kind you already gave removes it, reacting
 * with a different kind replaces it. A user cannot stack three celebrations on
 * one writ to inflate a count.
 *
 * Adding a reaction records a domain event with the subject's owner as
 * recipient, so Stage 2's notification path can tell the owner they were
 * reacted to. Removing a reaction records nothing: the absence of a reaction is
 * not news, and a removed reaction must not resurrect a notification the
 * recipient has already read.
 */
final class ReactionService
{
    public const WRIT = 'writ';
    public const DISCUSSION = 'discussion';
    public const QUESTION = 'question';
    public const ANSWER = 'answer';

    public const LIKE = 'like';
    public const CELEBRATE = 'celebrate';
    public const CURIOUS = 'curious';

    /** @var string[] */
    public const KINDS = [self::LIKE, self::CELEBRATE, self::CURIOUS];

    /**
     * subject_type => [table, owner column]. An owner has to exist for the
     * notification path, so a subject type that has no owner is not a subject
     * type this service accepts.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private const SUBJECTS = [
        self::WRIT => ['writs', 'user_id'],
        self::DISCUSSION => ['discussions', 'author_id'],
        self::QUESTION => ['questions', 'author_id'],
        self::ANSWER => ['answers', 'author_id'],
    ];

    /**
     * Apply or remove a reaction. Returns the resulting kind, or null when the
     * user's reaction was removed.
     */
    public static function react(
        string $subjectType,
        int $subjectId,
        int $userId,
        string $kind
    ): ?string {
        self::assertSubject($subjectType);
        self::assertKind($kind);

        // A polymorphic subject cannot carry a foreign key, so the service is
        // what refuses a reaction to something that does not exist. Without this
        // check a bad id would leave a permanent orphan row that no count, no
        // notification and no cleanup would ever reach.
        $ownerId = self::ownerId($subjectType, $subjectId);
        if ($ownerId === null) {
            throw new RuntimeException(
                'Reaction subject does not exist: ' . $subjectType . ' ' . $subjectId . '.'
            );
        }

        $pdo = Connection::getInstance();

        // One re-read pass: if a concurrent writer inserted the row between our
        // read and our insert, the unique key refuses our insert and we re-decide
        // on the row that actually exists rather than reporting a state we did
        // not write.
        for ($pass = 0; $pass < 2; $pass++) {
            $existing = self::findRow($pdo, $subjectType, $subjectId, $userId);
            $previousKind = $existing === null ? null : $existing['kind'];

            if ($existing !== null && $existing['kind'] === $kind) {
                // The same reaction again removes it. Idempotent by intent, so a
                // double-submitted form does not leave a stray row.
                self::delete($pdo, $existing['id']);
                return null;
            }

            if ($existing === null) {
                $collision = self::insert($pdo, $subjectType, $subjectId, $userId, $kind);
                if ($collision) {
                    continue;
                }
            } else {
                self::replace($pdo, $existing['id'], $kind);
            }

            self::recordEvent($subjectType, $subjectId, $userId, $kind, $previousKind, $ownerId);
            return $kind;
        }

        // Unreachable in single-writer terms; the loop always returns on the
        // second pass because either the row matches and we delete it, or it
        // does not and we replace what is there.
        return self::userReaction($subjectType, $subjectId, $userId);
    }

    /**
     * @return array<string,int> kind => count, including only kinds that have at
     *         least one reaction
     */
    public static function counts(string $subjectType, int $subjectId): array
    {
        self::assertSubject($subjectType);

        $stmt = Connection::getInstance()->prepare(
            'SELECT kind, COUNT(*) AS total
             FROM reactions
             WHERE subject_type = :t AND subject_id = :i
             GROUP BY kind'
        );
        $stmt->execute([':t' => $subjectType, ':i' => $subjectId]);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $counts[(string) $row['kind']] = (int) $row['total'];
        }
        return $counts;
    }

    /**
     * The kind this user gave the subject, or null when they gave none.
     */
    public static function userReaction(
        string $subjectType,
        int $subjectId,
        int $userId
    ): ?string {
        self::assertSubject($subjectType);

        $row = self::findRow(
            Connection::getInstance(),
            $subjectType,
            $subjectId,
            $userId
        );
        return $row === null ? null : $row['kind'];
    }

    /**
     * @return array<string,int> kind => count, across the subjects this user
     *         reacted to
     */
    public static function countsForUser(int $userId, int $limit = 100): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'SELECT kind, COUNT(*) AS total
             FROM reactions
             WHERE user_id = :u
             GROUP BY kind
             LIMIT :lim'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $counts[(string) $row['kind']] = (int) $row['total'];
        }
        return $counts;
    }

    /**
     * The user who owns the content being reacted to, or null when the subject
     * does not exist.
     */
    public static function ownerId(string $subjectType, int $subjectId): ?int
    {
        self::assertSubject($subjectType);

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
        int $userId,
        string $kind,
        ?string $previousKind,
        int $ownerId
    ): void {
        (new EventStore())->record(new DomainEvent(
            DomainEvents::REACTION_ADDED,
            [
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'kind' => $kind,
                'reactor_id' => $userId,
                'previous_kind' => $previousKind,
            ]
        ), [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'actor_id' => $userId,
            'recipient_id' => $ownerId,
            // One event per (subject, reactor, resulting kind), so a retry of
            // the same reaction cannot produce a second event.
            'dedupe_key' => 'reaction:' . $subjectType . ':' . $subjectId
                . ':' . $userId . ':' . $kind,
        ]);
    }

    /**
     * @return array{id:int,kind:string}|null
     */
    private static function findRow(
        PDO $pdo,
        string $subjectType,
        int $subjectId,
        int $userId
    ): ?array {
        $stmt = $pdo->prepare(
            'SELECT id, kind FROM reactions
             WHERE subject_type = :t AND subject_id = :i AND user_id = :u
             LIMIT 1'
        );
        $stmt->execute([
            ':t' => $subjectType, ':i' => $subjectId, ':u' => $userId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row)) {
            return null;
        }
        return ['id' => (int) $row['id'], 'kind' => (string) $row['kind']];
    }

    /**
     * Insert the first reaction for this user on this subject. Returns true when
     * a concurrent writer won the race and the row already exists.
     */
    private static function insert(
        PDO $pdo,
        string $subjectType,
        int $subjectId,
        int $userId,
        string $kind
    ): bool {
        try {
            $pdo->prepare(
                'INSERT INTO reactions (subject_type, subject_id, user_id, kind)
                 VALUES (:t, :i, :u, :k)'
            )->execute([
                ':t' => $subjectType, ':i' => $subjectId, ':u' => $userId, ':k' => $kind,
            ]);
            return false;
        } catch (PDOException $e) {
            // The driver error code is a string on this driver; compare loosely
            // and accept the SQLSTATE / message as corroboration.
            $driverCode = (string) ($e->errorInfo[1] ?? '');
            if ($driverCode === '1062' || $e->getCode() === '23000'
                || str_contains($e->getMessage(), 'Duplicate entry')) {
                return true;
            }
            throw $e;
        }
    }

    private static function replace(PDO $pdo, int $id, string $kind): void
    {
        $pdo->prepare('UPDATE reactions SET kind = :k WHERE id = :i')
            ->execute([':k' => $kind, ':i' => $id]);
    }

    private static function delete(PDO $pdo, int $id): void
    {
        $pdo->prepare('DELETE FROM reactions WHERE id = :i')
            ->execute([':i' => $id]);
    }

    private static function assertSubject(string $subjectType): void
    {
        if (! isset(self::SUBJECTS[$subjectType])) {
            throw new InvalidArgumentException(
                'Unsupported reaction subject: ' . $subjectType . '.'
            );
        }
    }

    private static function assertKind(string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unsupported reaction kind: ' . $kind . '.');
        }
    }
}