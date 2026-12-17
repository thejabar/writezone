<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\CommunityService;
use App\Services\FeatureGate;
use App\Services\FeatureSwitches;
use App\Services\ModerationService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
use PDO;
use RuntimeException;

/**
 * WZ-41 Stage 2: the community surface.
 *
 * CommunityService has existed since WZ-36 with membership, roles, requests,
 * approval and a visibility decision, and had no interface. This is that
 * interface, and it does not decide visibility anywhere: every read goes through
 * the service, which already filters in SQL, and the profile is resolved through
 * canSee() before anything is rendered.
 *
 * The community id in a URL is the numeric row id rather than the public id,
 * because the service's methods take a numeric id and changing that would mean a
 * second lookup path with its own chance to get the visibility rule wrong. The
 * service is the authority on access; this controller only routes to it.
 */
class CommunityController
{
    public function index(
        Request $request
    ): string {
        if (! FeatureSwitches::enabled('communities.enabled')) {
            return $this->unavailable();
        }

        $userId = (int) Auth::id();
        $communities = (new CommunityService())->discover($userId, 30, 0);

        return view(
            'communities.index',
            [
                'communities' => $communities,
                'memberships' => $userId > 0 ? (new CommunityService())->memberships($userId) : [],
                'pending' => $userId > 0 ? (new CommunityService())->pendingFor($userId) : [],
            ]
        );
    }

    public function createForm(Request $request): string
    {
        if (! FeatureSwitches::enabled('communities.enabled')) {
            return $this->unavailable();
        }
        if (! Auth::check()) {
            Response::redirect('/login');
            return '';
        }

        return view('communities.create', []);
    }

    public function store(Request $request): void
    {
        // WZ-AZ-03 / T-04: creating a community is the capability the
        // communities switch governs. The gate precedes authentication because
        // availability is a precondition for the action to exist at all, and it
        // fails closed through FeatureGate.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        if (! Auth::check()) {
            Response::redirect('/login');
            return;
        }

