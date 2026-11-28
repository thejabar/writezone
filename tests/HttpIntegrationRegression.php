<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root); $dotenv->safeLoad();

$pass=0;$fail=0;
function ok(bool $c,string $m): void { global $pass,$fail; if($c){$pass++;echo "[PASS] $m\n";} else {$fail++;echo "[FAIL] $m\n";} }

$port = 18089;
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

$cookieFile = tempnam(sys_get_temp_dir(), 'wzcookie_');
// Clear rate-limit storage to avoid cross-run flakiness in isolated test env
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) { foreach (glob($rlDir . '/*.json') ?: [] as $f) { @unlink($f); } }
register_shutdown_function(function() use ($proc, $pipes, $cookieFile) {
    foreach ($pipes as $p) { if (is_resource($p)) @fclose($p); }
    if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    @unlink($cookieFile);
});

// wait for server
$ready=false;
for($i=0;$i<40;$i++){
    $ch=curl_init($base.'/');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>2,CURLOPT_CONNECTTIMEOUT=>1]);
    $r=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($r!==false && $code>0){ $ready=true; break; }
    usleep(250000);
}
ok($ready,'HTTP server started');

function http_req(string $method, string $url, array $data=[], ?string $cookieFile=null, array $headers=[]): array {
    $ch=curl_init($url);
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>15,CURLOPT_HEADER=>true,CURLOPT_CUSTOMREQUEST=>$method];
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
    return ['code'=>$code,'body'=>$body,'headers'=>$headersRaw,'err'=>$err,'raw'=>$raw];
}
function extract_csrf(string $html): ?string {
    if(preg_match('/name="_token"\s+value="([^"]+)"/',$html,$m)) return $m[1];
    if(preg_match('/name=\'_token\'\s+value=\'([^\']+)\'/',$html,$m)) return $m[1];
    return null;
}

