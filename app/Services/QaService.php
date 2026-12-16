<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use PDO;
use RuntimeException;

/**
 * WZ-37 Stage 2: the Q&A engine.
 *
 * Accepted-answer state is enforced in the service and CONSISTENTLY in the schema
 * (one accepted answer per question), and only the question's author may accept -
 * an answer's own author accepting their own answer is refused, because that is
 * self-approval rather than a judgement.
 */
final class QaService
{
    public function ask(
        int $authorId,
        string $title,
        string $body,
        ?int $communityId = null,
        ?int $writId = null,
        ?string $topic = null,
        string $visibility = 'public'
    ): array {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw new RuntimeException('A question needs a title and a body.');
        }
        if (!in_array($visibility, ['public', 'community', 'private'], true)) {
            throw new RuntimeException('Unknown visibility.');
        }
        if ($communityId !== null && $visibility === 'private') {
            throw new RuntimeException('A community question cannot be private.');
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO questions (public_id, author_id, community_id, writ_id, title, body, topic, visibility)
             VALUES (:p, :a, :c, :w, :t, :b, :tp, :v)'
        );
        $stmt->execute([
            ':p' => strtoupper(bin2hex(random_bytes(5))),
            ':a' => $authorId, ':c' => $communityId, ':w' => $writId,
            ':t' => $title, ':b' => $body, ':tp' => $topic === null ? null : trim($topic), ':v' => $visibility,
        ]);

