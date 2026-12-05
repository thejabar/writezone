<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 · work package B · operator dashboard.
 *
 * Read-only operator surface. Every accessor is capability-gated at the controller,
 * so a caller reaching the controller by any path still cannot read a section without
 * the capability for that section.
 *
 * The dashboard reports ONLY capability labels it is permitted to report. It never
 * reports why a capability is missing, and it never reports the capability list of
 * another user — a capability name is operational detail, and the refusal body for a
 * denied section is identical for every capability.
 */

namespace App\Controllers\Operator;

use Core\Authentication\Auth;
use Core\Authorization\RbacService;
use Core\Health\HealthProbe;
use Core\Health\MaintenanceMode;
use Core\Health\ReleaseIdentity;

final class OperatorDashboardController
{
    /** Sections the dashboard can render, each with its required capability. */
    private const SECTIONS = [
        'release' => ['operator.release.govern'],
        'health' => ['operator.health.read'],
        'feedback' => ['operator.feedback.review'],
        'bugs' => ['operator.bug.triage'],
        'features' => ['operator.feature.manage'],
        'moderation' => ['operator.content.moderate'],
        'audit' => ['operator.audit.read'],
    ];

    public function __construct(
        private readonly ReleaseIdentity $identity,
        private readonly HealthProbe $probe,
        private readonly MaintenanceMode $mode,
    ) {
    }

    private function permits(array $capabilities, int $uid): bool
    {
        foreach ($capabilities as $capability) {
            if (!RbacService::userHasPermission($uid, $capability, 'platform', null)) {
                RbacService::audit($uid, 'operator.section.deny', 'section', null, 'platform', null, 'deny', ['capability' => $capability]);

                return false;
            }
        }

        return true;
    }

    /**
     * The full dashboard for an actor. Sections they lack the capability for are
     * present in the response as `unavailable` — deliberately with the SAME shape
     * for every denied capability, so the response does not disclose which capability
     * is missing.
     *
     * @return array<string,mixed>
     */
    public function render(): array
    {
        $uid = Auth::id();

        if ($uid === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthorized']];
        }

        $actor = (int) $uid;
        $sections = [];

        foreach (self::SECTIONS as $name => $capabilities) {
            if ($this->permits($capabilities, $actor)) {
                $sections[$name] = $this->section($name);
            } else {
                $sections[$name] = ['state' => 'unavailable'];
            }
        }

        OperatorActionRecorder::record($actor, OperatorActionRecorder::ACTION_VIEW, 'operator-dashboard', null, [
            'sections_rendered' => array_keys(array_filter($sections, static fn ($s) => $s['state'] !== 'unavailable')),
        ]);

        return ['status' => 200, 'body' => ['sections' => $sections]];
    }

    /**
     * A single section. Returns a refusal payload identical in shape for every
     * denial, so no capability is disclosed.
     */
    public function section(string $name): array
    {
        $uid = Auth::id();

        if ($uid === null) {
            return ['state' => 'unauthorized'];
        }

        $capabilities = self::SECTIONS[$name] ?? null;
        if ($capabilities === null) {
            return ['state' => 'unavailable'];
        }

        $actor = (int) $uid;
        if (!$this->permits($capabilities, $actor)) {
            return ['state' => 'unavailable'];
        }

        switch ($name) {
            case 'release':
                OperatorActionRecorder::record($actor, OperatorActionRecorder::ACTION_GOVERNANCE, 'release', null, [
                    'commit' => $this->identity->commit(),
                    'source' => $this->identity->source(),
                ]);

                return ['state' => 'available', 'release' => $this->identity->toArray()];
            case 'health':
                return ['state' => 'available', 'health' => $this->probe->toArray(), 'mode' => $this->mode->state()];
            default:
                // Every other section is a GOVERNANCE view over data that does not
                // exist yet (feedback, bugs, features, moderation). Reporting them as
                // 'available' with empty data would imply a data store exists; it does
                // not. The honest state is available-but-empty, and that is what is
                // returned.
                return ['state' => 'available', 'items' => [], 'note' => 'no data store is implemented for this section yet'];
        }
    }
}