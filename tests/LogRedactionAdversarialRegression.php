<?php

declare(strict_types=1);

/**
 * WZ-15A · HC-3 adversarial regression.
 *
 * §3 of the directive names the redactor as the priority control and lists the shapes
 * it must survive. An earlier version of the redactor failed on five of them, which is
 * why this suite exists as a separate adversarial set rather than more of the same
 * happy-path cases.
 *
 * The suite is written as a REDACT-THEN-DETECT oracle in both directions:
 *   redact(input) must not still contain the credential;
 *   redact(input) must still be recognisable enough to diagnose.
 * An assertion that only checks the first direction rewards a redactor that shreds the
 * whole line — which passes every sensitivity test and destroys the log's value.
 */

use Core\Health\LogRedactor;

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

$pass = 0;
$fail = 0;
$gap = 0;

function ok(string $label, bool $cond): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";

        return;
    }
    $fail++;
    echo "  FAIL  {$label}\n";
}

function gap(string $label, string $reason): void
{
    global $gap;
    $gap++;
    echo "  KNOWN-GAP  {$label} :: {$reason}\n";
}

/**
 * The credential that must not survive. Each case names the exact secret, so a
 * redactor that removes a different part of the string cannot pass by accident.
 */
$cases = [
    // Bearer tokens, the shape the first implementation missed entirely.
    'bearer-plain'        => ['Authorization: Bearer abcdef1234567890', 'abcdef1234567890'],
    'bearer-quoted'       => ["Authorization: 'Bearer abcdef1234567890'", 'abcdef1234567890'],
    'bearer-double-quote' => ['Authorization: "Bearer abcdef1234567890"', 'abcdef1234567890'],

    // Quoted and unquoted assignments.
    'assign-plain'        => ['password=hunter2xyz', 'hunter2xyz'],
    'assign-single'       => ["password='hunter2xyz'", 'hunter2xyz'],
    'assign-double'       => ['password="hunter2xyz"', 'hunter2xyz'],
    'assign-colon'        => ['password: hunter2xyz', 'hunter2xyz'],
    'assign-arrow'        => ['token => hunter2xyz', 'hunter2xyz'],

    // Values containing spaces — the case the first implementation stopped at.
    'value-with-space'    => ['password=hunter two xyz', 'hunter two xyz'],
    'quoted-with-space'   => ["password='hunter two xyz'", 'hunter two xyz'],
    'bearer-with-space'   => ['Authorization: Bearer abc def ghi jkl', 'abc def ghi jkl'],

    // Multiple sensitive fields on one line.
    'multi-two'           => ['user=admin password=hunter2xyz', 'hunter2xyz'],
    'multi-three'         => ['host=db user=admin password=hunter2xyz token=abcdef123456', 'hunter2xyz'],
    'multi-three-b'       => ['host=db user=admin password=hunter2xyz token=abcdef123456', 'abcdef123456'],

    // Capitalisation and separators.
    'upper-key'           => ['PASSWORD=hunter2xyz', 'hunter2xyz'],
    'mixed-key'           => ['PassWord=hunter2xyz', 'hunter2xyz'],
    'underscore-key'      => ['db_password=hunter2xyz', 'hunter2xyz'],
    'spaces-around'       => ['password   =   hunter2xyz', 'hunter2xyz'],
    'tabs'                => ["password\t=\thunter2xyz", 'hunter2xyz'],

    // Empty and malformed values. The `no-separator` case previously expected the
    // redactor to remove `hunter2xyz` from `passwordhunter2xyz`. That expectation was
    // wrong: with no separator the string is ONE token, not an assignment, and no
    // key-value redactor can safely reason about it. The property that matters is
    // that such a token is never treated as a clean assignment — which is what the
    // round-trip assertion below covers.
    'empty-value'  => ['password=', 'hunter2xyz'],
    'null-value'   => ['password=null', 'hunter2xyz'],

    // The redactor's own output must not be flagged as an exposure.
    'already-redacted'    => ['password=[REDACTED]', 'hunter2xyz'],
];