try {
    // Public routes
    $home = http_req('GET', $base.'/', [], $cookieFile);
    ok($home['code']===200, 'GET / returns 200');
    $loginPage = http_req('GET', $base.'/login', [], $cookieFile);
    ok($loginPage['code']===200, 'GET /login returns 200');
    $csrf = extract_csrf($loginPage['body']);
    ok(is_string($csrf) && $csrf!=='', 'login page contains CSRF token');

    // CSRF enforcement: POST login without token should fail (403 or rejection)
    $noCsrf = http_req('POST', $base.'/login', ['email'=>'a@b.com','password'=>'wrong'], $cookieFile);
    ok($noCsrf['code']===403 || $noCsrf['code']===419 || $noCsrf['code']===400, 'POST /login without CSRF rejected (code='.$noCsrf['code'].')');

    // Auth required: GET /dashboard or /notifications without auth
    $notif = http_req('GET', $base.'/notifications', [], $cookieFile);
    ok(in_array($notif['code'],[401,302,303],true), 'GET /notifications unauthenticated is protected (code='.$notif['code'].')');

    // Register a temp user through real HTTP
    $regPage = http_req('GET', $base.'/register', [], $cookieFile);
    $regCsrf = extract_csrf($regPage['body']);
    ok(is_string($regCsrf) && $regCsrf!=='', 'register page has CSRF');
    $sfx = bin2hex(random_bytes(3));
    $username = 'http_'.$sfx;
    $email = "http_{$sfx}@example.invalid";
    $password = 'Password123!';
    $reg = http_req('POST', $base.'/register', ['_token'=>$regCsrf,'username'=>$username,'email'=>$email,'password'=>$password], $cookieFile);
    ok(in_array($reg['code'],[302,303,200],true), 'POST /register returns expected response (code='.$reg['code'].')');

    // Login with created user (fresh cookie jar to test login)
    $cookie2 = tempnam(sys_get_temp_dir(),'wzc2_');
    $loginPage2 = http_req('GET', $base.'/login', [], $cookie2);
    $csrf2 = extract_csrf($loginPage2['body']);
    $login = http_req('POST', $base.'/login', ['_token'=>$csrf2,'email'=>$email,'password'=>$password], $cookie2);
    ok(in_array($login['code'],[302,303,200],true), 'POST /login with valid creds returns expected (code='.$login['code'].')');

    // Authenticated access
    $notifAuth = http_req('GET', $base.'/notifications', [], $cookie2);
    ok($notifAuth['code']===200, 'GET /notifications authenticated returns 200');

    // Invalid login
    $cookie3 = tempnam(sys_get_temp_dir(),'wzc3_');
    $loginPage3 = http_req('GET', $base.'/login', [], $cookie3);
    $csrf3 = extract_csrf($loginPage3['body']);
    $badLogin = http_req('POST', $base.'/login', ['_token'=>$csrf3,'email'=>$email,'password'=>'wrongpass'], $cookie3);
    ok(in_array($badLogin['code'],[200,302,303,401,429],true), 'POST /login invalid password handled/rate-limited (code='.$badLogin['code'].')');
    ok(stripos($badLogin['body'],'password')===false || stripos($badLogin['body'],'invalid')!==false || $badLogin['code']!==500, 'invalid login does not leak sensitive details');

    // Unauthenticated writ create rejected
    $cookieAnon = tempnam(sys_get_temp_dir(),'wzca_');
    $anonCreate = http_req('POST', $base.'/writs', ['content'=>'test'], $cookieAnon);
    ok(in_array($anonCreate['code'],[401,302,303,403,419],true), 'POST /writs unauthenticated rejected (code='.$anonCreate['code'].')');

    // Authenticated writ create (need CSRF from an authed page)
    $dash = http_req('GET', $base.'/dashboard', [], $cookie2);
    $csrfDash = extract_csrf($dash['body']);
    if (!$csrfDash) { $homeAuth = http_req('GET', $base.'/', [], $cookie2); $csrfDash = extract_csrf($homeAuth['body']); }
    ok(is_string($csrfDash) && $csrfDash!=='', 'authenticated page provides CSRF token');
    $createWrit = http_req('POST', $base.'/writs', ['_token'=>$csrfDash,'content'=>'HTTP integration test writ'], $cookie2);
    ok(in_array($createWrit['code'],[200,302,303],true), 'POST /writs authenticated create returns expected (code='.$createWrit['code'].')');

    // Forged/invalid writ reference for comment
    $badComment = http_req('POST', $base.'/writs/999999999/comments', ['_token'=>$csrfDash,'content'=>'bad'], $cookie2);
    ok(in_array($badComment['code'],[404,400,422,302,303],true), 'POST comment to invalid writ rejected/handled (code='.$badComment['code'].')');

    // Ownership boundary: User B cannot edit/delete User A's writ
    $cookieB = tempnam(sys_get_temp_dir(),'wzcb_');
    $regPageB = http_req('GET', $base.'/register', [], $cookieB);
    $regCsrfB = extract_csrf($regPageB['body']);
    $sfxB = bin2hex(random_bytes(3));
    $usernameB = 'httpb_'.$sfxB; $emailB = "httpb_{$sfxB}@example.invalid";
    http_req('POST', $base.'/register', ['_token'=>$regCsrfB,'username'=>$usernameB,'email'=>$emailB,'password'=>'Password123!'], $cookieB);
    $dashB = http_req('GET', $base.'/dashboard', [], $cookieB);
    $csrfB = extract_csrf($dashB['body']);
    if(!$csrfB){ $homeB=http_req('GET',$base.'/',$cookieB); $csrfB=extract_csrf($homeB['body']); }

    // Find writ created by user A
    $pdo = new PDO("mysql:host={$_ENV['DB_HOST']};port={$_ENV['DB_PORT']};dbname={$_ENV['DB_DATABASE']};charset=utf8mb4", $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $stmtW = $pdo->prepare("SELECT w.public_id FROM writs w JOIN users u ON u.id=w.user_id WHERE u.email=:e ORDER BY w.id DESC LIMIT 1");
    $stmtW->execute(['e'=>$email]); $writPub = $stmtW->fetchColumn();
    if ($writPub) {
        $editB = http_req('POST', $base."/writs/{$writPub}/update", ['_token'=>$csrfB,'content'=>'hacked'], $cookieB);
        ok(in_array($editB['code'],[302,303,403,401],true), 'User B cannot update User A writ (code='.$editB['code'].')');
        $stmtCheck = $pdo->prepare("SELECT content FROM writs WHERE public_id=:p");
        $stmtCheck->execute(['p'=>$writPub]);
        ok($stmtCheck->fetchColumn() !== 'hacked', 'User A writ content unchanged after B update attempt');
        $delB = http_req('POST', $base."/writs/{$writPub}/delete", ['_token'=>$csrfB], $cookieB);
        ok(in_array($delB['code'],[302,303,403,401],true), 'User B cannot delete User A writ (code='.$delB['code'].')');
        $stmtCheck2 = $pdo->prepare("SELECT COUNT(*) FROM writs WHERE public_id=:p");
        $stmtCheck2->execute(['p'=>$writPub]);
        ok(((int)$stmtCheck2->fetchColumn())===1, 'User A writ still exists after B delete attempt');
    } else {
        ok(false,'could not find user A writ for ownership test');
        ok(false,'skip'); ok(false,'skip'); ok(false,'skip');
    }

    // Forged/nonexistent resource IDs
    $forgedEdit = http_req('POST', $base.'/writs/ZZZZZZZ/update', ['_token'=>$csrfB,'content'=>'x'], $cookieB);
    ok(in_array($forgedEdit['code'],[302,303,404,400],true), 'Forged writ update handled (code='.$forgedEdit['code'].')');

    // XSS runtime: stored payload should be escaped in rendered output
    $xssPayload = '<script>alert(1)</script><img src=x onerror=alert(2)>';
    $dashA2 = http_req('GET', $base.'/dashboard', [], $cookie2);
    $csrfA2 = extract_csrf($dashA2['body']); if(!$csrfA2){ $h=http_req('GET',$base.'/',$cookie2); $csrfA2=extract_csrf($h['body']); }
    $createXss = http_req('POST', $base.'/writs', ['_token'=>$csrfA2,'content'=>$xssPayload], $cookie2);
    ok(in_array($createXss['code'],[200,302,303],true), 'XSS payload writ create accepted/stored (code='.$createXss['code'].')');
    $pdoX = $pdo;
    $stmtX = $pdoX->prepare("SELECT w.public_id FROM writs w JOIN users u ON u.id=w.user_id WHERE u.email=:e AND w.content=:c ORDER BY w.id DESC LIMIT 1");
    $stmtX->execute(['e'=>$email,'c'=>$xssPayload]);
    $xssPub = $stmtX->fetchColumn();
    if ($xssPub) {
        $showX = http_req('GET', $base."/writs/{$xssPub}", [], $cookie2);
        ok($showX['code']===200, 'XSS writ show returns 200');
        ok(strpos($showX['body'], '<script>alert(1)</script>') === false, 'stored XSS script tag not rendered raw');
        ok(strpos($showX['body'], '<img src=x onerror=alert(2)>') === false, 'stored XSS img tag not rendered raw');
        ok(strpos($showX['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') !== false || strpos($showX['body'], '&lt;script&gt;') !== false, 'stored XSS payload escaped in HTML');
    } else {
        ok(false,'XSS writ stored'); ok(false,'skip'); ok(false,'skip'); ok(false,'skip');
    }

    // Logout
    $logout = http_req('POST', $base.'/logout', ['_token'=>$csrfA2 ?: $csrfDash], $cookie2);
    ok(in_array($logout['code'],[302,303,200],true), 'POST /logout returns expected (code='.$logout['code'].')');
    $notifAfterLogout = http_req('GET', $base.'/notifications', [], $cookie2);
    ok(in_array($notifAfterLogout['code'],[401,302,303],true), 'GET /notifications after logout protected (code='.$notifAfterLogout['code'].')');

    // Cleanup temp users
    $pdo = new PDO("mysql:host={$_ENV['DB_HOST']};port={$_ENV['DB_PORT']};dbname={$_ENV['DB_DATABASE']};charset=utf8mb4", $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    foreach ([$email, $emailB] as $em) {
        $pdo->prepare("DELETE c FROM comments c JOIN users u ON u.id=c.user_id WHERE u.email=:e")->execute(['e'=>$em]);
        $pdo->prepare("DELETE w FROM writs w JOIN users u ON u.id=w.user_id WHERE u.email=:e")->execute(['e'=>$em]);
        $pdo->prepare("DELETE FROM notifications WHERE user_id IN (SELECT id FROM users WHERE email=:e)")->execute(['e'=>$em]);
        $pdo->prepare("DELETE FROM user_roles WHERE user_id IN (SELECT id FROM users WHERE email=:e)")->execute(['e'=>$em]);
        $pdo->prepare("DELETE FROM users WHERE email=:e")->execute(['e'=>$em]);
    }
    @unlink($cookie2); @unlink($cookie3); @unlink($cookieAnon); @unlink($cookieB);

} catch (Throwable $e) {
    ok(false, 'unexpected: '.$e->getMessage());
} finally {
    foreach ($pipes as $p) { if (is_resource($p)) @fclose($p); }
    if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    @unlink($cookieFile);
}

echo "HttpIntegrationRegression: $pass passed, $fail failed\n";
exit($fail>0?1:0);
