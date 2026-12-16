<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\TagService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;

/**
 * WZ-AZ-21 / WP-07: the topic discovery surface (T-11, D-010).
 *
 * The browse index is the discovery layer over the canonical tag entity:
 * active tags only, deterministic order, bounded. The lifecycle actions are
 * permissioned at the route (the moderation middleware checks
 * `platform.content.moderate`, the same boundary the moderation queue runs
 * behind) - this controller maps HTTP to the service and nothing else.
 * Archiving hides a tag from discovery; it never touches the content that
 * carries it (D-010: the tag analogue of unlisted content under D-002).
 */
class TagController
{
    public function showIndex(
        Request $request
    ): string {
        return view('tags.index', [
            'tags' => TagService::activeTags(),
        ]);
    }

    public function archive(
        Request $request,
        string $id
    ): string {
        $tag = TagService::find((int) $id);
        if ($tag === null) {
            flash('error', 'That tag could not be found.');

            return Response::redirect('/tags');
        }

        if (! TagService::archive((int) $tag['id'], (int) Auth::id())) {
            // Already archived, or a concurrent transition won: one answer.
            flash('error', 'The tag could not be archived.');

            return Response::redirect('/tags');
        }

        flash('success', 'The tag is archived. It is hidden from discovery; its content is unchanged.');

        return Response::redirect('/tags');
    }

    public function restore(
        Request $request,
        string $id
    ): string {
        $tag = TagService::find((int) $id);
        if ($tag === null) {
            flash('error', 'That tag could not be found.');

            return Response::redirect('/tags');
        }

        if (! TagService::restore((int) $tag['id'], (int) Auth::id())) {
            flash('error', 'The tag could not be restored.');

            return Response::redirect('/tags');
        }

        flash('success', 'The tag is active again and discoverable.');

        return Response::redirect('/tags');
    }
}