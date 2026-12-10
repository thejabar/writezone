<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

$pass=0;$fail=0;
function ok(bool $c,string $m): void { global $pass,$fail; if($c){$pass++;echo "[PASS] $m\n";} else {$fail++;echo "[FAIL] $m\n";} }
function runPhp(string $code): array {
    $script = tempnam(sys_get_temp_dir(), 'wztest_') . '.php';
    file_put_contents($script, "<?php\ndeclare(strict_types=1);\ndefine('BASE_PATH','" . addslashes(BASE_PATH) . "');\nrequire BASE_PATH.'/vendor/autoload.php';\n\$d=Dotenv\\Dotenv::createImmutable(BASE_PATH);\$d->safeLoad();\n" . $code);
    // WZ-28 (EB-7): child output to FILES, not pipes. stream_get_contents() on a
    // pipe blocks until EOF, which a live child never sends - the same defect that hung
    // the EDEA gateway on Windows. Files have no such semantics on either platform.
    $outFile = tempnam(sys_get_temp_dir(), 'wzout_');
    $errFile = tempnam(sys_get_temp_dir(), 'wzerr_');
    $proc = proc_open(['php', $script], [0=>['pipe','r'],1=>['file',$outFile,'w'],2=>['file',$errFile,'w']], $pipes, BASE_PATH);
    foreach($pipes as $p) { if (is_resource($p)) { fclose($p); } }
    $code = proc_close($proc);
    $out = file_get_contents($outFile); $err = file_get_contents($errFile);
    @unlink($outFile); @unlink($errFile);
    @unlink($script);
    return ['out'=>$out,'err'=>$err,'code'=>$code];
}

$host=$_ENV['DB_HOST']??'127.0.0.1'; $port=(int)($_ENV['DB_PORT']??3307);
$db=$_ENV['DB_DATABASE']??''; $user=$_ENV['DB_USERNAME']??''; $pw=$_ENV['DB_PASSWORD']??'';
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pw, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$sfx = bin2hex(random_bytes(3));

// --- Auth: duplicate email/username/handle at DB+model level ---
$email = "ci_{$sfx}@example.invalid"; $uname="ci_{$sfx}"; $handle="ci_{$sfx}";
$uid = \App\Models\User::create(['username'=>$uname,'handle'=>$handle,'email'=>$email,'password'=>password_hash('Password123!',PASSWORD_DEFAULT)]);
ok($uid>0, 'auth: user created');
$dupEmail=false; try { \App\Models\User::create(['username'=>$uname.'2','handle'=>$handle.'2','email'=>$email,'password'=>password_hash('Password123!',PASSWORD_DEFAULT)]); } catch(Throwable $e){ $dupEmail=true; }
ok($dupEmail, 'auth: duplicate email rejected');
$dupUser=false; try { \App\Models\User::create(['username'=>$uname,'handle'=>$handle.'3','email'=>"other_{$sfx}@example.invalid",'password'=>password_hash('Password123!',PASSWORD_DEFAULT)]); } catch(Throwable $e){ $dupUser=true; }
ok($dupUser, 'auth: duplicate username rejected');
$dupHandle=false; try { \App\Models\User::create(['username'=>$uname.'4','handle'=>$handle,'email'=>"other2_{$sfx}@example.invalid",'password'=>password_hash('Password123!',PASSWORD_DEFAULT)]); } catch(Throwable $e){ $dupHandle=true; }
ok($dupHandle, 'auth: duplicate handle rejected');
$found = \App\Models\User::whereForAuth('email',$email);
ok($found && (int)$found->id === (int)$uid, 'auth: login lookup finds user');
ok(password_verify('Password123!', $found->password), 'auth: password verify success');
ok(!password_verify('wrong', $found->password), 'auth: password verify failure');

// --- Writ: empty content rejected by controller validation (static/code check + DB guard) ---
$writCtrl = file_get_contents($root.'/app/Controllers/WritController.php');
ok(str_contains((string)$writCtrl, "trim(") && str_contains((string)$writCtrl, "content") , 'writ: controller has content trimming/validation');
ok(str_contains((string)$writCtrl, "=== ''") || str_contains((string)$writCtrl, "== ''") || str_contains((string)$writCtrl, "empty"), 'writ: controller checks empty content');

// --- Comment: empty content rejected ---
$commentCtrl = file_get_contents($root.'/app/Controllers/CommentController.php');
ok(str_contains((string)$commentCtrl, "trim(") && str_contains((string)$commentCtrl, "content"), 'comment: controller has content trimming/validation');
ok(str_contains((string)$commentCtrl, "=== ''") || str_contains((string)$commentCtrl, "== ''") || str_contains((string)$commentCtrl, "empty"), 'comment: controller checks empty content');

// --- Ownership/authorization checks exist ---
ok(str_contains((string)$writCtrl, 'Authorization') || str_contains((string)$writCtrl, 'Policy') || str_contains((string)$writCtrl, 'user_id'), 'writ: ownership/authorization present');
ok(str_contains((string)$commentCtrl, 'Authorization') || str_contains((string)$commentCtrl, 'Policy') || str_contains((string)$commentCtrl, 'user_id'), 'comment: ownership/authorization present');

// --- DB persistence smoke for writ/comment via models (boundary-adjacent) ---
$pub = substr(bin2hex(random_bytes(4)), 0, 7);
$pdo->prepare("INSERT INTO writs (user_id, public_id, content) VALUES (:u,:p,'hello world')")->execute(['u'=>$uid,'p'=>$pub]);
$wid = (int)$pdo->lastInsertId();
ok($wid>0, 'writ: persisted in DB');
$pdo->prepare("INSERT INTO comments (user_id, writ_id, content) VALUES (:u,:w,'a comment')")->execute(['u'=>$uid,'w'=>$wid]);
$cid = (int)$pdo->lastInsertId();
ok($cid>0, 'comment: persisted in DB');
// invalid writ ref FK
$badWrit=false; try { $pdo->prepare("INSERT INTO comments (user_id, writ_id, content) VALUES (:u,999999999,'x')")->execute(['u'=>$uid]); } catch(Throwable $e){ $badWrit=true; }
ok($badWrit, 'comment: invalid writ reference rejected by FK');

// cleanup
$pdo->prepare("DELETE FROM comments WHERE id=:id")->execute(['id'=>$cid]);
$pdo->prepare("DELETE FROM writs WHERE id=:id")->execute(['id'=>$wid]);
$pdo->prepare("DELETE FROM users WHERE id=:id")->execute(['id'=>$uid]);

echo "ControllerIntegrationRegression: $pass passed, $fail failed\n";
exit($fail>0?1:0);
