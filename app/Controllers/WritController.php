<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Bookmark;
use App\Models\Comment;
use App\Models\Writ;
use App\Services\FeatureGate;
    use App\Services\FeedService;
use App\Services\WritPublisher;
use App\Services\WritWorkflow;
use Core\Authentication\Auth;
use Core\Authorization\Authorization;
use App\Policies\WritPolicy;
use Core\Http\Request;
use Core\Http\Response;
use RuntimeException;

class WritController
{
    public function __construct(
        private readonly WritPublisher $publisher,
        private readonly WritWorkflow $workflow
    ) {
    }

    public function index(
    Request $request
): string {

    $feed = FeedService::get([
        'viewer_id' => Auth::id(),
    ]);

    return view(
        'writs.index',
        [
            'feed'  => $feed,
            'writs' => $feed
                ->candidates()
                ->all(),
        ]
    );
}

    public function create(
        Request $request
    ): string {
        // WZ-41 Stage 9: creating a writ is the capability the publishing switch
        // governs. Reading existing writs stays available - a switch disables the
        // action, not the archive.
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        return view('writs.create');
    }

    public function store(
        Request $request
    ): void {
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }


        $content = trim((string) $request->input('content', ''));

        if ($content === '') {
            flash('error', 'Writ cannot be empty.');
            Response::redirect('/writs/create');
            return;
        }

        $result = $this->publisher->publish(
            (int) Auth::id(),
            $content
        );

        flash(
            'success',
            'Writ published successfully.'
        );

        Response::redirect(
            "/writs/{$result['public_id']}"
        );

