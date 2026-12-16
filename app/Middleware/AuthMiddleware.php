<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\AccountService;
use Core\Authentication\Auth;
use Core\Http\Middleware\MiddlewareInterface;
use Core\Http\Request;
use Core\Session\Session;

class AuthMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): mixed
    {
        if (! Auth::check()) {
            http_response_code(401);

            return 'Unauthorized';
        }

        // WZ-AZ-20 / WP-13: lifecycle enforcement at the single authenticated
        // chokepoint. A closed account is refused exactly like an unauthenticated
        // one (same 401, no state leak), its session is destroyed so the next
        // request behaves as unauthenticated, and a session authenticated before
        // the account's last credential change (a password reset or change) is
        // invalid - recovery and password changes therefore invalidate other
        // sessions without a session index this stack does not have.
        //
        // The lookups are deliberately NOT cached across requests: under the
        // built-in server the process serves every request, and a cached status
        // would outlive the very transition (closure, credential change) this
        // enforcement exists to catch. One indexed primary-key lookup per
        // authenticated request is the honest cost of immediacy.
        $userId = (int) Auth::id();

        if (AccountService::statusOf($userId) !== 'active') {
            Session::destroy();
            http_response_code(401);

            return 'Unauthorized';
        }

        // The epoch comparison is of VALUES, never clocks: the session was
        // stamped with the epoch that existed when it authenticated (Auth::
        // login); if the account's epoch has moved since - a password reset
        // or change - the session is invalid. A session predating the
        // mechanism carries no stamp and is refused: deny by default.
        $epoch = AccountService::credentialsChangedAt($userId) ?? '';
        $sessionEpoch = Session::get('auth_epoch');
        if (! is_string($sessionEpoch) || $sessionEpoch !== $epoch) {
            Session::destroy();
            http_response_code(401);

            return 'Unauthorized';
        }

        return $next($request);
    }
}