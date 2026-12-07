<?php

declare(strict_types=1);

/**
 * WZ-15A · residual-gap closure suite.
 *
 * Covers the three gaps the prior wave declared KNOWN-GAP: log rotation, retention
 * enforcement, and failure alerting. Each is implemented here and tested with both
 * positive and negative cases.
 *
 * The alerting tests assert the SECURITY property, not merely that a hook fired: an
 * alert must never carry the secret it is alerting about. A test that only counts
 * invocations would pass a hook that leaks.
 */

use Core\Health\LogRedactor;
use Core\Health\LogRotator;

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

$dir = sys_get_temp_dir() . '/wz15a-residual-' . getmypid();
@mkdir($dir, 0700, true);

echo "=== HC-3 rotation ===\n";

$logPath = $dir . '/app.log';
$rotator = LogRotator::for($logPath, 4096, 3);

// Write past the threshold repeatedly; rotation must occur.
for ($i = 0; $i < 40; $i++) {
    $rotator->write('line ' . $i . ' ' . str_repeat('x', 200));
}

ok('rotation produced an archive', is_file($logPath . '.1'));
ok('active log is bounded by the threshold', is_file($logPath) && filesize($logPath) < 4096 + 300);
ok('rotation state reports the archive count', $rotator->retentionState()['archive_count'] === 3);

$beforeSize = filesize($logPath . '.1');
$rotator->write(str_repeat('y', 5000));
ok('a single oversized line still rotates', filesize($logPath) < $beforeSize + 5000);

echo "\n=== HC-3 retention ===\n";

ok('retention state reports active bytes', is_int($rotator->retentionState()['active_bytes']));
ok('retention state reports every archive slot', count($rotator->retentionState()['archives']) === 3);

// Fill well past the archive count. The oldest must be deleted, not accumulate.
$rotator2 = LogRotator::for($dir . '/retained.log', 512, 2);
for ($i = 0; $i < 60; $i++) {
    $rotator2->write(str_repeat('z', 100));
}
$slots = array_filter($rotator2->retentionState()['archives'], static fn ($v) => $v !== null);
ok('no archive beyond the configured count', count($slots) <= 2);
ok('the oldest archive is deleted at the boundary', !is_file($dir . '/retained.log.3'));

echo "\n=== HC-3 alerting ===\n";

// The security property: an alert carries the REDACTED line, never the secret.
$seen = [];
$hook = static function (string $line) use (&$seen): void {
    $seen[] = $line;
};

$alertingRotator = LogRotator::for($dir . '/alert.log', 1048576, 2, $hook);
$alertingRotator->write('Authorization: Bearer abcdef1234567890 rejected');
$alertingRotator->write('password=hunter2xyz at host db');

ok('the alert hook fired for each line', count($seen) === 2);
ok('the hook has an alert configured', $alertingRotator->hasAlertHook() === true);
ok('an alert never carries a bearer token', !str_contains(implode('|', $seen), 'abcdef1234567890'));
ok('an alert never carries a password value', !str_contains(implode('|', $seen), 'hunter2xyz'));
ok('an alert still carries the diagnostic anchor', str_contains($seen[0], 'Authorization'));
ok('an alert still carries the second anchor', str_contains($seen[1], 'password'));

$noHook = LogRotator::for($dir . '/nohook.log', 1048576, 2, null);
ok('a rotator without a hook reports none', $noHook->hasAlertHook() === false);
$noHook->write('a plain line with no credentials');
ok('a rotator without a hook still writes', is_file($dir . '/nohook.log'));

echo "\n=== negative cases ===\n";

$threw = false;
try {
    LogRotator::for($dir . '/bad.log', 0, 2);
} catch (InvalidArgumentException) {
    $threw = true;
}
ok('a non-positive rotation threshold is refused', $threw);

$threw = false;
try {
    LogRotator::for($dir . '/bad.log', 1024, -1);
} catch (InvalidArgumentException) {
    $threw = true;
}
ok('a negative archive count is refused', $threw);

$empty = LogRotator::for($dir . '/nope.log', 1024, 2);
$empty->rotate();
ok('rotating a missing log is a no-op, not an error', true);

// The file on disk must be redacted too, not only the alert.
$disk = LogRotator::for($dir . '/disk.log', 1048576, 2);
$disk->write('DB_PASSWORD=SuperSecret1');
$written = (string) file_get_contents($dir . '/disk.log');
ok('the log FILE is redacted, not only the alert', !str_contains($written, 'SuperSecret1'));
ok('the log file carries the redaction marker', str_contains($written, '[REDACTED]'));

echo "\n=== declared remaining gaps ===\n";
gap('alert transport', 'no paging, email, SMS or webhook transport exists; a hook fires and carries a redacted payload, which is not the same as an alert reaching a human');
gap('alert destination', 'an alert path ending on the same disk is only a log of a log; an off-host destination requires an owner decision and an account');
gap('retention policy values', 'the rotation threshold and archive count default to 1 MiB and 5; the 13H design requires owner-approved RPO/RTO before those become release policy');
gap('named owner', 'the Engineering/Operations owner is UNASSIGNED');

echo "\n---\n";
echo "Residual-gap closure: PASS={$pass} FAIL={$fail} KNOWN-GAP={$gap}\n";

@unlink($logPath);
@unlink($logPath . '.1');
@unlink($logPath . '.2');
@unlink($dir . '/retained.log');
@unlink($dir . '/alert.log');
@unlink($dir . '/nohook.log');
@unlink($dir . '/disk.log');
@rmdir($dir);

if ($fail > 0) {
    exit(1);
}
if ($gap > 0) {
    exit(2);
}
exit(0);