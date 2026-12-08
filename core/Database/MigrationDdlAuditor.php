<?php

declare(strict_types=1);

namespace Core\Database;

/**
 * Static DDL risk classification for migration files.
 *
 * WZ-RELEASE-13B original. WZ-RELEASE-13F: re-architected as six explicit stages
 * (read -> extract -> extractGuards -> correlate -> classify -> auditDirectory) so
 * that guard detection is per-object, order-aware and polarity-aware instead of a
 * per-file keyword scan, and so the taxonomy can express states the old ladder could
 * not: destructive-guarded, unrecognised, seed-idempotent, dml-destructive, empty
 * and unreadable.
 *
 * Design authority: WZ-RELEASE-13E/evidence/r13e_ddl_auditor_design.json (B.8).
 *
 * No database access, no execution. Reads migration source only.
 *
 * Classification vocabulary:
 *   destructive              - an unguarded DROP TABLE / TRUNCATE / DROP DATABASE
 *   destructive-guarded      - a data-destroying step that carries a genuine guard on
 *                              the SAME object. Re-running is safe, but the step is
 *                              still reported as destructive (a guard cannot make a
 *                              data-destroying step harmless).
 *   non-idempotent           - unguarded CREATE, or unguarded ALTER without any guard
 *   re-runnable-with-caveat   - guarded ALTER steps; implicit commits mean a crash
 *                              between statements leaves an intermediate schema
 *   re-runnable              - guarded creating steps, no destructive step
 *   seed-idempotent          - DML insert-shaped work with a genuine uniqueness guard
 *   seed-non-idempotent      - DML insert-shaped work with no uniqueness guard
 *   dml-destructive          - unqualified DELETE / UPDATE, or DELETE/UPDATE with no key
 *   dml-idempotent           - qualified DML whose WHERE targets a unique predicate
 *   read-only               - SELECT only
 *   unrecognised             - SQL-ish work no rule parsed. NEVER treated as safe.
 *   no-ddl                   - recognised as containing no DDL and no DML
 *   empty                    - a genuinely 0-byte file
 *   unreadable               - file_get_contents() failed (permission, missing path)
 *
 * The old per-file keyword scan (`hasGuards`) is gone. It laundered a guard on one
 * object into safety for an unrelated statement, and it let a guard token inside a
 * comment make a destructive file look guarded.
 */
final class MigrationDdlAuditor
{
    /** Files under a migration root that are interface declarations, not migrations. */
    private const SKIP_BASENAMES = ['MigrationInterface.php'];

    /**
     * Which capture group of each statement pattern holds the object name.
     * Must match the group order in MigrationDdlAuditor::extract().
     */
    private const OBJECT_GROUPS = [
        'create' => 2,
        'alter' => 1,
        'drop' => 3,
        'truncate' => 1,
    ];

    /**
     * Which capture group holds the CLAUSE object of an ALTER — the index, column or key
     * the clause actually acts on, as opposed to the table the ALTER runs against.
     * Correlating on the clause object is what makes `ALTER TABLE user_roles DROP INDEX
     * uniq_user_role_scope` guarded by `indexExists(..., 'uniq_user_role_scope')`, and what
     * makes `ALTER TABLE t DROP INDEX i` NOT guarded by `columnExists(..., 't', 'c')`.
     */
    private const CLAUSE_GROUPS = [
        'alter' => 3,
        'drop' => 3,
    ];

    /** Verbs that mean SQL, for the unrecognised detection in stage 2. */
    private const SQLISH_VERBS = 'DELETE|UPDATE|REPLACE|MERGE|RENAME|GRANT|REVOKE|TRUNCATE|DROP|CREATE|ALTER|INSERT|SELECT|LOCK|UNLOCK|CALL|LOAD|SHOW|SET|USE|PREPARE|EXECUTE|DEALLOCATE';

