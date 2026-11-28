<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

function ok(bool $c, string $m): void { if (!$c) { throw new RuntimeException("FAIL: {$m}"); } echo "PASS: {$m}\n"; }

$routes = file_get_contents($root . '/routes/web.php');
ok(is_string($routes) && str_contains($routes, "->post('/notifications/read'"), 'POST /notifications/read route exists');
ok(str_contains($routes, "auth','ratelimit','csrf") && str_contains($routes, "/notifications/read"), 'notifications read route protected by auth+ratelimit+csrf');

$controller = file_get_contents($root . '/app/Controllers/NotificationController.php');
ok(is_string($controller) && substr_count($controller, 'markAllRead') === 1, 'markAllRead only in markRead action');
ok(str_contains((string)$controller, 'function markRead'), 'markRead action exists');
$idxPos = strpos((string)$controller, 'function index');
$markPos = strpos((string)$controller, 'function markRead');
ok($idxPos !== false && $markPos !== false && !str_contains(substr((string)$controller, $idxPos, $markPos - $idxPos), 'markAllRead'), 'index does not call markAllRead');

$host=$_ENV['DB_HOST']??'127.0.0.1'; $port=(int)($_ENV['DB_PORT']??3307);
$db=$_ENV['DB_DATABASE']??''; $user=$_ENV['DB_USERNAME']??''; $pass=$_ENV['DB_PASSWORD']??'';
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$suffix = bin2hex(random_bytes(3));
$email = "notif_{$suffix}@example.invalid";
$username = "notif_{$suffix}";
$pdo->prepare("INSERT INTO users (username, handle, email, password) VALUES (:u,:h,:e,:p)")->execute(['u'=>$username,'h'=>$username,'e'=>$email,'p'=>password_hash('x',PASSWORD_DEFAULT)]);
$uid = (int)$pdo->lastInsertId();
try {
    $pdo->prepare("INSERT INTO notifications (user_id, actor_id, type, is_read) VALUES (:u, :u, 'user_followed', 0)")->execute(['u'=>$uid]);
    \App\Models\Notification::forUser($uid);
    $after = $pdo->query("SELECT is_read FROM notifications WHERE user_id={$uid}")->fetchColumn();
    ok((int)$after === 0, 'fetching notifications does not mark them read');
    \App\Models\Notification::markAllRead($uid);
    $after2 = $pdo->query("SELECT is_read FROM notifications WHERE user_id={$uid}")->fetchColumn();
    ok((int)$after2 === 1, 'markAllRead marks notifications read');
} finally {
    $pdo->prepare("DELETE FROM notifications WHERE user_id=:u")->execute(['u'=>$uid]);
    $pdo->prepare("DELETE FROM users WHERE id=:u")->execute(['u'=>$uid]);
}

echo "NotificationHttpSemantics: PASS\n";
