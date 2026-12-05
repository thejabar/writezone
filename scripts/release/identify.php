<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-2 · write the release identity file.
 *
 * Records the exact commit a build corresponds to, so the health endpoint can report
 * it without shelling out to `git` on a deployed tree that may not be a repository.
 *
 * Writes `storage/release.json`. The file contains the commit hash, branch and the
 * timestamp at which it was written, and NOTHING sensitive.
 *
 * Exit codes:
 *   0  identity written
 *   3  refused - the repository state could not be determined
 */

define('BASE_PATH', dirname(__DIR__, 2));

$outputPath = BASE_PATH . '/storage/release.json';

/**
 * Resolve HEAD from the repository that actually contains this tree.
 * `git rev-parse HEAD` is the only acceptable source; a hash invented here would be
 * exactly the fabrication HC-2 exists to prevent.
 */
function resolveRepository(string $cwd): array
{
    $branch = trim((string) shell_exec('git branch --show-current 2>&1'));
    $commit = trim((string) shell_exec('git rev-parse HEAD 2>&1'));

    // A failure prints a git error message. Detect it rather than recording garbage.
    $looksLikeError = str_contains($commit, 'fatal')
        || str_contains($commit, 'not a git repository')
        || $commit === '';

    if ($looksLikeError) {
        fwrite(STDERR, "Cannot resolve HEAD in {$cwd}: {$commit}\n");

        return ['commit' => '', 'branch' => ($branch === '' || str_contains($branch, 'fatal')) ? null : $branch, 'error' => $commit];
    }

    // A short hash is not an identity. Require the full 40-char object name.
    if (strlen($commit) !== 40) {
        fwrite(STDERR, "HEAD is not a full-length hash: {$commit}\n");

        return ['commit' => '', 'branch' => $branch, 'error' => 'short-hash'];
    }

    return ['commit' => $commit, 'branch' => ($batch = $branch) === '' ? null : $branch, 'error' => null];
}

$identity = resolveRepository(getcwd());

if ($identity['commit'] === '') {
    fwrite(STDERR, "Release identity was NOT written: the repository state could not be verified.\n");
    fwrite(STDERR, "A health endpoint reporting an unknown identity is honest; an invented one is not.\n");
    exit(3);
}

@mkdir(dirname($outputPath), 0700, true);

$payload = [
    'commit' => $identity['commit'],
    'branch' => $identity['branch'],
    // HOW this identity was obtained. A reader that cannot distinguish a git-derived
    // identity from an invented one cannot treat the identity as evidence, so the
    // source is part of the record rather than an implementation detail.
    'source' => 'git rev-parse HEAD',
    'recorded_utc' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
];

file_put_contents($outputPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

fwrite(STDOUT, "Release identity written: {$outputPath}\n");
fwrite(STDOUT, "  commit: {$identity['commit']}\n");
fwrite(STDOUT, "  branch: " . ($identity['branch'] ?? '(detached)') . "\n");
fwrite(STDOUT, "  source: git rev-parse HEAD\n");
exit(0);