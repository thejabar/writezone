<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

$pass=0;$fail=0;$cleanupErrors=0;$knownGaps=0;$blocked=0;$skip=0;
function ok(bool $c,string $m): void { global $pass,$fail; if($c){$pass++;echo "[PASS] $m\n";} else {$fail++;echo "[FAIL] $m\n";} }
function skip(string $m): void { global $skip; $skip++; echo "[SKIP] $m\n"; }
function knownGap(string $m): void { global $knownGaps; $knownGaps++; echo "[KNOWN-GAP] $m\n"; }
function blocked(string $m): void { global $blocked; $blocked++; echo "[BLOCKED] $m\n"; }
function cleanupFail(string $m): void { global $cleanupErrors; $cleanupErrors++; echo "[CLEANUP-FAIL] $m\n"; }

$port = 18091;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$php = PHP_BINARY;
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$router = $docroot . DIRECTORY_SEPARATOR . 'index.php';
$cmd = [$php, '-S', "{$host}:{$port}", '-t', $docroot, $router];
$desc = [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
$proc = proc_open($cmd, $desc, $pipes, $root);
if (!is_resource($proc)) { echo "[FAIL] could not start server\n"; exit(1); }
stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);

$cookieA = tempnam(sys_get_temp_dir(), 'wzA_');
$cookieB = tempnam(sys_get_temp_dir(), 'wzB_');
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) { foreach (glob($rlDir . '/*.json') ?: [] as $f) { @unlink($f); } }
register_shutdown_function(function() use ($proc, $pipes, $cookieA, $cookieB) {
    foreach ($pipes as $p) { if (is_resource($p)) @fclose($p); }
    if (is_resource($proc)) { @proc_terminate($proc); if (strncasecmp(PHP_OS,"WIN",3)==0){ $s=@proc_get_status($proc); if(!empty($s["running"])){ @proc_terminate($proc); } } else { @proc_close($proc); } }
    @unlink($cookieA); @unlink($cookieB);
});

$ready=false;
for($i=0;$i<40;$i++){
    $ch=curl_init($base.'/');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>2,CURLOPT_CONNECTTIMEOUT=>1]);
    $r=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($r!==false && $code>0){ $ready=true; break; }
    usleep(250000);
}
ok($ready,'HTTP server started');
if (!$ready) { echo "Phase3DHttpSecurityRegression: {$pass} passed, {$fail} failed\n"; exit(1); }

function http_req(string $method, string $url, array $data=[], ?string $cookieFile=null, array $headers=[]): array {
    $last=['code'=>0,'body'=>'','headers'=>'','err'=>'','raw'=>false];
    for ($attempt=0;$attempt<2;$attempt++) {
        $ch=curl_init($url);
        $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_HEADER=>true,CURLOPT_CUSTOMREQUEST=>$method];
        if($cookieFile){ $opts[CURLOPT_COOKIEJAR]=$cookieFile; $opts[CURLOPT_COOKIEFILE]=$cookieFile; }
        if(!empty($headers)) $opts[CURLOPT_HTTPHEADER]=$headers;
        if(in_array($method,['POST','PUT','PATCH','DELETE'],true)){
            $opts[CURLOPT_POSTFIELDS]=http_build_query($data);
            $opts[CURLOPT_HTTPHEADER]=array_merge($headers,['Content-Type: application/x-www-form-urlencoded']);
        }
        curl_setopt_array($ch,$opts);
        $raw=curl_exec($ch);
        $err=curl_error($ch);
        $code=curl_getinfo($ch,CURLINFO_HTTP_CODE);
        $hsize=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $headersRaw=$raw!==false?substr($raw,0,$hsize):'';
        $body=$raw!==false?substr($raw,$hsize):'';
        $last=['code'=>$code,'body'=>$body,'headers'=>$headersRaw,'err'=>$err,'raw'=>$raw];
        if($code!==0) break;
        usleep(250000);
    }
    return $last;
}
function extract_csrf(string $html): ?string {
    if(preg_match('/name="_token"\s+value="([^"]+)"/',$html,$m)) return $m[1];
    if(preg_match('/name=\'_token\'\s+value=\'([^\']+)\'/',$html,$m)) return $m[1];
    return null;
}

$pdo = Core\Database\Connection::getInstance();
$sfx = bin2hex(random_bytes(4));
$userAId=0;$userBId=0;$writId=0;$commentId=0;$writPub='';

