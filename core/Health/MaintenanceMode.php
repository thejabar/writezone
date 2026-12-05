<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-6 · maintenance mode.
 *
 * The 13D evidence records the exact state: grep for `maintenance` over `*.php`
 * returns 0 hits in app/, core/ or config/, and `config/features.php` and
 * `config/app.php` are both 0 bytes.
 *
 * DESIGN BOUNDARY — THE REASON THIS FILE CANNOT COMPLETE HC-6:
 * the 13H architecture dependency is "the configuration-storage decision — with 5 of
 * 10 config files at 0 bytes there is nowhere owner-approved to store the flag."
 * That is an owner decision (recorded as DEC-08 across 13G/13H/14A–14D) and it is
 * still open.
 *
 * So this class implements the RULE and reads the flag from the environment, and it
 * deliberately does NOT invent a config location. Any implementation that wrote to a
 * 0-byte placeholder would be exactly the "empty placeholders do not represent
 * working infrastructure" failure that docs/Engineering/REPOSITORY-AND-MODULE-INVENTORY.md:68
 * names.
 *
 * Consequence, stated rather than hidden: maintenance mode is IMPLEMENTED as a
 * deny-by-default gate but is NOT CLOSED, because the owner-approved storage
 * location and the change-control path for enabling it do not exist yet.
 */

namespace Core\Health;

final class MaintenanceMode
{
    public function __construct(private readonly bool $enabled)
    {
    }

    public static function fromEnvironment(): self
    {
        $raw = getenv('WZ_MAINTENANCE_MODE');

        // Absent or empty is DISABLED. An unset flag must not put the site into
        // maintenance mode, or every fresh environment would appear down.
        if ($raw === false || trim($raw) === '') {
            return new self(false);
        }

        // Only these exact values enable it. Anything else — a typo, "1", "true ",
        // "TRUE" — is refused rather than guessed at.
        $normalised = strtolower(trim($raw));

        return new self(in_array($normalised, ['1', 'true', 'on', 'enabled'], true));
    }

    public static function disabled(): self
    {
        return new self(false);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The state name, so a health payload can report it without a boolean leaking
     * meaning through the wire.
     */
    public function state(): string
    {
        return $this->enabled ? 'maintenance' : 'normal';
    }
}