<?php
declare(strict_types=1);

namespace Core\Authorization;

use Core\Database\Connection;
use PDO;

final class RbacService
{
    public static function userHasRole(int $userId, string $roleSlug, string $scopeType = 'platform', ?int $scopeId = null): bool
    {
        $pdo = self::pdo();
        if ($pdo === null) return false;
        $sql = "SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :uid AND r.slug = :slug AND ur.scope_type = :stype";
        $params = ['uid'=>$userId,'slug'=>$roleSlug,'stype'=>$scopeType];
        if ($scopeId === null) { $sql .= " AND ur.scope_id IS NULL"; } else { $sql .= " AND ur.scope_id = :sid"; $params['sid']=$scopeId; }
        $stmt = $pdo->prepare($sql . " LIMIT 1");
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }

    public static function userHasPermission(int $userId, string $permissionSlug, string $scopeType = 'platform', ?int $scopeId = null): bool
    {
        $pdo = self::pdo();
        if ($pdo === null) return false;
        // Platform super_administrator has all platform permissions but still audited at call sites.
        if ($scopeType === 'platform' && self::userHasRole($userId, 'super_administrator', 'platform', null)) {
            return true;
        }
        $sql = "SELECT 1
                FROM user_roles ur
                JOIN role_permissions rp ON rp.role_id = ur.role_id
                JOIN permissions p ON p.id = rp.permission_id
                WHERE ur.user_id = :uid AND p.slug = :perm AND ur.scope_type = :stype";
        $params = ['uid'=>$userId,'perm'=>$permissionSlug,'stype'=>$scopeType];
        if ($scopeId === null) { $sql .= " AND ur.scope_id IS NULL"; } else { $sql .= " AND ur.scope_id = :sid"; $params['sid']=$scopeId; }
        $stmt = $pdo->prepare($sql . " LIMIT 1");
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }

    public static function assignRole(int $userId, string $roleSlug, string $roleScope, string $assignmentScopeType = 'platform', ?int $scopeId = null, ?int $grantedBy = null): bool
    {
        $pdo = self::pdo();
        if ($pdo === null) return false;
        $allowedScopes = ['platform','organization','department'];
        if (!in_array($roleScope, ['platform','organization'], true) || !in_array($assignmentScopeType, $allowedScopes, true)) {
            self::audit($grantedBy, 'rbac.role.assign', 'user', $userId, $assignmentScopeType, $scopeId, 'deny', ['role'=>$roleSlug,'role_scope'=>$roleScope,'reason'=>'invalid_scope']);
            return false;
        }
        if ($assignmentScopeType === 'platform' && $scopeId !== null) {
            self::audit($grantedBy, 'rbac.role.assign', 'user', $userId, $assignmentScopeType, $scopeId, 'deny', ['role'=>$roleSlug,'role_scope'=>$roleScope,'reason'=>'platform_scope_id_must_be_null']);
            return false;
        }
        if (in_array($assignmentScopeType, ['organization','department'], true) && ($scopeId === null || $scopeId <= 0)) {
            self::audit($grantedBy, 'rbac.role.assign', 'user', $userId, $assignmentScopeType, $scopeId, 'deny', ['role'=>$roleSlug,'role_scope'=>$roleScope,'reason'=>'scope_id_required']);
            return false;
        }
        $roleStmt = $pdo->prepare("SELECT id FROM roles WHERE slug = :slug AND scope = :scope LIMIT 1");
        $roleStmt->execute(['slug'=>$roleSlug,'scope'=>$roleScope]);
        $roleId = $roleStmt->fetchColumn();
        if (!$roleId) return false;
        $stmt = $pdo->prepare("INSERT IGNORE INTO user_roles (user_id, role_id, scope_type, scope_id, granted_by) VALUES (:uid,:rid,:stype,:sid,:gb)");
        $stmt->execute(['uid'=>$userId,'rid'=>(int)$roleId,'stype'=>$assignmentScopeType,'sid'=>$scopeId,'gb'=>$grantedBy]);
        self::audit($grantedBy, 'rbac.role.assign', 'user', $userId, $assignmentScopeType, $scopeId, 'allow', ['role'=>$roleSlug,'role_scope'=>$roleScope,'affected'=>$stmt->rowCount()]);
        return true;
    }

    public static function revokeRole(int $userId, string $roleSlug, string $roleScope, string $assignmentScopeType = 'platform', ?int $scopeId = null, ?int $actorId = null): bool
    {
        $pdo = self::pdo();
        if ($pdo === null) return false;
        $stmt = $pdo->prepare("DELETE ur FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=:uid AND r.slug=:slug AND r.scope=:scope AND ur.scope_type=:stype AND ((:sid IS NULL AND ur.scope_id IS NULL) OR ur.scope_id=:sid2)");
        $stmt->execute(['uid'=>$userId,'slug'=>$roleSlug,'scope'=>$roleScope,'stype'=>$assignmentScopeType,'sid'=>$scopeId,'sid2'=>$scopeId]);
        $affected = $stmt->rowCount() > 0;
        self::audit($actorId, 'rbac.role.revoke', 'user', $userId, $assignmentScopeType, $scopeId, $affected ? 'allow' : 'deny', ['role'=>$roleSlug,'role_scope'=>$roleScope,'affected'=>$stmt->rowCount()]);
        return $affected;
    }

    public static function audit(?int $userId, string $action, ?string $resourceType, ?int $resourceId, ?string $scopeType, ?int $scopeId, string $decision, array $metadata = []): void
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            error_log('[RBAC][audit] skipped: no PDO connection');
            return;
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO authorization_audit_log (user_id, action, resource_type, resource_id, scope_type, scope_id, decision, metadata_json, ip_address) VALUES (:uid,:action,:rtype,:rid,:stype,:sid,:decision,:meta,:ip)");
            $stmt->execute([
                'uid'=>$userId,
                'action'=>$action,
                'rtype'=>$resourceType,
                'rid'=>$resourceId,
                'stype'=>$scopeType,
                'sid'=>$scopeId,
                'decision'=>$decision,
                'meta'=>json_encode($metadata, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                'ip'=>$_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (\Throwable $e) {
            error_log('[RBAC][audit] failure: ' . $e->getMessage());
        }
    }

    private static function pdo(): ?PDO
    {
        try { return Connection::getInstance(); } catch (\Throwable $e) { return null; }
    }
}
