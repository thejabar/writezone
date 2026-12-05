<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\BookmarkController;
use App\Controllers\CommentController;
use App\Controllers\CommentVoteController;
use App\Controllers\FollowController;
use App\Controllers\HashtagController;
use App\Controllers\HomeController;
use App\Controllers\LabController;
use App\Controllers\NotificationController;
use App\Controllers\ProfileController;
use App\Controllers\SearchController;
use App\Controllers\WritController;
use Core\Http\Request;
use Core\Routing\Router;

return static function (Router $router): void {

    /*
    |--------------------------------------------------------------------------
    | Public
    |--------------------------------------------------------------------------
    */

    $router->get('/', [
        HomeController::class,
        'index',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware('guest')
        ->get('/login', [
            AuthController::class,
            'showLogin',
        ]);

    $router
        ->middleware(['guest','ratelimit','csrf'])
        ->post('/login', [
            AuthController::class,
            'login',
        ]);

    $router
        ->middleware('guest')
        ->get('/register', [
            AuthController::class,
            'showRegister',
        ]);

    $router
        ->middleware(['guest','ratelimit','csrf'])
        ->post('/register', [
            AuthController::class,
            'register',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/logout', [
        AuthController::class,
        'logout',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware('auth')
        ->get('/dashboard', function (Request $request) {
            return view('dashboard.index');
        });

    /*
    |--------------------------------------------------------------------------
    | Writs
    |--------------------------------------------------------------------------
    */

    $router->get('/writs', [
        WritController::class,
        'index',
    ]);

    $router
        ->middleware('auth')
        ->get('/writs/create', [
            WritController::class,
            'create',
        ]);

    $router->get('/writs/{id}', [
        WritController::class,
        'show',
    ]);


    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs', [
            WritController::class,
            'store',
        ]);

    $router
        ->middleware('auth')
        ->get('/writs/{id}/edit', [
            WritController::class,
            'edit',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/{id}/update', [
            WritController::class,
            'update',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/{id}/delete', [
            WritController::class,
            'delete',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Search & Discovery
    |--------------------------------------------------------------------------
    */

    $router->get('/search', [
        SearchController::class,
        'index',
    ]);

    $router->get('/hashtags/{tag}', [
        HashtagController::class,
        'show',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Profiles
    |--------------------------------------------------------------------------
    */

    $router->get('/@{handle}', [
        ProfileController::class,
        'show',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Comments
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/{id}/comments', [
            CommentController::class,
            'store',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/comments/{id:[1-9][0-9]*}/reply', [
            CommentController::class,
            'reply',
        ]);

    $router
        ->middleware('auth')
        ->get('/comments/{id:[1-9][0-9]*}/edit', [
            CommentController::class,
            'edit',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/comments/{id:[1-9][0-9]*}/update', [
            CommentController::class,
            'update',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/comments/{id:[1-9][0-9]*}/delete', [
            CommentController::class,
            'delete',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Comment Voting
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/comments/{id:[1-9][0-9]*}/upvote', [
            CommentVoteController::class,
            'upvote',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/comments/{id:[1-9][0-9]*}/downvote', [
            CommentVoteController::class,
            'downvote',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Social
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/follow/{id:[1-9][0-9]*}', [
            FollowController::class,
            'follow',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/unfollow/{id:[1-9][0-9]*}', [
            FollowController::class,
            'unfollow',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Bookmarks
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware('auth')
        ->get('/bookmarks', [
            BookmarkController::class,
            'index',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/bookmarks/{id}', [
            BookmarkController::class,
            'store',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/bookmarks/{id}/delete', [
            BookmarkController::class,
            'destroy',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */

    $router
        ->middleware('auth')
        ->get('/notifications', [
            NotificationController::class,
            'index',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/notifications/read', [
            NotificationController::class,
            'markRead',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Intelligence Studio
    |--------------------------------------------------------------------------
    */

    $router->get('/lab', [
        LabController::class,
        'index',
    ]);

    $router
        ->middleware(['ratelimit','csrf'])
        ->post('/lab', [
        LabController::class,
        'index',
    ]);
    
    $router
        ->middleware(['ratelimit','csrf'])
        ->post('/lab/analyze', [
    LabController::class,
    'analyze',
]);

    /*
    |--------------------------------------------------------------------------
    | Admin (Future)
    |--------------------------------------------------------------------------
    |
    | Reserved for future administration routes.
    |
    */
};
