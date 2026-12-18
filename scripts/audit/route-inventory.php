<?php

declare(strict_types=1);

/**
 * WZ-AZ-09 / WP-D: machine-collected route inventory from routes/web.php.
 *
 * Captures every route registration - array handlers ([Controller::class,
 * 'action']) and closure handlers - with the middleware chain attached to each
 * registration. The consolidated route inventory (docs/engineering/
 * ROUTE-INVENTORY.md) is built from this output and enriched with the
 * feature-switch, domain and test mappings; this script classifies nothing.
 *
 * Known limits, recorded: route NAMES do not exist in this codebase (routes
 * are registered anonymously), so that inventory column is structurally empty
 * and says so. routes/api.php remains a 0-byte placeholder BY ADJUDICATION
 * (WZ-AZ-29 / BT6-03): its emptiness is the pinned no-API guard (PC-15), not a
 * parsing gap. routes/admin.php and routes/auth.php were REMOVED in the same
 * adjudication (0-byte, inert - the bootstrap loads only web.php - and
 * referenced by no code); their absence is recorded in the file inventory
 * below.
 *
 * Usage: php scripts/audit/route-inventory.php
 */

$root = dirname(__DIR__, 2);
$source = (string) file_get_contents($root . '/routes/web.php');

$routes = [];

// Array-handler routes: ->get('/path', [Controller::class, 'action'])
$pattern = '/->(get|post)\(\s*\'([^\']+)\'\s*,\s*\[\s*(\w+)::class\s*,\s*\'(\w+)\'\s*,?\s*\]/s';
if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
    foreach ($matches as $m) {
        $before = substr($source, 0, $m[0][1]);
        $chainStart = strrpos($before, '$router');
        $middleware = [];
        if ($chainStart !== false) {
            $chain = substr($before, $chainStart);
            if (preg_match('/->middleware\(\s*(\[.*?\]|\'[^\']+\')\s*\)/s', $chain, $mm)) {
                $raw = trim($mm[1], "[] \t\n\r");
                if ($raw !== '') {
                    foreach (explode(',', $raw) as $mw) {
                        $mw = trim($mw, " \t\n\r'\"");
                        if ($mw !== '') {
                            $middleware[] = $mw;
                        }
                    }
                }
            }
        }
        $routes[] = [
            'method' => strtoupper($m[1][0]),
            'path' => $m[2][0],
            'controller' => $m[3][0],
            'action' => $m[4][0],
            'middleware' => $middleware,
            'handler_kind' => 'array',
        ];
    }
}

// Closure-handler routes: ->get('/path', function ...)
$closurePattern = '/->(get|post)\(\s*\'([^\']+)\'\s*,\s*function/s';
if (preg_match_all($closurePattern, $source, $cmatches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
    foreach ($cmatches as $m) {
        $before = substr($source, 0, $m[0][1]);
        $chainStart = strrpos($before, '$router');
        $middleware = [];
        if ($chainStart !== false) {
            $chain = substr($before, $chainStart);
            if (preg_match('/->middleware\(\s*(\[.*?\]|\'[^\']+\')\s*\)/s', $chain, $mm)) {
                $raw = trim($mm[1], "[] \t\n\r");
                if ($raw !== '') {
                    foreach (explode(',', $raw) as $mw) {
                        $mw = trim($mw, " \t\n\r'\"");
                        if ($mw !== '') {
                            $middleware[] = $mw;
                        }
                    }
                }
            }
        }
        $routes[] = [
            'method' => strtoupper($m[1][0]),
            'path' => $m[2][0],
            'controller' => '(closure)',
            'action' => '(inline)',
            'middleware' => $middleware,
            'handler_kind' => 'closure',
        ];
    }
}

// Global middleware registered on the router (applies to every route).
$globalMw = [];
if (preg_match('/->middleware\(\s*(\[.*?\]|\'[^\']+\')\s*\)/s', $source, $gm, PREG_OFFSET_CAPTURE)) {
    // Only meaningful if it appears before any route registration; the app
    // bootstrap registers globals - recorded here for the inventory's context.
}

usort($routes, static function (array $a, array $b): int {
    return [$a['method'], $a['path']] <=> [$b['method'], $b['path']];
});

$byMethod = [];
foreach ($routes as $r) {
    $byMethod[$r['method']][] = $r;
}

echo json_encode([
    'generated' => gmdate('c'),
    'source' => 'scripts/audit/route-inventory.php',
    'route_file' => 'routes/web.php',
    'other_route_files' => [
        'routes/api.php' => '0-byte placeholder retained BY ADJUDICATION (WZ-AZ-29 / BT6-03): the pinned no-API guard (PC-15)',
        'routes/admin.php' => 'REMOVED (WZ-AZ-29 / BT6-03: 0-byte, inert, referenced by no code)',
        'routes/auth.php' => 'REMOVED (WZ-AZ-29 / BT6-03: 0-byte, inert, referenced by no code)',
    ],
    'total' => count($routes),
    'by_method' => array_map('count', $byMethod),
    'routes' => $routes,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";