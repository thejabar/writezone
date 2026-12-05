<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Models\Writ;
use App\Models\Follow;
use Core\Authentication\Auth;
use Core\Http\Request;

class ProfileController
{
    
public function show(
    Request $request,
    string $handle
): string {
    $user = User::where(
        'handle',
        $handle
    );
    if (! $user) {
        http_response_code(404);
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        $xrw = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        if (str_contains($accept, 'application/json') || $xrw === 'xmlhttprequest') {
            header('Content-Type: application/json; charset=utf-8');
            return json_encode(['error' => 'Not Found', 'status' => 404], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return view('errors.404', ['title' => 'Profile Not Found']);
    }
    return view('profile.show', [
        'user' => $user,
        'writs' => Writ::byUser(
    (int) $user->id
),
        'followersCount' =>
            Follow::followersCount(
                (int) $user->id
            ),
        'followingCount' =>
            Follow::followingCount(
                (int) $user->id
            ),
        'isFollowing' =>
            Auth::check()
            ? Follow::isFollowing(
                (int) Auth::id(),
                (int) $user->id
            )
            : false,
    ]);
}
}