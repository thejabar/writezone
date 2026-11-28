<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH); $dotenv->safeLoad();
$host=$_ENV['DB_HOST']??'127.0.0.1'; $port=(int)($_ENV['DB_PORT']??3307); $user=$_ENV['DB_USERNAME']??''; $pass=$_ENV['DB_PASSWORD']??'';
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db='wz_test_migrator_retry';
$admin->exec("DROP DATABASE IF EXISTS `$db`; CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo=new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$passCount=0;$failCount=0;
function ok($c,$m){global $passCount,$failCount; if($c){$passCount++; echo "[PASS] $m\n";} else {$failCount++; echo "[FAIL] $m\n";}}
$tmp=BASE_PATH.'/database/migrations/2026_11_28_990099_zzz_retry_regression.php';
$cleanup=function() use($tmp,$admin,$db){ if(file_exists($tmp)) @unlink($tmp); try{$admin->exec("DROP DATABASE IF EXISTS `$db`");}catch(Throwable $e){} };
register_shutdown_function($cleanup);
try {
    $m=new Core\Database\Migrator($pdo);
    $m->migrate();
    file_put_contents($tmp, "<?php\nnamespace Database\\Migrations; use PDO;\nfinal class ZzzRetryRegression implements MigrationInterface { public function up(PDO \$pdo): void { \$pdo->exec(\"CREATE TABLE IF NOT EXISTS zz_retry_probe (id INT PRIMARY KEY)\"); throw new \\RuntimeException('boom-retry-regression'); } }\n");
    try{$m->migrate(); ok(false,'first run throws');}catch(Throwable $e){ ok(str_contains($e->getMessage(),'boom-retry-regression'),'first run throws expected error'); }
    $tables=$pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $migs=$pdo->query("SELECT migration FROM migrations")->fetchAll(PDO::FETCH_COLUMN);
    ok(in_array('zz_retry_probe',$tables,true),'DDL auto-commit table exists');
    ok(!in_array('2026_11_28_990099_zzz_retry_regression',$migs,true),'failed migration not recorded');
    try{$m->migrate(); ok(false,'same-process retry throws');}catch(Throwable $e){ ok(str_contains($e->getMessage(),'boom-retry-regression'),'same-process retry throws same error (no class resolution failure)'); }
    $migs2=$pdo->query("SELECT migration FROM migrations")->fetchAll(PDO::FETCH_COLUMN);
    ok(!in_array('2026_11_28_990099_zzz_retry_regression',$migs2,true),'still not recorded after retry');
    $lockRow=$pdo->query("SELECT IS_FREE_LOCK('writezone_migration_lock') AS f")->fetch(PDO::FETCH_ASSOC);
    ok(((int)($lockRow['f']??0)===1),'migration lock released after failure');
} catch(Throwable $e) { ok(false,'unexpected: '.$e->getMessage()); }
finally { $cleanup(); }
echo "MigratorRetryRegression: $passCount passed, $failCount failed\n";
exit($failCount>0?1:0);
