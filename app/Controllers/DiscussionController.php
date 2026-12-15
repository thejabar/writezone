<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\CommunityService;
use App\Services\DiscussionService;
use App\Services\FeatureGate;
use App\Services\FeatureSwitches;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
use RuntimeException;

/**
 * WZ-41 Stage 3/4: the discussion surface.
 *
 * DiscussionService has existed since WZ-37 with threaded replies, visibility
 * enforced in SQL on every read, and ownership enforced on every mutation, and had
 * no interface.
 *
 * Visibility is decided by the service and nowhere else. A discussion that does not
 * resolve, or that this user may not see, is a 404 rather than a 403, so a private
 * discussion is indistinguishable from a nonexistent one to someone who cannot see
 * it. Community membership is read through canSee(), not reinterpreted here: a
 * community-scoped discussion is visible to that community's active members because
 * the service's query says so.
 */
class DiscussionController
{
    public function index(
        Request $request,
        string $id = ''
    ): string {
        if (! FeatureSwitches::enabled('discussions.enabled')) {
            return $this->unavailable();
        }

        // A community id scopes the listing to that community, and the
        // community's own visibility rule decides whether the caller may see it.
        if ($id !== '') {
            $service = new CommunityService();
            $community = $service->find((int) $id);
            if ($community === null || ! $service->canSee((array) $community, (int) Auth::id())) {
                http_response_code(404);
                return view('discussions.missing', []);
            }

            return view(
                'discussions.index',
                [
                    'discussions' => (new DiscussionService())->listVisible((int) Auth::id(), (int) $id, 30),
                    'community' => $community,
                    'heading' => 'Discussions in ' . (string) $community['name'],
                ]
            );
        }

        return view(
            'discussions.index',
            [
                'discussions' => (new DiscussionService())->listVisible((int) Auth::id(), null, 40),
                'community' => null,
                'heading' => 'Discussions',
            ]
        );
    }

    public function createForm(Request $request, string $id = ''): string
    {
        if (! FeatureSwitches::enabled('discussions.enabled')) {
            return $this->unavailable();
        }
        $this->requireAuth();

        $community = null;
        if ($id !== '') {
            $service = new CommunityService();
            $community = $service->find((int) $id);
            if ($community === null || ! $service->canSee((array) $community, (int) Auth::id())) {
                http_response_code(404);
                return view('discussions.missing', []);
            }
        }

        // The visibility choices are the ones the service accepts. A community
        // discussion cannot be private at all - the service refuses it - so the
        // form does not offer a state that cannot be created.
        $visibilities = $community === null
            ? ['public', 'private']
            : ['public', 'community'];

        return view(
            'discussions.create',
            [
                'community' => $community,
                'visibilities' => $visibilities,
            ]
        );
    }

    public function store(Request $request, string $id = ''): void
    {
        // WZ-AZ-03 / T-04: starting a discussion is the capability the
        // discussions switch governs; the read surfaces were already gated and
        // the write surface was the bypass.
        $blocked = FeatureGate::require('discussions.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new DiscussionService();

        try {
            $discussion = $service->create(
                (int) Auth::id(),
                (string) $request->input('title', ''),
                (string) $request->input('body', ''),
                $id !== '' ? (int) $id : null,
                null,
                (string) $request->input('visibility', 'public')
            );
            Response::redirect('/discussions/' . $discussion['id']);
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
            Response::redirect($id !== '' ? '/communities/' . $id . '/discussions/create' : '/discussions/create');
        }
    }

    public function show(
        Request $request,
        string $id
    ): string {
        if (! FeatureSwitches::enabled('discussions.enabled')) {
            return $this->unavailable();
        }

        $service = new DiscussionService();
        $discussion = $service->findVisible((int) $id, (int) Auth::id());

        if ($discussion === null) {
            http_response_code(404);
            return view('discussions.missing', []);
        }

        return view(
            'discussions.show',
            [
                'discussion' => $discussion,
                'replies' => $service->replies((int) $id, (int) Auth::id(), 50),
            ]
        );
    }

    public function reply(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: replying is a discussions-module action.
        $blocked = FeatureGate::require('discussions.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new DiscussionService();

        try {
            $service->reply(
                (int) $id,
                (int) Auth::id(),
                (string) $request->input('body', ''),
                $request->input('parent') !== null && $request->input('parent') !== ''
                    ? (int) $request->input('parent')
                    : null
            );
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        Response::redirect('/discussions/' . (int) $id);
    }

    public function editForm(Request $request, string $id): string
    {
        // WZ-AZ-03 / T-04: editing is a discussions-module action.
        $blocked = FeatureGate::require('discussions.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $service = new DiscussionService();
        $discussion = $service->findVisible((int) $id, (int) Auth::id());

        // Editing is the author's, so a visible discussion this user did not write
        // is a 404 rather than a form they cannot submit.
        if ($discussion === null || (int) $discussion['author_id'] !== (int) Auth::id()) {
            http_response_code(404);
            return view('discussions.missing', []);
        }

        return view('discussions.edit', ['discussion' => $discussion]);
    }

    public function update(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: updating is a discussions-module action.
        $blocked = FeatureGate::require('discussions.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $service = new DiscussionService();
        try {
            $service->edit(
                (int) $id,
                (int) Auth::id(),
                $request->input('title') !== null ? (string) $request->input('title') : null,
                (string) $request->input('body', '')
            );
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/discussions/' . (int) $id);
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
        return '<div class="card">Discussions are not available right now.</div>';
    }
}
