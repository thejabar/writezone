<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Notification;
use App\Services\NotificationService;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;

class NotificationController
{
    public function index(
        Request $request
    ): string {
        return view(
            'notifications.index',
            [
                'notifications' => Notification::forUser(
                    (int) Auth::id()
                ),
            ]
        );
    }

    public function markRead(
        Request $request
    ): void {
        Notification::markAllRead(
            (int) Auth::id()
        );
        Response::redirect('/notifications');
    }

    /**
     * WZ-38: dismiss one notification.
     *
     * The id arrives from the URL and the acting user from the session, so both
     * are passed to the service and it matches on the pair. An id that belongs
     * to another user silently does nothing instead of updating a foreign row.
     */
    public function markOne(
        Request $request,
        string $id
    ): void {
        NotificationService::markRead(
            (int) $id,
            (int) Auth::id()
        );
        Response::redirect('/notifications');
    }
}