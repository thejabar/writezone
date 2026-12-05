<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Writ;
use App\Services\FeedService;
use App\Services\WritPublisher;
use Core\Authentication\Auth;
use Core\Authorization\Authorization;
use App\Policies\WritPolicy;
use Core\Http\Request;
use Core\Http\Response;

class WritController
{
    public function __construct(
        private readonly WritPublisher $publisher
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
        return view('writs.create');
    }

    public function store(
        Request $request
    ): void {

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

    public function show(
        Request $request,
        string $id
    ): string {

        $writ = Writ::findByPublicId($id);

        if (! $writ) {
            http_response_code(404);
            $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
            $xrw = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
            if (str_contains($accept, 'application/json') || $xrw === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => 'Not Found', 'status' => 404], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return view('errors.404', ['title' => 'Writ Not Found']);
        }

        $isBookmarked = false;
        if (\Core\Authentication\Auth::check()) {
            $isBookmarked = \App\Models\Bookmark::isBookmarked((int) \Core\Authentication\Auth::id(), (int) $writ->id);
        }
        return view('writs.show', [
            'writ' => $writ,
            'comments' => Comment::forWrit(
                (int) $writ->id
            ),
            'isBookmarked' => $isBookmarked,
        ]);
    }

    public function edit(
        Request $request,
        string $id
    ): string {

        $writ = Writ::findByPublicId($id);

        if (! $writ) {
            http_response_code(404);
            $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
            $xrw = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
            if (str_contains($accept, 'application/json') || $xrw === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => 'Not Found', 'status' => 404], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return view('errors.404', ['title' => 'Writ Not Found']);
        }

        if (! Authorization::allows(
            WritPolicy::class,
            'update',
            (int) Auth::id(),
            $writ
        )) {
            http_response_code(403);
            $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
            $xrw = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
            if (str_contains($accept, 'application/json') || $xrw === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => 'Forbidden', 'status' => 403], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return view('errors.403', ['title' => 'Access Denied']);
        }

        return view('writs.edit', [
            'writ' => $writ,
        ]);
    }

    public function update(
        Request $request,
        string $id
    ): void {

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

        $affected = Writ::updateWhere(
            ['content' => $content],
            ['id' => (int) $writ->id, 'user_id' => (int) Auth::id()]
        );
        if ($affected < 1) {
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
