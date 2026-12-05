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
            if ($request->expectsJson()) {
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => 'Unauthorized', 'status' => 401], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return function_exists('view') ? view('errors.401', ['title' => 'Authentication Required']) : 'Unauthorized';
        }
        $uid = (int) $userId;
        if (!RbacService::userHasPermission($uid, 'platform.content.moderate', 'platform', null)) {
            RbacService::audit($uid, 'rbac.middleware.deny', 'route', null, 'platform', null, 'deny', ['middleware' => static::class]);
            http_response_code(403);
            if ($request->expectsJson()) {
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => 'Forbidden', 'status' => 403], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return function_exists('view') ? view('errors.403', ['title' => 'Access Denied']) : 'Forbidden';
        }
        RbacService::audit($uid, 'rbac.middleware.allow', 'route', null, 'platform', null, 'allow', ['middleware' => static::class]);
        return $next($request);
    }
}
