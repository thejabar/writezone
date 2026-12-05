<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-1 · health probe.
 *
 * A machine-readable, unauthenticated-safe health endpoint. The payload carries the
 * release identity (HC-2) and nothing else that could leak: no stack trace, no
 * configuration detail, no credential, no database DSN.
 *
 * DESIGN BOUNDARY, stated because it is the thing a health endpoint most often gets
 * wrong: a health endpoint that omits its dependencies is decoration. This probe
 * reports the declared dependency state WITHOUT connecting to anything. A database
 * check belongs to HC-4 and is deliberately not implemented here, because HC-4's
 * acceptance requires proof that connectivity was actually probed, and a
 * connection-less placeholder would look like that proof without being it.
 */

namespace Core\Health;

final class HealthProbe
{
    /** The build is serving and no declared dependency is failing. */
    public const STATUS_OK = 'ok';

    /** A declared dependency is unavailable. The payload explains which, without detail. */
    public const STATUS_DEGRADED = 'degraded';

    /** The build cannot determine its own state. Fail closed. */
    public const STATUS_UNKNOWN = 'unknown';

    /**
     * @param array<int,array{name:string,state:string,detail?:string}> $dependencies
     */
    private function __construct(
        private readonly string $status,
        private readonly array $dependencies = [],
    ) {
    }

    public static function fromDependencies(array $dependencies): self
    {
        $normalised = [];
        $failing = [];

        foreach ($dependencies as $dependency) {
            $name = (string) ($dependency['name'] ?? '');
            $state = (string) ($dependency['state'] ?? 'unknown');

            if ($name === '') {
                continue;
            }

            $normalised[] = ['name' => $name, 'state' => $state];

            // Only these two states are failures. Anything unrecognised is treated as
            // a failure rather than silently accepted, so a new state string cannot
            // quietly make an unhealthy build look healthy.
            if ($state !== 'up' && $state !== 'ok') {
                $failing[] = $name;
            }
        }

        $status = self::STATUS_OK;
        if ($failing !== []) {
            $status = self::STATUS_DEGRADED;
        } elseif ($normalised === []) {
            // No dependencies declared is not the same as all dependencies healthy.
            $status = self::STATUS_UNKNOWN;
        }

        return new self($status, $normalised);
    }

    public function status(): string
    {
        return $this->status;
    }

    public function dependencies(): array
    {
        return $this->dependencies;
    }

    /**
     * HTTP status: 200 healthy, 503 degraded or unknown.
     * A caller must never receive 200 for an unhealthy build.
     */
    public function httpStatus(): int
    {
        return $this->status === self::STATUS_OK ? 200 : 503;
    }

    /**
     * The wire payload. Deliberately minimal: no configuration, no versions of
     * dependencies, no error text, no paths, no credentials.
     *
     * @return array{status:string,dependencies:array<int,array{name:string,state:string}>}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'dependencies' => $this->dependencies,
        ];
    }
}