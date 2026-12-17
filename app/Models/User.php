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

    /**
     * Public-safe columns; never include password/email in public projections.
     * WZ-AZ-26 / WP-15: expertise and interests are user-provided public
     * profile claims (like bio and display_name), so they join the public
     * projection - they are claims, not credentials, and carry no private
     * data.
     */
    public const PUBLIC_COLUMNS = 'id, username, handle, display_name, bio, avatar, expertise, interests, created_at';
    private const SENSITIVE_COLUMNS = ['password'];

    public static function search(string $query): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("
            SELECT " . self::PUBLIC_COLUMNS . "
            FROM users
            WHERE
                username LIKE :query ESCAPE '\\\\'
                OR handle LIKE :query ESCAPE '\\\\'
                OR display_name LIKE :query ESCAPE '\\\\'
            ORDER BY username ASC
            LIMIT 20
        ");
        $stmt->execute(['query' => '%' . self::escapeLike($query) . '%']);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public static function find(int|string $id): ?object
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT ' . self::PUBLIC_COLUMNS . ' FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        return $row ?: null;
    }

    public static function where(string $column, mixed $value): ?object
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            throw new \InvalidArgumentException('Invalid column name.');
        }
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT ' . self::PUBLIC_COLUMNS . ' FROM users WHERE ' . $column . ' = :value LIMIT 1');
        $stmt->execute(['value' => $value]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        return $row ?: null;
    }

    public static function all(): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->query('SELECT ' . self::PUBLIC_COLUMNS . ' FROM users ORDER BY id DESC');
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public static function whereAll(string $column, mixed $value): array
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            throw new \InvalidArgumentException('Invalid column name.');
        }
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT ' . self::PUBLIC_COLUMNS . ' FROM users WHERE ' . $column . ' = :value ORDER BY id DESC');
        $stmt->execute(['value' => $value]);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public static function whereForAuth(string $column, mixed $value): ?object
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            throw new \InvalidArgumentException('Invalid column name.');
        }
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE ' . $column . ' = :value LIMIT 1');
        $stmt->execute(['value' => $value]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        return $row ?: null;
    }
}