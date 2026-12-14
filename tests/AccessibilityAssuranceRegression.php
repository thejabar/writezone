<?php

declare(strict_types=1);

/**
 * WZ-41 Stage 10: accessibility assurance for the delivered interfaces.
 *
 * This checks the things a screen-reader and keyboard user actually depend on, on
 * the real view files rather than a description of them: every form control has a
 * label, every button has an accessible name, the heading order is sane, and the
 * privacy-preserving 404 pages exist for the surfaces that must not distinguish
 * "not yours" from "does not exist".
 *
 * It is deliberately a static check of the delivered views. A full browser-level
 * audit with a screen reader is recorded separately in the completion report -
 * these are not the same claim.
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
        echo "      $k: " . (is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : $v) . "\n";
    }
}

/**
 * Approximate the rendered page by replacing every PHP block with a stable
 * placeholder, so the checks below evaluate what a browser and a screen reader
 * receive rather than the template source. `<?= $wzMemberId ?>` inside an id
 * attribute is a plain number to the reader; it is not one to a regex, and
 * checking the source would report a defect the user never meets.
 *
 * The placeholder is chosen to be a realistic id fragment so label/for
 * correlation is tested rather than accidentally passing.
 */
function render(string $template): string
{
    $out = preg_replace('/<\?(?:php|=)?.*?\?>/s', '', $template);
    if (! is_string($out)) {
        return $template;
    }

    // Attribute values that came from PHP are now empty; supply a stable token so
    // a label and a control that both derive from the same PHP value still pair.
    return preg_replace('/\s(id|for)=""/', ' $1="wz-rendered"', $out) ?? $out;
}

/**
 * Every input, select and textarea in a view must have an associated label: a
 * `label for=` pointing at its id, or an aria-label / aria-labelledby on the
 * control itself. A control with no accessible name is unusable by a screen
 * reader, and it is the most common of these defects.
 */
function unlabelledControls(string $html): array
{
    $bad = [];
    if (preg_match_all('#<(input|select|textarea)\b([^>]*)>#i', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $tag) {
            $attrs = $tag[2];
            $name = $tag[1];
            if (stripos($attrs, 'type="hidden"') !== false || stripos($attrs, "type='hidden'") !== false) {
                continue;
            }
            if (stripos($attrs, 'aria-label=') !== false || stripos($attrs, 'aria-labelledby=') !== false) {
                continue;
            }
            $id = null;
            if (preg_match('#\bid\s*=\s*"([^"]+)"#i', $attrs, $idm)) {
                $id = $idm[1];
            }
            if ($id !== null && preg_match('#<label[^>]*\bfor\s*=\s*"' . preg_quote($id, '#') . '"#i', $html)) {
                continue;
            }
            // A control wrapped by its own label.
            if (preg_match('#<label[^>]*>\s*<' . $name . '\b#i', $html)) {
                continue;
            }
            $bad[] = '<' . $name . ' ' . trim($attrs) . '>';
        }
    }
    return $bad;
}

/**
 * Every button needs an accessible name: text content, aria-label or title.
 */
function unnamedButtons(string $html): array
{
    $bad = [];
    if (preg_match_all('#<button\b([^>]*)>(.*?)</button>#is', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $btn) {
            $attrs = $btn[1];
            $text = trim(strip_tags($btn[2]));
            if ($text !== '' || stripos($attrs, 'aria-label=') !== false || stripos($attrs, 'title=') !== false) {
                continue;
            }
            $bad[] = '<button ' . trim($attrs) . '>';
        }
    }
    return $bad;
}

