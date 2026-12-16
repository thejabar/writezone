<?php
declare(strict_types=1);
namespace App\Models;
use Core\Database\Connection;
use PDO;
class Hashtag
{
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * WZ-38: this page previously matched the tag against every writ, so a
     * hashtag page listed drafts, archived and private content to any visitor.
     * The status and visibility rule now matches what search() applies, and the
     * result is bounded.
     *
     * WZ-39: a moderated restriction is enforced here as well - the integrated
     * journey found a restricted writ still listed on the hashtag page.
     */
    public static function findWrits(
        string $tag
    ): array {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("
            SELECT
                w.*,
                u.handle,
                u.username,
                u.display_name
            FROM writs w
            INNER JOIN users u
                ON u.id = w.user_id
            WHERE
                w.content LIKE :tag ESCAPE '\\\\'
                AND w.status = 'published'
                AND w.visibility = 'public'
                AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                      AND ms.restricted = 1
                )
            ORDER BY
                w.created_at DESC
            LIMIT 200
        ");
        $stmt->execute([
            'tag' => '%#' . self::escapeLike($tag) . '%',
        ]);
        return $stmt->fetchAll(
            PDO::FETCH_OBJ
        );
    }
    /**
     * WZ-AZ-02 / T-02: this method is the legacy /search path's hashtag
     * suggestion source, and it scanned every writ's content with no status,
     * visibility or restriction clause - so a tag whose only sources were
     * drafts, private, archived or restricted writs was still suggested. The
     * rule now matches findWrits() and the unified hashtag domain: a tag is
     * suggested only when a published, public, unrestricted writ carries it.
     */
    public static function search(
        string $query
    ): array {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("
            SELECT w.content
            FROM writs w
            WHERE w.content LIKE :query ESCAPE '\\\\'
                AND w.status = 'published'
                AND w.visibility = 'public'
                AND NOT EXISTS (
                    SELECT 1 FROM moderated_subjects ms
                    WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id
                      AND ms.restricted = 1
                )
        ");
        $stmt->execute([
            'query' => '%' . self::escapeLike($query) . '%',
        ]);
        $hashtags = [];
        foreach (
            $stmt->fetchAll(PDO::FETCH_OBJ)
            as $row
        ) {
            preg_match_all(
                '/#([A-Za-z0-9_]+)/',
                $row->content,
                $matches
            );
            foreach (
                $matches[1] ?? []
                as $tag
            ) {
                if (
                    stripos(
                        $tag,
                        $query
                    ) !== false
                ) {
                    $hashtags[] = $tag;
                }
            }
        }
        $hashtags = array_values(
            array_unique(
                $hashtags
            )
        );
        // WZ-AZ-21 / WP-07 (D-010): suggestions are discovery, and an
        // archived tag is hidden from discovery. Content-derived facts are
        // untouched - the tag still exists on its content; it is simply not
        // suggested. Unmaterialised tags stay discoverable (lazy
        // reconciliation: materialisation must never silently hide content).
        $hashtags = array_values(
            array_filter(
                $hashtags,
                static fn (string $tag): bool => \App\Services\TagService::isDiscoverable($tag)
            )
        );
        return $hashtags;
    }
}