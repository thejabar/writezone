<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FeatureGate;
use App\Services\SearchService;
use Core\Http\Request;

class SearchController
{
    public function index(
        Request $request
    ): string {
        // WZ-41 Stage 9: search is a switchable capability, and the results it
        // returns are a read surface. A disabled search returns 503 rather than an
        // empty result page, because an empty page is indistinguishable from a
        // search that found nothing.
        $blocked = FeatureGate::require('search.enabled', $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $query = trim(
            (string) $request->input('q')
        );
        if ($query === '') {
            return view(
                'search.index',
                [
                    'query'   => '',
                    'results' => [
                        'users'    => [],
                        'writs'    => [],
                        'hashtags' => [],
                    ],
                ]
            );
        }
        return view(
            'search.index',
            [
                'query'   => $query,
                'results' => SearchService::searchEverything(
                    $query
                ),
            ]
        );
    }
}