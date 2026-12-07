<?php

declare(strict_types=1);

namespace Core\Database;

abstract class Model
{
    protected static string $table;

    protected static function query(): QueryBuilder
    {
        return new QueryBuilder(
            Connection::getInstance(),
            static::$table
        );
    }

    public static function find(int|string $id): ?object
    {
        return static::query()->find($id);
    }

    public static function where(
        string $column,
        mixed $value
    ): ?object {
        return static::query()->where($column, $value);
    }

    public static function create(array $data): int
    {
        return static::query()->create($data);
    }
    public static function all(): array
{
    return static::query()->all();
}

public static function whereAll(
    string $column,
    mixed $value
): array {
    return static::query()->whereAll(
        $column,
        $value
    );
}

public static function updateById(
    int $id,
    array $data
): bool {
    return static::query()->update($id, $data);
}

public static function deleteById(int $id): bool
{
    return static::query()->delete($id);
}

/**
 * @param array<string,mixed> $data
 * @param array<string,mixed> $where
 */
public static function updateWhere(array $data, array $where): int
{
    return static::query()->updateWhere($data, $where);
}

/**
 * @param array<string,mixed> $where
 */
public static function deleteWhere(array $where): int
{
    return static::query()->deleteWhere($where);
}
}
