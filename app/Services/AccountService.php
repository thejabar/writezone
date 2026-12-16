<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use Core\Session\Session;
use PDO;

/**
 * WZ-AZ-20 / WP-13: the account lifecycle boundary (domain A).
 *
 * One service owns every lifecycle transition, so the rules cannot drift
 * between entry points:
 *
 *   - password recovery: an expiring, single-use, hashed token; the request
 *     response is identical whether or not the account exists (no
 *     enumeration); the reset invalidates sessions authenticated before it
 *     via the credentials epoch.
 *   - password change: the current password is verified; other sessions are
 *     invalidated by the same epoch; the actor's own session is re-stamped.
 *   - account closure: the current password is confirmed; the account moves
 *     to the explicit 'closed' state; the session is destroyed; the event is
 *     audited. Closure is one-way for the user: there is no self-service
 *     restoration and no automatic one (D-008).
 *
 * What this service deliberately does NOT do: hard-delete accounts or
 * content. D-008 records that closure preserves content for ownership and
 * audit integrity, and irreversible deletion waits for confirmed retention
 * and legal requirements. No second account table, no second identity
 * provider: the existing users table and the existing session stack are the
 * whole foundation.
 *
 * Tokens are stored hashed (sha256); the plaintext exists only in the
 * delivery message and never in the database, the logs or an audit record.
 */
final class AccountService
{
    public const TOKEN_TTL_SECONDS = 3600;

    public const EVENT_RECOVERY_REQUESTED = 'password_recovery_requested';
    public const EVENT_RECOVERY_COMPLETED = 'password_reset_completed';
    public const EVENT_PASSWORD_CHANGED = 'password_changed';
    public const EVENT_ACCOUNT_CLOSED = 'account_closed';

    /**
     * Issue a recovery token for the account behind the address.
     *
     * The return value tells the caller whether a token was created; callers
     * MUST NOT surface it to the requester - the forgot-password response is
     * deliberately identical either way (account-enumeration protection).
     *
     * @return array{token:string}|null the plaintext token for delivery, or null
     */
    public static function requestPasswordRecovery(string $email): ?array
    {
        $user = self::findByEmail($email);
        if ($user === null || (string) ($user['status'] ?? 'active') !== 'active') {
            // Unknown or closed accounts get no token and no distinguishable
            // signal: the response to the requester is identical.
            return null;
        }

        $token = bin2hex(random_bytes(32)); // 64 hex chars
        $stmt = Connection::getInstance()->prepare(
            'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
             VALUES (:u, :h, (CURRENT_TIMESTAMP + INTERVAL :ttl SECOND))'
        );
        $stmt->execute([
            ':u' => (int) $user['id'],
            ':h' => hash('sha256', $token),
            ':ttl' => self::TOKEN_TTL_SECONDS,
        ]);

        self::audit((int) $user['id'], self::EVENT_RECOVERY_REQUESTED, (int) $user['id']);

        return ['token' => $token];
    }

