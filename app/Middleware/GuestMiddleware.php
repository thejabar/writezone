<?php
declare(strict_types=1);
namespace App\Middleware;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
class GuestMiddleware
{
    public function handle(
        Request $request,
        callable $next
    ): mixed {
        if (Auth::check()) {
            // WZ-AZ-19 / WP-06: a signed-in visitor of a guest-only route goes
            // to the product's core, not to an admin-gated surface (the same
            // correction as the post-authentication landing).
            Response::redirect('/');
        }
        return $next($request);
    }
}