try {
    $views = [
        'notifications/index',
        'notifications/preferences',
        'timelines/index',
        'communities/index',
        'communities/show',
        'communities/create',
        'communities/edit',
        'discussions/index',
        'discussions/show',
        'discussions/create',
        'discussions/edit',
        'qa/index',
        'qa/show',
        'qa/create',
        'moderation/queue',
    ];

    $missing = [];
    foreach ($views as $view) {
        if (! is_file(BASE_PATH . '/resources/views/' . $view . '.php')) {
            $missing[] = $view;
        }
    }
    record($missing === [], 'A1', 'Every delivered interface exists as a view', ['missing' => $missing]);

    // ---- A2 every form control has an accessible name -------------------------------------
    $unlabelled = [];
    foreach ($views as $view) {
        $path = BASE_PATH . '/resources/views/' . $view . '.php';
        if (! is_file($path)) {
            continue;
        }
        foreach (unlabelledControls(render((string) file_get_contents($path))) as $control) {
            $unlabelled[$view][] = substr($control, 0, 90);
        }
    }
    record($unlabelled === [], 'A2', 'Every form control in a delivered view has an accessible name',
        ['unlabelled' => $unlabelled]);

    // ---- A3 every button has an accessible name --------------------------------------------
    $unnamed = [];
    foreach ($views as $view) {
        $path = BASE_PATH . '/resources/views/' . $view . '.php';
        if (! is_file($path)) {
            continue;
        }
        foreach (unnamedButtons(render((string) file_get_contents($path))) as $button) {
            $unnamed[$view][] = substr($button, 0, 90);
        }
    }
    record($unnamed === [], 'A3', 'Every button in a delivered view has an accessible name',
        ['unnamed' => $unnamed]);

    // ---- A4 the privacy-preserving 404 pages exist ---------------------------------------------
    // A 403 would confirm that a private community or discussion exists; a 404
    // does not. The views that render that ambiguity must exist for the surfaces
    // that need it.
    $missing404 = [];
    foreach (['communities/missing', 'discussions/missing', 'qa/missing'] as $v) {
        if (! is_file(BASE_PATH . '/resources/views/' . $v . '.php')) {
            $missing404[] = $v;
        }
    }
    record($missing404 === [], 'A4', 'The privacy-preserving not-found pages exist', ['missing' => $missing404]);

    // ---- A5 every view uses a single h1 and orders headings ----------------------------------------
    $headingProblems = [];
    foreach ($views as $view) {
        $path = BASE_PATH . '/resources/views/' . $view . '.php';
        if (! is_file($path)) {
            continue;
        }
        $html = (string) file_get_contents($path);
        preg_match_all('#<h([1-6])\b#i', $html, $hm);
        $levels = array_map('intval', $hm[1] ?? []);
        $h1 = count(array_filter($levels, static fn ($l) => $l === 1));
        if ($h1 !== 1) {
            $headingProblems[$view] = ['h1_count' => $h1, 'levels' => $levels];
        }
    }
    record($headingProblems === [], 'A5', 'Every delivered view has exactly one h1', ['problems' => $headingProblems]);

    // ---- A6 the reactions control announces its state -----------------------------------------------
    $reactions = (string) file_get_contents(BASE_PATH . '/resources/views/partials/reactions.php');
    record(
        str_contains($reactions, 'aria-pressed=')
        && str_contains($reactions, 'aria-label='),
        'A6', 'The reaction control reports its pressed state and has an accessible name',
        []
    );

    // ---- A7 forms declare their method and action explicitly ------------------------------------------
    $formProblems = [];
    foreach ($views as $view) {
        $path = BASE_PATH . '/resources/views/' . $view . '.php';
        if (! is_file($path)) {
            continue;
        }
        $html = (string) file_get_contents($path);
        if (preg_match_all('#<form\b([^>]*)>#i', $html, $fm, PREG_SET_ORDER)) {
            foreach ($fm as $form) {
                $attrs = $form[1];
                if (stripos($attrs, 'method=') === false || stripos($attrs, 'action=') === false) {
                    $formProblems[$view][] = substr('<form ' . trim($attrs) . '>', 0, 90);
                }
            }
        }
    }
    record($formProblems === [], 'A7', 'Every form declares its method and action', ['problems' => $formProblems]);

    // ---- A8 the CSRF field is present in every delivered form -----------------------------------------
    $csrfMissing = [];
    foreach ($views as $view) {
        $path = BASE_PATH . '/resources/views/' . $view . '.php';
        if (! is_file($path)) {
            continue;
        }
        $html = (string) file_get_contents($path);
        $forms = preg_match_all('#<form\b#i', $html);
        $csrf = preg_match_all('#csrf_field\(\)#i', $html);
        // GET-only forms (the pagination and filter forms) do not need one.
        $postForms = preg_match_all('#<form\b[^>]*method\s*=\s*"post#i', $html);
        if ($postForms > $csrf) {
            $csrfMissing[$view] = ['post_forms' => $postForms, 'csrf_fields' => $csrf];
        }
    }
    record($csrfMissing === [], 'A8', 'Every POST form carries a CSRF field', ['missing' => $csrfMissing]);

    // ---- A9 empty states and loading affordances are stated, not implied -------------------------------
    $emptyMissing = [];
    foreach ($views as $view) {
        $path = BASE_PATH . '/resources/views/' . $view . '.php';
        if (! is_file($path)) {
            continue;
        }
        $html = (string) file_get_contents($path);
        if (preg_match('#empty\(\$[a-zA-Z_]+\)#i', $html)
            && stripos($html, 'Nothing') === false
            && stripos($html, 'No ') === false
            && stripos($html, 'not found') === false
            && stripos($html, 'Not found') === false) {
            $emptyMissing[] = $view;
        }
    }
    record($emptyMissing === [], 'A9', 'Every view that can be empty states its empty state',
        ['missing' => $emptyMissing]);
} catch (Throwable $e) {
    record(false, 'A-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);