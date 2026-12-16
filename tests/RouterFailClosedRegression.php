<?php

declare(strict_types=1);

/**
 * WZ-AZ-08 / T-16: the router fails closed on a missing handler method.
 *
 * Before this stage a route whose controller method did not exist raised an
 * uncontrolled fatal error - an HTTP 500 with whatever the error boundary
 * produced. Two QA routes have carried that defect since WZ-37 (they are
 * implemented in this stage); the guard is the safety net for every future
 * route, so that a retired or mistyped handler can never surface as an
 * uncontrolled error.
 *
 * The guard's properties, each asserted here:
 *   - a missing handler method produces the same 404 a missing route
 *     produces (it confirms nothing) plus an internal log entry carrying the
 *     route, the controller and the missing action;
 *   - the guard is surgical: an unexpected exception from a handler that
 *     DOES exist still propagates to the central error boundary - the guard
 *     is not blanket exception handling;
 *   - legitimate routing is preserved: valid handlers dispatch, invalid HTTP
 *     methods and non-matching parameters still 404, and a route that no
 *     longer exists cannot reach an unintended alternative handler.
 *
 * Run in-process with the same pattern as RateLimitRouterRegression: real
 * Router + Container, test-local controller, $_SERVER-driven requests.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use Core\Container\Container;
use Core\Http\Request;
use Core\Routing\Router;

/**
 * A suite-local controller: the container resolves it (no constructor), one
 * method is the legitimate handler, one is the unexpected-exception probe.
 */
class RouterFailClosedTestController
{
    public function ok(Request $request): string
    {
        return 'HANDLER_REACHED';
    }

    public function boom(Request $request): string
    {
        throw new RuntimeException('unexpected handler failure');
    }
}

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
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true);
        echo "      $k: " . (strlen($v) > 300 ? substr($v, 0, 300) . '...' : $v) . "\n";
    }
}

/**
 * Dispatch one request in-process and capture status + body.
 *
 * @return array{status:int, body:string}
 */
function dispatch_capture(Router $router): array
{
    http_response_code(200);
    ob_start();
    try {
        $router->dispatch(new Request());
        $body = (string) ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return ['status' => (int) http_response_code(), 'body' => $body];
}

// The error log is redirected to a temp file so the guard's diagnostic can be
// asserted - error_log() honours the ini setting in-process.
$logFile = tempnam(sys_get_temp_dir(), 'wzrc_') . '.log';
file_put_contents($logFile, '');
$previousLog = ini_set('error_log', $logFile);

try {
    // ---- G1 a legitimate handler still dispatches (routing preserved) ----------
    $router = new Router(new Container());
    $router->get('/guard-ok', [RouterFailClosedTestController::class, 'ok']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/guard-ok';
    $r = dispatch_capture($router);
    record(
        $r['status'] === 200 && $r['body'] === 'HANDLER_REACHED',
        'G1', 'A route with an existing handler dispatches to it unchanged',
        $r
    );

    // ---- G2 a missing handler method fails closed with a logged diagnostic ----
    $router2 = new Router(new Container());
    $router2->get('/guard-missing', [RouterFailClosedTestController::class, 'nonExistentMethod']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/guard-missing';
    $r2 = dispatch_capture($router2);
    $log = (string) file_get_contents($logFile);
    record(
        $r2['status'] === 404 && $r2['body'] === '404 Not Found',
        'G2a', 'A missing handler method produces the same 404 a missing route produces',
        $r2
    );
    record(
        str_contains($log, 'no handler method')
        && str_contains($log, 'RouterFailClosedTestController::nonExistentMethod')
        && str_contains($log, 'GET')
        && str_contains($log, '/guard-missing'),
        'G2b', 'The missing handler is logged internally with route, controller and action',
        ['log' => substr($log, 0, 300)]
    );

    // ---- G3 the guard is not blanket exception handling --------------------------
    // An unexpected exception from a handler that DOES exist must propagate to
    // the central error boundary, not be converted into a silent 404.
    $router3 = new Router(new Container());
    $router3->get('/guard-boom', [RouterFailClosedTestController::class, 'boom']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/guard-boom';
    $propagated = false;
    $exceptionClass = '';
    try {
        dispatch_capture($router3);
    } catch (RuntimeException $e) {
        $propagated = $e->getMessage() === 'unexpected handler failure';
        $exceptionClass = $e::class;
    }
    record(
        $propagated,
        'G3', 'An unexpected exception from an existing handler still propagates (no blanket catching)',
        ['propagated' => $propagated, 'class' => $exceptionClass]
    );

    // ---- G4 an invalid HTTP method does not reach the handler --------------------
    $router4 = new Router(new Container());
    $router4->get('/guard-getonly', [RouterFailClosedTestController::class, 'ok']);

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/guard-getonly';
    $r4 = dispatch_capture($router4);
    record(
        $r4['status'] === 404 && $r4['body'] !== 'HANDLER_REACHED',
        'G4', 'A POST to a GET-only route 404s without reaching the handler',
        $r4
    );

    // ---- G5 a retired route cannot reach an unintended alternative handler -------
    // The retired path is registered nowhere; a handler for a different path
    // exists and must NOT answer it (no loose matching).
    $router5 = new Router(new Container());
    $router5->get('/guard-live', [RouterFailClosedTestController::class, 'ok']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/guard-retired';
    $r5 = dispatch_capture($router5);
    record(
        $r5['status'] === 404 && $r5['body'] !== 'HANDLER_REACHED',
        'G5', 'A retired route 404s and cannot reach an unintended alternative handler',
        $r5
    );

    // ---- G6 invalid route parameters do not reach the handler ---------------------
    $router6 = new Router(new Container());
    $router6->get('/guard/{id:[1-9][0-9]*}', [RouterFailClosedTestController::class, 'ok']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/guard/notanumber';
    $r6 = dispatch_capture($router6);
    record(
        $r6['status'] === 404 && $r6['body'] !== 'HANDLER_REACHED',
        'G6', 'A route parameter that violates its constraint 404s without reaching the handler',
        $r6
    );
} catch (Throwable $e) {
    record(false, 'G-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

ini_set('error_log', $previousLog === false ? '' : $previousLog);
@unlink($logFile);

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);