        return ['id' => (int) $pdo->lastInsertId(), 'title' => $title];
    }

    public function answer(int $questionId, int $authorId, string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            throw new RuntimeException('An answer cannot be empty.');
        }
        $question = $this->findVisible($questionId, $authorId, false);
        if ($question === null) {
            throw new RuntimeException('The question is not visible to you.');
        }

        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('INSERT INTO answers (question_id, author_id, body) VALUES (:q, :a, :b)');
        $stmt->execute([':q' => $questionId, ':a' => $authorId, ':b' => $body]);
        $answerId = (int) $pdo->lastInsertId();

        $pdo->prepare('UPDATE questions SET answer_count = answer_count + 1 WHERE id = :q')
            ->execute([':q' => $questionId]);

        return ['id' => $answerId];
    }

    /**
     * Only the question's author may accept, and never their own answer.
     * Accepting replaces any previously accepted answer.
     */
    public function accept(int $questionId, int $actingUserId, int $answerId): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT author_id FROM questions WHERE id = :q');
        $stmt->execute([':q' => $questionId]);
        $questionAuthor = $stmt->fetchColumn();
        if (!is_numeric($questionAuthor) || (int) $questionAuthor !== $actingUserId) {
            throw new RuntimeException('Only the question author may accept an answer.');
        }

        $stmt = $pdo->prepare('SELECT author_id FROM answers WHERE id = :a AND question_id = :q AND status = :s');
        $stmt->execute([':a' => $answerId, ':q' => $questionId, ':s' => 'visible']);
        $answerAuthor = $stmt->fetchColumn();
        if (!is_numeric($answerAuthor)) {
            throw new RuntimeException('That answer does not exist on this question.');
        }
        if ((int) $answerAuthor === $actingUserId) {
            throw new RuntimeException('You cannot accept your own answer.');
        }

        // Exactly one accepted answer per question: the previous one is cleared first, so
        // two concurrent accepts cannot leave two winners. Accepting is idempotent.
        $pdo->prepare('UPDATE answers SET status = :s WHERE question_id = :q AND status = :v')
            ->execute([':s' => 'visible', ':q' => $questionId, ':v' => 'visible']);
        $pdo->prepare('UPDATE questions SET accepted_answer_id = :a, status = :s WHERE id = :q')
            ->execute([':a' => $answerId, ':s' => 'closed', ':q' => $questionId]);

        return ['accepted' => $answerId];
    }

    public function follow(int $questionId, int $userId): void
    {
        $pdo = Connection::getInstance();
        $pdo->prepare('INSERT IGNORE INTO question_followers (question_id, user_id) VALUES (:q, :u)')
            ->execute([':q' => $questionId, ':u' => $userId]);
    }

    /**
     * WZ-AZ-08 / T-16: the author edits an open question.
     *
     * The edit routes existed since WZ-37 with no method behind them - the
     * dangling-route defect. This is the method they point at. The rules:
     *
     *  - the author only: a stranger gets the same refusal as a non-visible
     *    question, so nothing here confirms the question exists;
     *  - open questions only: a closed question is settled, an archived one
     *    retired, a removed one gone - none may be rewritten;
     *  - a restricted question is not editable by its author, because the
     *    restriction hides it from everyone (T-01's convention, asserted by
     *    R11): the remediation path is a moderator's audited restore first;
     *  - the validation mirrors ask(): trimmed, non-empty. Visibility is NOT
     *    editable here - changing it would change who may see existing
     *    answers, which is a separate, deliberate operation if ever built.
     */
    public function update(int $questionId, int $userId, string $title, string $body): array
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw new RuntimeException('A question needs a title and a body.');
        }

        $question = $this->findVisible($questionId, $userId);
        if ($question === null) {
            throw new RuntimeException('The question is not visible to you.');
        }
        if ((int) $question['author_id'] !== $userId) {
            throw new RuntimeException('Only the author can edit a question.');
        }
        if (($question['status'] ?? '') !== 'open') {
            throw new RuntimeException('Only an open question can be edited.');
        }

        $pdo = Connection::getInstance();
        $pdo->prepare('UPDATE questions SET title = :t, body = :b WHERE id = :q')
            ->execute([':t' => $title, ':b' => $body, ':q' => $questionId]);

        return ['id' => $questionId, 'title' => $title];
    }

    public function findVisible(int $questionId, int $actingUserId, bool $includeRemoved = false): ?array
    {
        $pdo = Connection::getInstance();
        $sql = "SELECT q.*, u.handle, u.display_name FROM questions q
                INNER JOIN users u ON u.id = q.author_id
                WHERE q.id = :d
                AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'question' AND ms.subject_id = q.id
                      AND ms.restricted = 1
                )
                  AND (:inc = 1 OR q.status <> 'removed')
                  AND (
                    q.visibility = 'public'
                    OR (q.visibility = 'community' AND q.community_id IN (
                        SELECT m.community_id FROM community_members m
                        WHERE m.user_id = :u AND m.status = 'active'))
                    OR q.author_id = :u2
                  )";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':d' => $questionId, ':u' => $actingUserId, ':u2' => $actingUserId,
            ':inc' => $includeRemoved ? 1 : 0,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function answers(int $questionId, int $actingUserId): array
    {
        $question = $this->findVisible($questionId, $actingUserId);
        if ($question === null) {
            throw new RuntimeException('The question is not visible to you.');
        }
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT a.id, a.body, a.created_at, u.handle, u.display_name
             FROM answers a INNER JOIN users u ON u.id = a.author_id
             WHERE a.question_id = :q AND a.status = 'visible'
             ORDER BY a.created_at ASC, a.id ASC"
        );
        $stmt->execute([':q' => $questionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function unanswered(int $actingUserId, int $limit = 20): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT q.* FROM questions q WHERE q.status = 'open' AND q.answer_count = 0
              AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'question' AND ms.subject_id = q.id
                      AND ms.restricted = 1
                )
                AND (q.visibility = 'public' OR q.author_id = :u)
             ORDER BY q.created_at DESC LIMIT :lim"
        );
        $stmt->bindValue(':u', $actingUserId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function listVisible(int $actingUserId, ?string $topic, ?int $communityId, int $limit = 20): array
    {
        $pdo = Connection::getInstance();
        $sql = "SELECT q.* FROM questions q WHERE q.status <> 'removed'
                AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'question' AND ms.subject_id = q.id
                      AND ms.restricted = 1
                )
                 AND (q.visibility = 'public' OR q.author_id = :u)";
        $params = [':u' => $actingUserId];
        if ($topic !== null) {
            $sql .= ' AND q.topic = :t';
            $params[':t'] = $topic;
        }
        if ($communityId !== null) {
            $sql .= ' AND q.community_id = :c';
            $params[':c'] = $communityId;
        }
        $sql .= ' ORDER BY q.created_at DESC, q.id DESC LIMIT :lim';
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':u', $actingUserId, PDO::PARAM_INT);
        if ($topic !== null) {
            $stmt->bindValue(':t', $topic, PDO::PARAM_STR);
        }
        if ($communityId !== null) {
            $stmt->bindValue(':c', $communityId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}