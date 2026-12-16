<?php

declare(strict_types=1);

/**
 * WZ-AZ-07 / WP-C: machine-collected evidence for the feature-switch
 * reconciliation register.
 *
 * This script classifies nothing. It reads the switch register from source and
 * collects, for every registered switch, every reference to its key across the
 * application, routes, views, tests, core and public surfaces, plus the route
 * registrations and middleware of every controller a switch's references touch.
 * The register's assessments are made by reading this evidence. The raw JSON
 * is re-derivable by re-running this script (storage/ is gitignored, so the
 * JSON is a local artefact); the register itself carries the file:line
 * citations, which is the committed evidence.
 *
 * Known limits, recorded rather than hidden: the route parser captures
 * [Controller::class, 'action'] handler arrays, so closure-registered routes
 * (the /dashboard admin gate at routes/web.php:93-101) are not in the per
 * switch route map and are cited from source in the register instead.
 *
 * Usage: php scripts/audit/switch-reconciliation.php
 */

$root = dirname(__DIR__, 2);

$configPath = $root . '/config/features.php';
$config = require $configPath;
if (! is_array($config) || ! isset($config['switches']) || ! is_array($config['switches'])) {
    fwrite(STDERR, "config/features.php did not yield a switch register\n");
    exit(1);
}

$switches = $config['switches'];

// ---- where to look -----------------------------------------------------------
$areas = [
    'app' => $root . '/app',
    'routes' => $root . '/routes',
    'views' => $root . '/resources/views',
    'tests' => $root . '/tests',
    'core' => $root . '/core',
    'config' => $root . '/config',
    'public' => $root . '/public_html',
    'scripts' => $root . '/scripts',
];

/**
 * @return array<int,array{area:string,file:string,line:int,text:string}>
 */
function referencesTo(string $key, array $areas, string $root): array
{
    $refs = [];
    foreach ($areas as $area => $dir) {
        if (! is_dir($dir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            $lines = @file($path, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                continue;
            }
            $quoted = "'" . $key . "'";
            $doubleQuoted = '"' . $key . '"';
            foreach ($lines as $i => $line) {
                if (str_contains($line, $quoted) || str_contains($line, $doubleQuoted)) {
                    $refs[] = [
                        'area' => $area,
                        'file' => str_replace($root . DIRECTORY_SEPARATOR, '', $path),
                        'line' => $i + 1,
                        'text' => mb_substr(trim($line), 0, 200),
                    ];
                }
            }
        }
    }
    return $refs;
}

/**
 * Parse routes/web.php into registrations: path, methods, middleware, controller,
 * action. The file's shape is regular enough for a targeted parser; anything it
 * cannot parse is skipped rather than guessed, and the skip count is reported.
 *
 * @return array{routes:array<int,array{method:string,path:string,middleware:array<int,string>,controller:string,action:string}>,skipped:int}
 */
function parseRoutes(string $path): array
{
    $source = (string) file_get_contents($path);
    $routes = [];
    $skipped = 0;

    // Split on each router registration chain. Each chain starts with $router
    // and ends with a ->get(...)/->post(...) handler array.
    // The handler array carries a trailing comma after the action name
    // ([Controller::class, 'action',]) - the optional comma is load-bearing.
    $pattern = '/->(get|post)\(\s*\'([^\']+)\'\s*,\s*\[\s*(\w+)::class\s*,\s*\'(\w+)\'\s*,?\s*\]/s';
    // Middleware is attached before the verb in the same chain; find the nearest
    // preceding ->middleware(...) for each match.
    if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $idx => $match) {
            $verb = $matches[1][$idx][0];
            $routePath = $matches[2][$idx][0];
            $controller = $matches[3][$idx][0];
            $action = $matches[4][$idx][0];

            $before = substr($source, 0, $match[1]);
            $middleware = [];
            // The chain for this route begins at the last "$router" before the match.
            $chainStart = strrpos($before, '$router');
            if ($chainStart !== false) {
                $chain = substr($before, $chainStart);
                if (preg_match('/->middleware\(\s*(\[.*?\]|\'[^\']+\')\s*\)/s', $chain, $mm)) {
                    $raw = trim($mm[1], "[] \t\n\r");
                    if ($raw !== '') {
                        foreach (explode(',', $raw) as $m) {
                            $m = trim($m, " \t\n\r'\"");
                            if ($m !== '') {
                                $middleware[] = $m;
                            }
                        }
                    }
                }
            }

            $routes[] = [
                'method' => strtoupper($verb),
                'path' => $routePath,
                'middleware' => $middleware,
                'controller' => $controller,
                'action' => $action,
            ];
        }
    }

    // Count handler-shaped blocks the parser did not capture.
    $handlerBlocks = preg_match_all('/\[\s*\w+::class\s*,\s*\'\w+\'\s*,?\s*\]/s', $source);
    if ($handlerBlocks - count($routes) > 0) {
        $skipped = $handlerBlocks - count($routes);
    }

    return ['routes' => $routes, 'skipped' => $skipped];
}

// ---- collect ------------------------------------------------------------------
$routesInfo = parseRoutes($root . '/routes/web.php');
$routesByController = [];
foreach ($routesInfo['routes'] as $route) {
    $routesByController[$route['controller']][] = $route;
}

$evidence = [];
foreach ($switches as $key => $definition) {
    $refs = referencesTo((string) $key, $areas, $root);

    // Controllers referenced by this switch's code references.
    $controllers = [];
    foreach ($refs as $ref) {
        if ($ref['area'] === 'app' && str_contains($ref['file'], 'Controllers')) {
            $controllers[] = basename($ref['file'], '.php');
        }
    }
    $controllers = array_values(array_unique($controllers));

    // Routes whose controller is one of those controllers.
    $routes = [];
    foreach ($controllers as $controller) {
        foreach ($routesByController[$controller] ?? [] as $route) {
            $routes[] = $route + ['via_controller' => $controller];
        }
    }

    // Test references, grouped by file.
    $testFiles = [];
    foreach ($refs as $ref) {
        if ($ref['area'] === 'tests') {
            $testFiles[$ref['file']][] = $ref['line'];
        }
    }

    // Navigation entries for this switch.
    $navEntries = [];
    foreach ($refs as $ref) {
        if (str_contains($ref['file'], 'Navigation.php')) {
            $navEntries[] = $ref;
        }
    }

    $evidence[$key] = [
        'definition' => $definition,
        'reference_count' => count($refs),
        'references' => $refs,
        'controllers' => $controllers,
        'routes' => $routes,
        'test_files' => $testFiles,
        'navigation_references' => $navEntries,
    ];
}

echo json_encode([
    'generated' => gmdate('c'),
    'source' => 'scripts/audit/switch-reconciliation.php',
    'config' => 'config/features.php',
    'switch_count' => count($switches),
    'controls_not_switchable' => $config['controls'] ?? [],
    'emergency_stop' => $config['emergency_stop'] ?? null,
    'route_parser' => ['parsed' => count($routesInfo['routes']), 'uncaptured_handler_blocks' => $routesInfo['skipped']],
    'switches' => $evidence,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";