        return;
    }

    /**
     * WZ-AZ-24 / WP-09: save a draft. The draft goes through the
     * authoritative workflow (D-006 - no direct write path): version 1 is
     * recorded in the same transaction (WP-01) and no publish event is
     * emitted, because nothing is public yet.
     */
    public function storeDraft(
        Request $request
    ): void {
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }

        $content = trim((string) $request->input('content', ''));

        if ($content === '') {
            flash('error', 'A draft cannot be empty.');
            Response::redirect('/writs/create');
            return;
        }

        $this->workflow->createDraft((int) Auth::id(), $content);

        flash('success', 'Draft saved.');
        Response::redirect('/writs/drafts');
    }

    /**
     * WZ-AZ-24 / WP-09: the draft management surface - the owner's own
     * drafts. Gated with the publishing capability it manages (the switch
     * disables the action, and draft management is an action surface; the
     * owner's reading of existing drafts through T-01's owner branch is
     * untouched), and the listing composes the T-01 restriction convention:
     * a restricted owner draft is hidden from everyone, the owner included.
     */
    public function drafts(
        Request $request
    ): string {
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        return view('writs.drafts', [
            'drafts' => Writ::draftsFor((int) Auth::id()),
        ]);
    }

    /**
     * WZ-AZ-24 / WP-09: publish a draft through the authoritative workflow.
     * Ownership is checked through the policy and re-checked by the workflow
     * (defence in depth, the update() pattern); the workflow refuses an
     * already-published writ, and the refusal maps to a generic failure -
     * the response never explains lifecycle state to a non-owner.
     */
    public function publish(
        Request $request,
        string $id
    ): void {
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }

        $writ = Writ::findByPublicId($id);

        if (! $writ) {
            flash('error', 'Writ not found.');
            Response::redirect('/writs/drafts');
            return;
        }

        if (! Authorization::allows(
            WritPolicy::class,
            'update',
            (int) Auth::id(),
            $writ
        )) {
            flash('error', 'Unauthorized.');
            Response::redirect('/writs', 403);
            return;
        }

        try {
            $this->workflow->publish((int) $writ->id, (int) Auth::id());
        } catch (RuntimeException) {
            flash('error', 'The draft could not be published.');
            Response::redirect('/writs/drafts');
            return;
        }

        flash('success', 'Writ published.');
        Response::redirect("/writs/{$writ->public_id}");
    }

    /**
     * WZ-AZ-24 / WP-09: archive a draft through the authoritative workflow
     * (the test-only trigger becomes a production path; the durable
     * writ.archived event already exists, WP-02). The workflow records the
     * archive as a version and refuses a re-archive; both map to the same
     * generic failure.
     */
    public function archive(
        Request $request,
        string $id
    ): void {
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }

        $writ = Writ::findByPublicId($id);

        if (! $writ) {
            flash('error', 'Writ not found.');
            Response::redirect('/writs/drafts');
            return;
        }

        if (! Authorization::allows(
            WritPolicy::class,
            'update',
            (int) Auth::id(),
            $writ
        )) {
            flash('error', 'Unauthorized.');
            Response::redirect('/writs', 403);
            return;
        }

        try {
            $this->workflow->archive((int) $writ->id, (int) Auth::id());
        } catch (RuntimeException) {
            flash('error', 'The draft could not be archived.');
            Response::redirect('/writs/drafts');
            return;
        }

        flash('success', 'Draft archived.');
        Response::redirect('/writs/drafts');
    }

    public function show(
        Request $request,
        string $id
    ): string {

        // WZ-AZ-06 / T-01: the detail page resolves through the one
        // authoritative writ access policy. Content the viewer may not read -
        // somebody else's draft, private or archived writ, or anything a
        // moderation restriction covers - is a 404 that does not distinguish
        // hidden from nonexistent, the convention the other privacy-preserving
        // not-found pages follow. Before this stage the page served whatever
        // findByPublicId() returned, drafts and restricted content included.
        $writ = Writ::viewableByPublicId($id, (int) Auth::id());

        if (! $writ) {
            http_response_code(404);
            return view('writs.missing', []);
        }

        return view('writs.show', [
            'writ' => $writ,
            // WZ-AZ-25 / T-09: the saved state, so the detail page can offer
            // unsave where it offers save. Anonymous viewers resolve to
            // user_id 0, which owns no bookmark - the state is simply false.
            'bookmarked' => Bookmark::isBookmarked(
                (int) Auth::id(),
                (int) $writ->id
            ),
            'comments' => Comment::forWrit(
                (int) $writ->id
            ),
        ]);
    }

    public function edit(
        Request $request,
        string $id
    ): string {

        // WZ-AZ-03 / T-04: editing is an action the publishing switch governs,
        // exactly as creating is; only reading stays available while it is off,
        // per the principle stated on create(): a switch disables the action,
        // not the archive.
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $writ = Writ::findByPublicId($id);

        if (! $writ) {
            return 'Writ not found.';
        }

        if (! Authorization::allows(
            WritPolicy::class,
            'update',
            (int) Auth::id(),
            $writ
        )) {
            http_response_code(403);
            return 'Unauthorized';
        }

        return view('writs.edit', [
            'writ' => $writ,
        ]);
    }

    public function update(
        Request $request,
        string $id
    ): void {

        // WZ-AZ-03 / T-04: the publishing gate, as on create() and store().
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }

        $writ = Writ::findByPublicId($id);

        if (! $writ) {

            flash(
                'error',
                'Writ not found.'
            );

            Response::redirect('/writs');

            return;
        }

        if (! Authorization::allows(
            WritPolicy::class,
            'update',
            (int) Auth::id(),
            $writ
        )) {

            flash(
                'error',
                'Unauthorized.'
            );

            Response::redirect('/writs', 403);

            return;
        }

        $content = trim((string) $request->input('content', ''));

        if ($content === '') {
            flash('error', 'Writ cannot be empty.');
            Response::redirect("/writs/{$writ->public_id}/edit");
            return;
        }

        // WP-01 / D-006: the edit goes through the authoritative workflow, so
        // every successful live edit records its immutable version in the same
        // transaction as the content update. Before this stage the controller
        // wrote the row directly and the edit destroyed the history silently.
        // The workflow re-checks ownership independently of the policy check
        // above (defence in depth); a refusal maps to the same response the
        // direct write path produced.
        try {
            $this->workflow->edit(
                (int) $writ->id,
                (int) Auth::id(),
                $content,
                'web edit'
            );
        } catch (RuntimeException) {
            flash('error', 'Unauthorized.');
            Response::redirect('/writs', 403);
            return;
        }

        flash(
            'success',
            'Writ updated successfully.'
        );

        Response::redirect(
            "/writs/{$writ->public_id}"
        );

        return;
    }

    public function delete(
        Request $request,
        string $id
    ): void {

        // WZ-AZ-03 / T-04: deletion is a publishing-module action and is gated
        // with it. Reading the archive remains available while publishing is
        // off; removing content is an action, and actions fail closed.
        $blocked = FeatureGate::require('publishing.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }

        $writ = Writ::findByPublicId($id);

        if (! $writ) {

            flash(
                'error',
                'Writ not found.'
            );

            Response::redirect('/writs');

            return;
        }

        if (! Authorization::allows(
            WritPolicy::class,
            'delete',
            (int) Auth::id(),
            $writ
        )) {

            flash(
                'error',
                'Unauthorized.'
            );

            Response::redirect('/writs', 403);

            return;
        }

        $affected = Writ::deleteWhere([
            'id' => (int) $writ->id,
            'user_id' => (int) Auth::id(),
        ]);
        if ($affected < 1) {
            flash('error', 'Unauthorized.');
            Response::redirect('/writs', 403);
            return;
        }

        flash(
            'success',
            'Writ deleted successfully.'
        );

        Response::redirect('/writs');

        return;
    }
}
