<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Follow;
use App\Models\Notification;
use App\Models\User;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;

class FollowController
{
    public function follow(
        Request $request,
        string $id
    ): void {

        $targetUser = User::find((int) $id);

        if (! $targetUser) {
            Response::redirect('/');
            return;
        }

        if ((int) $targetUser->id === (int) Auth::id()) {
            Response::redirect(
                '/@' . $targetUser->handle
            );
            return;
        }

        if (! Follow::isFollowing(
            (int) Auth::id(),
            (int) $targetUser->id
        )) {
            try {
                Follow::create([
                    'follower_id'  => (int) Auth::id(),
                    'following_id' => (int) $targetUser->id,
                ]);

                Notification::create([
                    'user_id'      => (int) $targetUser->id,
                    'actor_id'     => (int) Auth::id(),
                    'type'         => 'user_followed',
                    'reference_id' => (int) Auth::id(),
                ]);
            } catch (\PDOException $e) {
                // Idempotent on concurrent duplicate insert (unique constraint).
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
            }
        }

        Response::redirect(
            '/@' . $targetUser->handle
        );
    }

    public function unfollow(Request $request, string $id): void
    {
        $targetUser = User::find((int) $id);
        if (! $targetUser) {
            Response::redirect('/');
            return;
        }
        if ((int) $targetUser->id === (int) Auth::id()) {
            Response::redirect('/@' . $targetUser->handle);
            return;
        }
        Follow::remove((int) Auth::id(), (int) $targetUser->id);
        Response::redirect('/@' . $targetUser->handle);
    }
}