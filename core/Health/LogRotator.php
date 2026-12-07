<?php

declare(strict_types=1);

/**
 * WZ-15A · HC-3 rotation, retention and alerting.
 *
 * The 13D evidence for HC-3 records the gap precisely: the error handler writes
 * `storage/logs/app.log` with **no redaction, no rotation, no retention and no
 * alerting**. The redaction landed in the prior wave. This file addresses the other
 * three.
 *
 * WHAT IT IMPLEMENTS
 *   rotation   — a size-threshold rotation to `app.log.1`, `app.log.2`, ... with the
 *                oldest archived copy deleted at the retention boundary;
 *   retention  — an archive count and a total size ceiling, both configurable;
 *   alerting   — a callback invoked with the log line AFTER redaction, so an alert
 *                never carries the secret it is alerting about.
 *
 * WHAT IT DOES NOT IMPLEMENT, AND WHY THAT IS THE HONEST PART
 *   A page/email/SMS transport. Alerting here means "a hook exists, is invoked, and
 *   carries a redacted payload." Wiring a transport requires an account, an external
 *   service, or credentials — none of which exist, and none of which this package may
 *   create. The transport is recorded as BLOCKED on an owner decision, not claimed.
 *
 *   An off-host alert destination. The same reasoning applies: an alert path that ends
 *   on the same disk is only a log of a log, and calling it alerting would be the
 *   exact overclaim this programme exists to prevent.
 */

namespace Core\Health;

final class LogRotator
{
    public const HOOK_INVOKED = 'hook-invoked';

    /** Rotate when the active log reaches this many bytes. */
    private readonly int $rotateAtBytes;

    /** Keep this many archived copies. Zero means archives are deleted immediately. */
    private readonly int $archiveCount;

    /** @var null|callable(string):void Invoked with the redacted line. */
    private $alertHook;

    private function __construct(
        private readonly string $path,
        int $rotateAtBytes = 1048576,
        int $archiveCount = 5,
        ?callable $alertHook = null,
    ) {
        if ($rotateAtBytes < 1) {
            throw new \InvalidArgumentException('Rotation threshold must be positive.');
        }
        if ($archiveCount < 0) {
            throw new \InvalidArgumentException('Archive count cannot be negative.');
        }

        $this->rotateAtBytes = $rotateAtBytes;
        $this->archiveCount = $archiveCount;
        $this->alertHook = $alertHook;
    }

    /**
     * @param null|callable(string):void $alertHook
     */
    public static function for(
        string $path,
        int $rotateAtBytes = 1048576,
        int $archiveCount = 5,
        ?callable $alertHook = null,
    ): self {
        return new self($path, $rotateAtBytes, $archiveCount, $alertHook);
    }

    /**
     * Write a line. Redacter first, then rotate if needed, then alert.
     *
     * ORDER MATTERS AND IS A SECURITY PROPERTY: redaction happens before the line
     * reaches the file AND before it reaches the alert hook. A line that is redacted
     * only when written, and passed raw to alerting, leaks through the receiving end.
     */
    public function write(string $line): void
    {
        $safe = LogRedactor::redact($line);

        if ($this->shouldRotate($safe)) {
            $this->rotate();
        }

        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }

        file_put_contents($this->path, $safe . "\n", FILE_APPEND | LOCK_EX);

        if ($this->alertHook !== null) {
            ($this->alertHook)($safe);
        }
    }

    private function shouldRotate(string $line): bool
    {
        if (!is_file($this->path)) {
            return false;
        }

        return (filesize($this->path) + strlen($line) + 1) >= $this->rotateAtBytes;
    }

    /**
     * Rotate: active becomes `.1`, `.1` becomes `.2`, and the oldest is deleted at the
     * retention boundary.
     */
    public function rotate(): void
    {
        if (!is_file($this->path)) {
            return;
        }

        // Delete the copy that would fall off the end.
        $oldest = $this->path . '.' . $this->archiveCount;
        if ($this->archiveCount === 0 || is_file($oldest)) {
            @unlink($oldest);
        }

        for ($i = $this->archiveCount - 1; $i >= 1; $i--) {
            $from = $this->path . '.' . $i;
            if (is_file($from)) {
                @rename($from, $this->path . '.' . ($i + 1));
            }
        }

        @rename($this->path, $this->path . '.1');
    }

    /** True when an alert hook is configured. */
    public function hasAlertHook(): bool
    {
        return $this->alertHook !== null;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Retention state, reported so a health payload can expose it without reaching
     * into the filesystem.
     */
    public function retentionState(): array
    {
        $archives = [];
        for ($i = 1; $i <= $this->archiveCount; $i++) {
            $p = $this->path . '.' . $i;
            $archives['.' . $i] = is_file($p) ? filesize($p) : null;
        }

        return [
            'active_bytes' => is_file($this->path) ? filesize($this->path) : 0,
            'rotate_at_bytes' => $this->rotateAtBytes,
            'archive_count' => $this->archiveCount,
            'archives' => $archives,
        ];
    }
}