<?php

declare(strict_types=1);

/**
 * WZ-39: the Module and Feature Control System.
 *
 * `config/features.php` was a 0-byte file and nothing in the application read a
 * `features` key: WriteZone had 18 services and 24 tables with no way to enable,
 * disable, test or isolate a capability. This file is that register.
 *
 * three rules the whole system obeys:
 *
 *   1. A switch NEVER grants permission. Authentication, authorisation, ownership
 *      and privacy checks run regardless of any switch. Enabling a module does
 *      not grant anyone access to it.
 *   2. Security-sensitive behaviour FAILS CLOSED. Anything marked `fails_closed`
 *      is OFF when its configuration is missing, unreadable or unparseable - a
 *      broken switch must not silently open a door.
 *   3. Disabling a module must not disable security controls. `security.*`
 *      entries are controls, not capabilities, and cannot be switched off.
 *
 * State resolution order: the database's enabled flag for the environment, then
 * the `WZ_FEATURE_<KEY>` environment variable, then this `default` value. The
 * database is the administrative record; the environment is the per-run override;
 * the default here is the safe floor.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Capability switches
    |--------------------------------------------------------------------------
    | `key` is the switch identifier. `module` groups capabilities. `requires`
    | lists keys that must be enabled for this one to be enabled: a dependent
    | switch cannot be turned on while its dependency is off, so a half-enabled
    | module cannot be produced by accident.
    */
    'switches' => [

        // ---- Publishing -------------------------------------------------------------
        'publishing.enabled' => [
            'label' => 'Publishing',
            'module' => 'publishing',
            'default' => true,
            'description' => 'Creating, editing, publishing and archiving writs.',
            'requires' => [],
        ],

        // ---- Communities ------------------------------------------------------------
        'communities.enabled' => [
            'label' => 'Communities',
            'module' => 'communities',
            'default' => true,
            'description' => 'Communities, membership and community timelines.',
            'requires' => [],
        ],

        // ---- Discussions ------------------------------------------------------------
        'discussions.enabled' => [
            'label' => 'Discussions',
            'module' => 'discussions',
            'default' => true,
            'description' => 'Discussion threads and replies.',
            'requires' => ['publishing.enabled'],
        ],

        // ---- Q&A ---------------------------------------------------------------------
        'qa.enabled' => [
            'label' => 'Questions and answers',
            'module' => 'qa',
            'default' => true,
            'description' => 'Questions, answers and accepted answers.',
            'requires' => ['publishing.enabled'],
        ],

        // ---- Social graph ---------------------------------------------------------------
        'social.follow' => [
            'label' => 'Following',
            'module' => 'social',
            'default' => true,
            'description' => 'Following and unfollowing other users.',
            'requires' => [],
        ],

        // ---- Reactions ------------------------------------------------------------------
        'reactions.enabled' => [
            'label' => 'Reactions',
            'module' => 'reactions',
            'default' => true,
            'description' => 'Reacting to content and reaction counts.',
            'requires' => ['publishing.enabled'],
        ],

        // ---- Notifications -------------------------------------------------------------------
        'notifications.enabled' => [
            'label' => 'Notifications',
            'module' => 'notifications',
            'default' => true,
            'description' => 'Creating, delivering and listing notifications.',
            'requires' => [],
        ],

        // ---- Timelines --------------------------------------------------------------------
        'timelines.personal' => [
            'label' => 'Personal timelines',
            'module' => 'timelines',
            'default' => true,
            'description' => 'The following and discover timelines.',
            'requires' => [],
        ],
        'timelines.community' => [
            'label' => 'Community timelines',
            'module' => 'timelines',
            'default' => true,
            'description' => 'Timelines scoped to a community.',
            'requires' => ['communities.enabled'],
        ],

        // ---- Knowledge graph ------------------------------------------------------------------
        'knowledge_graph.enabled' => [
            'label' => 'Knowledge graph',
            'module' => 'knowledge_graph',
            'default' => true,
            'description' => 'Storing, traversing and deriving knowledge edges.',
            'requires' => ['publishing.enabled'],
        ],
        'knowledge_graph.derive' => [
            'label' => 'Knowledge graph derivation',
            'module' => 'knowledge_graph',
            'default' => true,
            'description' => 'Automatic derivation of shared-topic edges.',
            'requires' => ['knowledge_graph.enabled'],
        ],

        // ---- Search -------------------------------------------------------------------------
        'search.enabled' => [
            'label' => 'Unified search',
            'module' => 'search',
            'default' => true,
            'description' => 'Search across users, content, discussions, questions, answers and communities.',
            'requires' => [],
        ],

        // ---- Trust and moderation ------------------------------------------------------
        'reporting.enabled' => [
            'label' => 'Reporting',
            'module' => 'moderation',
            'default' => true,
            'description' => 'Reporting content for moderator review.',
            'requires' => [],
        ],
        'moderation.enabled' => [
            'label' => 'Moderation',
            'module' => 'moderation',
            'default' => false,
            'fails_closed' => true,
            'description' => 'Moderation queues and actions. Off until the moderation workflow is delivered and reviewed.',
            'requires' => ['reporting.enabled'],
        ],

        // ---- Creator OS -------------------------------------------------------------------
        'creator_os.enabled' => [
            'label' => 'Creator OS',
            'module' => 'creator_os',
            'default' => true,
            'description' => 'Creator workspace, master content and variants.',
            'requires' => ['publishing.enabled'],
        ],
        'creator_analytics.enabled' => [
            'label' => 'Creator analytics',
            'module' => 'creator_os',
            'default' => false,
            'fails_closed' => true,
            'description' => 'Creator performance surfaces. Off until analytics is delivered and reviewed.',
            'requires' => ['creator_os.enabled'],
        ],

        // ---- Intelligence ----------------------------------------------------------------------
        'intelligence.enabled' => [
            'label' => 'Intelligence',
            'module' => 'intelligence',
            'default' => (bool) (getenv('WRITEZONE_INTELLIGENCE_ENABLED') === 'true'),
            'fails_closed' => true,
            'description' => 'Approved AI operations through the Python service boundary.',
            'requires' => [],
        ],
        'recommendations.enabled' => [
            'label' => 'Recommendations',
            'module' => 'recommendations',
            'default' => false,
            'fails_closed' => true,
            'description' => 'Recommendation services. Off until evaluation foundations exist.',
            'requires' => ['knowledge_graph.enabled', 'intelligence.enabled'],
        ],

        // ---- Integrations ------------------------------------------------------------------------
        'integrations.enabled' => [
            'label' => 'External integrations',
            'module' => 'integrations',
            'default' => false,
            'fails_closed' => true,
            'description' => 'Provider adapters. Off until a provider is separately approved.',
            'requires' => [],
        ],

        // ---- Platform ----------------------------------------------------------------------------
        'mobile_api.enabled' => [
            'label' => 'Mobile API',
            'module' => 'platform',
            'default' => false,
            'fails_closed' => true,
            'description' => 'Versioned API contracts for mobile consumers. Off until contracts are approved.',
            'requires' => [],
        ],
        'admin.enabled' => [
            'label' => 'Administrative interfaces',
            'module' => 'platform',
            'default' => true,
            'description' => 'Administrative surfaces. Authorisation is never delegated to this switch.',
            'requires' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security controls (never switchable)
    |--------------------------------------------------------------------------
    | These are not capabilities. A switch can never disable them, because
    | "disable authentication to unblock a module" must never be expressible.
    */
    'controls' => [
        'security.csrf',
        'security.rate_limit',
        'security.session',
        'security.output_escaping',
        'security.authorisation',
    ],

    /*
    |--------------------------------------------------------------------------
    | Emergency stop
    |--------------------------------------------------------------------------
    | A single key that stops every switchable capability without touching the
    | controls. The runtime effect is that no capability is enabled; security
    | controls keep running. This is the kill switch for an incident.
    */
    'emergency_stop' => [
        'environment_variable' => 'WZ_FEATURE_EMERGENCY_STOP',
        'default' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit
    |--------------------------------------------------------------------------
    | Every change of state is recorded with the actor, the previous value, the
    | new value, the reason, the environment and the related task or incident.
    */
    'audit' => [
        'table' => 'feature_switch_audit',
    ],
];