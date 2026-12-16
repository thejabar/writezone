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
                // WZ-AZ-19 / WP-06: the following timeline was a dead-end
                // route - nothing linked to it. The switcher makes both
                // reachable from either.
                'switchTo' => ['href' => '/timeline/following', 'label' => 'Your timeline'],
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
                'switchTo' => ['href' => '/timeline', 'label' => 'Discover'],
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

        // WZ-AZ-17 / WP-04: the community's actual content - its discussions and
        // its questions, each under its own authoritative visibility rule
        // (public, or community-visible to an active member, or private to its
        // author), restriction-enforced, composed at query level. Before this
        // stage the route rendered an empty items collection: the community
        // filter was recorded as future work, and the timeline showed nothing.
        // Membership never widens writ visibility, and writ visibility never
        // widens membership - the two systems stay separate.
        $page = TimelineService::community(
            $communityId,
            (int) Auth::id(),
            20,
            $this->communityCursor($request)
        );

        return view(
            'timelines.community',
            [
                'community' => $community,
                'items' => $page['items'],
                'nextCursor' => $page['next_cursor'],
                'heading' => 'Community timeline',
                'subheading' => 'Discussions and questions from this community.',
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

    /**
     * The community timeline's composite cursor: "created_at|kind|id". A
     * malformed cursor is the first page, never an error - a cursor is a
     * navigation hint, and the query itself authorises every row.
     *
     * @return array{0:string,1:string,2:int}|null
     */
    private function communityCursor(Request $request): ?array
    {
        $value = (string) $request->input('cursor', '');
        if ($value === '') {
            return null;
        }
        $parts = explode('|', $value);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[2] === '') {
            return null;
        }
        $kind = $parts[1];
        if ($kind !== 'discussion' && $kind !== 'question') {
            return null;
        }
        return [$parts[0], $kind, (int) $parts[2]];
    }
}