<?php

declare(strict_types=1);

/**
 * WZ-37 Stage 1: discussion engine integration tests.
 *
 * Community discussions must be invisible to non-members, ownership must hold, and
 * thread depth must be bounded.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\CommunityService;
use App\Services\DiscussionService;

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

function mk(string $l): int
{
    $h = 'wzd' . $l . bin2hex(random_bytes(3));
    return User::create([
        'username' => $h, 'handle' => $h, 'email' => $h . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
}

try {
    $owner = mk('owner');
    $member = mk('member');
    $outsider = mk('out');
    $svc = new DiscussionService();
    $cs = new CommunityService();
    $topic = 'wzdisc' . bin2hex(random_bytes(3));

    // ---- D1 a public discussion can be created -------------------------
    $d = $svc->create($owner, 'A talk about ' . $topic, 'the body of the talk');
    record((int) $d['id'] > 0, 'D1', 'A public discussion can be created');

    // ---- D2 a member can reply ----------------------------------------
    $r = $svc->reply((int) $d['id'], $member, 'a useful reply');
    record((int) $r['id'] > 0 && (int) $r['depth'] === 1, 'D2', 'A member can reply to a discussion',
        ['depth' => $r['depth']]);

    // ---- D3 threaded replies carry computed depth ----------------------
    $r2 = $svc->reply((int) $d['id'], $outsider, 'a nested reply', (int) $r['id']);
    record((int) $r2['depth'] === 2, 'D3', 'A reply to a reply nests with a computed depth',
        ['depth' => $r2['depth']]);

    // ---- D4 depth is bounded -------------------------------------------
    $blocked = false;
    $parent = (int) $r2['id'];
    for ($i = 0; $i < DiscussionService::MAX_DEPTH + 1; $i++) {
        try {
            $deep = $svc->reply((int) $d['id'], $outsider, 'deeper ' . $i, $parent);
            $parent = (int) $deep['id'];
        } catch (RuntimeException $e) {
            $blocked = true;
            break;
        }
    }
    record($blocked, 'D4', 'Thread depth is bounded and cannot be exceeded',
        ['max' => DiscussionService::MAX_DEPTH]);

    // ---- D5 replies are retrievable in order ---------------------------
    // D3 leaves a depth-2 reply; D4 walks to the depth cap, adding four more
    // (depths 3..6) before the fifth is refused. Two + four = six.
    $replies = $svc->replies((int) $d['id'], $outsider);
    $ordered = true;
    for ($i = 1; $i < count($replies); $i++) {
        if ((int) $replies[$i - 1]['id'] > (int) $replies[$i]['id']) { $ordered = false; break; }
    }
    record(count($replies) === 6 && $ordered, 'D5', 'Replies are retrievable, complete and ordered',
        ['count' => count($replies), 'ordered' => $ordered]);

    // ---- D6 another user cannot edit my discussion ---------------------
    $refused = false;
    try {
        $svc->edit((int) $d['id'], $member, 'hijacked', 'hijacked');
    } catch (RuntimeException $e) {
        $refused = true;
    }
    record($refused, 'D6', 'A user who does not own a discussion cannot edit it');

    // ---- D7 the owner can edit ------------------------------------------
    $svc->edit((int) $d['id'], $owner, 'A talk about ' . $topic, 'a revised body');
    $after = $svc->find((int) $d['id']);
    record($after['title'] === 'A talk about ' . $topic && $after['body'] === 'a revised body',
        'D7', 'The owner can edit their discussion');

    // ---- D8 a community discussion is invisible to non-members ----------
    $c = $cs->create($owner, 'Closed ' . bin2hex(random_bytes(3)), 'a closed community', 'private');
    $cd = $svc->create($owner, 'Members only', 'inside the private community', (int) $c['id'], null, 'community');
    $hidden = $svc->findVisible((int) $cd['id'], $outsider);
    record($hidden === null, 'D8', 'A private community discussion is invisible to a non-member');

    // ---- D9 an approved member can see it ------------------------------
    $cs->join((int) $c['id'], $member);
    $cs->approve((int) $c['id'], $owner, $member);
    $memberView = $svc->findVisible((int) $cd['id'], $member);
    record($memberView !== null, 'D9', 'An active member can see the community discussion');

    // ---- D10 an outsider cannot reply to it ------------------------------
    $replyRefused = false;
    try {
        $svc->reply((int) $cd['id'], $outsider, 'let me in');
    } catch (RuntimeException $e) {
        $replyRefused = true;
    }
    record($replyRefused, 'D10', 'A non-member cannot reply to a private community discussion');

    // ---- D11 listing is visibility-aware ----------------------------------
    $list = $svc->listVisible($outsider, null);
    $ids = array_map(static fn ($r) => (int) $r['id'], $list);
    record(in_array((int) $d['id'], $ids, true) && !in_array((int) $cd['id'], $ids, true),
        'D11', 'Listing shows public discussions and hides private community ones');

    // ---- D12 archiving removes it from listing ---------------------------
    $svc->archive((int) $d['id'], $owner);
    $afterArchive = $svc->listVisible($member, null);
    $ids2 = array_map(static fn ($r) => (int) $r['id'], $afterArchive);
    record(!in_array((int) $d['id'], $ids2, true), 'D12', 'Archiving removes a discussion from listing');

    // ---- D13 an empty reply is refused ------------------------------------
    $emptyRefused = false;
    try {
        $svc->reply((int) $d['id'], $member, '   ');
    } catch (RuntimeException $e) {
        $emptyRefused = true;
    }
    record($emptyRefused, 'D13', 'An empty reply is refused');
} catch (Throwable $e) {
    record(false, 'D-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);