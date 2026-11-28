<?php
declare(strict_types=1);
namespace App\Models;
use Core\Database\Connection;
use Core\Database\Model;
use PDO;
class User extends Model
{
    protected static string $table = 'users';
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    public static function search(
        string $query
    ): array {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("
            SELECT *
            FROM users
            WHERE
                username LIKE :query ESCAPE '\\\\'
                OR handle LIKE :query ESCAPE '\\\\'
                OR display_name LIKE :query ESCAPE '\\\\'
            ORDER BY username ASC
            LIMIT 20
        ");
        $stmt->execute([
            'query' => '%' . self::escapeLike($query) . '%',
        ]);
        return $stmt->fetchAll(
            PDO::FETCH_OBJ
        );
    }
}