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
}