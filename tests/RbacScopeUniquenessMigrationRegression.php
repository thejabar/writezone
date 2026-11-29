<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

$pass=0;$fail=0;$knownGaps=0;$blocked=0;$cleanupErrors=0;
function ok(bool $c,string $m): void { global $pass,$fail; if($c){$pass++;echo "[PASS] $m\n";} else {$fail++;echo "[FAIL] $m\n";} }
function knownGap(string $m): void { global $knownGaps; $knownGaps++; echo "[KNOWN-GAP] $m\n"; }
function blocked(string $m): void { global $blocked; $blocked++; echo "[BLOCKED] $m\n"; }
function cleanupFail(string $m): void { global $cleanupErrors; $cleanupErrors++; echo "[CLEANUP-FAIL] $m\n"; }

$host=$_ENV['DB_HOST']??'127.0.0.1'; $port=(int)($_ENV['DB_PORT']??3307);
$user=$_ENV['DB_USERNAME']??''; $pw=$_ENV['DB_PASSWORD']??'';
$adminDb = $_ENV['DB_DATABASE'] ?? '';
$tmpDb = 'wz_test_rbac_scope_' . substr(bin2hex(random_bytes(3)),0,6);

try {
    $admin = new PDO("mysql:host={$host};port={$port};dbname={$adminDb};charset=utf8mb4", $user, $pw, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $admin->exec("CREATE DATABASE `{$tmpDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$tmpDb};charset=utf8mb4", $user, $pw, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);

    // Minimal schema needed
    $pdo->exec("CREATE TABLE users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(50) NOT NULL, handle VARCHAR(50) NOT NULL, email VARCHAR(255) NOT NULL, password VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE roles (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(64) NOT NULL, name VARCHAR(100) NOT NULL, scope ENUM('platform','organization') NOT NULL DEFAULT 'platform', description VARCHAR(255) NULL, UNIQUE KEY uniq_roles_slug_scope (slug,scope)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE user_roles (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, role_id BIGINT UNSIGNED NOT NULL, scope_type ENUM('platform','organization','department') NOT NULL DEFAULT 'platform', scope_id BIGINT UNSIGNED NULL, granted_by BIGINT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_user_role_scope (user_id,role_id,scope_type,scope_id), KEY idx_user_roles_user (user_id), KEY idx_user_roles_scope (scope_type,scope_id), KEY fk_user_roles_role (role_id), CONSTRAINT fk_ur_u FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_ur_r FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO users (username,handle,email,password) VALUES ('u1','u1','u1@example.invalid','x'),('u2','u2','u2@example.invalid','x')");
    $pdo->exec("INSERT INTO roles (slug,name,scope) VALUES ('administrator','Administrator','platform'),('organisation_administrator','Organisation Administrator','organization')");

    require_once $root . '/database/migrations/MigrationInterface.php';
    require_once $root . '/database/migrations/2026_11_29_000001_rbac_scope_uniqueness.php';
    $mig = new Database\Migrations\RbacScopeUniqueness();

    // Pre-migration: create duplicate NULL-scope rows by dropping unique temporarily to simulate legacy dirty data
    $pdo->exec("ALTER TABLE user_roles DROP INDEX uniq_user_role_scope");
    $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (1,1,'platform',NULL),(1,1,'platform',NULL)");
    $pdo->exec("ALTER TABLE user_roles ADD UNIQUE KEY uniq_user_role_scope (user_id,role_id,scope_type,scope_id)"); // will fail on dup in MySQL? no, adding unique with dup data fails
} catch (Throwable $e) {
    // If setup failed at unique-add due to dup, recreate without unique for the test
}
try {
    // Rebuild cleanly for duplicate-detection test
    $pdo->exec("DROP TABLE IF EXISTS user_roles");
    $pdo->exec("CREATE TABLE user_roles (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, role_id BIGINT UNSIGNED NOT NULL, scope_type ENUM('platform','organization','department') NOT NULL DEFAULT 'platform', scope_id BIGINT UNSIGNED NULL, granted_by BIGINT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_user_roles_user (user_id), KEY idx_user_roles_scope (scope_type,scope_id), KEY fk_user_roles_role (role_id), CONSTRAINT fk_ur_u2 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_ur_r2 FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (1,1,'platform',NULL),(1,1,'platform',NULL)");
    $aborted = false;
    try { $mig->up($pdo); } catch (Throwable $e) { $aborted = true; }
    ok($aborted, 'migration aborts when duplicate NULL-scope rows exist');

    // Clean DB for successful migration
    $pdo->exec("DELETE FROM user_roles");
    $pdo->exec("ALTER TABLE user_roles ADD UNIQUE KEY uniq_user_role_scope (user_id,role_id,scope_type,scope_id)");
    $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (1,1,'platform',NULL),(1,2,'organization',10)");
    $mig2 = new Database\Migrations\RbacScopeUniqueness();
    $mig2->up($pdo);
    ok(true, 'migration applies on clean data');

    $cols = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='user_roles' AND COLUMN_NAME='scope_id_key'")->fetchColumn();
    ok((int)$cols>0, 'scope_id_key column exists');
    $idx = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='user_roles' AND INDEX_NAME='uniq_user_role_scope_key'")->fetchColumn();
    ok((int)$idx>0, 'uniq_user_role_scope_key exists');
    $old = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='user_roles' AND INDEX_NAME='uniq_user_role_scope'")->fetchColumn();
    ok((int)$old===0, 'old uniq_user_role_scope removed');

    // Existing valid data preserved
    $count = (int)$pdo->query("SELECT COUNT(*) FROM user_roles")->fetchColumn();
    ok($count===2, 'existing valid rows preserved');

    // DB enforcement
    $rejectedNull = false;
    try { $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (1,1,'platform',NULL)"); } catch(Throwable $e){ $rejectedNull=true; }
    ok($rejectedNull, 'duplicate NULL-scope insert rejected after migration');
    $rejectedScoped = false;
    try { $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (1,2,'organization',10)"); } catch(Throwable $e){ $rejectedScoped=true; }
    ok($rejectedScoped, 'duplicate scoped insert rejected after migration');
    $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (1,2,'organization',11)");
    ok(true, 'distinct scoped insert allowed after migration');

    // CHECK constraint presence and scope_id=0 rejection (SEC-01 finding coverage)
    $chk = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$tmpDb}' AND TABLE_NAME='user_roles' AND CONSTRAINT_NAME='chk_user_roles_scope_id_positive'")->fetchColumn();
    ok((int)$chk>0, 'chk_user_roles_scope_id_positive exists');
    $rejectedZero = false;
    try { $pdo->exec("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (2,2,'organization',0)"); } catch (Throwable $e) { $rejectedZero = true; }
    ok($rejectedZero, 'scope_id=0 rejected after migration');

    // Idempotent re-run
    $mig3 = new Database\Migrations\RbacScopeUniqueness();
    $mig3->up($pdo);
    ok(true, 'migration is idempotent on already-migrated schema');

} catch (Throwable $e) {
    ok(false, 'Unexpected: '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine());
} finally {
    try { $admin->exec("DROP DATABASE IF EXISTS `{$tmpDb}`"); } catch (Throwable $e) { cleanupFail($e->getMessage()); }
}

$total=$pass+$fail;
$clean=($fail===0 && $knownGaps===0 && $blocked===0 && $cleanupErrors===0);
echo "RbacScopeUniquenessMigrationRegression: {$pass} passed, {$fail} failed, {$knownGaps} known-gaps, {$blocked} blocked, {$cleanupErrors} cleanup-errors ({$total} assertions)\n";
exit($clean ? 0 : ($fail>0||$cleanupErrors>0 ? 1 : 2));