try {
    // Register users via HTTP
    $reg = function(string $cookie, string $u) use ($base) : bool {
        $p = http_req('GET', $base.'/register', [], $cookie);
        $csrf = extract_csrf($p['body']);
        if (!$csrf) return false;
        $r = http_req('POST', $base.'/register', ['_token'=>$csrf,'username'=>$u,'email'=>$u.'@example.invalid','password'=>'Password123!'], $cookie);
        return in_array($r['code'],[200,302,303],true);
    };
    ok($reg($cookieA, "p3ha_{$sfx}"), 'register user A');
    ok($reg($cookieB, "p3hb_{$sfx}"), 'register user B');

    // Resolve user IDs
    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE username IN (:a,:b)");
    $stmt->execute(['a'=>"p3ha_{$sfx}",'b'=>"p3hb_{$sfx}"]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['username'] === "p3ha_{$sfx}") $userAId = (int)$row['id'];
        if ($row['username'] === "p3hb_{$sfx}") $userBId = (int)$row['id'];
    }
    ok($userAId>0 && $userBId>0, 'resolved user IDs');

    // User A creates writ
    $createPage = http_req('GET', $base.'/writs/create', [], $cookieA);
    $csrfA = extract_csrf($createPage['body']);
    ok(is_string($csrfA) && $csrfA!=='', 'user A create page has CSRF');
    $create = http_req('POST', $base.'/writs', ['_token'=>$csrfA,'content'=>'P3D owned content'], $cookieA);
    ok(in_array($create['code'],[200,302,303],true), 'user A create writ response code='. $create['code']);
    $writRow = $pdo->prepare("SELECT id, public_id, content, user_id FROM writs WHERE user_id=:u ORDER BY id DESC LIMIT 1");
    $writRow->execute(['u'=>$userAId]);
    $writ = $writRow->fetch(PDO::FETCH_ASSOC);
    ok(is_array($writ), 'user A writ persisted');
    $writId = (int)($writ['id'] ?? 0);
    $writPub = (string)($writ['public_id'] ?? '');

    // User A creates comment
    $show = http_req('GET', $base."/writs/{$writPub}", [], $cookieA);
    $csrfA2 = extract_csrf($show['body']);
    ok(is_string($csrfA2) && $csrfA2!=='', 'writ show has CSRF');
    $cRes = http_req('POST', $base."/writs/{$writPub}/comments", ['_token'=>$csrfA2,'content'=>'P3D owned comment'], $cookieA);
    ok(in_array($cRes['code'],[200,302,303],true), 'user A create comment code='.$cRes['code']);
    $cRow = $pdo->prepare("SELECT id, content, user_id FROM comments WHERE writ_id=:w AND user_id=:u ORDER BY id DESC LIMIT 1");
    $cRow->execute(['w'=>$writId,'u'=>$userAId]);
    $comment = $cRow->fetch(PDO::FETCH_ASSOC);
    ok(is_array($comment), 'user A comment persisted');
    $commentId = (int)($comment['id'] ?? 0);

    // Login B CSRF
    $bPage = http_req('GET', $base.'/writs/'.$writPub, [], $cookieB);
    $csrfB = extract_csrf($bPage['body']);
    ok(is_string($csrfB) && $csrfB!=='', 'user B has CSRF token');

    // ---- Denied writ update (HTTP) ----
    $beforeWrit = $pdo->query("SELECT content, user_id FROM writs WHERE id={$writId}")->fetch(PDO::FETCH_ASSOC);
    $upd = http_req('POST', $base."/writs/{$writPub}/update", ['_token'=>$csrfB,'content'=>'HACKED_BY_B'], $cookieB);
    $afterWrit = $pdo->query("SELECT content, user_id FROM writs WHERE id={$writId}")->fetch(PDO::FETCH_ASSOC);
    ok($upd['code']===403 || $upd['code']===302 || $upd['code']===303, 'denied writ update HTTP returns 403/redirect (code='.$upd['code'].')');
    ok($beforeWrit === $afterWrit, 'denied writ update: DB unchanged (HTTP)');
    ok(($afterWrit['content'] ?? '') !== 'HACKED_BY_B', 'denied writ update: content not overwritten');

    // ---- Denied writ delete (HTTP) ----
    $beforeWritCount = (int)$pdo->query("SELECT COUNT(*) FROM writs WHERE id={$writId}")->fetchColumn();
    $del = http_req('POST', $base."/writs/{$writPub}/delete", ['_token'=>$csrfB], $cookieB);
    $afterWritCount = (int)$pdo->query("SELECT COUNT(*) FROM writs WHERE id={$writId}")->fetchColumn();
    ok($del['code']===403 || $del['code']===302 || $del['code']===303, 'denied writ delete HTTP returns 403/redirect (code='.$del['code'].')');
    ok($beforeWritCount === 1 && $afterWritCount === 1, 'denied writ delete: DB unchanged (HTTP)');

    // ---- Denied comment update (HTTP) ----
    $beforeCom = $pdo->query("SELECT content, user_id FROM comments WHERE id={$commentId}")->fetch(PDO::FETCH_ASSOC);
    $cupd = http_req('POST', $base."/comments/{$commentId}/update", ['_token'=>$csrfB,'content'=>'HACKED_COMMENT'], $cookieB);
    $afterCom = $pdo->query("SELECT content, user_id FROM comments WHERE id={$commentId}")->fetch(PDO::FETCH_ASSOC);
    ok($cupd['code']===403 || $cupd['code']===302 || $cupd['code']===303, 'denied comment update HTTP returns 403/redirect (code='.$cupd['code'].')');
    ok($beforeCom === $afterCom, 'denied comment update: DB unchanged (HTTP)');

    // ---- Denied comment delete (HTTP) ----
    $beforeComCount = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE id={$commentId}")->fetchColumn();
    $cdel = http_req('POST', $base."/comments/{$commentId}/delete", ['_token'=>$csrfB], $cookieB);
    $afterComCount = (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE id={$commentId}")->fetchColumn();
    ok($cdel['code']===403 || $cdel['code']===302 || $cdel['code']===303, 'denied comment delete HTTP returns 403/redirect (code='.$cdel['code'].')');
    ok($beforeComCount === 1 && $afterComCount === 1, 'denied comment delete: DB unchanged (HTTP)');

    // ---- CSRF missing on denied mutation (should be rejected before mutation) ----
    $beforeWrit2 = $pdo->query("SELECT content FROM writs WHERE id={$writId}")->fetch(PDO::FETCH_ASSOC);
    $noCsrf = http_req('POST', $base."/writs/{$writPub}/update", ['content'=>'NO_CSRF_HACK'], $cookieB);
    $afterWrit2 = $pdo->query("SELECT content FROM writs WHERE id={$writId}")->fetch(PDO::FETCH_ASSOC);
    ok(in_array($noCsrf['code'],[400,403,419],true), 'denied writ update without CSRF rejected (code='.$noCsrf['code'].')');
    ok($beforeWrit2 === $afterWrit2, 'no-CSRF writ update: DB unchanged');

    // ---- Forged/malformed identifiers ----
    $badId = http_req('POST', $base."/writs/NOTEXIST/update", ['_token'=>$csrfB,'content'=>'x'], $cookieB);
    ok(in_array($badId['code'],[302,303,403,404],true), 'forged writ public_id update handled (code='.$badId['code'].')');
    $badCom = http_req('POST', $base."/comments/999999999/delete", ['_token'=>$csrfB], $cookieB);
    ok(in_array($badCom['code'],[302,303,403,404],true), 'forged comment id delete handled (code='.$badCom['code'].')');
    $malCom = http_req('POST', $base."/comments/abc/delete", ['_token'=>$csrfB], $cookieB);
    ok(in_array($malCom['code'],[302,303,400,403,404],true), 'malformed comment id handled (code='.$malCom['code'].')');

    // ---- Profile 404 at HTTP level (Finding 3) ----
    $p404 = http_req('GET', $base.'/@no_such_profile_'.$sfx, [], $cookieA);
    ok($p404['code']===404, 'missing profile HTTP returns 404 (code='.$p404['code'].')');
    ok(stripos($p404['body'], 'not found') !== false, 'missing profile HTTP body indicates not found');
    ok(stripos($p404['body'], 'password') === false && stripos($p404['body'], 'stack trace') === false, 'missing profile HTTP no sensitive leakage');

    // ---- Controller-level idempotency via HTTP (Finding 5) ----
    $bmBefore = (int)$pdo->query("SELECT COUNT(*) FROM bookmarks WHERE user_id={$userBId} AND writ_id={$writId}")->fetchColumn();
    $bm1 = http_req('POST', $base."/bookmarks/{$writPub}", ['_token'=>$csrfB], $cookieB);
    $bmAfter1 = (int)$pdo->query("SELECT COUNT(*) FROM bookmarks WHERE user_id={$userBId} AND writ_id={$writId}")->fetchColumn();
    $bm2 = http_req('POST', $base."/bookmarks/{$writPub}", ['_token'=>$csrfB], $cookieB);
    $bmAfter2 = (int)$pdo->query("SELECT COUNT(*) FROM bookmarks WHERE user_id={$userBId} AND writ_id={$writId}")->fetchColumn();
    ok(in_array($bm1['code'],[200,302,303],true), 'bookmark HTTP first request accepted (code='.$bm1['code'].')');
    ok(in_array($bm2['code'],[200,302,303],true), 'bookmark HTTP repeated request accepted (code='.$bm2['code'].')');
    ok($bmAfter1 === $bmBefore + 1, 'bookmark HTTP first request creates one row');
    ok($bmAfter2 === $bmAfter1, 'bookmark HTTP repeated request idempotent (no duplicate)');

    $flBefore = (int)$pdo->query("SELECT COUNT(*) FROM follows WHERE follower_id={$userBId} AND following_id={$userAId}")->fetchColumn();
    $fl1 = http_req('POST', $base."/follow/{$userAId}", ['_token'=>$csrfB], $cookieB);
    $flAfter1 = (int)$pdo->query("SELECT COUNT(*) FROM follows WHERE follower_id={$userBId} AND following_id={$userAId}")->fetchColumn();
    $fl2 = http_req('POST', $base."/follow/{$userAId}", ['_token'=>$csrfB], $cookieB);
    $flAfter2 = (int)$pdo->query("SELECT COUNT(*) FROM follows WHERE follower_id={$userBId} AND following_id={$userAId}")->fetchColumn();
    ok(in_array($fl1['code'],[200,302,303],true), 'follow HTTP first request accepted (code='.$fl1['code'].')');
    ok(in_array($fl2['code'],[200,302,303],true), 'follow HTTP repeated request accepted (code='.$fl2['code'].')');
    ok($flAfter1 === $flBefore + 1, 'follow HTTP first request creates one row');
    ok($flAfter2 === $flAfter1, 'follow HTTP repeated request idempotent (no duplicate)');

    // ---- Runtime security header observation (Finding 4 - runtime checks, not comprehensive) ----
    $homeHead = http_req('GET', $base.'/', [], $cookieA);
    $h = strtolower($homeHead['headers']);
    $hasXfo = strpos($h, 'x-frame-options:') !== false;
    $hasNosniff = strpos($h, 'x-content-type-options: nosniff') !== false;
    $hasCsp = strpos($h, 'content-security-policy') !== false;
    $hasRef = strpos($h, 'referrer-policy:') !== false;
    if ($hasXfo) ok(true, 'RUNTIME: X-Frame-Options present'); else knownGap('RUNTIME: X-Frame-Options missing on / (security header gap)');
    if ($hasNosniff) ok(true, 'RUNTIME: X-Content-Type-Options nosniff present'); else knownGap('RUNTIME: X-Content-Type-Options nosniff missing on / (security header gap)');
    if ($hasCsp) ok(true, 'RUNTIME: Content-Security-Policy present'); else knownGap('RUNTIME: CSP missing on / (feasibility/enforcement not implemented)');
    if ($hasRef) ok(true, 'RUNTIME: Referrer-Policy present'); else knownGap('RUNTIME: Referrer-Policy missing on / (security header gap)');

} catch (Throwable $e) {
    ok(false, 'Unexpected exception: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($commentId>0) $pdo->prepare("DELETE FROM comments WHERE id=:id")->execute(['id'=>$commentId]);
        if ($writId>0) { $pdo->prepare("DELETE FROM comments WHERE writ_id=:w")->execute(['w'=>$writId]); $pdo->prepare("DELETE FROM writs WHERE id=:id")->execute(['id'=>$writId]); }
        foreach ([$userAId,$userBId] as $uid) {
            if ($uid<=0) continue;
            $pdo->prepare("DELETE FROM bookmarks WHERE user_id=:u")->execute(['u'=>$uid]);
            $pdo->prepare("DELETE FROM follows WHERE follower_id=:u OR following_id=:u2")->execute(['u'=>$uid,'u2'=>$uid]);
            $pdo->prepare("DELETE FROM notifications WHERE user_id=:u OR actor_id=:u2")->execute(['u'=>$uid,'u2'=>$uid]);
            $pdo->prepare("DELETE FROM user_roles WHERE user_id=:u")->execute(['u'=>$uid]);
            $pdo->prepare("DELETE FROM authorization_audit_log WHERE user_id=:u OR resource_id=:u2")->execute(['u'=>$uid,'u2'=>$uid]);
            $pdo->prepare("DELETE FROM users WHERE id=:u")->execute(['u'=>$uid]);
        }
    } catch (Throwable $e) { cleanupFail('cleanup: '.$e->getMessage()); }
}

$totalAssertions = $pass + $fail;
$clean = ($fail===0 && $knownGaps===0 && $blocked===0 && $cleanupErrors===0);
echo "Phase3DHttpSecurityRegression: {$pass} passed, {$fail} failed, {$skip} skipped, {$knownGaps} known-gaps, {$blocked} blocked, {$cleanupErrors} cleanup-errors ({$totalAssertions} assertions)\n";
if ($knownGaps > 0) echo "RESULT: NOT CLEAN - unresolved known security gaps remain.\n";
if ($cleanupErrors > 0) echo "RESULT: NOT CLEAN - cleanup errors occurred.\n";
exit($clean ? 0 : ($fail>0 || $cleanupErrors>0 ? 1 : 2));
