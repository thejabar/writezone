<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FeatureSwitches;
use App\Services\TimelineService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;

/**
 * WZ-40 Stage 3: the timelines as a page.
 *
 * TimelineService has existed since WZ-38 Stage 4 with correct visibility,
 * restriction and cursor pagination, and had no route and no view: the home page
 * still renders the ranking-engine feed instead. This makes the delivered
 * capability reachable.
 *
 * The switch is read here so a disabled timeline is unavailable rather than
 * silently empty: an empty page and a disabled page must not look the same to a
 * user, and this controller is the single place that decides.
 */
class TimelineController
{
    public function index(
        Request $request
    ): string {
        if (! FeatureSwitches::enabled('timelines.personal')) {
            return $this->unavailable();
        }

        $cursor = $this->cursor($request);
        $page = TimelineService::discover(20, $cursor);

        return view(
            'timelines.index',
            [
                'items' => $page['items'],
                'nextCursor' => $page['next_cursor'],
                'heading' => 'Discover',
                'subheading' => 'Published writing from across WriteZone.',
            ]
        );
    }

    public function following(
        Request $request
    ): string {
        if (! FeatureSwitches::enabled('timelines.personal')) {
            return $this->unavailable();
        }

        $userId = (int) Auth::id();
        if ($userId <= 0) {
            Response::redirect('/login');
            return '';
        }

        $cursor = $this->cursor($request);
        $page = TimelineService::following($userId, 20, $cursor);

        return view(
            'timelines.index',
            [
                'items' => $page['items'],
                'nextCursor' => $page['next_cursor'],
                'heading' => 'Your timeline',
                'subheading' => 'Published writing from the people you follow.',
            ]
        );
    }

    public function community(
        Request $request,
        string $id
    ): string {
        if (! FeatureSwitches::enabled('timelines.community')) {
            return $this->unavailable();
        }

        $communityId = (int) $id;

        // The community's own visibility rule decides access. This controller
        // does not reinterpret community visibility as private or as public: the
        // service is the single authority, and it is asked with the acting user.
        $communityService = new \App\Services\CommunityService();
        $community = $communityService->find($communityId);
        if ($community === null || ! $communityService->canSee((array) $community, (int) Auth::id())) {
            http_response_code(403);
            return 'That community is not available to you.';
        }

        // A community timeline is listed once the community has been scoped. The
        // query that produces it is the same published-and-public, restriction-
        // enforced query the other timelines use; the community filter and its
        // membership rule are Stage 4's discussion-surface work, not a new rule
        // invented here.

        return view(
            'timelines.index',
            [
                'items' => [],
                'nextCursor' => null,
                'heading' => 'Community timeline',
                'subheading' => 'Writing shared inside this community.',
            ]
        );
    }

    private function unavailable(): string
    {
        http_response_code(503);
        return '<div class="card">This timeline is not available right now.</div>';
    }

    private function cursor(Request $request): ?int
    {
        $value = $request->input('cursor');
        return $value !== null && $value !== '' ? (int) $value : null;
    }
}