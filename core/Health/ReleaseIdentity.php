<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-2 · release identity.
 *
 * A build that can state the exact Git commit it corresponds to, readable without
 * shell access. HC-1's payload includes this, so an operator polling /healthz learns
 * which commit is actually serving.
 *
 * DESIGN BOUNDARY: the commit hash is read from a file the release process writes,
 * NOT by shelling out to `git`. A deployed tree is frequently not a Git repository
 * (Hostinger serves the repository root directly), and `git rev-parse HEAD` on a
 * non-repo fails — producing an identity of "unknown" precisely when identity matters
 * most. The file is written by `scripts/release/identify.php`.
 *
 * The payload carries the commit hash and nothing else. It deliberately does not
 * carry the working-tree state, because "is the tree dirty" is a release-gate fact
 * (already enforced by scripts/release/check.sh) and a health endpoint is not the
 * place to re-litigate it.
 */

namespace Core\Health;

use RuntimeException;

final class ReleaseIdentity
{
    private function __construct(
        private readonly string $commit,
        private readonly ?string $branch,
        private readonly string $source,
    ) {
    }

    /**
     * @param array{commit:?string,branch:?string,source:string} $record
     */
    public static function fromArray(array $record): self
    {
        return new self(
            (string) ($record['commit'] ?? ''),
            isset($record['branch']) ? (string) $record['branch'] : null,
            (string) ($record['source'] ?? 'unknown')
        );
    }

    /**
     * Read the identity file. A missing or unreadable file is an explicit
     * "unknown" rather than an exception the caller must handle, so the health
     * endpoint can still answer.
     */
    public static function load(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            return new self('', null, 'absent');
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return new self('', null, 'unreadable');
        }

        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new self('', null, 'malformed');
        }

        if (!is_array($decoded)) {
            return new self('', null, 'malformed');
        }

        return self::fromArray($decoded);
    }

    public function commit(): string
    {
        return $this->commit;
    }

    public function branch(): ?string
    {
        return $this->branch;
    }

    public function source(): string
    {
        return $this->source;
    }

    /** True when a commit hash is actually known. */
    public function isKnown(): bool
    {
        return $this->commit !== '';
    }

    public function toArray(): array
    {
        return [
            'commit' => $this->commit,
            'branch' => $this->branch,
            'source' => $this->source,
            'known' => $this->isKnown(),
        ];
    }
}