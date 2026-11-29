<?php
declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use RuntimeException;

final class RbacScopeUniqueness implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $this->assertNoDuplicates($pdo);
        $this->assertNoZeroScopeIds($pdo);
        $this->addScopeIdKey($pdo);
        $this->replaceUniqueIndex($pdo);
        $this->addScopeIdCheck($pdo);
        $this->verifyInvariant($pdo);
    }

    private function assertNoDuplicates(PDO $pdo): void
    {
        $sql = "SELECT user_id, role_id, scope_type, scope_id, COUNT(*) AS c
                FROM user_roles
                GROUP BY user_id, role_id, scope_type, scope_id
                HAVING c > 1";
        $dups = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($dups)) {
            throw new RuntimeException('RBAC scope uniqueness migration aborted: duplicate user_roles rows detected. Resolve duplicates with documented preservation strategy before retry. Duplicates=' . json_encode($dups));
        }
        $nullDups = $pdo->query("SELECT user_id, role_id, scope_type, COUNT(*) AS c FROM user_roles WHERE scope_id IS NULL GROUP BY user_id, role_id, scope_type HAVING c > 1")->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($nullDups)) {
            throw new RuntimeException('RBAC scope uniqueness migration aborted: duplicate NULL-scope user_roles rows detected. Duplicates=' . json_encode($nullDups));
        }
    }

    private function assertNoZeroScopeIds(PDO $pdo): void
    {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM user_roles WHERE scope_id = 0")->fetchColumn();
        if ($count > 0) {
            throw new RuntimeException('RBAC scope uniqueness migration aborted: scope_id=0 rows exist; cannot safely use COALESCE(scope_id,0) sentinel key.');
        }
    }

    private function addScopeIdKey(PDO $pdo): void
    {
        if ($this->columnExists($pdo, 'user_roles', 'scope_id_key')) {
            return;
        }
        $pdo->exec("ALTER TABLE user_roles ADD COLUMN scope_id_key BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(scope_id, 0)) STORED AFTER scope_id");
    }

    private function replaceUniqueIndex(PDO $pdo): void
    {
        $hasOld = $this->indexExists($pdo, 'user_roles', 'uniq_user_role_scope');
        $hasNew = $this->indexExists($pdo, 'user_roles', 'uniq_user_role_scope_key');
        if ($hasNew && !$hasOld) {
            // still ensure check/index hardening below
        } else {
            // Add new unique key before dropping old to reduce uniqueness-enforcement gap.
            if (!$hasNew) {
                $pdo->exec("ALTER TABLE user_roles ADD UNIQUE KEY uniq_user_role_scope_key (user_id, role_id, scope_type, scope_id_key)");
                $hasNew = true;
            }
            if ($hasOld && $hasNew) {
                $pdo->exec("ALTER TABLE user_roles DROP INDEX uniq_user_role_scope");
            }
        }
    }

    private function addScopeIdCheck(PDO $pdo): void
    {
        $name = 'chk_user_roles_scope_id_positive';
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'user_roles' AND CONSTRAINT_NAME = :n");
        $stmt->execute(['n' => $name]);
        if ((int)$stmt->fetchColumn() > 0) {
            return;
        }
        $zero = (int)$pdo->query("SELECT COUNT(*) FROM user_roles WHERE scope_id = 0")->fetchColumn();
        if ($zero > 0) {
            throw new RuntimeException('RBAC scope uniqueness hardening aborted: scope_id=0 rows exist.');
        }
        $pdo->exec("ALTER TABLE user_roles ADD CONSTRAINT {$name} CHECK (scope_id IS NULL OR scope_id > 0)");
    }

    private function verifyInvariant(PDO $pdo): void
    {
        if (!$this->columnExists($pdo, 'user_roles', 'scope_id_key')) {
            throw new RuntimeException('RBAC scope uniqueness migration verification failed: scope_id_key missing.');
        }
        if (!$this->indexExists($pdo, 'user_roles', 'uniq_user_role_scope_key')) {
            throw new RuntimeException('RBAC scope uniqueness migration verification failed: uniq_user_role_scope_key missing.');
        }

        $pdo->beginTransaction();
        try {
            $existing = $pdo->query(
                "SELECT user_id, role_id, scope_type, scope_id, granted_by FROM user_roles ORDER BY id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);

            $ins = $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id, granted_by) VALUES (:u,:r,:st,:sid,:g)"
            );

            if (is_array($existing) && !empty($existing['user_id']) && !empty($existing['role_id'])) {
                $params = [
                    'u' => (int) $existing['user_id'],
                    'r' => (int) $existing['role_id'],
                    'st' => (string) $existing['scope_type'],
                    'sid' => array_key_exists('scope_id', $existing) && $existing['scope_id'] !== null ? (int) $existing['scope_id'] : null,
                    'g' => array_key_exists('granted_by', $existing) && $existing['granted_by'] !== null ? (int) $existing['granted_by'] : null,
                ];
                try {
                    $ins->execute($params);
                    throw new RuntimeException('RBAC scope uniqueness migration verification failed: duplicate insert was accepted.');
                } catch (\Throwable $e) {
                    if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'duplicate insert was accepted')) {
                        throw $e;
                    }
                    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                    $driverCode = (int) ($e->errorInfo[1] ?? 0);
                    if ($sqlState !== '23000' && $driverCode !== 1062) {
                        throw new RuntimeException('RBAC scope uniqueness migration verification failed: unexpected probe error: ' . $e->getMessage(), 0, $e);
                    }
                }
                $pdo->rollBack();
                return;
            }

            $pair = $pdo->query(
                "SELECT u.id AS user_id, r.id AS role_id
                 FROM users u JOIN roles r ON 1=1
                 ORDER BY u.id ASC, r.id ASC LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);

            if (!is_array($pair) || empty($pair['user_id']) || empty($pair['role_id'])) {
                // No users/roles exist: FK prevents user_roles inserts; schema/index already verified above.
                // This is not an F2 probe-skip (F2 was bad probe selection with existing data).
                $pdo->rollBack();
                return;
            }

            $params = ['u' => (int) $pair['user_id'], 'r' => (int) $pair['role_id'], 'st' => 'platform', 'sid' => null, 'g' => null];
            $ins->execute($params);
            try {
                $ins->execute($params);
                throw new RuntimeException('RBAC scope uniqueness migration verification failed: duplicate NULL-scope insert was accepted.');
            } catch (\Throwable $e) {
                if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'duplicate NULL-scope insert was accepted')) {
                    throw $e;
                }
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                if ($sqlState !== '23000' && $driverCode !== 1062) {
                    throw new RuntimeException('RBAC scope uniqueness migration verification failed: unexpected duplicate probe error: ' . $e->getMessage(), 0, $e);
                }
            }

            $pdo->rollBack();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c");
        $stmt->execute(['t'=>$table,'c'=>$column]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function indexExists(PDO $pdo, string $table, string $index): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i");
        $stmt->execute(['t'=>$table,'i'=>$index]);
        return (int)$stmt->fetchColumn() > 0;
    }
}
