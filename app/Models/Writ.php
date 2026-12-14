<?php

declare(strict_types=1);

namespace App\Models;

use Core\Database\Connection;
use Core\Database\Model;
use PDO;

class Writ extends Model
{
    protected static string $table = 'writs';

    private static function authorSelect(): string
    {
        return "
            SELECT
                w.*,
                u.handle,
                u.username,
                u.display_name
            FROM writs w
            INNER JOIN users u
                ON u.id = w.user_id
        ";
    }

    /**
     * The public timeline of published writs.
     *
     * WZ-38: this method previously had no WHERE clause at all, so the home feed
     * returned drafts, archived writs, unlisted ones and private ones to every
     * visitor of the site. The status and visibility columns were added by the
     * publishing workflow after this method was written and were never wired in
     * here, which is the same class of defect as the search() visibility gap
     * fixed in WZ-34.
     *
     * WZ-39: a moderated restriction is enforced here too. The integrated journey
     * found a restricted writ still listed on the home feed, because restriction
     * was recorded and never applied at a read surface.
     */
    public static function feed(): array
    {
        $pdo = Connection::getInstance();

        $stmt = $pdo->query(
            self::authorSelect() . "
            WHERE w.status = 'published'
              AND w.visibility = 'public'
              AND NOT EXISTS (
                  SELECT 1 FROM moderated_subjects ms
                  WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                    AND ms.restricted = 1
              )
            ORDER BY w.created_at DESC
            LIMIT 200
        "
        );

        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    /**
     * A user's published public writs.
     *
     * WZ-40: this previously returned everything a user had ever written, so a
     * profile page showed that user's drafts, their archived writs and their
     * private ones to every visitor - the same class of defect as the feed and
     * hashtag visibility gaps, and the reason the profile is another read
     * surface that must enforce the rule. A moderated restriction is enforced
     * here too, for the same reason.
     */
    public static function byUser(
        int $userId
    ): array {

        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            self::authorSelect() . "
            WHERE w.user_id = :user_id
              AND w.status = 'published'
              AND w.visibility = 'public'
              AND NOT EXISTS (
                  SELECT 1 FROM moderated_subjects ms
                  WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                    AND ms.restricted = 1
              )
            ORDER BY w.created_at DESC
        "
        );

        $stmt->execute([
            'user_id' => $userId,
        ]);

        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public static function generatePublicId(): string
    {
        $characters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {

            $code = '';

            for ($i = 0; $i < 7; $i++) {

                $code .= $characters[
                    random_int(
                        0,
                        strlen($characters) - 1
                    )
                ];

            }

        } while (
            static::where(
                'public_id',
                $code
            )
        );

        return $code;
    }

    public static function findWithAuthor(
        int $id
    ): ?object {

        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            self::authorSelect() . "
            WHERE w.id = :id
            LIMIT 1
        "
        );

        $stmt->execute([
            'id' => $id,
        ]);

        return $stmt->fetchObject() ?: null;
    }

    public static function findByPublicId(
        string $publicId
    ): ?object {

        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            self::authorSelect() . "
            WHERE w.public_id = :public_id
            LIMIT 1
        "
        );

        $stmt->execute([
            'public_id' => $publicId,
        ]);

        return $stmt->fetchObject() ?: null;
    }

    public static function belongsToUser(
        int $writId,
        int $userId
    ): bool {

        $writ = static::find($writId);

        return $writ !== null
            && (int) $writ->user_id === $userId;
    }

    public static function belongsToUserByPublicId(
        string $publicId,
        int $userId
    ): bool {

        $writ = static::findByPublicId($publicId);

        return $writ !== null
            && (int) $writ->user_id === $userId;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    public static function search(
        string $query
    ): array {

        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            self::authorSelect() . "
            WHERE w.content LIKE :query ESCAPE '\\\\'
              AND w.status = 'published'
              AND w.visibility = 'public'
              AND NOT EXISTS (
                  SELECT 1 FROM moderated_subjects ms
                  WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                    AND ms.restricted = 1
              )
            ORDER BY w.created_at DESC
            LIMIT 20
        "
        );

        $stmt->execute([
            'query' => '%' . self::escapeLike($query) . '%',
        ]);

        return $stmt->fetchAll(
            PDO::FETCH_OBJ
        );
    }
}