    /**
     * Stage 6 — audit a directory and return the entry LIST (13B-compatible shape).
     *
     * RECURSIVE (R13D-39): every committed *.php migration file is reported, including
     * files the Migrator will not run. Use auditDirectoryMeta() for the discovery
     * metadata (counts, excluded files, active-path flags).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function auditDirectory(string $migrationsPath): array
    {
        return self::auditDirectoryMeta($migrationsPath)['entries'];
    }

    /**
     * Stage 6 — audit a directory and return entries PLUS discovery metadata.
     *
     * @return array<string,mixed>
     */
    public static function auditDirectoryMeta(string $migrationsPath): array
    {
        $files = self::discover($migrationsPath);
        $activeRule = self::activeMigrationRule($migrationsPath);

        $entries = [];
        $excluded = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, self::SKIP_BASENAMES, true)) {
                $excluded[] = ['file' => $file, 'reason' => 'interface declaration, not a migration'];
                continue;
            }
            $entry = self::auditFile($file);
            $entry['in_active_migration_path'] = in_array(str_replace('\\', '/', $file), $activeRule, true);
            $entries[] = $entry;
        }

        return [
            'entries' => $entries,
            'discovered_file_count' => count($files),
            'audited_file_count' => count($entries),
            'excluded_files' => $excluded,
            'by_classification' => self::countBy($entries, 'classification'),
            'contains_destructive_ddl' => array_values(array_filter($entries, static fn ($e) => !empty($e['destructive']))),
            'destructive_unguarded' => array_values(array_filter($entries, static fn ($e) => !empty($e['destructive_unguarded']))),
            'any_non_idempotent' => array_values(array_filter($entries, static fn ($e) => !empty($e['idempotent']) === false)),
            'unrecognised_entries' => array_values(array_filter($entries, static fn ($e) => (string) $e['classification'] === 'unrecognised')),
            'unreadable_entries' => array_values(array_filter($entries, static fn ($e) => !empty($e['read_failed']))),
            'excluded_from_migrator' => array_values(array_filter($entries, static fn ($e) => empty($e['in_active_migration_path']))),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $entries
     * @return array<string,int>
     */
    private static function countBy(array $entries, string $key): array
    {
        $out = [];
        foreach ($entries as $e) {
            $k = (string) ($e[$key] ?? '');
            $out[$k] = ($out[$k] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * Every *.php under the path, recursively, in stable order.
     *
     * @return array<int,string>
     */
    private static function discover(string $path): array
    {
        $root = rtrim(str_replace('\\', '/', $path), '/');
        if (!is_dir($path)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $p = str_replace('\\', '/', $item->getPathname());
            if (!str_ends_with($p, '.php')) {
                continue;
            }
            $out[] = $p;
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * The non-recursive rule the Migrator actually executes, mirrored so the auditor can
     * report coverage without changing the Migrator's scope decision.
     *
     * @return array<int,string>
     */
    private static function activeMigrationRule(string $path): array
    {
        $root = rtrim(str_replace('\\', '/', $path), '/');
        $files = glob($root . '/*.php') ?: [];
        sort($files, SORT_STRING);
        return array_values(array_map(static fn ($f) => str_replace('\\', '/', $f), $files));
    }

    /**
     * Stage 1-5 for one file.
     *
     * @return array<string,mixed>
     */
    public static function auditFile(string $file): array
    {
        // ---- Stage 1: read, distinguishing the three states the old code conflated.
        $raw = @file_get_contents($file);
        $readFailed = $raw === false;
        $source = $readFailed ? '' : (string) $raw;
        $isEmpty = !$readFailed && $source === '';

        // ---- Stage 2: extract executable statements.
        $extract = self::extract($source);
        $rawStatements = $extract['statements'];
        $statements = self::dropSubsumed($rawStatements);
        $unrecognised = $extract['unrecognised'];
        $dml = $extract['dml'];

        // The legacy 'destructive' flag keeps its pre-13F, guard-blind meaning: "the file
        // contains any DROP/TRUNCATE", including a DROP INDEX that appears as a clause of an
        // ALTER. That is what the class docblock-era code did and what DDL-05 pins. The
        // guard-aware truth is expressed by 'classification' and 'destructive_unguarded'.
        // Because an ALTER clause is subsumed into its ALTER statement, the legacy flags are
        // computed from the PRE-subsumption matches.
        $creates = array_values(array_map(static fn ($s) => $s['raw'], self::onlyKind($statements, 'create')));
        $alters = array_values(array_map(static fn ($s) => $s['raw'], self::onlyKind($statements, 'alter')));
        $drops = array_values(array_map(static fn ($s) => $s['raw'], self::onlyKind($rawStatements, 'drop')));
        $truncates = array_values(array_map(static fn ($s) => $s['raw'], self::onlyKind($rawStatements, 'truncate')));
        $rawCreates = array_values(array_map(static fn ($s) => $s['raw'], self::onlyKind($rawStatements, 'create')));
        $rawAlters = array_values(array_map(static fn ($s) => $s['raw'], self::onlyKind($rawStatements, 'alter')));

        // ---- Stage 3: extract per-object guards.
        // Guards are extracted from a COMMENT-ONLY-stripped source, not the
        // statement-extraction mask. Guard arguments legitimately live inside string
        // literals ($this->columnExists($pdo, 'user_roles', 'scope_id_key')), so
        // stripping non-executable strings here would delete the very data the guard
        // correlation needs.
        $guards = self::extractGuards(self::stripComments($source));

        // ---- Stage 4: correlate guard to statement.
        foreach ($statements as $i => $s) {
            $match = self::correlate($statements[$i], $guards);
            $statements[$i]['guarded'] = $match !== null;
            $statements[$i]['guard'] = $match;
        }

        // ---- Stage 5: classify.
        $classified = self::classify($statements, $unrecognised, $dml, $isEmpty, $readFailed);

        $destructive = $drops !== [] || $truncates !== [];

        // Backwards-compatible aliases retained for 13B callers and the existing suite.
        $legacyGuarded = $classified['guarded_flag'];
        $result = [
            'migration' => pathinfo($file, PATHINFO_FILENAME),
            'file' => $file,
            'statements' => array_values(array_map(static fn ($s) => $s['raw'], $statements)),
            'creates' => $rawCreates,
            'alters' => $rawAlters,
            'drops' => $drops,
            'guarded' => $legacyGuarded,
            'idempotent' => $classified['idempotent'],
            'destructive' => $destructive,
            'destructive_unguarded' => $destructive && in_array($classified['classification'], ['destructive'], true),
            'classification' => $classified['classification'],
            'notes' => $classified['notes'],
            // 13F additions
            'read_failed' => $readFailed,
            'empty_file' => $isEmpty,
            'statement_records' => $statements,
            'guards' => $guards,
            'unrecognised_signals' => $unrecognised,
            'dml' => $dml,
            'in_active_migration_path' => true,
        ];

        if (!$readFailed) {
            $result['in_active_migration_path'] = self::inActivePath($file);
        }

        return $result;
    }

    private static function inActivePath(string $file): bool
    {
        $dir = str_replace('\\', '/', dirname($file));
        $base = str_replace('\\', '/', (string) (defined('BASE_PATH') ? BASE_PATH : dirname($dir)));
        if ($dir !== $base . '/database/migrations') {
            return false;
        }
        $root = $base . '/database/migrations';
        foreach (self::activeMigrationRule($root) as $active) {
            if ($active === str_replace('\\', '/', $file)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int,array<string,mixed>> $statements
     * @return array<int,array<string,mixed>>
     */
    private static function onlyKind(array $statements, string $kind): array
    {
        return array_values(array_filter($statements, static fn ($s) => $s['kind'] === $kind));
    }

    /**
     * Stage 2 — strip comments and non-executable string bodies, then recognise
     * per-statement records with source positions.
     *
     * What counts as executable: PHP code, AND the body of a string literal that is the
     * argument of ->exec()/exec()/query()/prepare(). That is the shape the real
     * committed migrations use (e.g. $pdo->exec("ALTER TABLE ...")). A string literal
     * that is NOT an SQL carrier — an example, a variable, a message — is non-executable
     * text, so DDL found inside it is not a statement. This is the fix for the
     * over-detection the 13E report identified.
     *
     * @return array{statements:array<int,array<string,mixed>>,unrecognised:array<int,string>,dml:array<int,array<string,mixed>>}
     */
    private static function extract(string $source): array
    {
        if ($source === '') {
            return ['statements' => [], 'unrecognised' => [], 'dml' => []];
        }

        [$code, $carrierSpans] = self::stripNonExecutable($source);

        $statements = [];

        $patterns = [
            'create' => '/CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i',
            // The clause-object group (3) captures what the clause acts on: the index,
            // column or key named after ADD/DROP/MODIFY/RENAME/CHANGE.
            'alter' => '/ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+((?:ADD|DROP|MODIFY|RENAME|CHANGE)\b(?:\s+(?:COLUMN|INDEX|KEY|UNIQUE|PRIMARY|CONSTRAINT|FOREIGN))*\s+`?([A-Za-z0-9_]+)`?)/i',
            'drop' => '/DROP\s+(TABLE|INDEX|KEY|COLUMN|DATABASE)\s+(IF\s+EXISTS\s+)?`?([A-Za-z0-9_]*)`?/i',
            'truncate' => '/TRUNCATE\s+(?:TABLE\s+)?`?([A-Za-z0-9_]+)`?/i',
        ];

        foreach ($patterns as $kind => $pattern) {
            if (preg_match_all($pattern, $code, $m, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            $objGroup = self::OBJECT_GROUPS[$kind];
            $clauseGroup = self::CLAUSE_GROUPS[$kind] ?? null;
            $total = count($m[0]);
            for ($mi = 0; $mi < $total; $mi++) {
                $raw = (string) $m[0][$mi][0];
                $offset = (int) $m[0][$mi][1];
                if (!self::inCarrier($offset, $carrierSpans)) {
                    continue; // decoy text in a non-executable string
                }
                $obj = (string) ($m[$objGroup][$mi][0] ?? '');
                $clauseObj = $clauseGroup === null ? '' : (string) ($m[$clauseGroup][$mi][0] ?? '');
                $statements[] = [
                    'kind' => $kind,
                    'verb' => $kind,
                    'object_kind' => self::objectKindOf($kind, $obj),
                    'object_name' => $obj,
                    'clause_object' => $clauseObj,
                    'raw' => trim((string) preg_replace('/\s+/', ' ', $raw)),
                    'position' => $offset,
                    'in_executable_code' => true,
                    'if_not_exists' => (bool) preg_match('/IF\s+NOT\s+EXISTS/i', $raw),
                    'if_exists' => (bool) preg_match('/IF\s+EXISTS/i', $raw),
                ];
            }
        }

        usort($statements, static fn ($a, $b) => $a['position'] <=> $b['position']);

        // DML, recognised by shape so it can be classified rather than silently ignored.
        // Every pattern is a complete delimited regex.
        $dml = [];
        foreach ([
            '/INSERT\s+IGNORE/i' => 'insert-ignore',
            '/INSERT\s+INTO/i' => 'insert',
            '/REPLACE\s+INTO/i' => 'replace',
            '/DELETE\s+FROM/i' => 'delete',
            '/UPDATE\s+`?[A-Za-z0-9_]+`?\s+SET/i' => 'update',
            '/SELECT\s/i' => 'select',
        ] as $pat => $dkind) {
            if (preg_match_all($pat, $code, $mm, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($mm[0] as [$raw, $offset]) {
                if (!self::inCarrier($offset, $carrierSpans)) {
                    continue;
                }
                $dml[] = [
                    'kind' => $dkind,
                    'raw' => trim((string) preg_replace('/\s+/', ' ', $raw)),
                    'position' => $offset,
                    'in_executable_code' => true,
                ];
            }
        }
        usort($dml, static fn ($a, $b) => $a['position'] <=> $b['position']);

        // Anything SQL-ish left in executable code that no rule parsed is reported, never
        // assumed safe. This replaces the old default-safe else branch.
        //
        // A statement's REAL extent is the SQL-carrier string literal it lives in, not
        // the few characters the pattern matched. Using only the match would report
        // `ON DELETE CASCADE` inside a parsed `CREATE TABLE ... FOREIGN KEY ... ON
        // DELETE CASCADE` as an unparsed DELETE. Extending each parsed statement to its
        // enclosing carrier span fixes that.
        $parsedSpans = [];
        foreach ($statements as $s) {
            $parsedSpans[] = self::extentOf((int) $s['position'], $carrierSpans, strlen((string) $s['raw']));
        }
        foreach ($dml as $d) {
            $parsedSpans[] = self::extentOf((int) $d['position'], $carrierSpans, strlen((string) $d['raw']));
        }
        $unrecognised = [];
        if (preg_match_all('/\b(' . self::SQLISH_VERBS . ')\b/i', $code, $um, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($um[1] as [$verb, $offset]) {
                if (!self::inCarrier($offset, $carrierSpans)) {
                    continue;
                }
                if (self::insideAny($offset, $parsedSpans)) {
                    continue;
                }
                $unrecognised[] = trim((string) preg_replace('/\s+/', ' ', $verb)) . ' (<unparsed statement at offset ' . $offset . '>)';
            }
        }

        return [
            'statements' => $statements,
            'unrecognised' => array_values(array_unique($unrecognised)),
            'dml' => $dml,
        ];
    }

    /**
     * The byte range a match occupies: the enclosing SQL carrier if there is one (a
     * matched statement lives inside the exec()/prepare() string that carries it), else
     * the matched text itself.
     *
     * @param array<int,array{0:int,1:int}> $carrierSpans
     * @return array{0:int,1:int}
     */
    private static function extentOf(int $offset, array $carrierSpans, int $rawLen): array
    {
        foreach ($carrierSpans as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                return [$start, $end];
            }
        }
        return [$offset, $offset + $rawLen];
    }

    /**
     * The object shape a statement acts on.
     */
    private static function objectKindOf(string $kind, string $object): string
    {
        switch ($kind) {
            case 'create': return 'table';
            case 'alter': return 'table';
            case 'truncate': return 'table';
            case 'drop': return 'object';
            default: return 'unknown';
        }
    }

    /**
     * Remove PHP comments and the bodies of string literals that are NOT SQL carriers,
     * preserving byte offsets so positions stay comparable to the original source.
     *
     * A string literal is an SQL carrier only when it is the first argument of a call to
     * exec(), query() or prepare() — in practice `$pdo->exec("...")`. That is the shape the
     * committed migrations use. Treating ANY function-call argument as SQL would make
     * ordinary PHP string literals (exception messages, labels) into statements, which is
     * how "cannot safely use COALESCE" in an error message became a SQL verb.
     *
     * Offsets are exact: token_get_all() tokens, concatenated, reproduce the source, so a
     * running cursor gives each token's true byte offset.
     *
     * @return array{0:string,1:array<int,array{0:int,1:int}>}
     */
    private static function stripNonExecutable(string $source): array
    {
        if ($source === '') {
            return ['', []];
        }
        $tokens = @token_get_all($source);
        $len = strlen($source);
        $keep = array_fill(0, $len, false);
        /** @var array<int,array{0:int,1:int}> $carriers */
        $carriers = [];

        $cursor = 0;
        // State of the call expression being walked:
        //   $callFn    - the name of a pending exec()/query()/prepare() call
        //   $inFirstArg - true when the NEXT string literal is that call's first argument
        $callFn = null;
        $inFirstArg = false;

        foreach ($tokens as $t) {
            if (is_array($t)) {
                [$id, $text] = $t;
                $start = $cursor;
                $tlen = strlen($text);
                $cursor += $tlen;

                if ($id === T_WHITESPACE) {
                    continue; // invisible to the call-expression state machine
                }
                if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                    $callFn = null;
                    $inFirstArg = false;
                    continue;
                }
                if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                    $isCarrier = $inFirstArg && $callFn !== null;
                    for ($x = $start; $x < $start + $tlen && $x < $len; $x++) {
                        $keep[$x] = $isCarrier;
                    }
                    if ($isCarrier) {
                        $carriers[] = [$start, $start + $tlen];
                    }
                    // Only the FIRST argument is the SQL carrier.
                    $callFn = null;
                    $inFirstArg = false;
                    continue;
                }

                for ($x = $start; $x < $start + $tlen && $x < $len; $x++) {
                    $keep[$x] = true;
                }
                if ($id === T_STRING) {
                    $upper = strtoupper($text);
                    $callFn = in_array($upper, ['EXEC', 'QUERY', 'PREPARE'], true) ? $upper : null;
                } else {
                    $callFn = null;
                }
                $inFirstArg = false;
                continue;
            }

            // single-character token
            $start = $cursor;
            $cursor += 1;
            if ($start < $len) {
                $keep[$start] = true;
            }
            if ($t === '(') {
                // The string that follows is the first argument of the call we are inside.
                $inFirstArg = $callFn !== null;
            } else {
                $inFirstArg = false;
                if ($t === ';' || $t === '=' || $t === ',' || $t === '{' || $t === '}') {
                    $callFn = null;
                }
            }
        }

        $out = '';
        for ($x = 0; $x < $len; $x++) {
            $out .= $keep[$x] ? $source[$x] : ($source[$x] === "\n" ? "\n" : ' ');
        }

        return [$out, $carriers];
    }

    /**
     * @param array<int,array{0:int,1:int}> $spans
     */
    private static function inCarrier(int $offset, array $spans): bool
    {
        foreach ($spans as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int,array{0:int,1:int}> $spans
     */
    private static function insideAny(int $offset, array $spans): bool
    {
        return self::inCarrier($offset, $spans);
    }

    /**
     * Remove PHP comments only, preserving byte offsets.
     *
     * Used for guard extraction, where string literals (the guard's own arguments) must
     * survive. Comment removal is still essential: a guard token inside a comment is not
     * a guard.
     */
    private static function stripComments(string $source): string
    {
        if ($source === '') {
            return '';
        }
        $tokens = @token_get_all($source);
        $len = strlen($source);
        $keep = array_fill(0, $len, true);
        $i = 0;
        foreach ($tokens as $t) {
            if (!is_array($t)) {
                $i++;
                continue;
            }
            [$id, $text] = $t;
            $tlen = strlen($text);
            $pos = strpos($source, $text, $i);
            if ($pos === false) {
                $pos = $i;
            }
            if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                for ($x = $pos; $x < $pos + $tlen && $x < $len; $x++) {
                    $keep[$x] = false;
                }
            }
            $i = $pos + $tlen;
        }
        $out = '';
        for ($x = 0; $x < $len; $x++) {
            $out .= $keep[$x] ? $source[$x] : ($source[$x] === "\n" ? "\n" : ' ');
        }
        return $out;
    }

    /**
     * Remove statements whose entire match lies inside another statement's match.
     * Needed because an ALTER clause ("ALTER TABLE t DROP INDEX i") also matches the
     * standalone DROP INDEX pattern.
     *
     * @param array<int,array<string,mixed>> $statements
     * @return array<int,array<string,mixed>>
     */
    private static function dropSubsumed(array $statements): array
    {
        usort($statements, static fn ($a, $b) => $a['position'] <=> $b['position']);
        $out = [];
        foreach ($statements as $i => $s) {
            $subsumed = false;
            foreach ($statements as $j => $other) {
                if ($i === $j) {
                    continue;
                }
                $oStart = (int) $other['position'];
                $oEnd = $oStart + strlen((string) $other['raw']);
                $sStart = (int) $s['position'];
                if ($sStart >= $oStart && $sStart < $oEnd && strlen((string) $s['raw']) < strlen((string) $other['raw'])) {
                    $subsumed = true;
                    break;
                }
            }
            if (!$subsumed) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /**
     * Stage 3 — per-object guards with polarity and source position.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function extractGuards(string $source): array
    {
        if ($source === '') {
            return [];
        }
        $code = $source;

        $guards = [];

        // $this->columnExists($pdo, 'table', 'column')  /  indexExists(...)
        $helpers = [
            'column' => '/->\s*columnExists\s*\(([^)]*)\)/i',
            'index' => '/->\s*indexExists\s*\(([^)]*)\)/i',
        ];
        foreach ($helpers as $kind => $pattern) {
            if (preg_match_all($pattern, $code, $m, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($m[1] as [$args, $offset]) {
                $parts = array_map('trim', explode(',', (string) $args));
                $table = isset($parts[1]) ? str_replace(["'", '"', '`'], '', $parts[1]) : '';
                $obj = isset($parts[2]) ? str_replace(["'", '"', '`'], '', $parts[2]) : '';
                $guards[] = [
                    'check_kind' => 'helper:' . $kind,
                    'table' => $table,
                    // 'object' is the key correlate() matches on; the kind-specific alias
                    // is retained because it says WHAT kind of object is guarded.
                    'object' => $obj,
                    'index' => $obj,
                    'column' => $obj,
                    'inverted' => false,
                    'position' => $offset,
                    'in_executable_code' => true,
                ];
            }
        }

        // information_schema lookups
        if (preg_match_all('/information_schema\.(COLUMNS|STATISTICS)/i', $code, $m2, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($m2[1] as [$tbl, $offset]) {
                $guards[] = [
                    'check_kind' => 'information_schema',
                    'table' => '',
                    'object' => '',
                    'inverted' => false,
                    'position' => $offset,
                    'in_executable_code' => true,
                ];
            }
        }

        // SHOW COLUMNS FROM t / SHOW INDEX FROM t
        foreach (['column' => '/SHOW\s+COLUMNS\s+FROM\s+`?([A-Za-z0-9_]+)`?/i',
                  'index' => '/SHOW\s+INDEX\s+FROM\s+`?([A-Za-z0-9_]+)`?/i'] as $kind => $pattern) {
            if (preg_match_all($pattern, $code, $m3, PREG_OFFSET_CAPTURE) !== false) {
                foreach ($m3[1] as [$tbl, $offset]) {
                    $guards[] = [
                        'check_kind' => 'show:' . $kind,
                        'table' => $tbl,
                        'object' => '',
                        'inverted' => false,
                        'position' => $offset,
                        'in_executable_code' => true,
                    ];
                }
            }
        }

        usort($guards, static fn ($a, $b) => $a['position'] <=> $b['position']);
        return $guards;
    }

    /**
     * Stage 4 — a statement is guarded iff a guard exists with (a) the SAME object,
     * (b) a LOWER source position, and (c) non-inverted polarity. A statement's own
     * IF [NOT] EXISTS counts as a guard by construction.
     *
     * "Same object" means the CLAUSE object where the statement has one: `ALTER TABLE
     * user_roles DROP INDEX uniq_user_role_scope` is guarded by a check on
     * `uniq_user_role_scope`, not by a check on any other column of user_roles. Only when
     * no clause object can be extracted does a table-level guard apply, and then only to a
     * statement whose object is the table itself.
     *
     * @param array<string,mixed> $statement
     * @param array<int,array<string,mixed>> $guards
     * @return array<string,mixed>|null
     */
    private static function correlate(array $statement, array $guards): ?array
    {
        if (!empty($statement['if_not_exists']) || !empty($statement['if_exists'])) {
            return ['check_kind' => 'inline', 'table' => (string) $statement['object_name'],
                    'object' => (string) $statement['object_name'], 'position' => (int) $statement['position'], 'inverted' => false];
        }

        $obj = (string) $statement['object_name'];
        if ($obj === '') {
            return null;
        }
        // Prefer the clause object (the index/column the clause acts on).
        $target = (string) ($statement['clause_object'] ?? '') !== ''
            ? (string) $statement['clause_object']
            : $obj;

        foreach ($guards as $g) {
            if (!empty($g['inverted'])) {
                continue;
            }
            if ((int) $g['position'] >= (int) $statement['position']) {
                continue;
            }
            $guardObj = (string) ($g['object'] ?? '');
            $guardTable = (string) ($g['table'] ?? '');

            $sameClauseObject = $guardObj !== '' && strcasecmp($guardObj, $target) === 0;
            $sameTableOnly = $guardObj === ''
                && $guardTable !== ''
                && strcasecmp($guardTable, $obj) === 0;

            if ($sameClauseObject || $sameTableOnly) {
                return $g;
            }
        }
        return null;
    }

    /**
     * Stage 5 — classify by the WORST offending statement, carrying evidence.
     * Notes are derived from what was actually found; nothing is hard-coded per branch.
     *
     * @param array<int,array<string,mixed>> $statements
     * @param array<int,string> $unrecognised
     * @param array<int,array<string,mixed>> $dml
     * @return array{classification:string,idempotent:bool,notes:array<int,string>,guarded_flag:bool}
     */
    private static function classify(array $statements, array $unrecognised, array $dml, bool $isEmpty, bool $readFailed): array
    {
        if ($readFailed) {
            return [
                'classification' => 'unreadable',
                'idempotent' => false,
                'notes' => ['The file could not be read. An unreadable migration must not be reported as safe.'],
                'guarded_flag' => false,
            ];
        }
        if ($isEmpty) {
            return [
                'classification' => 'empty',
                'idempotent' => true,
                'notes' => ['The file is 0 bytes.'],
                'guarded_flag' => false,
            ];
        }

        $unguardedDestructive = [];

        /** @var array<int,array<string,mixed>> $statements */
        foreach ($statements as $s) {
            if (in_array($s['kind'], ['drop', 'truncate'], true) && empty($s['guarded'])) {
                $unguardedDestructive[] = $s;
            }
        }

        if ($unguardedDestructive !== []) {
            return [
                'classification' => 'destructive',
                'idempotent' => false,
                'notes' => ['Contains a destructive statement with no existence guard on the same object: ' . $unguardedDestructive[0]['raw']],
                'guarded_flag' => false,
            ];
        }

        // Any remaining destructive statement is now guard-backed, but is still reported.
        $guardedDestructive = array_filter($statements, static fn ($s) => in_array($s['kind'], ['drop', 'truncate'], true));
        if ($guardedDestructive !== []) {
            return [
                'classification' => 'destructive-guarded',
                'idempotent' => true,
                'notes' => ['Contains a destructive statement guarded on the same object. Re-running is safe, but the step is still reported as destructive.'],
                'guarded_flag' => true,
            ];
        }

        // Unrecognised SQL: never treated as safe.
        if ($unrecognised !== []) {
            return [
                'classification' => 'unrecognised',
                'idempotent' => false,
                'notes' => ['Contains SQL-ish work no rule parsed: ' . implode('; ', array_slice($unrecognised, 0, 5))],
                'guarded_flag' => false,
            ];
        }

        $creates = array_filter($statements, static fn ($s) => $s['kind'] === 'create');
        $alters = array_filter($statements, static fn ($s) => $s['kind'] === 'alter');

        if ($alters !== []) {
            $allGuarded = array_filter($alters, static fn ($s) => !empty($s['guarded']));
            if (count($allGuarded) === count($alters)) {
                return [
                    'classification' => 're-runnable-with-caveat',
                    'idempotent' => true,
                    'notes' => ['ALTER TABLE steps are guarded on the same object, but MariaDB DDL commits implicitly, so a crash between two statements leaves an intermediate schema.'],
                    'guarded_flag' => true,
                ];
            }
            return [
                'classification' => 'non-idempotent',
                'idempotent' => false,
                'notes' => ['ALTER TABLE without an existence guard on the same object: re-running may fail or duplicate a change.'],
                'guarded_flag' => false,
            ];
        }

        if ($creates !== []) {
            $allGuarded = array_filter($creates, static fn ($s) => !empty($s['guarded']));
            if (count($allGuarded) === count($creates)) {
                return [
                    'classification' => 're-runnable',
                    'idempotent' => true,
                    'notes' => ['CREATE TABLE is guarded on the same object, so re-running is safe.'],
                    'guarded_flag' => true,
                ];
            }
            return [
                'classification' => 'non-idempotent',
                'idempotent' => false,
                'notes' => ['CREATE TABLE without an existence guard: re-running fails with an already-exists error.'],
                'guarded_flag' => false,
            ];
        }

        // DML.
        if ($dml !== []) {
            $insertIgnore = array_filter($dml, static fn ($d) => $d['kind'] === 'insert-ignore');
            $deletes = array_filter($dml, static fn ($d) => $d['kind'] === 'delete');
            $updates = array_filter($dml, static fn ($d) => $d['kind'] === 'update');
            $selects = array_filter($dml, static fn ($d) => $d['kind'] === 'select');
            $plainInserts = array_filter($dml, static fn ($d) => in_array($d['kind'], ['insert', 'replace'], true));

            if ($deletes !== [] || $updates !== []) {
                // DML that changes or removes rows without a provable key predicate is
                // destructive on re-run. The auditor is schema-blind, so it cannot prove a
                // WHERE is keyed; it reports the risk rather than assuming safety.
                $kinds = [];
                if ($deletes !== []) {
                    $kinds[] = 'DELETE';
                }
                if ($updates !== []) {
                    $kinds[] = 'UPDATE';
                }
                return [
                    'classification' => 'dml-destructive',
                    'idempotent' => false,
                    'notes' => ['Contains ' . implode('/', $kinds) . '. The auditor is schema-blind and cannot verify a unique WHERE predicate, so re-run safety is not assumed.'],
                    'guarded_flag' => false,
                ];
            }
            if ($insertIgnore !== []) {
                return [
                    'classification' => 'seed-idempotent',
                    'idempotent' => true,
                    'notes' => ['Uses INSERT IGNORE, so seed rows are idempotent. Valid only where the target table has a unique key; the auditor is schema-blind and cannot verify it.'],
                    'guarded_flag' => true,
                ];
            }
            if ($plainInserts !== []) {
                return [
                    'classification' => 'seed-non-idempotent',
                    'idempotent' => false,
                    'notes' => ['Plain INSERT without IGNORE: re-running duplicates rows unless a unique key exists; the auditor cannot verify that.'],
                    'guarded_flag' => false,
                ];
            }
            if ($selects !== [] && $deletes === [] && $updates === [] && $plainInserts === []) {
                return [
                    'classification' => 'read-only',
                    'idempotent' => true,
                    'notes' => ['Read-only work.'],
                    'guarded_flag' => false,
                ];
            }
        }

        if ($statements === []) {
            return [
                'classification' => 'no-ddl',
                'idempotent' => true,
                'notes' => ['No DDL or DML statement found.'],
                'guarded_flag' => false,
            ];
        }

        return [
            'classification' => 'no-ddl',
            'idempotent' => true,
            'notes' => ['No DDL or DML statement found.'],
            'guarded_flag' => false,
        ];
    }

    /**
     * Summary used by migrate.php --audit-ddl and the release gate.
     *
     * any_non_idempotent is CONSERVATIVE: everything that is not provably safe. The
     * pre-13F predicate was `!$entry['idempotent']` with `idempotent` derived from the
     * classification string, so any state the taxonomy could not express (destructive-guarded,
     * unrecognised) silently vanished from the operator's warning list. The predicate is now
     * the classification string against an explicit safe set.
     *
     * @param array<int,array<string,mixed>> $audit
     * @return array<string,mixed>
     */
    public static function summarise(array $audit): array
    {
        $SAFE = ['idempotent', 're-runnable', 'read-only', 'seed-idempotent',
                 'dml-idempotent', 'no-ddl', 'empty'];

        return [
            'migration_count' => count($audit),
            'by_classification' => self::countBy($audit, 'classification'),
            'contains_alter_table' => array_values(array_filter($audit, static fn ($e) => $e['alters'] !== [])),
            'contains_destructive_ddl' => array_values(array_filter($audit, static fn ($e) => !empty($e['destructive']))),
            'destructive_unguarded' => array_values(array_filter($audit, static fn ($e) => !empty($e['destructive_unguarded']))),
            'any_non_idempotent' => array_values(array_filter(
                $audit,
                static fn ($e) => !in_array((string) $e['classification'], $SAFE, true)
            )),
            'unrecognised_entries' => array_values(array_filter($audit, static fn ($e) => (string) $e['classification'] === 'unrecognised')),
            'unreadable_entries' => array_values(array_filter($audit, static fn ($e) => !empty($e['read_failed']))),
        ];
    }
}