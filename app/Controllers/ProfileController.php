<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Models\Writ;
use App\Models\Follow;
use App\Services\ProfileService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;

class ProfileController
{
    /**
     * The public profile (GET /@{handle}).
     *
     * WZ-AZ-26 / WP-15: the profile now carries the owner's self-reported
     * expertise and interests (decoded from their JSON columns) and a
     * public-scope contribution summary. The contribution counts are computed
     * at the query level under each content type's visibility rule, so they
     * never include content the viewer may not see (ProfileService).
     */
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
            return 'User not found.';
        }
        return view('profile.show', [
            'user' => $user,
            'writs' => Writ::byUser(
                (int) $user->id
            ),
            'expertise' => ProfileService::decodeTags($user->expertise ?? null),
            'interests' => ProfileService::decodeTags($user->interests ?? null),
            'contributions' => ProfileService::contributionCounts((int) $user->id),
            'isOwner' => Auth::check() && (int) Auth::id() === (int) $user->id,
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

    /**
     * The owner's profile edit form (GET /profile/edit).
     *
     * Auth-gated by the route; the form edits the AUTHENTICATED user's own
     * profile - there is no handle/user parameter, so there is nothing to
     * tamper into editing someone else's profile (BT3-09).
     */
    public function editForm(
        Request $request
    ): string {
        $user = User::find((int) Auth::id());
        if ($user === null) {
            // The auth middleware should have refused first; fail closed.
            http_response_code(401);
            return 'Unauthorized';
        }

        return view('profile.edit', [
            'user' => $user,
            'errors' => [],
            'values' => [
                'display_name' => (string) ($user->display_name ?? ''),
                'bio' => (string) ($user->bio ?? ''),
                'expertise' => implode(', ', ProfileService::decodeTags($user->expertise ?? null)),
                'interests' => implode(', ', ProfileService::decodeTags($user->interests ?? null)),
            ],
        ]);
    }

    /**
     * Save the owner's profile (POST /profile/edit).
     *
     * The target is Auth::id() — never request input — so a forged user field
     * cannot redirect the write (BT3-09, identifier manipulation). Identity
     * and authentication columns are outside the update set (ProfileService).
     * Validation errors re-render the form with the submitted values; a clean
     * save redirects to the profile with a flash.
     */
    public function update(
        Request $request
    ): string {
        $userId = (int) Auth::id();
        $user = User::find($userId);
        if ($user === null) {
            http_response_code(401);
            return 'Unauthorized';
        }

        $input = [
            'display_name' => (string) $request->input('display_name', ''),
            'bio' => (string) $request->input('bio', ''),
            'expertise' => $request->input('expertise', ''),
            'interests' => $request->input('interests', ''),
        ];

        $result = ProfileService::updateProfile($userId, $input);
        if (! $result['ok']) {
            // Re-render with the raw submitted values so the user sees exactly
            // what they typed, alongside the errors.
            return view('profile.edit', [
                'user' => $user,
                'errors' => $result['errors'],
                'values' => [
                    'display_name' => (string) $input['display_name'],
                    'bio' => (string) $input['bio'],
                    'expertise' => is_array($input['expertise']) ? implode(', ', $input['expertise']) : (string) $input['expertise'],
                    'interests' => is_array($input['interests']) ? implode(', ', $input['interests']) : (string) $input['interests'],
                ],
            ]);
        }

        flash('success', 'Profile updated.');

        return Response::redirect('/@' . $user->handle);
    }
}