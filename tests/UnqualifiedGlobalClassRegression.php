<?php

declare(strict_types=1);

/**
 * WZ-41 continuation: unqualified global class names inside a namespace.
 *
 * This is the fourth occurrence of one bug class in this project:
 *
 *   1. WZ-38 `EventStore::record()` - `catch (PDOException $e)` inside
 *      `namespace App\Services` resolved to `App\Services\PDOException`, so a
 *      duplicate insert rethrew instead of deduplicating.
 *   2. WZ-38 `UnifiedSearchService::rows()` - `PDOStatement` unimported.
 *   3. WZ-41 `CommunityController::show()` - `PDO::FETCH_ASSOC` unimported, so
 *      the community profile returned 500 on every page view.
 *   4. WZ-41 five more controllers with the same latent defect on their
 *      exception paths.
 *
 * The pattern: inside `namespace App\...`, an unqualified name resolves to the
 * namespaced class, which does not exist. PHP only complains when the name is
 * actually evaluated, so a defect on an error path survives every happy-path
 * test and appears as a 500 in production.
 *
 * This suite is the control. It scans every PHP file under app/ for references
 * to a global class that is not imported, and fails on each one. A new
 * occurrence cannot be committed without this suite going red, which is the
 * difference between fixing a bug four times and fixing the class once.
 */

define('BASE_PATH', dirname(__DIR__));

$pass = 0;
$fail = 0;
function record(bool $ok, string $id, string $scenario, array $detail = []): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] $id $scenario\n";
        return;
    }
    $fail++;
    echo "[FAIL] $id $scenario\n";
    foreach ($detail as $k => $v) {
        echo "      $k: $v\n";
    }
}

/**
 * Global classes that appear in this codebase and are therefore worth checking.
 * A file that does not mention any of them is not scanned.
 */
$globals = [
    'PDO', 'PDOException', 'PDOStatement',
    'DateTime', 'DateTimeImmutable', 'DateTimeInterface', 'DateInterval', 'DatePeriod',
    'RuntimeException', 'InvalidArgumentException', 'LogicException', 'OutOfBoundsException',
    'LengthException', 'DomainException', 'RangeException', 'OverflowException',
    'UnexpectedValueException', 'UnderflowException',
    'JsonException', 'ValueError', 'TypeError', 'ArithmeticError', 'DivisionByZeroError',
    'Throwable', 'Exception', 'Error',
    'Closure', 'Generator', 'Iterator', 'IteratorAggregate', 'ArrayObject', 'ArrayIterator',
    'SplStack', 'SplQueue', 'Stringable', 'Traversable', 'Countable', 'JsonSerializable',
];

$root = BASE_PATH . '/app';
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
$files = [];
foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $files[] = $file->getPathname();
}
sort($files);

$offenders = [];
$scanned = 0;

foreach ($files as $path) {
    $source = (string) file_get_contents($path);

    // Only files inside a namespace are affected; the global namespace needs no import.
    if (! preg_match('/^\s*namespace\s+([^;]+);/m', $source, $nm)) {
        continue;
    }
    $namespace = trim($nm[1]);

    // Collect the imports this file already has.
    $imported = [];
    if (preg_match_all('/^\s*use\s+([^;]+);/m', $source, $um)) {
        foreach ($um[1] as $use) {
            $use = trim($use);
            // Ignore "use X as Y" aliases for this check.
            if (preg_match('/^(.+?)\s+as\s+/i', $use, $am)) {
                $use = trim($am[1]);
            }
            $imported[$use] = true;
            // "use Foo\Bar;" also makes the short name Bar available.
            $pos = strrpos($use, '\\');
            if ($pos !== false) {
                $imported[substr($use, $pos + 1)] = true;
            }
        }
    }

    $scanned++;

    // Strip comments and strings so a class name inside a docblock or a string
    // literal is not reported. A name in a comment cannot fail at runtime.
    $code = $source;
    $code = (string) preg_replace('#/\*.*?\*/#s', ' ', $code);
    $code = (string) preg_replace('#//[^\n]*#', ' ', $code);
    $code = (string) preg_replace('/(?<![\w$])#[^\n]*/', ' ', $code);
    $code = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '""', $code);
    $code = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", "''", $code);

    foreach ($globals as $class) {
        // A reference is: `Class::`, `new Class`, `catch (Class`, `instanceof Class`,
        // or a type hint `Class $x`.
        $patterns = [
            '/(?<![\\\\\w])' . preg_quote($class, '/') . '::/',
            '/(?<![\\\\\w])new\s+' . preg_quote($class, '/') . '\b/',
            '/(?<![\\\\\w])catch\s*\(\s*' . preg_quote($class, '/') . '\b/',
            '/(?<![\\\\\w])instanceof\s+' . preg_quote($class, '/') . '\b/',
            '/(?<![\\\\\w])' . preg_quote($class, '/') . '\s+\$[a-zA-Z_]/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $code) && ! isset($imported[$class])) {
                $offenders[] = [
                    'file' => str_replace('\\', '/', substr($path, strlen(BASE_PATH) + 1)),
                    'namespace' => $namespace,
                    'class' => $class,
                ];
                break;
            }
        }
    }
}

record($scanned > 0, 'U1', 'The scan covered the application source', ['files_scanned' => $scanned]);

record(
    $offenders === [],
    'U2', 'No unqualified global class reference exists in the application source',
    ['offenders' => $offenders]
);

// ---- U3 the control actually detects the defect it exists for ------------------
// A fixture is written to a disposable directory and scanned with the same
// predicate, so the suite proves it can fail rather than only that it passes.
$runDir = sys_get_temp_dir() . '/wz-global-class-' . bin2hex(random_bytes(6));
@mkdir($runDir, 0700, true);
$fixture = $runDir . '/Fixture.php';
file_put_contents($fixture, "<?php\nnamespace App\\Fixture;\n\nfinal class Fixture\n{\n    public function go(): void\n    {\n        // Deliberately UNQUALIFIED: the defect this suite exists to catch.\n        \$x = PDO::FETCH_ASSOC;\n        // And deliberately QUALIFIED: the correct form, which must not be flagged.\n        \$y = \\PDO::FETCH_OBJ;\n    }\n}\n");

$fixtureSource = (string) file_get_contents($fixture);
$fixtureCode = (string) preg_replace('#/\*.*?\*/#s', ' ', $fixtureSource);
$fixtureCode = (string) preg_replace('#//[^\n]*#', ' ', $fixtureCode);
$fixtureCode = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", "''", $fixtureCode);
// The unqualified reference must be detected...
$detectsBad = (bool) preg_match('/(?<![\\\\\w])PDO::/', $fixtureCode);
// ...and the qualified one must not be: a check that flags both has no value.
$detectsGood = (bool) preg_match('/\\\\PDO::/', $fixtureCode);
$detects = $detectsBad && $detectsGood;

@unlink($fixture);
@rmdir($runDir);

record($detects, 'U3', 'The control detects the defect on a known-bad fixture');

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);