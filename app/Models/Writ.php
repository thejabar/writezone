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

    /**
     * WZ-AZ-24 / WP-09: the owner's own drafts, for the draft management
     * surface. A draft is the owner's work-in-progress: only the owner sees
     * it (the query is keyed by user_id), and a moderated restriction hides
     * it from everyone including the author - the T-01 convention the
     * listing surfaces compose (a restricted owner draft is not listed
     * here). Bounded and deterministically ordered like the other listings.
     *
     * @return array<int,object>
     */
    public static function draftsFor(int $userId): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            "SELECT w.id, w.public_id, w.user_id, w.content, w.status, w.visibility,
                    w.created_at, w.updated_at
             FROM writs w
             WHERE w.user_id = :u
               AND w.status = 'draft'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                     AND ms.restricted = 1
               )
             ORDER BY w.updated_at DESC, w.id DESC
             LIMIT 200"
        );
        $stmt->execute([':u' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_OBJ) ?: [];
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

    /**
     * Raw lookup by numeric id. NOT a read surface: this returns any writ in
     * any state, so it is for management and ownership flows (the owner's edit
     * form, update, delete, redirect resolution) where visibility is not the
     * question and the authorisation layer decides. Every user-facing read of
     * a single writ goes through viewable()/viewableByPublicId() instead -
     * WZ-AZ-06 / T-01 records the defect class: a projection with no policy
     * composed into it is a read surface waiting to leak.
     */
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

    /**
     * Raw lookup by public identifier. NOT a read surface - same reasoning as
     * findWithAuthor(): ownership checks and management flows may need the row
     * regardless of state; reads go through viewableByPublicId().
     */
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

    /**
     * WZ-AZ-06 / T-01: the single authoritative writ access policy.
     *
     * Every user-facing read of a single writ - the detail page, the bookmark
     * list, the comment and reaction targets, the related-content panel -
     * resolves through this policy, so the visibility decision lives in exactly
     * one place. Controllers and views make no visibility decision of their
     * own. The listing surfaces (feed, profile registry, search, timelines,
     * hashtag pages) keep their own published+public+unrestricted queries:
     * a listing answers a stricter question - it may only ever contain content
     * that is public to everyone - and the non-owner branch of this policy is
     * deliberately more permissive, because unlisted content stays link-only.
     *
     * The policy, branch by branch, and where each comes from:
     *
     *  - A moderated restriction hides the writ from EVERYONE, the author
     *    included. That is the convention the discussion and question surfaces
     *    already enforce (read-surface R9/R11: "excludes ... from its own
     *    author"), and the programme directive is explicit that restricted
     *    content must not become accessible through ordinary ownership.
     *    Explicit moderation access is the moderation queue - role-gated and
     *    audited - and is deliberately NOT a branch of this policy.
     *  - The author may read their own writ in any state: draft, private,
     *    unlisted, archived. Owners keep draft access; that is the standing
     *    owner-visibility requirement.
     *  - Anyone, anonymous included, may read a published writ whose
     *    visibility is 'public'.
     *  - A published 'unlisted' writ is readable by anyone holding its public
     *    id and is listed nowhere: every listing surface in this codebase
     *    requires visibility='public', which is the existing convention this
     *    policy completes. This reading of "unlisted" (link-accessible, not
     *    discoverable) is the interpretation recorded in the read-surface
     *    inventory, flagged for owner review.
     *  - The writ schema has no 'community' visibility - community-scoped
     *    content is discussions and questions, whose visibility CommunityService
     *    ::canSee() and their own SQL decide - so there is no community branch
     *    to implement here, and inventing one would be a schema decision, not
     *    an access fix.
     *  - Everything else - somebody else's draft, private or archived writ -
     *    is null, and the calling surface answers with a 404 that does not
     *    distinguish hidden from nonexistent (concealment).
     *
     * $viewerId is (int) Auth::id(); anonymous is 0, and no writ has user_id 0
     * (the column is a foreign key to users), so the owner branch can never
     * match an anonymous viewer.
     */
    public static function viewable(
        int $writId,
        int $viewerId
    ): ?object {
        return self::viewableWhere('w.id = :key', ['key' => $writId, 'viewer' => $viewerId]);
    }

    /**
     * The same authoritative policy, keyed by the public identifier routes
     * carry. See viewable() for the policy itself.
     */
    public static function viewableByPublicId(
        string $publicId,
        int $viewerId
    ): ?object {
        return self::viewableWhere('w.public_id = :key', ['key' => $publicId, 'viewer' => $viewerId]);
    }

    /**
     * The policy SQL in one place. The key column is an internal literal,
     * never user input; the values are bound.
     *
     * @param array<string,int|string> $params
     */
    private static function viewableWhere(
        string $keyCondition,
        array $params
    ): ?object {
        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            self::authorSelect() . "
            WHERE {$keyCondition}
              AND (
                    w.user_id = :viewer
                 or (w.status = 'published' and w.visibility in ('public', 'unlisted'))
              )
              AND NOT EXISTS (
                  SELECT 1 FROM moderated_subjects ms
                  WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                    AND ms.restricted = 1
              )
            LIMIT 1
        "
        );

        $stmt->execute($params);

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