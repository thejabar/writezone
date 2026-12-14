<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database\Connection;
use PDO;

/**
 * The closed set of things content can point at.
 *
 * A polymorphic subject cannot carry a foreign key, so every service that
 * stores one - reactions today, the knowledge graph in this cycle - needs the
 * same answer to the same three questions: is this a real subject type, which
 * table holds it, and who owns the row. That map exists in one place so a new
 * subject type cannot be added to one service and silently stay unknown to the
 * other, which would produce edges that never resolve to an owner.
 *
 * Both the table and the owner column come from this closed map, never from a
 * request, so the SQL they are inlined into is not user-influenced.
 */
final class Subjects
{
    public const WRIT = 'writ';
    public const DISCUSSION = 'discussion';
    public const QUESTION = 'question';
    public const ANSWER = 'answer';

    /**
     * type => [table, owner column]
     *
     * @var array<string,array{0:string,1:string}>
     */
    private const MAP = [
        self::WRIT => ['writs', 'user_id'],
        self::DISCUSSION => ['discussions', 'author_id'],
        self::QUESTION => ['questions', 'author_id'],
        self::ANSWER => ['answers', 'author_id'],
    ];

    public static function supports(string $type): bool
    {
        return isset(self::MAP[$type]);
    }

    /**
     * @return string[]
     */
    public static function all(): array
    {
        return array_keys(self::MAP);
    }

    public static function table(string $type): string
    {
        return self::MAP[$type][0];
    }

    public static function ownerColumn(string $type): string
    {
        return self::MAP[$type][1];
    }

    /**
     * The owner of a specific row, or null when it does not exist. This is the
     * only way a polymorphic reference gets validated, because no foreign key
     * validates it.
     */
    public static function ownerId(string $type, int $id): ?int
    {
        if (! self::supports($type)) {
            return null;
        }

        $sql = sprintf(
            'SELECT %s FROM %s WHERE id = :id LIMIT 1',
            self::ownerColumn($type),
            self::table($type)
        );

        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute([':id' => $id]);
        $owner = $stmt->fetchColumn();

        return is_numeric($owner) ? (int) $owner : null;
    }
}