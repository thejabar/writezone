<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root); $dotenv->safeLoad();

use App\Models\User;
use Core\Database\Connection;

$pass = 0;
$fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "[PASS] $m\n"; } else { $fail++; echo "[FAIL] $m\n"; } }

$pdo = Connection::getInstance();
$sfx = bin2hex(random_bytes(4));
$username = "usexp_{$sfx}";
$handle = "usexp_{$sfx}";
$email = "usexp_{$sfx}@example.invalid";
$passwordPlain = 'SecretPass!123';
$passwordHash = password_hash($passwordPlain, PASSWORD_DEFAULT);

$stmt = $pdo->prepare("INSERT INTO users (username, handle, email, password, display_name) VALUES (:u,:h,:e,:p,:d)");
$stmt->execute(['u' => $username, 'h' => $handle, 'e' => $email, 'p' => $passwordHash, 'd' => 'User Exposure']);
$userId = (int) $pdo->lastInsertId();

try {
    $results = User::search('usexp_' . $sfx);
    ok(count($results) >= 1, 'search returns inserted user');
    $row = $results[0];
    ok(!isset($row->password), 'search result does not expose password');
    ok(!property_exists($row, 'password'), 'search result has no password property');
    ok(!isset($row->email), 'search result does not expose email');
    ok(isset($row->handle) && $row->handle === $handle, 'search result includes handle');
    ok(isset($row->username) && $row->username === $username, 'search result includes username');

    $byId = User::find($userId);
    ok($byId !== null, 'find returns user');
    ok(!isset($byId->password), 'find does not expose password');
    ok(!isset($byId->email), 'find does not expose email');

    $byHandle = User::where('handle', $handle);
    ok($byHandle !== null, 'where returns user');
    ok(!isset($byHandle->password), 'where does not expose password');
    ok(!isset($byHandle->email), 'where does not expose email');

    $auth = User::whereForAuth('email', $email);
    ok($auth !== null, 'whereForAuth returns user for auth');
    ok(isset($auth->password) && password_verify($passwordPlain, $auth->password), 'whereForAuth includes password for verification');

    // Ensure no result leaks hash in serialized/json form
    $json = json_encode($results);
    ok(is_string($json) && strpos($json, $passwordHash) === false, 'search JSON does not contain password hash');
    ok(is_string($json) && strpos($json, $email) === false, 'search JSON does not contain email');

} finally {
    $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $userId]);
}

echo "UserSearchExposureRegression: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
