<?php
declare(strict_types=1);

namespace App\Middleware;

use Core\Authentication\Auth;
use Core\Authorization\RbacService;
use Core\Http\Middleware\MiddlewareInterface;
use Core\Http\Request;

class ContentModerationMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): mixed
    {
        $userId = Auth::id();
        if ($userId === null) {
            http_response_code(401);
            return 'Unauthorized';
        }
        $uid = (int) $userId;
        if (!RbacService::userHasPermission($uid, 'platform.content.moderate', 'platform', null)) {
            RbacService::audit($uid, 'rbac.middleware.deny', 'route', null, 'platform', null, 'deny', ['middleware' => static::class]);
            http_response_code(403);
            return 'Forbidden';
        }
        RbacService::audit($uid, 'rbac.middleware.allow', 'route', null, 'platform', null, 'allow', ['middleware' => static::class]);
        return $next($request);
    }
}