    /**
     * Complete a recovery: validate the token (expiry, single use), set the
     * new password, stamp the credentials epoch.
     *
     * Every failure mode returns false with no distinguishing detail - an
     * expired token, a used token and an unknown token are the same answer.
     */
    public static function completePasswordRecovery(string $token, string $newPassword): bool
    {
        if (strlen($newPassword) < 8) {
            return false;
        }

        $pdo = Connection::getInstance();

        // Expiry and single-use are decided by the database clock and the row
        // state together, in one statement. A PHP-side comparison of the
        // stored timestamp against PHP's clock would be wrong whenever the
        // two disagree - a real defect this suite caught: on this host the
        // MySQL session clock runs ahead of PHP's, so a just-expired token
        // still read as valid. Unknown, used and expired are one answer:
        // no row.
        $stmt = $pdo->prepare(
            'SELECT id, user_id FROM password_reset_tokens
             WHERE token_hash = :h AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP
             LIMIT 1'
        );
        $stmt->execute([':h' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (! is_array($row)) {
            return false;
        }

        $pdo->beginTransaction();
        try {
            // The claim is conditional and counted: a second concurrent
            // completion of the same token finds used_at already set and the
            // rowCount is 0, so single-use holds under concurrency, not just
            // in sequence.
            $spend = $pdo->prepare(
                'UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND used_at IS NULL'
            );
            $spend->execute([':id' => (int) $row['id']]);
            if ($spend->rowCount() !== 1) {
                $pdo->rollBack();

                return false;
            }

            $update = $pdo->prepare(
                'UPDATE users SET password = :p, credentials_changed_at = CURRENT_TIMESTAMP WHERE id = :u'
            );
            $update->execute([
                ':p' => password_hash($newPassword, PASSWORD_DEFAULT),
                ':u' => (int) $row['user_id'],
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        self::audit((int) $row['user_id'], self::EVENT_RECOVERY_COMPLETED, (int) $row['user_id']);

        return true;
    }

    /**
     * Change the password of a signed-in account. The current password is
     * verified; the credentials epoch invalidates every other session; the
     * caller re-stamps its own session (the controller does that, because the
     * session belongs to the request, not to the service).
     */
    public static function changePassword(int $userId, string $currentPassword, string $newPassword): bool
    {
        if (strlen($newPassword) < 8) {
            return false;
        }

        $user = self::find($userId);
        if ($user === null || (string) ($user['status'] ?? 'active') !== 'active') {
            return false;
        }
        if (! password_verify($currentPassword, (string) $user['password'])) {
            return false;
        }

        Connection::getInstance()->prepare(
            'UPDATE users SET password = :p, credentials_changed_at = CURRENT_TIMESTAMP WHERE id = :u'
        )->execute([
            ':p' => password_hash($newPassword, PASSWORD_DEFAULT),
            ':u' => $userId,
        ]);

        self::audit($userId, self::EVENT_PASSWORD_CHANGED, $userId);

        return true;
    }

    /**
     * Close an account: the explicit lifecycle transition (D-008). The current
     * password is confirmed, the state moves to 'closed', the event is
     * audited, and the caller destroys the session. Content is preserved for
     * ownership and audit integrity; closure is one-way for the user.
     */
    public static function closeAccount(int $userId, string $currentPassword): bool
    {
        $user = self::find($userId);
        if ($user === null) {
            return false;
        }
        if ((string) ($user['status'] ?? 'active') !== 'active') {
            return false; // already closed: one-way, and no re-closure
        }
        if (! password_verify($currentPassword, (string) $user['password'])) {
            return false;
        }

        Connection::getInstance()->prepare(
            "UPDATE users SET status = 'closed', closed_at = CURRENT_TIMESTAMP WHERE id = :u AND status = 'active'"
        )->execute([':u' => $userId]);

        self::audit($userId, self::EVENT_ACCOUNT_CLOSED, $userId);

        return true;
    }

    /**
     * The lifecycle state the middleware and login enforce. A missing row or
     * a missing status column value resolves to 'closed' for enforcement
     * purposes: deny by default.
     */
    public static function statusOf(int $userId): string
    {
        $user = self::find($userId);
        if ($user === null) {
            return 'closed';
        }
        return (string) ($user['status'] ?? 'closed');
    }

    public static function credentialsChangedAt(int $userId): ?string
    {
        $user = self::find($userId);
        if ($user === null || $user['credentials_changed_at'] === null) {
            return null;
        }
        return (string) $user['credentials_changed_at'];
    }

    /**
     * Stamp the current session with the credentials epoch it is
     * authenticated under (WZ-AZ-20 / WP-13).
     *
     * Called by every real login surface right after Auth::login. When the
     * account's epoch later moves (a password reset or change), sessions
     * stamped with the old value are invalid - how recovery invalidates
     * other sessions without a session index this stack does not have. The
     * comparison in AuthMiddleware is of epoch VALUES, never clocks: a
     * wall-clock comparison across the PHP/MySQL boundary is wrong whenever
     * the two disagree (AccountLifecycleRegression caught exactly that
     * defect before this design settled).
     *
     * The stamp lives at the App layer, not inside Core\Authentication\Auth:
     * the core login mechanism stays database-free (the session-security
     * suite exercises it in-process without a database), and a session
     * without the stamp is refused by the middleware - a login path that
     * forgot to stamp fails closed, not open.
     */
    public static function stampSessionEpoch(int $userId): void
    {
        Session::put('auth_epoch', (string) (self::credentialsChangedAt($userId) ?? ''));
    }

    public static function findByEmail(string $email): ?array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, status, password FROM users WHERE email = :e LIMIT 1'
        );
        $stmt->execute([':e' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function find(int $userId): ?array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT id, status, password, credentials_changed_at FROM users WHERE id = :u LIMIT 1'
        );
        $stmt->execute([':u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private static function audit(int $userId, string $event, int $actorId): void
    {
        Connection::getInstance()->prepare(
            'INSERT INTO account_lifecycle_audit (user_id, event, actor_id) VALUES (:u, :e, :a)'
        )->execute([':u' => $userId, ':e' => $event, ':a' => $actorId]);
    }
}