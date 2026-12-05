<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

use Core\Database\QueryBuilder;

function check_qb(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "[FAIL] {$message}" . PHP_EOL);
        exit(1);
    }
    echo "[PASS] {$message}" . PHP_EOL;
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, name TEXT)');
$pdo->exec("INSERT INTO users (email,name) VALUES ('a@example.com','A')");

$qb = new QueryBuilder($pdo, 'users');

try {
    $qb->where('email; DROP TABLE users; --', 'x');
    check_qb(false, 'Malicious column identifier must be rejected');
} catch (InvalidArgumentException $e) {
    check_qb(true, 'Malicious column identifier rejected');
}

try {
    $qb->whereAll('name OR 1=1', 'x');
    check_qb(false, 'Invalid whereAll column must be rejected');
} catch (InvalidArgumentException $e) {
    check_qb(true, 'Invalid whereAll column rejected');
}

try {
    $qb->create(['email' => 'b@example.com', 'bad-column' => 'x']);
    check_qb(false, 'Invalid create key must be rejected');
} catch (InvalidArgumentException $e) {
    check_qb(true, 'Invalid create key rejected');
}

try {
    $qb->update(1, ['name = "hacked" --' => 'x']);
    check_qb(false, 'Invalid update key must be rejected');
} catch (InvalidArgumentException $e) {
    check_qb(true, 'Invalid update key rejected');
}

$row = $qb->where('email', 'a@example.com');
check_qb(is_object($row) && $row->email === 'a@example.com', 'Valid where query still works');

echo "QueryBuilderIdentifierRegression: PASS (5/5)" . PHP_EOL;
