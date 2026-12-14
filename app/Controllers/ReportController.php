<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\ModerationService;
use App\Services\ReportingService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
use InvalidArgumentException;
use RuntimeException;

/**
 * WZ-39 / WZ-38 Stage 7: reporting, from a user's side.
 *
 * The subject and the reason both arrive from a form, so both are values a user
 * chose and both are validated here. The service validates them again, because it
 * must not depend on every caller having done so.
 */
class ReportController
{
    public function store(
        Request $request,
        string $id
    ): void {
        $subjectType = trim((string) $request->input('subject_type', 'writ'));
        $reason = trim((string) $request->input('reason', ''));
        $detail = trim((string) $request->input('detail', ''));
        $subjectId = (int) $id;

        // The writ is resolved by its public identifier so a forged numeric id
        // cannot point the report at somebody else's row through a guessable
        // sequence: the public id is looked up, and the row it belongs to is used.
        if ($subjectType === 'writ') {
            $writ = \App\Models\Writ::findByPublicId($id);
            if (! $writ) {
                flash('error', 'Not found.');
                Response::redirect('/');
                return;
            }
            $subjectId = (int) $writ->id;
        }

        try {
            ReportingService::report(
                $subjectType,
                $subjectId,
                (int) Auth::id(),
                $reason,
                $detail
            );
            flash('success', 'Thank you. A moderator will review this.');
        } catch (InvalidArgumentException $e) {
            // A reason the reporter cannot choose is a bad request, not a 500.
            flash('error', 'That report could not be filed.');
        } catch (RuntimeException $e) {
            flash('error', 'That content could not be reported.');
        }

        Response::redirect('/');
    }

    /**
     * The moderator's queue. The route carries the existing
     * ContentModerationMiddleware, which checks `platform.content.moderate`; this
     * action trusts that and does not repeat it.
     */
    public function queue(
        Request $request
    ): string {
        return view(
            'moderation.queue',
            [
                'queue' => ModerationService::queue(50),
                'subjects' => ModerationService::subjects(),
            ]
        );
    }

    /**
     * A moderation action. The moderator, the action and the reason all arrive
     * from a form; the record of what was done is written by the service.
     */
    public function action(
        Request $request,
        string $id
    ): void {
        $subjectType = trim((string) $request->input('subject_type', ''));
        $action = trim((string) $request->input('action', ''));
        $reason = trim((string) $request->input('reason', ''));
        $subjectId = (int) $id;

        try {
            switch ($action) {
                case ModerationService::RESTRICT:
                    ModerationService::restrict($subjectType, $subjectId, (int) Auth::id(), $reason);
                    break;
                case ModerationService::RESTORE:
                    ModerationService::restore($subjectType, $subjectId, (int) Auth::id(), $reason);
                    break;
                case ModerationService::DISMISS:
                    ModerationService::dismiss($subjectType, $subjectId, (int) Auth::id(), $reason);
                    break;
                case ModerationService::ESCALATE:
                    ModerationService::escalate($subjectType, $subjectId, (int) Auth::id(), $reason);
                    break;
                default:
                    throw new InvalidArgumentException('Unknown moderation action.');
            }
            flash('success', 'Recorded.');
        } catch (InvalidArgumentException $e) {
            flash('error', 'That action was refused: ' . $e->getMessage());
        } catch (RuntimeException $e) {
            flash('error', 'That action could not be recorded.');
        }

        Response::redirect('/moderation');
    }
}