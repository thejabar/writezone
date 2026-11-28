<?php
declare(strict_types=1);

namespace Core\Authorization;

final class Authorization
{
    /**
     * Determine whether a policy permits an action.
     *
     * @param object $subject
     */
    public static function allows(
        string $policyClass,
        string $ability,
        int|string $userId,
        object $subject
    ): bool {
        $policy = new $policyClass();

        if (! method_exists($policy, $ability)) {
            return false;
        }

        return (bool) $policy->{$ability}($userId, $subject);
    }

    public static function hasPermission(int $userId, string $permissionSlug, string $scopeType = 'platform', ?int $scopeId = null): bool
    {
        $allowed = RbacService::userHasPermission($userId, $permissionSlug, $scopeType, $scopeId);
        RbacService::audit($userId, 'rbac.permission.check', null, null, $scopeType, $scopeId, $allowed ? 'allow' : 'deny', ['permission' => $permissionSlug]);
        return $allowed;
    }

    public static function hasRole(int $userId, string $roleSlug, string $scopeType = 'platform', ?int $scopeId = null): bool
    {
        $allowed = RbacService::userHasRole($userId, $roleSlug, $scopeType, $scopeId);
        RbacService::audit($userId, 'rbac.role.check', 'role', null, $scopeType, $scopeId, $allowed ? 'allow' : 'deny', ['role' => $roleSlug]);
        return $allowed;
    }
}
