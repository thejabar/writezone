<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 · work package B · operator action recorder.
 *
 * An append-only record of every sensitive operator action, written through the
 * repository's own `RbacService::audit` so operator actions and RBAC denials land in
 * one trail rather than two.
 *
 * THE RECORD IS APPEND-ONLY BY CONSTRUCTION: this class has no update or delete
 * method, and it writes through the existing audited path. A correction is a new row,
 * never an edit — the same discipline the feedback architecture uses.
 *
 * The metadata passes through `LogRedactor`, so an operator action that echoes a
 * value cannot carry a credential into the audit trail. HC-3's redaction is therefore
 * a dependency of work package B, not a nice-to-have.
 */

namespace App\Controllers\Operator;

use Core\Authorization\RbacService;
use Core\Health\LogRedactor;

final class OperatorActionRecorder
{
    /** Actions recorded on the audit trail. */
    public const ACTION_VIEW = 'operator.view';
    public const ACTION_TRIAGE = 'operator.triage';
    public const ACTION_DECIDE = 'operator.decide';
    public const ACTION_CONFIG_CHANGE = 'operator.config.change';
    public const ACTION_GOVERNANCE = 'operator.governance';

    public static function record(
        int $actorId,
        string $action,
        string $resourceType,
        ?int $resourceId,
        array $metadata = []
    ): void {
        // Redact before the trail, not after. An unredacted audit entry is the same
        // secret-leak channel HC-3 exists to close, one layer down.
        $safe = LogRedactor::redactContext($metadata);

        RbacService::audit(
            $actorId,
            $action,
            $resourceType,
            $resourceId,
            'platform',
            null,
            'allow',
            $safe
        );
    }
}