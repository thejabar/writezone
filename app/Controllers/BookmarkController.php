<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Models\Bookmark;
use App\Models\Writ;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
class BookmarkController
{
    public function store(
        Request $request,
        string $id
    ): void {
        // WZ-AZ-06 / T-01: a bookmark must never grant access to content the
        // user cannot otherwise read. The save is refused for anything the
        // authoritative writ access policy does not give this viewer, and the
        // refusal is indistinguishable from the not-found path.
        $writ = Writ::viewableByPublicId($id, (int) Auth::id());
        if (! $writ) {
            flash('error', 'Writ not found.');
            Response::redirect('/writs');
            return;
        }
        if (! Bookmark::isBookmarked(
            (int) Auth::id(),
            (int) $writ->id
        )) {
            try {
                Bookmark::create([
                    'user_id' => (int) Auth::id(),
                    'writ_id' => (int) $writ->id,
                ]);
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
            }
        }
        Response::redirect(
            "/writs/{$writ->public_id}"
        );
    }
    public function index(
        Request $request
    ): string {
        return view(
            'bookmarks.index',
            [
                'writs' => Bookmark::forUser(
                    (int) Auth::id()
                ),
            ]
        );
    }

    /**
     * WZ-AZ-25 / T-09: unsave - remove the owner's bookmark of a writ.
     *
     * The removal is owner-scoped in the model (Bookmark::remove keys on
     * user_id), so a caller can only ever remove their OWN bookmark - the
     * ownership predicate is in the WHERE clause, not a check that could be
     * bypassed. The response is deliberately identical whether the writ
     * exists, whether the bookmark exists, or neither: the same redirect and
     * the same flash, so the endpoint reveals nothing about content the
     * viewer cannot read and confirms nothing about bookmark state. Idempotent
     * by construction - an already-absent bookmark removes zero rows and is
     * not an error (the same contract the save side has via the unique key).
     *
     * A bookmark is a pointer, never an access grant: removing the pointer is
     * a data operation on the owner's own row, and the content the pointer
     * referred to is re-authorised on its own surface regardless (T-01).
     */
    public function destroy(
        Request $request,
        string $id
    ): void {
        // Resolve the public_id to the row the delete is scoped to. The writ's
        // current state is irrelevant to removing the owner's own bookmark
        // reference; an unresolvable id simply removes nothing.
        $writ = Writ::findByPublicId($id);
        if ($writ !== null) {
            Bookmark::remove((int) Auth::id(), (int) $writ->id);
        }

        flash('success', 'Bookmark removed.');
        Response::redirect('/bookmarks');
    }
}