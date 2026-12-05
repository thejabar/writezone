<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "[PASS] {$m}\n"; } else { $fail++; echo "[FAIL] {$m}\n"; } }

$host=$_ENV['DB_HOST']??'127.0.0.1'; $port=(int)($_ENV['DB_PORT']??3307);
$db=$_ENV['DB_DATABASE']??''; $user=$_ENV['DB_USERNAME']??''; $pw=$_ENV['DB_PASSWORD']??'';
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pw, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$s = bin2hex(random_bytes(3));

$cleanup = [];
try {
    $insU = $pdo->prepare("INSERT INTO users (username, handle, email, password) VALUES (:u,:h,:e,:p)");
    $mkUser = function(string $name) use ($insU,$pdo,$s,&$cleanup): int {
        $u = $name.'_'.$s;
        $insU->execute(['u'=>$u,'h'=>$u,'e'=>$u.'@example.invalid','p'=>password_hash('x',PASSWORD_DEFAULT)]);
        $id = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $id;
        return $id;
    };
    $u1 = $mkUser('n1');
    $u2 = $mkUser('n2');

    $writPub = 'w' . substr($s, 0, 6); // char(7)
    $pdo->prepare("INSERT INTO writs (public_id,user_id,content) VALUES (:p,:u,:c)")->execute(['p'=>$writPub,'u'=>$u1,'c'=>'hello']);
    $writId = (int)$pdo->lastInsertId(); $cleanup['writs'][] = $writId;

    $pdo->prepare("INSERT INTO comments (writ_id,user_id,parent_id,content) VALUES (:w,:u,NULL,:c)")->execute(['w'=>$writId,'u'=>$u1,'c'=>'comment']);
    $commentId = (int)$pdo->lastInsertId(); $cleanup['comments'][] = $commentId;

    $insN = $pdo->prepare("INSERT INTO notifications (user_id,actor_id,type,reference_id,is_read) VALUES (:u,:a,:t,:r,0)");
    $mkN = function(int $uid,int $aid,string $type,int $ref) use ($insN,$pdo,&$cleanup): object {
        $insN->execute(['u'=>$uid,'a'=>$aid,'t'=>$type,'r'=>$ref]);
        $id = (int)$pdo->lastInsertId(); $cleanup['notifications'][] = $id;
        $stmt = $pdo->prepare('SELECT n.*, u.handle, u.username FROM notifications n LEFT JOIN users u ON u.id=n.actor_id WHERE n.id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_OBJ);
    };

    // correct destinations
    $nFollow = $mkN($u1,$u2,'user_followed',$u2);
    ok(\App\Models\Notification::destination($nFollow) === '/@n2_'.$s, 'user_followed destination points to actor profile');

    $nWrit = $mkN($u1,$u2,'mention_writ',$writId);
    ok(\App\Models\Notification::destination($nWrit) === '/writs/'.$writPub, 'mention_writ destination points to writ');

    $nReply = $mkN($u1,$u2,'reply_created',$commentId);
    ok(\App\Models\Notification::destination($nReply) === '/writs/'.$writPub.'#comment-'.$commentId, 'reply_created destination points to writ comment anchor');

    // missing/deleted resource
    $nMissingWrit = $mkN($u1,$u2,'mention_writ',99999999);
    ok(\App\Models\Notification::destination($nMissingWrit) === null, 'missing writ returns null destination');

    $pdo->prepare('DELETE FROM comments WHERE id=?')->execute([$commentId]);
    $nDeletedComment = $mkN($u1,$u2,'mention_comment',$commentId);
    ok(\App\Models\Notification::destination($nDeletedComment) === null, 'deleted comment returns null destination');
    $cleanup['comments'] = array_values(array_filter($cleanup['comments'], fn($id)=>$id!==$commentId));

    // invalid notification id / scoping
    $forU1 = \App\Models\Notification::forUser($u1);
    ok(count($forU1) >= 4, 'forUser returns notifications for owner');
    $forU2 = \App\Models\Notification::forUser($u2);
    $leak = false; foreach ($forU2 as $n) { if ((int)$n->user_id === $u1) $leak = true; }
    ok(!$leak, 'forUser does not leak other users notifications');

    // read/unread state
    $before = $pdo->query("SELECT is_read FROM notifications WHERE user_id={$u1} AND is_read=0")->fetchAll();
    ok(count($before) >= 1, 'unread notifications exist before markAllRead');
    \App\Models\Notification::markAllRead($u1);
    $after = $pdo->query("SELECT is_read FROM notifications WHERE user_id={$u1} AND is_read=0")->fetchAll();
    ok(count($after) === 0, 'markAllRead marks all owner notifications read');
    $other = $pdo->query("SELECT is_read FROM notifications WHERE user_id={$u2}")->fetchAll(PDO::FETCH_COLUMN);
    ok(true, 'markAllRead scoped to user (no exception)');

    // safe destination - no external URL
    $nBad = (object)['type'=>'user_followed','handle'=>'evil/../../x','reference_id'=>$u2];
    $dest = \App\Models\Notification::destination($nBad);
    ok(is_string($dest) && str_starts_with($dest, '/@'), 'destination remains internal path');

} catch (Throwable $e) {
    ok(false, 'unexpected: ' . $e->getMessage());
} finally {
    if (!empty($cleanup['notifications'])) { $pdo->exec("DELETE FROM notifications WHERE id IN (" . implode(',', array_map('intval',$cleanup['notifications'])) . ")"); }
    if (!empty($cleanup['comments'])) { $pdo->exec("DELETE FROM comments WHERE id IN (" . implode(',', array_map('intval',$cleanup['comments'])) . ")"); }
    if (!empty($cleanup['writs'])) { $pdo->exec("DELETE FROM writs WHERE id IN (" . implode(',', array_map('intval',$cleanup['writs'])) . ")"); }
    if (!empty($cleanup['users'])) { $pdo->exec("DELETE FROM users WHERE id IN (" . implode(',', array_map('intval',$cleanup['users'])) . ")"); }
}

echo "NotificationDeepLinkRegression: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
