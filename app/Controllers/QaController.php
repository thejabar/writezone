<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\CommunityService;
use App\Services\FeatureGate;
use App\Services\FeatureSwitches;
use App\Services\QaService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
use RuntimeException;

/**
 * WZ-41 Stage 5: the Q&A surface.
 *
 * QaService has existed since WZ-37 with questions, answers, accepted answers,
 * question followers and visibility enforced in every read, and had no interface.
 *
 * Visibility is decided by the service and nowhere else. A question that does not
 * resolve, or that this user may not see, is a 404 rather than a 403, so a private
 * or community question is indistinguishable from a nonexistent one. Accepting an
 * answer is authorised in the service against the question's author, not against
 * the caller's route.
 */
class QaController
{
    public function index(
        Request $request,
        string $id = ''
    ): string {
        if (! FeatureSwitches::enabled('qa.enabled')) {
            return $this->unavailable();
        }

        if ($id !== '') {
            $service = new CommunityService();
            $community = $service->find((int) $id);
            if ($community === null || ! $service->canSee((array) $community, (int) Auth::id())) {
                http_response_code(404);
                return view('qa.missing', []);
            }

            return view(
                'qa.index',
                [
                    'questions' => (new QaService())->listVisible((int) Auth::id(), null, (int) $id, 30),
                    'community' => $community,
                    'heading' => 'Questions in ' . (string) $community['name'],
                ]
            );
        }

        return view(
            'qa.index',
            [
                'questions' => (new QaService())->listVisible((int) Auth::id(), null, null, 40),
                'community' => null,
                'heading' => 'Questions',
            ]
        );
    }

    public function unanswered(Request $request): string
    {
        if (! FeatureSwitches::enabled('qa.enabled')) {
            return $this->unavailable();
        }

        return view(
            'qa.index',
            [
                'questions' => (new QaService())->unanswered((int) Auth::id(), 40),
                'community' => null,
                'heading' => 'Questions awaiting an answer',
            ]
        );
    }

    public function createForm(Request $request, string $id = ''): string
    {
        if (! FeatureSwitches::enabled('qa.enabled')) {
            return $this->unavailable();
        }
        $this->requireAuth();

        $community = null;
        if ($id !== '') {
            $service = new CommunityService();
            $community = $service->find((int) $id);
            if ($community === null || ! $service->canSee((array) $community, (int) Auth::id())) {
                http_response_code(404);
                return view('qa.missing', []);
            }
        }

        $visibilities = $community === null ? ['public', 'private'] : ['public', 'community'];

        return view(
            'qa.create',
            [
                'community' => $community,
                'visibilities' => $visibilities,
            ]
        );
    }

    public function store(Request $request, string $id = ''): void
    {
        // WZ-AZ-03 / T-04: asking is the capability the qa switch governs; the
        // read and form surfaces were already gated and the write surface was
        // the bypass.
        $blocked = FeatureGate::require('qa.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new QaService();

        try {
            $question = $service->ask(
                (int) Auth::id(),
                (string) $request->input('title', ''),
                (string) $request->input('body', ''),
                $id !== '' ? (int) $id : null,
                null,
                $request->input('topic') !== null ? (string) $request->input('topic') : null,
                (string) $request->input('visibility', 'public')
            );
            Response::redirect('/questions/' . $question['id']);
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
            Response::redirect($id !== '' ? '/communities/' . $id . '/questions/create' : '/questions/create');
        }
    }

    public function show(
        Request $request,
        string $id
    ): string {
        if (! FeatureSwitches::enabled('qa.enabled')) {
            return $this->unavailable();
        }

        $service = new QaService();
        $question = $service->findVisible((int) $id, (int) Auth::id());

        if ($question === null) {
            http_response_code(404);
            return view('qa.missing', []);
        }

        return view(
            'qa.show',
            [
                'question' => $question,
                'answers' => $service->answers((int) $id, (int) Auth::id()),
                'isAuthor' => Auth::check() && (int) Auth::id() === (int) $question['author_id'],
            ]
        );
    }

    public function answer(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: answering is a qa-module action.
        $blocked = FeatureGate::require('qa.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new QaService();

        try {
            $service->answer((int) $id, (int) Auth::id(), (string) $request->input('body', ''));
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        Response::redirect('/questions/' . (int) $id);
    }

    /**
     * Accept an answer. The service authorises this against the question's author,
     * so a route cannot offer it to somebody who does not own the question.
     */
    public function accept(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: accepting an answer is a qa-module action.
        $blocked = FeatureGate::require('qa.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        $service = new QaService();

        try {
            $service->accept((int) $id, (int) Auth::id(), (int) $request->input('answer', 0));
            flash('success', 'Answer accepted.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        Response::redirect('/questions/' . (int) $id);
    }

    public function follow(Request $request, string $id): void
    {
        // WZ-AZ-03 / T-04: following a question is a qa-module action. Unlike
        // the user-follow exit path, question following has no unfollow route,
        // so there is no trap to preserve by leaving it open; the gate applies.
        $blocked = FeatureGate::require('qa.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }

        $this->requireAuth();
        try {
            (new QaService())->follow((int) $id, (int) Auth::id());
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        Response::redirect('/questions/' . (int) $id);
    }

    /**
     * WZ-AZ-08 / T-16: the edit form. The route existed since WZ-37 pointing
     * at a method that never did; the router now fails closed on a missing
     * handler, and this is the handler. Editing is the author's: a question
     * that is not the author's, not visible, restricted, or no longer open
     * gets the same privacy-preserving 404 the question pages use, so a
     * stranger cannot confirm the question exists.
     */
    public function editForm(
        Request $request,
        string $id
    ): string {
        $blocked = FeatureGate::require('qa.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }
        $this->requireAuth();

        $question = (new QaService())->findVisible((int) $id, (int) Auth::id());
        if (
            $question === null
            || (int) $question['author_id'] !== (int) Auth::id()
            || ($question['status'] ?? '') !== 'open'
        ) {
            http_response_code(404);
            return view('qa.missing', []);
        }

        return view('qa.edit', ['question' => $question]);
    }

    /**
     * WZ-AZ-08 / T-16: the edit submission. The service authorises the
     * authorship and the open state; a refusal flashes and returns to the
     * question, exactly as the other QA write paths do.
     */
    public function update(Request $request, string $id): void
    {
        $blocked = FeatureGate::require('qa.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/');
            return;
        }
        $this->requireAuth();

        $service = new QaService();
        try {
            $service->update(
                (int) $id,
                (int) Auth::id(),
                (string) $request->input('title', ''),
                (string) $request->input('body', '')
            );
            flash('success', 'Question updated.');
        } catch (RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        Response::redirect('/questions/' . (int) $id);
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
        return '<div class="card">Questions are not available right now.</div>';
    }
}
