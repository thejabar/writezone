<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Services\MentionService;
use App\Services\NotificationService;
use App\Models\Comment;
use App\Models\Writ;
use Core\Authentication\Auth;
use Core\Authorization\Authorization;
use App\Policies\CommentPolicy;
use Core\Http\Request;
use Core\Http\Response;
class CommentController
{
    public function store(
        Request $request,
        string $id
    ): void {
        // WZ-AZ-06 / T-01: commenting is an interaction with readable content.
        // The authoritative writ access policy decides what may be commented
        // on; a writ the viewer cannot read is refused on the same path as a
        // missing one.
        $writ = Writ::viewableByPublicId($id, (int) Auth::id());
        if (! $writ) {
            flash('error', 'Writ not found.');
            Response::redirect('/writs');
            return;
        }
        $content = trim(
            $request->input('content')
        );
        if ($content === '') {
            flash(
                'error',
                'Comment cannot be empty.'
            );
            Response::redirect(
                "/writs/{$writ->public_id}"
            );
            return;
        }
        Comment::create([
            'writ_id'   => (int) $writ->id,
            'user_id'   => Auth::id(),
            'parent_id' => null,
            'content'   => $content,
        ]);
        flash(
            'success',
            'Comment added successfully.'
        );
        Response::redirect(
            "/writs/{$writ->public_id}"
        );
    }
    public function reply(
        Request $request,
        string $id
    ): void {
        $parent = Comment::find((int) $id);
        if (! $parent) {
            flash(
                'error',
                'Comment not found.'
            );
            Response::redirect('/writs');
            return;
        }
        // WZ-AZ-06 / T-01: the reply target is resolved through the
        // authoritative writ access policy, not the raw projection: replying
        // into a writ the viewer cannot read is refused.
        $writ = Writ::viewable(
            (int) $parent->writ_id,
            (int) Auth::id()
        );
        if (! $writ) {
            flash(
                'error',
                'Writ not found.'
            );
            Response::redirect('/writs');
            return;
        }
        $content = trim(
            $request->input('content')
        );
        if ($content === '') {
            flash(
                'error',
                'Reply cannot be empty.'
            );
            Response::redirect(
                "/writs/{$writ->public_id}"
            );
            return;
        }
        $replyId = Comment::create([
    'writ_id'   => (int) $parent->writ_id,
    'user_id'   => Auth::id(),
    'parent_id' => (int) $parent->id,
    'content'   => $content,
]);

MentionService::notifyMentions(
    $content,
    (int) Auth::id(),
    'mention_reply',
    $replyId
);
        if (
            (int) $parent->user_id !== (int) Auth::id()
        ) {
            NotificationService::notify(
                (int) $parent->user_id,
                'reply_created',
                (int) Auth::id(),
                'comment',
                (int) $parent->id,
                ['reply_id' => (int) $replyId],
                // The unit of work is the reply: a redelivered or retried
                // processor for this reply collapses to one notification, while
                // two genuinely separate replies remain two notifications.
                'reply_created:reply:' . (int) $replyId
            );
        }
        flash(
            'success',
            'Reply added successfully.'
        );
        Response::redirect(
            "/writs/{$writ->public_id}"
        );
    }
    public function edit(
        Request $request,
        string $id
    ): string {
        $comment = Comment::findWithAuthor(
            (int) $id
        );
        if (! $comment) {
            return 'Comment not found.';
        }
        if (! Authorization::allows(
            CommentPolicy::class,
            'update',
            (int) Auth::id(),
            $comment
        )) {
            http_response_code(403);
            return 'Unauthorized';
        }
        return view(
            'comments.edit',
            [
                'comment' => $comment,
            ]
        );
    }
    public function update(
        Request $request,
        string $id
    ): void {
        $comment = Comment::find(
            (int) $id
        );
        if (! $comment) {
            flash(
                'error',
                'Comment not found.'
            );
            Response::redirect('/writs');
            return;
        }
        if (! Authorization::allows(
            CommentPolicy::class,
            'update',
            (int) Auth::id(),
            $comment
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
            flash('error', 'Comment cannot be empty.');
            $writ = Writ::findWithAuthor((int) $comment->writ_id);
            Response::redirect("/writs/{$writ->public_id}");
            return;
        }

        $affected = Comment::updateWhere(
            ['content' => $content],
            ['id' => (int) $id, 'user_id' => (int) Auth::id()]
        );
        if ($affected < 1) {
            flash('error', 'Unauthorized.');
            Response::redirect('/writs', 403);
            return;
        }
        $writ = Writ::findWithAuthor(
            (int) $comment->writ_id
        );
        flash(
            'success',
            'Comment updated successfully.'
        );
        Response::redirect(
            "/writs/{$writ->public_id}"
        );
    }
    public function delete(
        Request $request,
        string $id
    ): void {
        $comment = Comment::find(
            (int) $id
        );
        if (! $comment) {
            flash(
                'error',
                'Comment not found.'
            );
            Response::redirect('/writs');
            return;
        }
        if (! Authorization::allows(
            CommentPolicy::class,
            'delete',
            (int) Auth::id(),
            $comment
        )) {
            flash(
                'error',
                'Unauthorized.'
            );
            Response::redirect('/writs', 403);
            return;
        }
        $writ = Writ::findWithAuthor(
            (int) $comment->writ_id
        );
        $affected = Comment::deleteWhere([
            'id' => (int) $id,
            'user_id' => (int) Auth::id(),
        ]);
        if ($affected < 1) {
            flash('error', 'Unauthorized.');
            Response::redirect('/writs', 403);
            return;
        }
        flash(
            'success',
            'Comment deleted successfully.'
        );
        Response::redirect(
            "/writs/{$writ->public_id}"
        );
    }
}
