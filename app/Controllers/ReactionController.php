<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\ReactionService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
use InvalidArgumentException;
use RuntimeException;

/**
 * WZ-38 Stage 3: reacting to a writ.
 *
 * The kind comes from the request body, so it is a value the user chose and
 * must be validated here rather than deep in the service: an unrecognised kind
 * is a flash-and-return, not a 500. The service still validates it too, because
 * it must not depend on every caller having done so.
 */
class ReactionController
{
    public function react(
        Request $request,
        string $id
    ): void {
        $writ = \App\Models\Writ::findByPublicId($id);

        if (! $writ) {
            flash('error', 'Writ not found.');
            Response::redirect('/writs');
            return;
        }

        $kind = trim((string) $request->input('kind', ReactionService::LIKE));

        try {
            ReactionService::react(
                ReactionService::WRIT,
                (int) $writ->id,
                (int) Auth::id(),
                $kind
            );
        } catch (InvalidArgumentException $e) {
            flash('error', 'Unknown reaction.');
        } catch (RuntimeException $e) {
            flash('error', 'That content cannot be reacted to.');
        }

        Response::redirect('/writs/' . $writ->public_id);
    }
}