        $service = new CommunityService();
        try {
            $community = $service->create(
                (int) Auth::id(),
                (string) $request->input('name', ''),
                (string) $request->input('description', ''),
                (string) $request->input('visibility', 'public'),
                $request->input('topic') !== null ? (string) $request->input('topic') : null
            );
            Response::redirect('/communities/' . $community['id']);
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
            Response::redirect('/communities/create');
        }
    }

    public function show(
        Request $request,
        string $id
    ): string {
        if (! FeatureSwitches::enabled('communities.enabled')) {
            return $this->unavailable();
        }

        $service = new CommunityService();
        $community = $service->find((int) $id);

        // The visibility decision is taken by the service and nowhere else. A
        // community that does not resolve, or that this user may not see, is a
        // 404 rather than a 403: a 403 would confirm the community exists.
        // WZ-AZ-27 / BT4-07: a restricted community joins the same treatment -
        // hidden from everyone (the T-01 convention the moderation machinery
        // composes), and the 404 confirms nothing about why.
        if ($community === null
            || ModerationService::isRestricted('community', (int) $community['id'])
            || ! $service->canSee((array) $community, (int) Auth::id())) {
            http_response_code(404);
            return view('communities.missing', []);
        }

        $membership = null;
        if (Auth::check()) {
            $pdo = \Core\Database\Connection::getInstance();
            $stmt = $pdo->prepare(
                "SELECT role, status FROM community_members
                 WHERE community_id = :c AND user_id = :u"
            );
            $stmt->execute([':c' => (int) $id, ':u' => (int) Auth::id()]);
            $membership = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        return view(
            'communities.show',
            [
                'community' => $community,
                'membership' => $membership,
                'members' => $service->members((int) $id, (int) Auth::id()),
                'canManage' => Auth::check() && $this->canManage($service, (int) $id, (int) Auth::id()),
                'requests' => Auth::check() && $this->canManage($service, (int) $id, (int) Auth::id())
                    ? $service->requests((int) $id, (int) Auth::id())
                    : [],
            ]
        );
    }

    public function join(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: membership requests are a communities-module action.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new CommunityService();

        try {
            $community = $service->find((int) $id);
            // WZ-AZ-27 / BT4-07: a restricted community accepts no new
            // members - the same refusal an invisible community produces.
            if ($community === null
                || ModerationService::isRestricted('community', (int) $community['id'])
                || ! $service->canSee((array) $community, (int) Auth::id())) {
                Response::redirect('/');
                return;
            }
            $result = $service->join((int) $id, (int) Auth::id());
            flash(
                'success',
                $result['status'] === 'requested'
                    ? 'Your request has been sent.'
                    : 'You have joined the community.'
            );
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        Response::redirect('/communities/' . (int) $id);
    }

    public function leave(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: deliberately NOT gated. Leaving is the exit path of
        // a relationship the user is already in, and the FollowController
        // unfollow precedent states the principle: a capability switch must not
        // trap a user in a membership they cannot leave. The same reasoning
        // that keeps unfollow available while social.follow is off keeps leave
        // available while communities.enabled is off.
        $this->requireAuth();
        $service = new CommunityService();
        try {
            $service->leave((int) $id, (int) Auth::id());
            flash('success', 'You have left the community.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/communities/' . (int) $id);
    }

    /**
     * Membership decisions. The route carries the community, and the service
     * re-checks authority: this controller does not decide who may approve.
     */
    public function approve(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: membership decisions are communities-module actions.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new CommunityService();
        try {
            $service->approve((int) $id, (int) Auth::id(), (int) $request->input('user', 0));
            flash('success', 'Membership approved.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/communities/' . (int) $id);
    }

    public function reject(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: membership decisions are communities-module actions.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new CommunityService();
        try {
            $service->reject((int) $id, (int) Auth::id(), (int) $request->input('user', 0));
            flash('success', 'Request declined.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/communities/' . (int) $id);
    }

    public function setRole(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: role management is a communities-module action.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new CommunityService();
        try {
            $service->setRole(
                (int) $id,
                (int) Auth::id(),
                (int) $request->input('user', 0),
                (string) $request->input('role', 'member')
            );
            flash('success', 'Role updated.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/communities/' . (int) $id);
    }

    public function removeMember(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: member removal is a communities-module action.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new CommunityService();
        try {
            $service->removeMember((int) $id, (int) Auth::id(), (int) $request->input('user', 0));
            flash('success', 'Member removed.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/communities/' . (int) $id);
    }

    public function editForm(Request $request, string $id): string
    {
        // WZ-AZ-03 / T-04: editing is a communities-module action.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $service = new CommunityService();
        $community = $service->find((int) $id);
        if ($community === null || ! Auth::check() || ! $this->canManage($service, (int) $id, (int) Auth::id())) {
            http_response_code(404);
            return view('communities.missing', []);
        }

        return view('communities.edit', ['community' => $community]);
    }

    public function update(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: updating is a communities-module action.
        $blocked = FeatureGate::require('communities.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new CommunityService();
        try {
            $service->update(
                (int) $id,
                (int) Auth::id(),
                $request->input('name') !== null ? (string) $request->input('name') : null,
                $request->input('description') !== null ? (string) $request->input('description') : null,
                $request->input('topic') !== null ? (string) $request->input('topic') : null,
                $request->input('rules') !== null ? (string) $request->input('rules') : null,
                $request->input('visibility') !== null ? (string) $request->input('visibility') : null
            );
            flash('success', 'Community updated.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/communities/' . (int) $id);
    }

    private function canManage(CommunityService $service, int $communityId, int $userId): bool
    {
        try {
            $service->assertCanManage($communityId, $userId);
            return true;
        } catch (RuntimeException $e) {
            return false;
        }
    }

    private function requireAuth(): void
    {
        if (! Auth::check()) {
            Response::redirect('/login');
        }
    }

    private function unavailable(): string
    {
        http_response_code(503);
        return '<div class="card">Communities are not available right now.</div>';
    }
}
