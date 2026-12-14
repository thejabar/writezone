<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Notification;
use App\Services\NotificationDispatcher;
use App\Services\NotificationService;
use App\Services\NotificationLinks;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;

class NotificationController
{
    public function index(
        Request $request
    ): string {
        $userId = (int) Auth::id();
        $category = trim((string) $request->input('category', ''));
        $cursor = $request->input('cursor') !== null && $request->input('cursor') !== ''
            ? (int) $request->input('cursor')
            : null;

        // The category filter maps to a notification type, so the page state is
        // carried in the query string and the pagination cursor survives it.
        $type = $category !== '' ? (NotificationService::categories()[$category] ?? null) : null;

        $page = NotificationService::page($userId, 20, $cursor, $type);

        foreach ($page['items'] as $i => $item) {
            $page['items'][$i]['url'] = NotificationLinks::for($item);
            $page['items'][$i]['label'] = NotificationLinks::label($item);
            $page['items'][$i]['category'] = NotificationLinks::category((string) $item['type']);
        }

        return view(
            'notifications.index',
            [
                'notifications' => $page['items'],
                'nextCursor' => $page['next_cursor'],
                'category' => $category,
                'unreadOnly' => trim((string) $request->input('filter', '')) === 'unread',
                'categories' => NotificationService::categories(),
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

    /**
     * WZ-40: notification preferences.
     *
     * A preference decides delivery, never permission: it cannot grant access to
     * anything, and it cannot stop a moderation outcome that must be delivered.
     */
    public function preferences(Request $request): string
    {
        $userId = (int) Auth::id();

        return view(
            'notifications.preferences',
            [
                'preferences' => NotificationDispatcher::preferencesFor($userId),
            ]
        );
    }

    public function savePreferences(Request $request): void
    {
        $userId = (int) Auth::id();

        // Every controllable type is submitted, so a checkbox left unchecked is
        // an explicit "off" rather than an absent key that means nothing.
        foreach (NotificationDispatcher::preferenceTypes() as $type) {
            $enabled = $request->input('pref_' . $type) !== null;
            NotificationDispatcher::setPreference($userId, $type, $enabled);
        }

        Response::redirect('/notifications/preferences');
    }
}