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
        $writ = Writ::findByPublicId($id);
        if (! $writ) {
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

    public function destroy(Request $request, string $id): void
    {
        $writ = Writ::findByPublicId($id);
        if (! $writ) {
            Response::redirect('/writs');
            return;
        }
        Bookmark::remove((int) Auth::id(), (int) $writ->id);
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $path = parse_url($referer, PHP_URL_PATH);
        if (is_string($path) && $path === '/bookmarks') {
            Response::redirect('/bookmarks');
            return;
        }
        Response::redirect("/writs/{$writ->public_id}");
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