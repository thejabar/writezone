<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FeedService;
use Core\Authentication\Auth;
use Core\Http\Request;

class HomeController
{
    public function index(
        Request $request
    ): string {

        $feed = FeedService::get([
            'viewer_id' => Auth::id(),
        ]);

        $all = $feed->candidates()->all();

        return view(
            'home.index',
            [
                'feed'  => $feed,
                // WZ-AZ-19 / WP-06: the home feed rendered every candidate the
                // engine returned - unbounded. The landing surface is bounded
                // to the 50 most recent while the feed-stack migration (the
                // dead-engine-stack decision) is pending; the recorded gap is
                // that pagination belongs to that migration, not to a patch.
                'writs' => array_slice($all, 0, 50),
            ]
        );

    }
}