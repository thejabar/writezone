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
            ORDER BY
                w.created_at DESC
        ");
        $stmt->execute([
            'tag' => '%#' . self::escapeLike($tag) . '%',
        ]);
        return $stmt->fetchAll(
            PDO::FETCH_OBJ
        );
    }
    public static function search(
        string $query
    ): array {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("
            SELECT content
            FROM writs
            WHERE content LIKE :query ESCAPE '\\\\'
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
        return array_values(
            array_unique(
                $hashtags
            )
        );
    }
}