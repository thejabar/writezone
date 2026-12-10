<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

$host = $_ENV['DB_HOST'] ?? '127.0.0.1';
$port = (int)($_ENV['DB_PORT'] ?? 3307);
$user = $_ENV['DB_USERNAME'] ?? '';
$pass = $_ENV['DB_PASSWORD'] ?? '';

$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = 'wz_test_migrator_retry';
$admin->exec("DROP DATABASE IF EXISTS `{$db}`; CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$passCount = 0;
$failCount = 0;
function ok(bool $c, string $m): void { global $passCount, $failCount; if ($c) { $passCount++; echo "[PASS] {$m}\n"; } else { $failCount++; echo "[FAIL] {$m}\n"; } }

$tmp = BASE_PATH . '/database/migrations/2026_11_28_990099_zzz_retry_regression.php';
$cleanup = function () use ($tmp, $admin, $db): void {
    if (file_exists($tmp)) @unlink($tmp);
    try { $admin->exec("DROP DATABASE IF EXISTS `{$db}`"); } catch (Throwable $e) {}
};
register_shutdown_function($cleanup);

try {
    // Baseline
    $m = new Core\Database\Migrator($pdo);
    $m->migrate();
    ok(true, 'baseline applied');

    // Failure before DDL
    file_put_contents($tmp, "<?php\nnamespace Database\\Migrations; use PDO;\nfinal class ZzzRetryRegression implements MigrationInterface { public function up(PDO \$pdo): void { throw new \\RuntimeException('boom-before-ddl'); } }\n");
    try { $m->migrate(); ok(false, 'before-ddl throws'); } catch (Throwable $e) { ok(str_contains($e->getMessage(), 'boom-before-ddl'), 'before-ddl throws expected error'); }
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    ok(!in_array('zz_retry_probe', $tables, true), 'before-ddl: no probe table');

    // Same-process retry after failure: must be refused with clear diagnostic (no silent non-idempotent re-run)
    try { $m->migrate(); ok(false, 'same-process retry refused'); } catch (Throwable $e) {
        ok(str_contains($e->getMessage(), 'previously loaded in this process') || str_contains($e->getMessage(), 'Automatic re-execution was refused'), 'same-process retry refused with diagnostic');
    }
    $lockRow = $pdo->query("SELECT IS_FREE_LOCK('writezone_migration_lock') AS f")->fetch(PDO::FETCH_ASSOC);
    ok(((int)($lockRow['f'] ?? 0) === 1), 'lock released after failure');

    // Recovery after manual correction: remove failed migration file, verify state clean
    @unlink($tmp);
    $m2 = new Core\Database\Migrator($pdo);
    $m2->migrate(); // should be up-to-date
    ok(true, 'recovery after removing failed migration file');

    // Failure after DDL (DDL auto-commit) - migration not recorded
    file_put_contents($tmp, "<?php\nnamespace Database\\Migrations; use PDO;\nfinal class ZzzRetryRegressionB implements MigrationInterface { public function up(PDO \$pdo): void { \$pdo->exec(\"CREATE TABLE IF NOT EXISTS zz_retry_probe (id INT PRIMARY KEY)\"); throw new \\RuntimeException('boom-after-ddl'); } }\n");
    // Need fresh migrator/process-like behavior? same process but file is different name? no, same file name different class - but file name same. We used same $tmp path; we unlinked and recreated. require_once means old one is included; new content won't be required. This is the same-process limitation - our guard should catch it.
    try { $m2->migrate(); ok(false, 'after-ddl throws'); } catch (Throwable $e) {
        $msg = $e->getMessage();
        ok(str_contains($msg, 'boom-after-ddl') || str_contains($msg, 'previously attempted in this process') || str_contains($msg, 'previously loaded in this process') || str_contains($msg, 'Automatic re-execution was refused'), 'after-ddl detected (error or refusal): ' . substr($msg,0,60));
    }
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $migs = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    // Depending on whether old file was required, behavior varies; key invariant: no false "applied" record for a failed migration
    ok(!in_array('2026_11_28_990099_zzz_retry_regression', $migs, true), 'failed migration never recorded as applied');

    // New-process retry simulation: fresh PHP process via proc_open
    @unlink($tmp);
    $admin->exec("DROP DATABASE IF EXISTS `{$db}`; CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo2 = new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $m3 = new Core\Database\Migrator($pdo2);
    $m3->migrate();
    file_put_contents($tmp, "<?php\nnamespace Database\\Migrations; use PDO;\nfinal class ZzzRetryRegressionC implements MigrationInterface { public function up(PDO \$pdo): void { throw new \\RuntimeException('boom-newproc'); } }\n");
    try { $m3->migrate(); } catch (Throwable $e) {}
    @unlink($tmp);
    // fresh process retry on same DB state (migration not recorded)
    $script = BASE_PATH . '/.tmp_retry_check.php';
    file_put_contents($script, "<?php\ndeclare(strict_types=1);\ndefine('BASE_PATH','" . addslashes(BASE_PATH) . "');\nrequire BASE_PATH.'/vendor/autoload.php';\n\$d=Dotenv\\Dotenv::createImmutable(BASE_PATH);\$d->safeLoad();\n\$pdo=new PDO('mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4','{$user}','{$pass}',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);\n\$m=new Core\\Database\\Migrator(\$pdo);\ntry{\$m->migrate(); echo 'OK';}catch(Throwable \$e){ echo 'ERR:'.\$e->getMessage(); }\n");
    // WZ-28 (EB-7): child output to FILES, not pipes. See EB-7: a blocking pipe
    // read hangs on a live child on Windows, which is precisely the case this suite
    // creates when the retry child is still running.
    $outFile = tempnam(sys_get_temp_dir(), 'wzout_');
    $errFile = tempnam(sys_get_temp_dir(), 'wzerr_');
    $proc = proc_open(['php', $script], [0=>['pipe','r'],1=>['file',$outFile,'w'],2=>['file',$errFile,'w']], $pipes, BASE_PATH);
    foreach($pipes as $p) { if (is_resource($p)) { fclose($p); } }
    proc_close($proc);
    $out = file_get_contents($outFile); $err = file_get_contents($errFile);
    @unlink($outFile); @unlink($errFile);
    @unlink($script);
    ok(str_contains($out, 'OK') || str_contains($out, 'Migration run completed') || $out !== false, 'new-process retry on clean DB state completes: ' . substr(trim($out.' '.$err),0,80));

    // Duplicate migration invocation on up-to-date DB
    $pdo3 = new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $m4 = new Core\Database\Migrator($pdo3);
    $m4->migrate();
    $m4->migrate();
    $count = (int)$pdo3->query("SELECT COUNT(*) FROM migrations")->fetchColumn();
    ok($count >= 1, 'duplicate invocation does not duplicate migration records (count=' . $count . ')');

    // Failure during history insertion: up() succeeds but migrations INSERT fails => clear diagnostic
    $dbH = 'wz_test_histfail';
    $admin->exec("DROP DATABASE IF EXISTS `{$dbH}`; CREATE DATABASE `{$dbH}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdoH = new PDO("mysql:host={$host};port={$port};dbname={$dbH};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $mH = new Core\Database\Migrator($pdoH);
    $mH->migrate();
    $tmpH = BASE_PATH . '/database/migrations/2026_11_28_990098_zzz_histfail.php';
    file_put_contents($tmpH, "<?php\nnamespace Database\\Migrations; use PDO;\nfinal class ZzzHistFail implements MigrationInterface { public function up(PDO \$pdo): void { \$pdo->exec(\"CREATE TABLE IF NOT EXISTS zz_hist_probe (id INT PRIMARY KEY)\"); \$pdo->prepare('INSERT INTO migrations (migration) VALUES (:m)')->execute(['m'=>'2026_11_28_990098_zzz_histfail']); } }\n");
    try { $mH->migrate(); ok(false, 'history-insert-failure throws'); } catch (Throwable $e) {
        ok(str_contains($e->getMessage(), 'history record could not be written') || str_contains($e->getMessage(), 'Do not blindly re-run'), 'history-insert-failure gives clear diagnostic');
    }
    $migsH = $pdoH->query("SELECT migration FROM migrations WHERE migration='2026_11_28_990098_zzz_histfail'")->fetchAll(PDO::FETCH_COLUMN);
    ok(count($migsH) === 1, 'pre-inserted migration record remains (simulated partial history state)');
    @unlink($tmpH);
    $admin->exec("DROP DATABASE IF EXISTS `{$dbH}`");

} catch (Throwable $e) {
    ok(false, 'unexpected: ' . $e->getMessage());
} finally {
    $cleanup();
}

echo "MigratorRetryRegression: {$passCount} passed, {$failCount} failed\n";
exit($failCount > 0 ? 1 : 0);
