<?php
declare(strict_types=1);

namespace Database\Migrations;

use PDO;

final class RbacFoundation implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS roles (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(64) NOT NULL,
                name VARCHAR(100) NOT NULL,
                scope ENUM('platform','organization') NOT NULL DEFAULT 'platform',
                description VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_roles_slug_scope (slug, scope)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS permissions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(100) NOT NULL UNIQUE,
                name VARCHAR(150) NOT NULL,
                description VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS role_permissions (
                role_id BIGINT UNSIGNED NOT NULL,
                permission_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (role_id, permission_id),
                CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
                CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_roles (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                scope_type ENUM('platform','organization','department') NOT NULL DEFAULT 'platform',
                scope_id BIGINT UNSIGNED NULL,
                granted_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user_role_scope (user_id, role_id, scope_type, scope_id),
                INDEX idx_user_roles_user (user_id),
                INDEX idx_user_roles_scope (scope_type, scope_id),
                CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
                CONSTRAINT fk_user_roles_granted_by FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS authorization_audit_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NULL,
                action VARCHAR(100) NOT NULL,
                resource_type VARCHAR(100) NULL,
                resource_id BIGINT UNSIGNED NULL,
                scope_type ENUM('platform','organization','department') NULL,
                scope_id BIGINT UNSIGNED NULL,
                decision ENUM('allow','deny') NOT NULL,
                metadata_json JSON NULL,
                ip_address VARCHAR(45) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_auth_audit_user (user_id),
                INDEX idx_auth_audit_action (action),
                INDEX idx_auth_audit_created (created_at),
                CONSTRAINT fk_auth_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->seed($pdo);
    }

    private function seed(PDO $pdo): void
    {
        $roles = [
            ['user', 'User', 'platform', 'Standard platform user'],
            ['moderator', 'Moderator', 'platform', 'Platform moderator'],
            ['administrator', 'Administrator', 'platform', 'Platform administrator'],
            ['super_administrator', 'Super Administrator', 'platform', 'Platform super administrator with audited access'],
            ['organisation_administrator', 'Organisation Administrator', 'organization', 'Organisation administrator'],
            ['department_administrator', 'Department Administrator', 'organization', 'Department administrator'],
            ['manager', 'Manager', 'organization', 'Organisation manager'],
            ['employee', 'Employee', 'organization', 'Organisation employee'],
            ['external_collaborator', 'External Collaborator', 'organization', 'External collaborator with limited scope'],
        ];
        $rStmt = $pdo->prepare("INSERT IGNORE INTO roles (slug,name,scope,description) VALUES (:slug,:name,:scope,:description)");
        foreach ($roles as [$slug,$name,$scope,$desc]) {
            $rStmt->execute(['slug'=>$slug,'name'=>$name,'scope'=>$scope,'description'=>$desc]);
        }

        $perms = [
            ['platform.admin.access','Platform admin access','Access platform administration'],
            ['platform.users.manage','Manage users','Manage platform users'],
            ['platform.roles.manage','Manage roles','Manage roles and assignments'],
            ['platform.content.moderate','Moderate content','Moderate platform content'],
            ['platform.audit.view','View audit logs','View authorization audit logs'],
            ['org.manage','Manage organisation','Manage organisation settings'],
            ['org.departments.manage','Manage departments','Manage departments'],
            ['org.members.manage','Manage members','Manage organisation members'],
            ['org.content.manage','Manage organisation content','Manage organisation content'],
        ];
        $pStmt = $pdo->prepare("INSERT IGNORE INTO permissions (slug,name,description) VALUES (:slug,:name,:description)");
        foreach ($perms as [$slug,$name,$desc]) {
            $pStmt->execute(['slug'=>$slug,'name'=>$name,'description'=>$desc]);
        }

        $map = [
            'moderator' => ['platform.content.moderate'],
            'administrator' => ['platform.admin.access','platform.users.manage','platform.content.moderate','platform.audit.view'],
            'super_administrator' => ['platform.admin.access','platform.users.manage','platform.roles.manage','platform.content.moderate','platform.audit.view'],
            'organisation_administrator' => ['org.manage','org.departments.manage','org.members.manage','org.content.manage'],
            'department_administrator' => ['org.departments.manage','org.members.manage','org.content.manage'],
            'manager' => ['org.members.manage','org.content.manage'],
            'employee' => ['org.content.manage'],
            'external_collaborator' => [],
        ];
        $roleIds = [];
        foreach ($pdo->query("SELECT id, slug, scope FROM roles") as $row) {
            $roleIds[$row['scope'].':'.$row['slug']] = (int)$row['id'];
        }
        $permIds = [];
        foreach ($pdo->query("SELECT id, slug FROM permissions") as $row) {
            $permIds[$row['slug']] = (int)$row['id'];
        }
        $rp = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (:r,:p)");
        foreach ($map as $roleSlug => $permSlugs) {
            $scope = in_array($roleSlug, ['user','moderator','administrator','super_administrator'], true) ? 'platform' : 'organization';
            $rid = $roleIds[$scope.':'.$roleSlug] ?? null;
            if (!$rid) continue;
            foreach ($permSlugs as $ps) {
                $pid = $permIds[$ps] ?? null;
                if ($pid) $rp->execute(['r'=>$rid,'p'=>$pid]);
            }
        }
    }
}
