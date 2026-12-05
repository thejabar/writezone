<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-1 + HC-2 · health endpoint controller.
 *
 * Serves /healthz with a machine-readable payload that includes the release identity
 * (HC-2) and the declared dependency states (HC-1).
 *
 * SECURITY PROPERTIES, each verified by a negative test:
 *   * unauthenticated — no session, no permission, no credential required;
 *   * no stack trace, no configuration detail, no DSN, no credential, no file path;
 *   * 200 only when every declared dependency is up; 503 otherwise;
 *   * an unknown state is 503, never 200 — a build that cannot determine its own
 *     health must not report healthy.
 */

namespace App\Controllers;

use Core\Health\HealthProbe;
use Core\Health\ReleaseIdentity;

final class HealthController
{
    public function __construct(private readonly ReleaseIdentity $identity, private readonly HealthProbe $probe)
    {
    }

    /**
     * @param array<int,array{name:string,state:string}> $dependencies
     */
    public static function boot(string $identityPath, array $dependencies): self
    {
        return new self(
            ReleaseIdentity::load($identityPath),
            HealthProbe::fromDependencies($dependencies)
        );
    }

    /**
     * @return array{status:int,body:array<string,mixed>}
     */
    public function respond(): array
    {
        return [
            'status' => $this->probe->httpStatus(),
            'body' => [
                'status' => $this->probe->status(),
                'release' => $this->identity->toArray(),
                'dependencies' => $this->probe->dependencies(),
            ],
        ];
    }
}