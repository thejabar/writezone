<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FeatureGate;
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
        // WZ-AZ-03 / T-03: reactions are a switchable capability and this route
        // is its interface, so the gate belongs here and not only in navigation:
        // a direct POST while the switch is off must not create a reaction.
        // FeatureGate fails closed, and a blocked action redirects to the writs
        // index rather than rendering an error page for a state change.
        $blocked = FeatureGate::require('reactions.enabled', $request);
        if ($blocked !== null) {
            Response::redirect('/writs');
            return;
        }

        // WZ-AZ-06 / T-01: reacting is an interaction with readable content.
        // The authoritative writ access policy decides what may be reacted to;
        // a writ the viewer cannot read takes the same not-found path.
        $writ = \App\Models\Writ::viewableByPublicId($id, (int) Auth::id());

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
