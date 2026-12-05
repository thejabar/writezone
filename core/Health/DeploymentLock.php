<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-5 · deployment lock.
 *
 * The 13D evidence records exactly what exists: a migration-scoped
 * `GET_LOCK('writezone_migration_lock', 0)` that serialises migrations, and
 * `docs/Deployment/README.md:43` listing deployment locking as not implemented.
 * A migration lock is not a deployment lock — different scope, different lifetime.
 *
 * This is a filesystem advisory lock, acquired with a non-blocking exclusive
 * `flock`, held for the duration of a deployment, and released on exit.
 *
 * SCOPE LIMIT, stated so it is not over-read: this serialises deployments that go
 * THROUGH this tool. It cannot prevent a deployment performed by a different
 * mechanism on a different host, and the deployment model is manual with no CI/CD,
 * so the lock is a guard against concurrent manual runs rather than a full
 * deployment-control system. The 13H architecture dependency says so: "the
 * deployment model (manual, Hostinger, no CI/CD)".
 */

namespace Core\Health;

use RuntimeException;

final class DeploymentLock
{
    public const EXIT_REFUSED = 3;

    private bool $held = false;

    /** @var resource|null Retained for the object's lifetime; see acquire(). */
    private $handle = null;

    private function __construct(private readonly string $path)
    {
    }

    public static function at(string $path): self
    {
        return new self($path);
    }

    /**
     * Acquire, or fail with a specific reason. Non-blocking: a held lock is a
     * refusal, never a wait.
     *
     * THE HANDLE MUST BE RETAINED. An earlier version opened the file, took the
     * flock, and let the handle go out of scope — so the lock was released the
     * instant the function returned, and a SECOND caller then acquired it
     * successfully. The regression suite caught this: "a second concurrent
     * deployment is REFUSED" failed, because two processes could both hold the
     * same lock. A lock that does not exclude is worse than no lock, because it
     * reports protection it does not provide.
     */
    public function acquire(): void
    {
        if ($this->held) {
            throw new RuntimeException('Deployment lock is already held by this process.');
        }

        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the deployment lock directory.');
        }

        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the deployment lock file.');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException(
                'A deployment lock is already held. Another deployment is in progress or a stale lock exists.'
            );
        }

        // Truncate and write the holder identity so a refusal can name itself.
        ftruncate($handle, 0);
        fwrite($handle, (string) getmypid());
        fflush($handle);

        // RETAIN the handle for the object's lifetime. This is what makes the
        // exclusion real rather than momentary.
        $this->handle = $handle;
        $this->held = true;
    }

    /** Record the holder identity in the file, for the refusal message. */
    public function writeHolder(string $identity): void
    {
        if (!$this->held || !is_file($this->path)) {
            return;
        }

        file_put_contents($this->path, $identity . "\n" . (string) getmypid());
    }

    /** Release. Safe to call more than once. */
    public function release(): void
    {
        if (!$this->held) {
            return;
        }

        // Release the RETAINED handle. Re-opening the file and unlocking that
        // second handle does nothing: flock is per handle-descriptor, so unlocking
        // a different descriptor leaves the original lock held.
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }

        @unlink($this->path);
        $this->held = false;
    }

    public function isHeld(): bool
    {
        return $this->held;
    }

    /** True when a lock file exists and can be excluded. */
    public function isRefused(): bool
    {
        return is_file($this->path);
    }

    public function __destruct()
    {
        $this->release();
    }
}