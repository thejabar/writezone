<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\Bookmark;
use App\Models\Follow;
use App\Models\User;
use App\Models\Writ;
use App\Policies\CommentPolicy;
use App\Policies\WritPolicy;
use Core\Authorization\Authorization;
use Core\Authorization\RbacService;
use Core\Database\Connection;

$pass = 0; $fail = 0; $skip = 0; $knownGaps = 0; $blocked = 0; $cleanupErrors = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "[PASS] $m\n"; } else { $fail++; echo "[FAIL] $m\n"; } }
function skip(string $m): void { global $skip; $skip++; echo "[SKIP] $m\n"; }
function knownGap(string $m): void { global $knownGaps; $knownGaps++; echo "[KNOWN-GAP] $m\n"; }
function blocked(string $m): void { global $blocked; $blocked++; echo "[BLOCKED] $m\n"; }
function cleanupFail(string $m): void { global $cleanupErrors; $cleanupErrors++; echo "[CLEANUP-FAIL] $m\n"; }

$pdo = Connection::getInstance();
$sfx = bin2hex(random_bytes(4));
$createdUsers = [];
$writId = 0; $commentId = 0; $pub = '';
$userA = 0; $userB = 0;

try {
    $mkUser = function(string $prefix) use ($pdo, $sfx, &$createdUsers): int {
        $u = "{$prefix}_{$sfx}";
        $pdo->prepare("INSERT INTO users (username,handle,email,password,display_name) VALUES (:u,:h,:e,:p,:d)")
            ->execute(['u'=>$u,'h'=>$u,'e'=>"{$u}@example.invalid",'p'=>password_hash('Pass!12345', PASSWORD_DEFAULT),'d'=>$u]);
        $id = (int)$pdo->lastInsertId();
        $createdUsers[] = $id;
        return $id;
    };
    $userA = $mkUser('p3da');
    $userB = $mkUser('p3db');

    $pub = substr(bin2hex(random_bytes(4)), 0, 7);
    $pdo->prepare("INSERT INTO writs (user_id,public_id,content) VALUES (:u,:p,:c)")
        ->execute(['u'=>$userA,'p'=>$pub,'c'=>'original content A']);
    $writId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO comments (user_id,writ_id,content) VALUES (:u,:w,:c)")
        ->execute(['u'=>$userA,'w'=>$writId,'c'=>'original comment A']);
    $commentId = (int)$pdo->lastInsertId();

    // -----------------------------------------------------------------
    // 1) Denied writ update/delete: policy denies and owner-scoped mutation leaves DB unchanged
    // -----------------------------------------------------------------
    $writ = Writ::findByPublicId($pub);
    ok($writ !== null, 'setup: writ exists');
    ok(!Authorization::allows(WritPolicy::class, 'update', $userB, $writ), 'writ update denied for non-owner');
    ok(!Authorization::allows(WritPolicy::class, 'delete', $userB, $writ), 'writ delete denied for non-owner');

    $before = $pdo->query("SELECT content, user_id FROM writs WHERE id={$writId}")->fetch(PDO::FETCH_ASSOC);
    $affected = Writ::updateWhere(['content' => 'hacked by B'], ['id' => $writId, 'user_id' => $userB]);
    $after = $pdo->query("SELECT content, user_id FROM writs WHERE id={$writId}")->fetch(PDO::FETCH_ASSOC);
    ok((int)$affected === 0, 'denied writ updateWhere owner-scope affects 0 rows');
    ok($before === $after, 'denied writ update leaves DB unchanged');

    $beforeCount = (int)$pdo->query("SELECT COUNT(*) FROM writs WHERE id={$writId}")->fetchColumn();
    $delStmt = $pdo->prepare("DELETE FROM writs WHERE id = :id AND user_id = :uid");
    $delStmt->execute(['id' => $writId, 'uid' => $userB]);
    $delAffected = $delStmt->rowCount();
    $afterCount = (int)$pdo->query("SELECT COUNT(*) FROM writs WHERE id={$writId}")->fetchColumn();
    ok((int)$delAffected === 0, 'denied writ delete owner-scope affects 0 rows');
    ok($beforeCount === $afterCount && $afterCount === 1, 'denied writ delete leaves DB unchanged');

    // -----------------------------------------------------------------
    // 2) Denied comment update/delete: DB unchanged
    // -----------------------------------------------------------------
    $comment = \App\Models\Comment::find($commentId);
    ok($comment !== null, 'setup: comment exists');
    ok(!Authorization::allows(CommentPolicy::class, 'update', $userB, $comment), 'comment update denied for non-owner');
    ok(!Authorization::allows(CommentPolicy::class, 'delete', $userB, $comment), 'comment delete denied for non-owner');

    $beforeC = $pdo->query("SELECT content, user_id FROM comments WHERE id={$commentId}")->fetch(PDO::FETCH_ASSOC);
    $cAffected = \App\Models\Comment::updateWhere(['content' => 'hacked comment'], ['id' => $commentId, 'user_id' => $userB]);
    $afterC = $pdo->query("SELECT content, user_id FROM comments WHERE id={$commentId}")->fetch(PDO::FETCH_ASSOC);
    ok((int)$cAffected === 0, 'denied comment updateWhere owner-scope affects 0 rows');
    ok($beforeC === $afterC, 'denied comment update leaves DB unchanged');

    $beforeCCount = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE id={$commentId}")->fetchColumn();
    $cDelStmt = $pdo->prepare("DELETE FROM comments WHERE id = :id AND user_id = :uid");
    $cDelStmt->execute(['id' => $commentId, 'uid' => $userB]);
    $cDel = $cDelStmt->rowCount();
    $afterCCount = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE id={$commentId}")->fetchColumn();
    ok((int)$cDel === 0, 'denied comment delete owner-scope affects 0 rows');
    ok($beforeCCount === $afterCCount && $afterCCount === 1, 'denied comment delete leaves DB unchanged');

    // -----------------------------------------------------------------
    // 3) Missing resources - profile 404 behavior (controller direct call, returns string)
    // -----------------------------------------------------------------
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $_SESSION = ['user_id' => $userA];
    $pc = new \App\Controllers\ProfileController();
    http_response_code(200);
    ob_start();
    $profileResp = $pc->show(new \Core\Http\Request([], 'GET', '/@no_such_'.$sfx, []), 'no_such_'.$sfx);
    $profileBody = (string)ob_get_clean();
    $profileCode = http_response_code();
    ok($profileCode === 404, 'missing profile returns 404 status');
    ok(stripos($profileBody . (string)$profileResp, 'not found') !== false, 'missing profile returns not-found body');

    // -----------------------------------------------------------------
    // 4) LIKE wildcard escaping
    // -----------------------------------------------------------------
    $likeA = "lk{$sfx}%a_b";
    $likeB = "lk{$sfx}XaXb"; // would match if % and _ were unescaped wildcards
    foreach ([[$likeA, $likeA], [$likeB, $likeB]] as [$u,$h]) {
        $pdo->prepare("INSERT INTO users (username,handle,email,password,display_name) VALUES (:u,:h,:e,:p,:d)")
            ->execute(['u'=>$u,'h'=>$h,'e'=>"{$u}@example.invalid",'p'=>'x','d'=>'d']);
        $createdUsers[] = (int)$pdo->lastInsertId();
    }
    $resPct = User::search("lk{$sfx}%");
    $handlesPct = array_map(fn($r) => $r->handle ?? null, $resPct);
    ok(in_array($likeA, $handlesPct, true), 'LIKE escaping: literal % search finds exact handle containing %');
    ok(!in_array($likeB, $handlesPct, true), 'LIKE escaping: literal % not treated as wildcard');

    $resUnd = User::search("lk{$sfx}%a_b");
    $handlesUnd = array_map(fn($r) => $r->handle ?? null, $resUnd);
    ok(in_array($likeA, $handlesUnd, true), 'LIKE escaping: literal _ search finds exact handle containing _');
    ok(!in_array($likeB, $handlesUnd, true), 'LIKE escaping: literal _ not treated as wildcard');

    // -----------------------------------------------------------------
    // 5) RBAC scope validation
    // -----------------------------------------------------------------
    ok(RbacService::assignRole($userA, 'administrator', 'platform', 'bogus_scope', null, $userB) === false, 'RBAC rejects invalid scope type');
    ok(RbacService::assignRole($userA, 'administrator', 'platform', 'platform', 123, $userB) === false, 'RBAC rejects platform scope with non-null scope_id');
    ok(RbacService::assignRole($userA, 'organisation_administrator', 'organization', 'organization', null, $userB) === false, 'RBAC rejects org scope with null scope_id');
    ok(RbacService::assignRole($userA, 'organisation_administrator', 'organization', 'organization', 0, $userB) === false, 'RBAC rejects org scope with zero scope_id');

    // -----------------------------------------------------------------
    // 6) Nullable scope_id uniqueness / duplicate handling (actual DB behavior)
    // -----------------------------------------------------------------
    $pdo->prepare("DELETE ur FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=:u AND r.slug='administrator' AND ur.scope_type='platform' AND ur.scope_id IS NULL")
        ->execute(['u'=>$userA]);
    $ok1 = RbacService::assignRole($userA, 'administrator', 'platform', 'platform', null, $userB);
    $ok2 = RbacService::assignRole($userA, 'administrator', 'platform', 'platform', null, $userB);
    ok($ok1 === true, 'RBAC first null-scope platform assignment returns true');
    $dupCount = (int)$pdo->query("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id={$userA} AND r.slug='administrator' AND ur.scope_type='platform' AND ur.scope_id IS NULL")->fetchColumn();
    // MariaDB/MySQL UNIQUE allows multiple NULLs: this is an integrity gap unless schema enforces uniqueness.
    ok($dupCount >= 1, "RBAC null-scope assignment persisted (count={$dupCount})");
    if ($dupCount === 1) {
        ok(true, 'STRICT: RBAC null-scope uniqueness enforced (no duplicate rows)');
    } else {
        knownGap("RBAC NULL-scope uniqueness NOT enforced: duplicate platform role rows observed (count={$dupCount}). MariaDB UNIQUE allows multiple NULLs; schema hardening/migration required. This MUST NOT be treated as a clean pass.");
    }
    ok(RbacService::userHasRole($userA, 'administrator', 'platform', null), 'RBAC role check still true after duplicate-null assignment');
    // Additional DB-level invariant checks
    $cols = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_roles' AND COLUMN_NAME='scope_id_key'");
    $cols->execute();
    ok((int)$cols->fetchColumn() > 0, 'RBAC schema has scope_id_key generated column');
    $idx = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_roles' AND INDEX_NAME='uniq_user_role_scope_key'");
    $idx->execute();
    ok((int)$idx->fetchColumn() > 0, 'RBAC schema has uniq_user_role_scope_key unique index');
    // Duplicate scoped assignment rejected at DB level
    $pdo->prepare("DELETE ur FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=:u AND r.slug='organisation_administrator' AND ur.scope_type='organization' AND ur.scope_id=777")->execute(['u'=>$userA]);
    $okScoped1 = RbacService::assignRole($userA, 'organisation_administrator', 'organization', 'organization', 777, $userB);
    $okScoped2 = RbacService::assignRole($userA, 'organisation_administrator', 'organization', 'organization', 777, $userB);
    $scopedCount = (int)$pdo->query("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id={$userA} AND r.slug='organisation_administrator' AND ur.scope_type='organization' AND ur.scope_id=777")->fetchColumn();
    ok($okScoped1 === true, 'RBAC scoped assignment succeeds');
    ok($scopedCount === 1, 'RBAC duplicate scoped assignment rejected/enforced (count=1)');
    // Distinct scoped assignments allowed
    $okScoped3 = RbacService::assignRole($userA, 'organisation_administrator', 'organization', 'organization', 778, $userB);
    $scopedCount778 = (int)$pdo->query("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id={$userA} AND r.slug='organisation_administrator' AND ur.scope_type='organization' AND ur.scope_id=778")->fetchColumn();
    ok($okScoped3 === true && $scopedCount778 === 1, 'RBAC distinct scoped assignment allowed');
    // Global and scoped do not collide
    $globalCount = (int)$pdo->query("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id={$userA} AND r.slug='administrator' AND ur.scope_type='platform' AND ur.scope_id IS NULL")->fetchColumn();
    ok($globalCount === 1, 'RBAC global assignment remains intact (no collision with scoped)');
    // Duplicate insert attempts across separate connections (DB-level enforcement)
    $dupRaceRejected = false;
    try {
        $pdo2 = new PDO(
            'mysql:host=' . ($_ENV['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($_ENV['DB_PORT'] ?? '3307') . ';dbname=' . ($_ENV['DB_DATABASE'] ?? '') . ';charset=utf8mb4',
            $_ENV['DB_USERNAME'] ?? '',
            $_ENV['DB_PASSWORD'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $roleIdRow = $pdo->query("SELECT id FROM roles WHERE slug='administrator' AND scope='platform' LIMIT 1")->fetchColumn();
        $tmpU = 'racedup_' . $sfx;
        $pdo->prepare("INSERT INTO users (username,handle,email,password) VALUES (:u,:h,:e,'x')")->execute(['u'=>$tmpU,'h'=>$tmpU,'e'=>$tmpU.'@example.invalid']);
        $tmpUid = (int)$pdo->lastInsertId();
        $createdUsers[] = $tmpUid;
        $ins1 = $pdo->prepare("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id,granted_by) VALUES (:u,:r,'platform',NULL,NULL)");
        $ins2 = $pdo2->prepare("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id,granted_by) VALUES (:u,:r,'platform',NULL,NULL)");
        $ins1->execute(['u'=>$tmpUid,'r'=>(int)$roleIdRow]);
        try {
            $ins2->execute(['u'=>$tmpUid,'r'=>(int)$roleIdRow]);
            $dupRaceRejected = false;
        } catch (Throwable $e) {
            $dupRaceRejected = true;
        }
    } catch (Throwable $e) {
        $dupRaceRejected = null;
        echo "[INFO] concurrent duplicate probe issue: " . $e->getMessage() . "\n";
    }
    if ($dupRaceRejected === true) ok(true, 'RBAC duplicate NULL-scope insert across connections rejected by DB');
    elseif ($dupRaceRejected === false) ok(false, 'RBAC duplicate NULL-scope insert across connections should be rejected');
    else blocked('RBAC duplicate-connection probe could not be executed reliably');

    // -----------------------------------------------------------------
    // 7) Bookmark/follow idempotency (model-level + DB constraint)
    // -----------------------------------------------------------------
    $pdo->prepare("DELETE FROM bookmarks WHERE user_id=:u AND writ_id=:w")->execute(['u'=>$userB,'w'=>$writId]);
    ok(!Bookmark::isBookmarked($userB, $writId), 'bookmark not present initially');
    Bookmark::create(['user_id'=>$userB,'writ_id'=>$writId]);
    ok(Bookmark::isBookmarked($userB, $writId), 'bookmark created');
    $bmCount1 = (int)$pdo->query("SELECT COUNT(*) FROM bookmarks WHERE user_id={$userB} AND writ_id={$writId}")->fetchColumn();
    $dupBm1062 = false;
    try { Bookmark::create(['user_id'=>$userB,'writ_id'=>$writId]); } catch (PDOException $e) { $dupBm1062 = ((int)($e->errorInfo[1] ?? 0) === 1062); }
    $bmCount2 = (int)$pdo->query("SELECT COUNT(*) FROM bookmarks WHERE user_id={$userB} AND writ_id={$writId}")->fetchColumn();
    ok($dupBm1062, 'duplicate bookmark insert raises 1062');
    ok($bmCount1 === 1 && $bmCount2 === 1, 'bookmark idempotency: row count remains 1');

    $pdo->prepare("DELETE FROM follows WHERE follower_id=:a AND following_id=:b")->execute(['a'=>$userA,'b'=>$userB]);
    ok(!Follow::isFollowing($userA, $userB), 'follow not present initially');
    Follow::create(['follower_id'=>$userA,'following_id'=>$userB]);
    ok(Follow::isFollowing($userA, $userB), 'follow created');
    $flCount1 = (int)$pdo->query("SELECT COUNT(*) FROM follows WHERE follower_id={$userA} AND following_id={$userB}")->fetchColumn();
    $dupFl1062 = false;
    try { Follow::create(['follower_id'=>$userA,'following_id'=>$userB]); } catch (PDOException $e) { $dupFl1062 = ((int)($e->errorInfo[1] ?? 0) === 1062); }
    $flCount2 = (int)$pdo->query("SELECT COUNT(*) FROM follows WHERE follower_id={$userA} AND following_id={$userB}")->fetchColumn();
    ok($dupFl1062, 'duplicate follow insert raises 1062');
    ok($flCount1 === 1 && $flCount2 === 1, 'follow idempotency: row count remains 1');

    // -----------------------------------------------------------------
    // 8) Static checks (labeled STATIC - not runtime proof)
    // -----------------------------------------------------------------
    $respSrc = (string)file_get_contents($root . '/core/Http/Response.php');
    ok(strpos($respSrc, 'X-Frame-Options') !== false, 'STATIC: Response defines X-Frame-Options');
    ok(strpos($respSrc, 'Content-Security-Policy') !== false, 'STATIC: Response defines Content-Security-Policy');
    ok(strpos($respSrc, 'X-Content-Type-Options') !== false, 'STATIC: Response defines X-Content-Type-Options nosniff');
    ok(strpos($respSrc, 'Referrer-Policy') !== false, 'STATIC: Response defines Referrer-Policy');

    $studioPath = $root . '/public_html/assets/js/studio.js';
    ok(is_file($studioPath), 'STATIC: studio.js exists at public_html/assets/js/studio.js');
    $studioJs = is_file($studioPath) ? (string)file_get_contents($studioPath) : '';
    ok($studioJs !== '' && strpos($studioJs, 'innerHTML') === false, 'STATIC: studio.js has no innerHTML');
    ok($studioJs !== '' && strpos($studioJs, 'outerHTML') === false, 'STATIC: studio.js has no outerHTML');
    ok($studioJs !== '' && strpos($studioJs, 'document.write') === false, 'STATIC: studio.js has no document.write');
    ok($studioJs !== '' && preg_match('/\.html\s*\(/', $studioJs) !== 1, 'STATIC: studio.js has no .html() sink');

    $showView = (string)file_get_contents($root . '/resources/views/writs/show.php');
    ok(strpos($showView, 'MentionService::render') !== false, 'STATIC: writ show renders content via MentionService::render');
    ok(strpos($showView, '<script') === false, 'STATIC: writ show contains no inline script tag');

    // Controllers have 1062 idempotency catch
    $bcSrc = (string)file_get_contents($root . '/app/Controllers/BookmarkController.php');
    $fcSrc = (string)file_get_contents($root . '/app/Controllers/FollowController.php');
    ok(strpos($bcSrc, '1062') !== false, 'STATIC: BookmarkController handles 1062 duplicate');
    ok(strpos($fcSrc, '1062') !== false, 'STATIC: FollowController handles 1062 duplicate');

} catch (Throwable $e) {
    ok(false, 'Unexpected exception: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $_SESSION = [];
    try {
        if ($writId > 0) {
            $pdo->prepare("DELETE FROM bookmarks WHERE writ_id=:w")->execute(['w'=>$writId]);
            $pdo->prepare("DELETE FROM comments WHERE writ_id=:w")->execute(['w'=>$writId]);
            $pdo->prepare("DELETE FROM writs WHERE id=:id")->execute(['id'=>$writId]);
        }
        if ($userA > 0 && $userB > 0) {
            $pdo->prepare("DELETE FROM follows WHERE follower_id IN (:a,:b) OR following_id IN (:a2,:b2)")->execute(['a'=>$userA,'b'=>$userB,'a2'=>$userA,'b2'=>$userB]);
            $pdo->prepare("DELETE FROM notifications WHERE user_id IN (:a,:b) OR actor_id IN (:a2,:b2)")->execute(['a'=>$userA,'b'=>$userB,'a2'=>$userA,'b2'=>$userB]);
            $pdo->prepare("DELETE FROM bookmarks WHERE user_id IN (:a,:b)")->execute(['a'=>$userA,'b'=>$userB]);
            $pdo->prepare("DELETE FROM authorization_audit_log WHERE user_id IN (:a,:b) OR resource_id IN (:a2,:b2)")->execute(['a'=>$userA,'b'=>$userB,'a2'=>$userA,'b2'=>$userB]);
            $pdo->prepare("DELETE FROM user_roles WHERE user_id IN (:a,:b)")->execute(['a'=>$userA,'b'=>$userB]);
        }
        foreach ($createdUsers as $uid) {
            $pdo->prepare("DELETE FROM users WHERE id=:id")->execute(['id'=>$uid]);
        }
    } catch (Throwable $cleanup) {
        cleanupFail('cleanup exception: ' . $cleanup->getMessage());
    }
}

$totalAssertions = $pass + $fail;
$clean = ($fail === 0 && $knownGaps === 0 && $blocked === 0 && $cleanupErrors === 0);
echo "Phase3DSecurityRegression: {$pass} passed, {$fail} failed, {$skip} skipped, {$knownGaps} known-gaps, {$blocked} blocked, {$cleanupErrors} cleanup-errors ({$totalAssertions} assertions)\n";
if ($knownGaps > 0) {
    echo "RESULT: NOT CLEAN - unresolved known security gaps remain. Release-gate MUST NOT treat this as a clean pass.\n";
}
if ($cleanupErrors > 0) {
    echo "RESULT: NOT CLEAN - cleanup errors occurred.\n";
}
exit($clean ? 0 : ($fail > 0 || $cleanupErrors > 0 ? 1 : 2));