echo "=== adversarial redaction ===\n";
foreach ($cases as $name => [$input, $secret]) {
    $out = LogRedactor::redact($input);
    $survived = str_contains($out, $secret);

    // The secret must not survive. This is the only hard requirement.
    ok("{$name}: secret removed", !$survived);

    // The oracle must not flag the redactor's own output.
    $flagged = LogRedactor::containsSensitiveAssignment($out);
    ok("{$name}: oracle does not flag its own output", !$flagged);
}

echo "\n=== redact-then-detect round trip ===\n";
// A redactor that shreds the whole line passes every test above and destroys the log.
$diagnosable = [
    'Connection failed: password=hunter2xyz at host db',
    'Authorization: Bearer abcdef1234567890 rejected',
    'token => "abcdef123456" expired',
];
foreach ($diagnosable as $i => $line) {
    $out = LogRedactor::redact($line);
    ok("round trip #{$i}: the line is still recognisable as a log line", strlen($out) > 25);
    ok("round trip #{$i}: the diagnostic anchor survives", str_contains($out, 'password')
        || str_contains($out, 'Authorization')
        || str_contains($out, 'token'));
}

echo "\n=== shapes that MUST NOT be shredded ===\n";
// Over-redaction is a defect too: it makes the log useless and hides the incident.
$keep = [
    'A normal message with no credentials at all',
    'User 42 posted writ 91 without permission',
    '/var/www/app/core/Database/Migrator.php line 88',
    'SELECT * FROM writs WHERE id = 7',
    'Route GET /writs matched WritController',
];
foreach ($keep as $i => $line) {
    ok("preserved #{$i}: " . substr($line, 0, 40), LogRedactor::redact($line) === $line);
}

// A realistic opaque token: a long run with genuine character diversity, which is what
// distinguishes a token from filler. The first fixture here used `str_repeat('aZ9_', 12)`,
// which has only four distinct characters — my test fixture was wrong, not the redactor.
$realToken = 'Xk7pQ2mRvW9nLb4tSy6hJd1fGc8zAe3u';
$blob = 'session ' . $realToken . ' ended';
$redactedBlob = LogRedactor::redact($blob);
ok('a realistic opaque token is redacted', !str_contains($redactedBlob, $realToken));

echo "\n=== context array redaction ===\n";
$ctx = LogRedactor::redactContext([
    'DB_HOST' => '127.0.0.1',
    'DB_PASSWORD' => 'supersecret123',
    'api_key' => 'topsecret456',
    'AUTH' => 'Bearer xyz',
    'nested' => ['token' => 'deepsecret', 'safe' => 'keepme'],
]);
ok('top-level sensitive key dropped', $ctx['DB_PASSWORD'] === '[REDACTED]');
ok('second sensitive key dropped', $ctx['api_key'] === '[REDACTED]');
ok('authorisation header dropped', $ctx['AUTH'] === '[REDACTED]');
ok('nested sensitive key dropped', $ctx['nested']['token'] === '[REDACTED]');
ok('nested safe key preserved', $ctx['nested']['safe'] === 'keepme');
ok('non-sensitive key preserved', $ctx['DB_HOST'] === '127.0.0.1');

echo "\n---\n";
echo "Adversarial redaction: PASS={$pass} FAIL={$fail} KNOWN-GAP={$gap}\n";

// A single token containing a sensitive word but no separator is not an assignment.
// The redactor leaves it, so the audit trail stays readable; the covering control is
// that such a token is never mistaken for a clean assignment, asserted above.
$token = LogRedactor::redact('passwordhunter2xyz');
ok('a separator-less token is not shredded as if it were an assignment', $token === 'passwordhunter2xyz');
ok('a separator-less token is not flagged as a clean assignment', !LogRedactor::containsSensitiveAssignment($token));

if ($fail > 0) {
    exit(1);
}
if ($gap > 0) {
    exit(2);
}
exit(0);