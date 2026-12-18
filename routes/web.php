<?php

declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AnalyticsController;
use App\Controllers\AuthController;
use App\Controllers\BookmarkController;
use App\Controllers\HealthController;
use App\Controllers\CommentController;
use App\Controllers\CommentVoteController;
use App\Controllers\CommunityController;
use App\Controllers\DiscussionController;
use App\Controllers\FollowController;
use App\Controllers\HashtagController;
use App\Controllers\HomeController;
use App\Controllers\LabController;
use App\Controllers\NotificationController;
use App\Controllers\ProfileController;
use App\Controllers\KnowledgeController;
use App\Controllers\QaController;
use App\Controllers\ReactionController;
use App\Controllers\ReportController;
use App\Controllers\SearchController;
use App\Controllers\TagController;
use App\Controllers\TimelineController;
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
    | Account lifecycle (WZ-AZ-20 / WP-13, domain A)
    |--------------------------------------------------------------------------
    |
    | Password recovery and the account lifecycle surfaces. The request
    | endpoint carries the password_recovery rate-limit profile (the existing
    | limiter); the signed-in actions carry auth_action. The forgot-password
    | response is identical whether or not the account exists.
    */

    $router
        ->get('/password/forgot', [
            AccountController::class,
            'showForgot',
        ]);

    $router
        ->middleware(['ratelimit','csrf'])
        ->post('/password/forgot', [
            AccountController::class,
            'sendForgot',
        ]);

    $router
        ->get('/password/reset', [
            AccountController::class,
            'showReset',
        ]);

    $router
        ->middleware(['ratelimit','csrf'])
        ->post('/password/reset', [
            AccountController::class,
            'sendReset',
        ]);

    $router
        ->middleware('auth')
        ->get('/account', [
            AccountController::class,
            'showAccount',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/account/password', [
            AccountController::class,
            'changePassword',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/account/close', [
            AccountController::class,
            'closeAccount',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    */

    /**
     * WZ-41 Stage 9: the dashboard is an administrative surface, and
     * admin.enabled governs whether it is available at all. The auth middleware
     * decides who may sign in; this switch decides whether the capability exists.
     * Neither is the other.
     */
    $router
        ->middleware('auth')
        ->get('/dashboard', function (Request $request) {
            $blocked = \App\Services\FeatureGate::require('admin.enabled', $request);
            if ($blocked !== null) {
                return $blocked;
            }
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

    // WZ-AZ-24 / WP-09: the draft management surface. Registered BEFORE
    // /writs/{id} on purpose: the router matches in registration order, so
    // a literal route must precede the parameterised one or 'drafts' would
    // resolve as a public_id (the same reason /writs/create sits here).
    $router
        ->middleware('auth')
        ->get('/writs/drafts', [
            WritController::class,
            'drafts',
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

    // WZ-AZ-24 / WP-09: draft save + lifecycle transitions, every one
    // through the authoritative workflow (D-006) behind the publishing
    // gate, ownership and CSRF/ratelimit like every state change.
    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/draft', [
            WritController::class,
            'storeDraft',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/{id}/publish', [
            WritController::class,
            'publish',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/{id}/archive', [
            WritController::class,
            'archive',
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
    | Profile editing (WZ-AZ-26 / WP-15)
    |--------------------------------------------------------------------------
    |
    | The owner's own profile edit surface. Auth-gated; the write targets
    | Auth::id(), never request input, so there is no identifier to tamper
    | into editing someone else's profile. The POST carries ratelimit + csrf
    | like every state change.
    */

    $router
        ->middleware('auth')
        ->get('/profile/edit', [
            ProfileController::class,
            'editForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/profile/edit', [
            ProfileController::class,
            'update',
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

    /**
     * WZ-40: unfollow.
     *
     * FollowController::unfollow has existed since WZ-35, and no route exposed
     * it, so a follow was permanent from the interface: the only way out was a
     * direct database edit. Unfollowing is idempotent, because a double-submit
     * or a stale tab must not surface a failure for work that is already in the
     * requested state.
     */
    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/unfollow/{id:[1-9][0-9]*}', [
            FollowController::class,
            'unfollow',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Follower lists (WZ-AZ-27 / BT4-01)
    |--------------------------------------------------------------------------
    |
    | The relationship becomes browsable: the profile has always shown the
    | counts; these pages show the people behind them. Public data under the
    | existing follow convention (no new access rule); the controller gates
    | the capability switch (G3) and an unknown handle is the same 404 the
    | profile page produces.
    */

    $router->get('/@{handle}/followers', [
        FollowController::class,
        'followers',
    ]);

    $router->get('/@{handle}/following', [
        FollowController::class,
        'following',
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

    // WZ-AZ-25 / T-09: unsave. The owner-scoped delete behind the same
    // auth + ratelimit + csrf composition as the save; idempotent, and the
    // response reveals nothing about content or bookmark state.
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

    /**
     * WZ-38: dismiss a single notification. The id is a positive integer so a
     * non-numeric or negative segment cannot reach the controller, and the
     * controller itself matches the row against the acting user, so an id
     * belonging to someone else is a no-op rather than another user's state.
     */
    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/notifications/{id:[1-9][0-9]*}/read', [
            NotificationController::class,
            'markOne',
        ]);

    /**
     * WZ-40: notification preferences.
     *
     * A preference decides delivery, not permission, so it is a user's own
     * setting rather than an administrative one.
     */
    $router
        ->middleware(['auth'])
        ->get('/notifications/preferences', [
            NotificationController::class,
            'preferences',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/notifications/preferences', [
            NotificationController::class,
            'savePreferences',
        ]);

    /**
     * WZ-40: the timelines.
     *
     * TimelineService has existed since WZ-38 Stage 4 with visibility,
     * restriction and cursor pagination, and had no route. The switch decides
     * whether the capability is available, so a disabled timeline is a 503 rather
     * than an empty page that looks like a feature nobody used.
     */
    $router
        ->middleware(['auth'])
        ->get('/timeline', [
            TimelineController::class,
            'index',
        ]);

    $router
        ->middleware(['auth'])
        ->get('/timeline/following', [
            TimelineController::class,
            'following',
        ]);

    $router
        ->middleware(['auth'])
        ->get('/communities/{id:[1-9][0-9]*}/timeline', [
            TimelineController::class,
            'community',
        ]);

    /**
     * WZ-41: discussions.
     *
     * DiscussionService has existed since WZ-37 with threaded replies, visibility
     * enforced in SQL on every read and ownership enforced on every mutation, and
     * had no interface. Visibility is decided by the service; this router does not
     * carry a visibility decision of its own.
     */
    $router
        ->get('/discussions', [
            DiscussionController::class,
            'index',
        ]);

    $router
        ->middleware(['auth','ratelimit'])
        ->get('/discussions/create', [
            DiscussionController::class,
            'createForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/discussions', [
            DiscussionController::class,
            'store',
        ]);

    $router
        ->get('/discussions/{id:[1-9][0-9]*}', [
            DiscussionController::class,
            'show',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/discussions/{id:[1-9][0-9]*}/reply', [
            DiscussionController::class,
            'reply',
        ]);

    $router
        ->middleware(['auth','ratelimit'])
        ->get('/discussions/{id:[1-9][0-9]*}/edit', [
            DiscussionController::class,
            'editForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/discussions/{id:[1-9][0-9]*}', [
            DiscussionController::class,
            'update',
        ]);

    // Community-scoped discussion listing and creation.
    $router
        ->get('/communities/{id:[1-9][0-9]*}/discussions', [
            DiscussionController::class,
            'index',
        ]);

    $router
        ->middleware(['auth','ratelimit'])
        ->get('/communities/{id:[1-9][0-9]*}/discussions/create', [
            DiscussionController::class,
            'createForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/discussions', [
            DiscussionController::class,
            'store',
        ]);

    /**
     * WZ-41 continuation: knowledge-graph navigation.
     *
     * Traversal existed since WZ-38 and returned identifiers only, so it was not
     * a surface a user could read through. This route makes it one, gated on the
     * knowledge_graph switch. The restriction rule is enforced inside the
     * service's hydration query, not here and not in the view.
     */
    $router
        ->get('/writs/{id}/related', [
            KnowledgeController::class,
            'related',
        ]);

    /**
     * WZ-41: questions and answers.
     *
     * QaService has existed since WZ-37 with questions, answers, accepted answers
     * and question followers, and had no interface. Accepting an answer is
     * authorised in the service against the question's author, not here.
     */
    $router
        ->get('/questions', [
            QaController::class,
            'index',
        ]);

    $router
        ->get('/questions/unanswered', [
            QaController::class,
            'unanswered',
        ]);

    $router
        ->middleware(['auth','ratelimit'])
        ->get('/questions/create', [
            QaController::class,
            'createForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/questions', [
            QaController::class,
            'store',
        ]);

    $router
        ->get('/questions/{id:[1-9][0-9]*}', [
            QaController::class,
            'show',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/questions/{id:[1-9][0-9]*}/answer', [
            QaController::class,
            'answer',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/questions/{id:[1-9][0-9]*}/accept', [
            QaController::class,
            'accept',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/questions/{id:[1-9][0-9]*}/follow', [
            QaController::class,
            'follow',
        ]);

    $router
        ->middleware(['auth','ratelimit'])
        ->get('/questions/{id:[1-9][0-9]*}/edit', [
            QaController::class,
            'editForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/questions/{id:[1-9][0-9]*}', [
            QaController::class,
            'update',
        ]);

    // Community-scoped questions.
    $router
        ->get('/communities/{id:[1-9][0-9]*}/questions', [
            QaController::class,
            'index',
        ]);

    $router
        ->middleware(['auth','ratelimit'])
        ->get('/communities/{id:[1-9][0-9]*}/questions/create', [
            QaController::class,
            'createForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/questions', [
            QaController::class,
            'store',
        ]);

    /**
     * WZ-41: communities.
     *
     * CommunityService has existed since WZ-36 with membership, roles, requests,
     * approval and a visibility decision, and had no interface. Every read goes
     * through the service, which already filters in SQL, and the profile is
     * resolved through canSee() before anything is rendered: this router does not
     * carry a visibility decision of its own.
     */
    $router
        ->get('/communities', [
            CommunityController::class,
            'index',
        ]);

    $router
        ->middleware(['auth'])
        ->get('/communities/create', [
            CommunityController::class,
            'createForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities', [
            CommunityController::class,
            'store',
        ]);

    $router
        ->get('/communities/{id:[1-9][0-9]*}', [
            CommunityController::class,
            'show',
        ]);

    $router
        ->middleware(['auth'])
        ->get('/communities/{id:[1-9][0-9]*}/edit', [
            CommunityController::class,
            'editForm',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}', [
            CommunityController::class,
            'update',
        ]);

    // Membership actions. Each one re-checks authority in the service; a route
    // carrying 'auth' is not the authorisation decision.
    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/join', [
            CommunityController::class,
            'join',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/leave', [
            CommunityController::class,
            'leave',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/approve', [
            CommunityController::class,
            'approve',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/reject', [
            CommunityController::class,
            'reject',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/role', [
            CommunityController::class,
            'setRole',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/communities/{id:[1-9][0-9]*}/remove', [
            CommunityController::class,
            'removeMember',
        ]);

    /**
     * WZ-38: reacting to content. The kind is a request value, so it is
     * validated in the controller; the route carries the same auth, CSRF and
     * rate-limit boundary as the other state-changing routes.
     */
    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/writs/{id}/react', [
            ReactionController::class,
            'react',
        ]);

    /**
     * WZ-38 Stage 7: reporting content. Any authenticated user may file a report;
     * the reason is a request value and is validated in the controller.
     */
    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/report/{id}', [
            ReportController::class,
            'store',
        ]);

    /**
     * WZ-38 Stage 7: the moderation queue.
     *
     * This route finally puts ContentModerationMiddleware to work - it checks
     * `platform.content.moderate` and had been registered on no route, so the
     * permission existed with nothing behind it. Permission is the middleware's
     * job; the controller does not repeat it, and the route is what makes the
     * boundary real.
     */
    $router
        ->middleware(['auth', 'ratelimit', 'csrf', 'moderate'])
        ->get('/moderation', [
            ReportController::class,
            'queue',
        ]);

    $router
        ->middleware(['auth', 'ratelimit', 'csrf', 'moderate'])
        ->post('/moderation/{id}', [
            ReportController::class,
            'action',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Topic taxonomy (WZ-AZ-21 / WP-07, T-11, D-010)
    |--------------------------------------------------------------------------
    |
    | The browse index is the discovery layer over the canonical tag entity.
    | The lifecycle actions run behind the same moderation boundary as the
    | moderation queue: archiving hides a tag from discovery; it never
    | touches the content that carries it.
    */

    $router->get('/tags', [
        TagController::class,
        'showIndex',
    ]);

    $router
        ->middleware(['auth','ratelimit','csrf','moderate'])
        ->post('/tags/{id:[1-9][0-9]*}/archive', [
            TagController::class,
            'archive',
        ]);

    $router
        ->middleware(['auth','ratelimit','csrf','moderate'])
        ->post('/tags/{id:[1-9][0-9]*}/restore', [
            TagController::class,
            'restore',
        ]);

    /*
    |--------------------------------------------------------------------------
    | Health (WZ-AZ-29 / BT6-04)
    |--------------------------------------------------------------------------
    |
    | A minimal liveness/readiness probe for local and staging operation. No
    | middleware: a monitoring layer must be able to reach it unauthenticated,
    | and the response reports component state only — never user data,
    | configuration values or anything a probe consumer cannot already know.
    | A failed component check degrades the status to 503 so a monitor can
    | alert on it.
    */

    $router->get('/health', [
        HealthController::class,
        'health',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Analytics (WZ-AZ-29 / BT6-01)
    |--------------------------------------------------------------------------
    |
    | Two surfaces, two authorisation postures. The creator's own analytics is
    | gated by the creator_analytics.enabled switch (fail-closed, default off —
    | the switch finally gets its interface) and by authentication; the data is
    | the signed-in user's own. Platform analytics is authorised by the
    | platform.admin.access permission through the existing `admin` middleware
    | (PlatformAdminMiddleware checks the permission and audits) — this is that
    | middleware's first route attachment, and the data is aggregates only.
    */

    $router->middleware(['auth'])
        ->get('/analytics', [
        AnalyticsController::class,
        'index',
    ]);

    $router->middleware(['admin'])
        ->get('/analytics/platform', [
        AnalyticsController::class,
        'platform',
    ]);

    // BT6-10: community-level analytics for the community's managers. The
    // community's own boundary (assertCanManage) decides access - the auth
    // middleware establishes identity, the service decides authority.
    $router->middleware(['auth'])
        ->get('/communities/{id:[1-9][0-9]*}/analytics', [
        AnalyticsController::class,
        'community',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Intelligence Studio
    |--------------------------------------------------------------------------
    |
    | WZ-AZ-28 / batch 5 (BT5-06, F7): the lab surface is an AI-adjacent
    | surface and now carries auth. The product-purpose decision behind the
    | gate: the Intelligence Studio is a local-analysis surface for signed-in
    | users (it writes nothing and calls no external service); removal was
    | the alternative and was not chosen - the surface has a purpose and the
    | authentication boundary is the minimal honest closure. The recorded F7
    | finding's other half (the Python client's production caller + gate)
    | remains open by design: wiring a caller without an approved capability
    | requirement would be capability-first, which the governance document
    | (docs/Intelligence/GOVERNANCE.md) rules out.
    */

    $router->middleware('auth')
        ->get('/lab', [
        LabController::class,
        'index',
    ]);

    $router
        ->middleware(['auth','ratelimit','csrf'])
        ->post('/lab', [
        LabController::class,
        'index',
    ]);
    
    $router
        ->middleware(['auth','ratelimit','csrf'])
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
