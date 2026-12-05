<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root); $dotenv->safeLoad();

use Core\Authorization\RbacService;
use Core\Authorization\Authorization;
use Core\Database\Connection;

$pass=0;$fail=0;
function ok(bool $c,string $m): void { global $pass,$fail; if($c){$pass++;echo "[PASS] $m\n";} else {$fail++;echo "[FAIL] $m\n";} }

$pdo = Connection::getInstance();
$sfx = bin2hex(random_bytes(3));
$u1 = "rbac1_{$sfx}"; $u2 = "rbac2_{$sfx}";
$pdo->prepare("INSERT INTO users (username,handle,email,password) VALUES (:u,:h,:e,'x')")->execute(['u'=>$u1,'h'=>$u1,'e'=>"{$u1}@example.invalid"]);
$id1 = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username,handle,email,password) VALUES (:u,:h,:e,'x')")->execute(['u'=>$u2,'h'=>$u2,'e'=>"{$u2}@example.invalid"]);
$id2 = (int)$pdo->lastInsertId();

try {
    ok(!RbacService::userHasPermission($id1,'platform.admin.access','platform',null), 'default deny: no permission');
    ok(!RbacService::userHasRole($id1,'administrator','platform',null), 'default deny: no role');

    ok(RbacService::assignRole($id1,'administrator','platform','platform',null,$id2), 'assign platform administrator');
    ok(RbacService::userHasRole($id1,'administrator','platform',null), 'has assigned role');
    ok(RbacService::userHasPermission($id1,'platform.admin.access','platform',null), 'admin has platform.admin.access');
    ok(RbacService::userHasPermission($id1,'platform.users.manage','platform',null), 'admin has platform.users.manage');
    ok(!RbacService::userHasPermission($id1,'platform.roles.manage','platform',null), 'admin does not have super-admin-only permission');

    ok(RbacService::assignRole($id2,'super_administrator','platform','platform',null,$id1), 'assign super_administrator');
    ok(RbacService::userHasPermission($id2,'platform.roles.manage','platform',null), 'super_admin has platform.roles.manage');
    ok(RbacService::userHasPermission($id2,'platform.admin.access','platform',null), 'super_admin has platform.admin.access');

    // scope isolation
    ok(RbacService::assignRole($id1,'organisation_administrator','organization','organization',999,$id2), 'assign org admin in org scope 999');
    ok(RbacService::userHasPermission($id1,'org.manage','organization',999), 'org admin has org.manage in scope 999');
    ok(!RbacService::userHasPermission($id1,'org.manage','organization',1000), 'org scope isolation: no access to different org');
    ok(!RbacService::userHasPermission($id1,'platform.admin.access','organization',999), 'no cross-dimension privilege leakage');

    // revoke
    ok(RbacService::revokeRole($id1,'administrator','platform','platform',null,$id2), 'revoke role');
    ok(!RbacService::userHasRole($id1,'administrator','platform',null), 'revoked role gone');

    // audit log
    $audit = $pdo->prepare("SELECT COUNT(*) FROM authorization_audit_log WHERE user_id = :u OR metadata_json LIKE :m");
    $audit->execute(['u'=>$id2,'m'=>'%"role":"administrator"%']);
    ok(((int)$audit->fetchColumn()) > 0, 'audit log written for role assignment/check');

    // Authorization facade
    ok(Authorization::hasRole($id2,'super_administrator','platform',null), 'Authorization::hasRole works');
    ok(Authorization::hasPermission($id2,'platform.roles.manage','platform',null), 'Authorization::hasPermission works');

    // middleware behavior (unauthenticated/forbidden)
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $_SESSION = [];
    $mw = new \App\Middleware\PlatformAdminMiddleware();
    $req = new \Core\Http\Request([], 'GET', '/admin', []);
    $res1 = $mw->handle($req, fn($r) => 'OK');
    ok($res1 !== 'OK' && http_response_code() === 401, 'admin middleware denies unauthenticated');

    // authenticated but no permission
    $_SESSION['user_id'] = $id1; // id1 no longer admin
    $res2 = $mw->handle($req, fn($r) => 'OK');
    ok($res2 !== 'OK' && http_response_code() === 403, 'admin middleware denies unauthorized user');

    // authenticated with permission
    $_SESSION['user_id'] = $id2; // super admin
    $res3 = $mw->handle($req, fn($r) => 'OK');
    ok($res3 === 'OK', 'admin middleware allows authorized user');

    $cmw = new \App\Middleware\ContentModerationMiddleware();
    $_SESSION['user_id'] = $id1;
    $res4 = $cmw->handle($req, fn($r) => 'OK');
    ok($res4 !== 'OK' && http_response_code() === 403, 'moderation middleware denies user without permission');

} catch (Throwable $e) {
    ok(false, 'unexpected: '.$e->getMessage());
} finally {
    $pdo->prepare("DELETE FROM authorization_audit_log WHERE user_id IN (:a,:b) OR resource_id IN (:a2,:b2)")->execute(['a'=>$id1,'b'=>$id2,'a2'=>$id1,'b2'=>$id2]);
    $pdo->prepare("DELETE FROM user_roles WHERE user_id IN (:a,:b)")->execute(['a'=>$id1,'b'=>$id2]);
    $pdo->prepare("DELETE FROM users WHERE id IN (:a,:b)")->execute(['a'=>$id1,'b'=>$id2]);
    $_SESSION = [];
}

echo "RbacFoundationRegression: $pass passed, $fail failed\n";
exit($fail>0?1:0);
