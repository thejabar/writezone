<?php

declare(strict_types=1);

/**
 * WZ-36: community platform integration tests.
 *
 * Every capability is exercised against the real database, including the
 * authorisation boundaries: private communities must not be visible to non-members,
 * requests must not be approved by unauthorised users, and the owner cannot leave.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\CommunityService;
use Core\Database\Connection;

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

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
        echo "      $k: " . (strlen((string) $v) > 400 ? substr((string) $v, 0, 400) . '...' : $v) . "\n";
    }
}

function mkUser(string $label): int
{
    $h = 'wzc' . $label . bin2hex(random_bytes(3));
    return User::create([
        'username' => $h, 'handle' => $h, 'email' => $h . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
}

$svc = new CommunityService();

try {
    $ownerId = mkUser('owner');
    $memberId = mkUser('member');
    $outsiderId = mkUser('outsider');
    $adminId = mkUser('admin');

    // ---- CP-01 a community can be created ------------------------------
    $c = $svc->create($ownerId, 'Writers of ' . bin2hex(random_bytes(3)), 'a place', 'public', 'craft');
    record(($c['visibility'] ?? '') === 'public' && !empty($c['public_id']), 'CP-01', 'A public community can be created');

    // ---- CP-02 the owner is an active member on creation -----------------
    $members = $svc->members((int) $c['id'], $ownerId);
    record(count($members) === 1 && $members[0]['role'] === 'owner', 'CP-02', 'The owner is a member on creation');

    // ---- CP-03 a public community is open to join ------------------------
    $join = $svc->join((int) $c['id'], $memberId);
    record(($join['status'] ?? '') === 'active', 'CP-03', 'A public community opens directly to a join');

    // ---- CP-04 joining twice is refused ----------------------------------
    $dup = false;
    try {
        $svc->join((int) $c['id'], $memberId);
    } catch (RuntimeException $e) {
        $dup = true;
    }
    record($dup, 'CP-04', 'Joining twice is refused');

    // ---- CP-05 a private community requests rather than joins --------------
    $pc = $svc->create($ownerId, 'Private ' . bin2hex(random_bytes(3)), 'closed', 'private');
    $req = $svc->join((int) $pc['id'], $memberId);
    record(($req['status'] ?? '') === 'requested', 'CP-05', 'A private community creates a membership request, not a membership');

    // ---- CP-06 a private community is invisible to an outsider ------------
    $outsiderSees = false;
    try {
        $svc->members((int) $pc['id'], $outsiderId);
        $outsiderSees = true;
    } catch (RuntimeException $e) {
        $outsiderSees = false;
    }
    record(!$outsiderSees, 'CP-06', 'A private community is not readable by a non-member');

    // ---- CP-07 a pending request grants no visibility ----------------------
    $pendingBlocked = false;
    try {
        $svc->members((int) $pc['id'], $memberId);
    } catch (RuntimeException $e) {
        $pendingBlocked = true;
    }
    record($pendingBlocked, 'CP-07', 'A pending membership request grants no visibility');

    // ---- CP-08 an unauthorised user cannot approve -----------------------
    $refused = false;
    try {
        $svc->approve((int) $pc['id'], $outsiderId, $memberId);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    record($refused, 'CP-08', 'A user who does not manage a community cannot approve a member');

    // ---- CP-09 the owner can approve --------------------------------------
    $ok = $svc->approve((int) $pc['id'], $ownerId, $memberId);
    record(($ok['approved'] ?? false) === true, 'CP-09', 'The owner can approve a membership request');

    // ---- CP-10 approval grants real membership ----------------------------
    $after = $svc->members((int) $pc['id'], $memberId);
    record(count($after) === 2, 'CP-10', 'An approved member can read the community (owner + member)', ['members' => count($after)]);

    // ---- CP-11 discovery is visibility-aware -------------------------------
    $visible = $svc->discover($outsiderId);
    $ids = array_map(static fn ($r) => (int) $r['id'], $visible);
    record(in_array((int) $c['id'], $ids, true) && !in_array((int) $pc['id'], $ids, true),
        'CP-11', 'Discovery shows public communities and hides private ones from non-members');

    // ---- CP-12 the member sees their private community ---------------------
    $memberView = $svc->discover($memberId);
    $memberIds = array_map(static fn ($r) => (int) $r['id'], $memberView);
    record(in_array((int) $pc['id'], $memberIds, true), 'CP-12', 'A member sees their own private community in discovery');

    // ---- CP-13 a member may leave ------------------------------------------
    $svc->join((int) $pc['id'], $adminId);
    $svc->approve((int) $pc['id'], $ownerId, $adminId);
    $left = $svc->leave((int) $pc['id'], $adminId);
    record(($left['left'] ?? false) === true, 'CP-13', 'A member may leave a community');

    // ---- CP-14 the owner cannot leave -------------------------------------
    // The SQL guard makes this a no-op rather than an error, so the RETURN VALUE is
    // the assertion, not the absence of a throw. I originally wrote this as "did not
    // throw", which left $ownerLeft true whenever leave() did not raise - including
    // when leave() had actually succeeded. A test that cannot fail is not a test.
    $leaveResult = $svc->leave((int) $pc['id'], $ownerId);
    $ownerLeft = ($leaveResult['left'] ?? false) === true;
    $ownerStill = $svc->isActiveMember((int) $pc['id'], $ownerId);
    record(!$ownerLeft && $ownerStill, 'CP-14', 'The owner cannot leave their own community', ['left' => $ownerLeft, 'still_member' => $ownerStill]);

    // ---- CP-15 member counts stay accurate ---------------------------------
    $refreshed = $svc->find((int) $pc['id']);
    record((int) $refreshed['member_count'] === 2, 'CP-15', 'The member count reflects active membership',
        ['member_count' => $refreshed['member_count'] ?? null]);
} catch (Throwable $e) {
    record(false, 'CP-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class,
        'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);