<?php

declare(strict_types=1);

namespace App\Middleware;

use Core\Authentication\Auth;
use Core\Http\Middleware\MiddlewareInterface;
use Core\Http\Request;

class AuthMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): mixed
    {
        if (! Auth::check()) {
            http_response_code(401);
            if ($request->expectsJson()) {
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => 'Unauthorized', 'status' => 401], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if (function_exists('view')) {
                return view('errors.401', ['title' => 'Authentication Required']);
            }
            return 'Unauthorized';
        }

        return $next($request);
    }
}