<?php

declare(strict_types=1);

namespace Core\Authentication;

use Core\Session\Session;

final class Auth
{
    public static function login(int|string $userId): void
    {
        Session::regenerate(true);
        Session::put('user_id', $userId);
        // WZ-AZ-20 / WP-13: this method stays database-free by design - it is
        // the core session mechanism, and the session-security suite exercises
        // it in-process without a database. The credentials-epoch stamp that
        // accompanies a real login lives at the App layer
        // (AccountService::stampSessionEpoch, called by the login surfaces);
        // a session without the stamp is refused by AuthMiddleware, so a
        // login path that forgot it fails closed rather than open.
    }

    public static function logout(): void
    {
        Session::destroy();
    }

    public static function check(): bool
    {
        return Session::has('user_id');
    }

    public static function id(): int|string|null
    {
        return Session::get('user_id');
    }

    public static function user(): ?object
    {
        if (! self::check()) {
            return null;
        }

        return \App\Models\User::find(
            self::id()
        );
    }
}
