<?php

declare(strict_types=1);

namespace Core\Database;

use PDO;

class QueryBuilder
{
    public function __construct(
        private PDO $pdo,
        private string $table
    ) {
        $this->assertIdentifier($this->table);
    }

    private function assertIdentifier(string $identifier): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) !== 1) {
            throw new \InvalidArgumentException('Invalid SQL identifier.');
        }
    }

    public function all(): array
    {
        $stmt = $this->pdo->query(
            sprintf('SELECT * FROM %s ORDER BY id DESC', $this->table)
        );

    return $stmt->fetchAll(PDO::FETCH_OBJ);
}

public function update(int $id, array $data): bool
    {
        foreach (array_keys($data) as $key) {
            $this->assertIdentifier((string) $key);
        }

        $fields = implode(
            ', ',
            array_map(
                fn ($key) => sprintf('%s = :%s', $key, $key),
                array_keys($data)
            )
        );

        $sql = sprintf(
            'UPDATE %s SET %s WHERE id = :id',
            $this->table,
            $fields
        );

        $data['id'] = $id;

        $stmt = $this->pdo->prepare($sql);

        return $stmt->execute($data);
    }

public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            sprintf('DELETE FROM %s WHERE id = :id', $this->table)
        );

        return $stmt->execute([
            'id' => $id,
        ]);
    }

    public function whereAll(string $column, mixed $value): array
    {
        $this->assertIdentifier($column);

        $stmt = $this->pdo->prepare(
            sprintf(
                'SELECT * FROM %s WHERE %s = :value ORDER BY id DESC',
                $this->table,
                $column
            )
        );

        $stmt->execute([
            'value' => $value,
        ]);

        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function find(int|string $id): ?object
    {
        $stmt = $this->pdo->prepare(
            sprintf('SELECT * FROM %s WHERE id = :id LIMIT 1', $this->table)
        );

        $stmt->execute(['id' => $id]);

        return $stmt->fetchObject() ?: null;
    }

    public function where(string $column, mixed $value): ?object
    {
        $this->assertIdentifier($column);

        $stmt = $this->pdo->prepare(
            sprintf(
                'SELECT * FROM %s WHERE %s = :value LIMIT 1',
                $this->table,
                $column
            )
        );

        $stmt->execute(['value' => $value]);

        return $stmt->fetchObject() ?: null;
    }

    public function create(array $data): int
    {
        $keys = array_keys($data);
        foreach ($keys as $key) {
            $this->assertIdentifier((string) $key);
        }

        $columns = implode(', ', $keys);

        $placeholders = implode(
            ', ',
            array_map(
                fn ($key) => ':' . $key,
                $keys
            )
        );

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table,
            $columns,
            $placeholders
        );

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute($data);

        return (int) $this->pdo->lastInsertId();
    }
}
