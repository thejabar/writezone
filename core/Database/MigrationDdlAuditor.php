<?php

declare(strict_types=1);

namespace Core\Database;

/**
 * Static DDL risk classification for migration files.
 *
 * WZ-RELEASE-13B: recovery readiness starts with knowing, before anything runs,
 * which migrations can be safely re-executed after a partial failure and which
 * cannot. This class performs no database access and no execution; it reads
 * migration source and classifies statements.
 *
 * Classification:
 *   idempotent      - guarded by IF NOT EXISTS / EXISTS checks or IGNORE
 *   re-runnable     - has internal existence guards and no destructive step
 *   re-runnable-with-caveat
 *                  - guarded, but contains a destructive step that leaves a
 *                    window if the process dies between two statements
 *   non-idempotent  - no guard found for a creating statement
 *   destructive     - DROP / TRUNCATE without an existence guard
 */
final class MigrationDdlAuditor
{
    /**
     * @return array<int,array{
     *     migration:string,file:string,statements:array<int,string>,
     *     creates:array<int,string>,alters:array<int,string>,drops:array<int,string>,
     *     guarded:bool,idempotent:bool,destructive:bool,classification:string,notes:array<int,string>
     * }>
     */
    public static function auditDirectory(string $migrationsPath): array
    {
        $files = glob(rtrim($migrationsPath, '/\\') . '/*.php') ?: [];
        sort($files, SORT_STRING);

        $out = [];
        foreach ($files as $file) {
            $name = basename($file);
            if ($name === 'MigrationInterface.php') {
                continue;
            }
            $out[] = self::auditFile($file);
        }
        return $out;
    }

    /**
     * @return array{
     *     migration:string,file:string,statements:array<int,string>,
     *     creates:array<int,string>,alters:array<int,string>,drops:array<int,string>,
     *     guarded:bool,idempotent:bool,destructive:bool,classification:string,notes:array<int,string>
     * }
     */
    public static function auditFile(string $file): array
    {
        $source = (string) file_get_contents($file);

        $creates = self::matches($source, '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i');
        $alters = self::matches(
            $source,
            '/ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+((?:ADD|DROP|MODIFY|RENAME|CHANGE)\s+[A-Z]+)/i'
        );
        $drops = self::matches($source, '/DROP\s+(TABLE|INDEX|KEY|COLUMN|DATABASE)\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_]*)`?/i');
        $truncates = self::matches($source, '/TRUNCATE\s+(?:TABLE\s+)?`?([A-Za-z0-9_]+)`?/i');

        $statements = [];
        foreach (array_merge($creates, $alters, $drops, $truncates) as $statement) {
            $statements[] = trim(preg_replace('/\s+/', ' ', $statement) ?? $statement);
        }

        $guarded = self::hasGuards($source);
        $createIfNotExists = preg_match('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS/i', $source) === 1;
        $insertIgnore = preg_match('/INSERT\s+IGNORE/i', $source) === 1;
        $existenceChecks = preg_match('/columnExists|indexExists|information_schema\.(COLUMNS|STATISTICS)/i', $source) === 1;

        $notes = [];
        $destructive = $drops !== [] || $truncates !== [];

        if ($source === '') {
            $classification = 'unreadable';
        } elseif ($destructive && !$guarded) {
            $classification = 'destructive';
            $notes[] = 'Contains a destructive statement without an existence guard.';
        } elseif ($alters !== [] && $existenceChecks) {
            $classification = 're-runnable-with-caveat';
            $notes[] = 'ALTER TABLE steps are guarded by information_schema checks, but MariaDB DDL commits implicitly, so a crash between two statements leaves an intermediate schema.';
        } elseif ($alters !== [] && !$existenceChecks) {
            $classification = 'non-idempotent';
            $notes[] = 'ALTER TABLE without an existence guard: re-running may fail or duplicate a change.';
        } elseif ($createIfNotExists || ($creates !== [] && $guarded)) {
            $classification = 're-runnable';
            $notes[] = 'CREATE TABLE IF NOT EXISTS makes re-running safe.';
        } else {
            $classification = 'idempotent';
            $notes[] = 'No DDL statement found; the migration performs seeded or read-only work.';
        }

        if ($insertIgnore) {
            $notes[] = 'Uses INSERT IGNORE, so seed rows are idempotent.';
        }

        $idempotent = in_array($classification, ['idempotent', 're-runnable'], true)
            || ($classification === 're-runnable-with-caveat' && $existenceChecks);

        return [
            'migration' => pathinfo($file, PATHINFO_FILENAME),
            'file' => $file,
            'statements' => $statements,
            'creates' => $creates,
            'alters' => $alters,
            'drops' => $drops,
            'guarded' => $guarded,
            'idempotent' => $idempotent,
            'destructive' => $destructive,
            'classification' => $classification,
            'notes' => $notes,
        ];
    }

    /**
     * @return array<int,string>
     */
    private static function matches(string $source, string $pattern): array
    {
        if (preg_match_all($pattern, $source, $m) !== false && $m[0] !== []) {
            return array_values(array_unique(array_map('strval', $m[0])));
        }
        return [];
    }

    private static function hasGuards(string $source): bool
    {
        return preg_match('/IF\s+NOT\s+EXISTS|IF\s+EXISTS|INSERT\s+IGNORE|columnExists|indexExists|information_schema\.(COLUMNS|STATISTICS)/i', $source) === 1;
    }

    /**
     * @param array<int,array<string,mixed>> $audit
     * @return array<string,mixed>
     */
    public static function summarise(array $audit): array
    {
        $byClassification = [];
        foreach ($audit as $entry) {
            $key = (string) $entry['classification'];
            $byClassification[$key] = ($byClassification[$key] ?? 0) + 1;
        }

        return [
            'migration_count' => count($audit),
            'by_classification' => $byClassification,
            'contains_alter_table' => array_values(array_filter($audit, static fn ($e) => $e['alters'] !== [])),
            'contains_destructive_ddl' => array_values(array_filter($audit, static fn ($e) => $e['destructive'])),
            'any_non_idempotent' => array_values(array_filter($audit, static fn ($e) => !$e['idempotent'])),
        ];
    }
}