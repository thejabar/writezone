<?php

declare(strict_types=1);

/**
 * WZ-AZ-21 / WP-07: the taxonomy foundation (T-11, decision D-010).
 *
 * The single canonical tag entity: identity (unique name), lazy
 * reconciliation (ensure), lifecycle (active/archived, moderated and
 * audited), discovery rules (archived hidden from discovery, never from
 * content), the browse surface, and the guarantees the package must not
 * break: existing content untouched, extraction unchanged, no new feature
 * switch, no access grant.
 *
 *   TT-00  fixtures sign in (ordinary user, moderator)
 *   TT-01  ensure materialises a tag idempotently; the name is unique
 *   TT-02  over-cap names are skipped, never truncated or stored
 *   TT-03  statusOf: unmaterialised resolves active; materialised resolves its state
 *   TT-04  lifecycle transitions: archive/restore work; invalid transitions refused
 *   TT-05  every executed transition is audited with its actor
 *   TT-06  the browse index lists active tags only, deterministically, bounded
 *   TT-07  suggestions exclude archived tags; unmaterialised stay discoverable
 *   TT-08  an archived tag's page still resolves and lists its content (HTTP)
 *   TT-09  the browse surface is public and navigable (HTTP)
 *   TT-10  the archive route is permissioned: anonymous 401, ordinary 403, moderator acts
 *   TT-11  the restore route restores for a moderator (HTTP)
 *   TT-12  the lifecycle routes enforce CSRF
 *   TT-13  the backfill materialises public content's tags and never drafts/private
 *   TT-14  no new feature switch exists; the nav entry carries none
 *   TT-15  existing tag behaviour intact: page renders content; extraction unchanged
 *   TT-16  knowledge-graph derivation still works through the entity (not gated by it)
 */

$root = dirname(__DIR__);
define('BASE_PATH', $root);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

use App\Models\Hashtag;
use App\Models\Tag;
use App\Models\User;
use App\Models\Writ;
use App\Services\FeatureSwitches;
use App\Services\HashtagService;
use App\Services\KnowledgeGraphService;
use App\Services\Navigation;
use App\Services\TagService;
use Core\Authorization\RbacService;
use Core\Database\Connection;

$pass = 0;
$fail = 0;
$cleanupErrors = 0;
function ok(bool $c, string $m, array $d = []): void
{
    global $pass, $fail;
    if ($c) {
        $pass++;
        echo "[PASS] $m\n";
        return;
    }
    $fail++;
    echo "[FAIL] $m\n";
    foreach ($d as $k => $v) {
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : (string) $v;
        echo "      $k: " . (strlen($v) > 300 ? substr($v, 0, 300) . '...' : $v) . "\n";
    }
}
function cleanupFail(string $m): void
{
    global $cleanupErrors;
    $cleanupErrors++;
    echo "[CLEANUP-FAIL] $m\n";
}

$run = bin2hex(random_bytes(3));
$port = 18128;
$host = '127.0.0.1';
$base = "http://{$host}:{$port}";
$docroot = $root . DIRECTORY_SEPARATOR . 'public_html';
$cmd = [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $docroot, $docroot . DIRECTORY_SEPARATOR . 'index.php'];

$logDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'audit';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$serverErrLog = $logDir . DIRECTORY_SEPARATOR . 'tt-server-err.log';
@unlink($serverErrLog);
$proc = proc_open($cmd, [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', $logDir . DIRECTORY_SEPARATOR . 'tt-server-out.log', 'a'],
    2 => ['file', $serverErrLog, 'a'],
], $pipes, $root);
if (! is_resource($proc)) {
    echo "[FAIL] could not start server\n";
    exit(1);
}

$jarAnon = tempnam(sys_get_temp_dir(), 'wztt_anon_');
$jarUser = tempnam(sys_get_temp_dir(), 'wztt_user_');
$jarMod = tempnam(sys_get_temp_dir(), 'wztt_mod_');

// The aggregate convention: an HTTP suite starts with a fresh limiter
// budget. The login profile is per-IP and earlier suites in the same run
// log in from the same address, so without this the suite's own fixtures
// could be refused by hits a previous suite earned (the topic-search run
// proved it: TS-00 was 429'd by the accumulated budget).
$rlDir = $root . '/storage/cache/rate-limit';
if (is_dir($rlDir)) {
    foreach (glob($rlDir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}

register_shutdown_function(function () use ($proc, $jarAnon, $jarUser, $jarMod, $serverErrLog) {
    global $fail;
    if (is_resource($proc)) {
        @proc_terminate($proc);
        if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
            $s = @proc_get_status($proc);
            if (! empty($s['running'])) {
                @proc_terminate($proc);
            }
        } else {
            @proc_close($proc);
        }
    }
    @unlink($jarAnon);
    @unlink($jarUser);
    @unlink($jarMod);
    if ($fail > 0 && is_file($serverErrLog)) {
        $tail = (string) file_get_contents($serverErrLog);
        if (trim($tail) !== '') {
            echo "--- server stderr (tail 2000 chars) ---\n" . substr($tail, -2000) . "\n";
        }
    }
});

function http_req(string $method, string $url, array $data = [], ?string $jar = null): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($method === 'POST') {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($data);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = $raw === false ? '' : substr($raw, 0, $hsize);
    curl_close($ch);
    $location = null;
    if (preg_match('/^Location:\s*(\S+)/mi', $headers, $m)) {
        $location = trim($m[1]);
    }

    return [
        'code' => $code,
        'body' => $raw === false ? '' : substr($raw, $hsize),
        'location' => $location,
    ];
}

function extract_csrf(string $html): ?string
{
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }

    return null;
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
    if (http_req('GET', $base . '/')['code'] > 0) {
        $ready = true;
        break;
    }
    usleep(250000);
}
ok($ready, 'the taxonomy server started', ['port' => $port]);
if (! $ready) {
    echo "SUMMARY {\"PASS\":$pass,\"FAIL\":1,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
    exit(1);
}

try {
    $pdo = Connection::getInstance();
    $pw = 'TaxonomyPass1!';

    $mkUser = static function (string $tag) use ($run, $pw): int {
        return (int) User::create([
            'username' => "tt{$tag}_" . $run, 'handle' => "tt{$tag}" . $run,
            'email' => "tt{$tag}_{$run}@example.invalid", 'password' => password_hash($pw, PASSWORD_BCRYPT),
        ]);
    };
    $uidAuthor = $mkUser('a');   // content author
    $uidUser = $mkUser('u');     // ordinary signed-in user
    $uidMod = $mkUser('m');      // the moderator
    // The moderator grant follows the journey suite's fixture: role 'moderator'
    // at platform scope grants platform.content.moderate.
    RbacService::assignRole($uidMod, 'moderator', 'platform', 'platform', null, $uidAuthor);

    // ---- TT-00: the fixtures sign in.
    $signIn = static function (string $jar, string $email, string $pw): bool {
        $form = http_req('GET', 'http://127.0.0.1:18128/login', [], $jar);
        $res = http_req('POST', 'http://127.0.0.1:18128/login', [
            '_token' => (string) extract_csrf((string) $form['body']),
            'email' => $email,
            'password' => $pw,
        ], $jar);

        return in_array($res['code'], [302, 303], true);
    };
    ok($signIn($jarUser, "ttu_{$run}@example.invalid", $pw),
        'TT-00a the ordinary user signs in');
    ok($signIn($jarMod, "ttm_{$run}@example.invalid", $pw),
        'TT-00b the moderator signs in');

    // ---- TT-01: ensure materialises idempotently; the name is unique.
    $tagName = 'ttcore' . $run;
    $id1 = TagService::ensure($tagName);
    $id2 = TagService::ensure($tagName);
    ok($id1 !== null && $id1 > 0 && $id1 === $id2,
        'TT-01a ensure materialises a tag and re-ensuring returns the same id',
        ['id1' => $id1, 'id2' => $id2]);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tags WHERE name = :n');
    $stmt->execute([':n' => $tagName]);
    ok((int) $stmt->fetchColumn() === 1, 'TT-01b the canonical name is unique - one row, never two');

    // ---- TT-02: over-cap names are skipped, never truncated.
    $longName = str_repeat('x', TagService::NAME_MAX_LENGTH + 1);
    ok(TagService::ensure($longName) === null,
        'TT-02a an over-cap name is skipped (truncation would merge distinct tags)');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tags WHERE name LIKE :p');
    $stmt->execute([':p' => str_repeat('x', TagService::NAME_MAX_LENGTH) . '%']);
    ok((int) $stmt->fetchColumn() === 0,
        'TT-02b no truncated row was stored for the over-cap name');

    // ---- TT-03: status resolution.
    ok(TagService::statusOf('ttnever' . $run) === 'active',
        'TT-03a an unmaterialised tag resolves active (materialisation never hides content)');
    $discId = TagService::ensure('ttdisc' . $run);
    ok($discId !== null && TagService::statusOf('ttdisc' . $run) === 'active',
        'TT-03b a materialised active tag resolves active');

    // ---- TT-04/TT-05: lifecycle transitions and their audit.
    ok(TagService::archive((int) $discId, $uidMod, 'TT suite fixture') === true,
        'TT-04a archive succeeds for an active tag');
    ok(TagService::statusOf('ttdisc' . $run) === 'archived',
        'TT-04b the tag now resolves archived');
    ok(TagService::archive((int) $discId, $uidMod) === false,
        'TT-04c re-archiving an archived tag is refused');
    ok(TagService::restore((int) $discId, $uidMod, 'TT suite fixture') === true,
        'TT-04d restore succeeds for an archived tag');
    ok(TagService::statusOf('ttdisc' . $run) === 'active',
        'TT-04e the tag is active again');
    ok(TagService::restore((int) $discId, $uidMod) === false,
        'TT-04f restoring an active tag is refused');
    $stmt = $pdo->prepare('SELECT event, actor_id FROM tag_lifecycle_audit WHERE tag_id = :t ORDER BY id');
    $stmt->execute([':t' => $discId]);
    $auditRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    ok(count($auditRows) === 2
        && $auditRows[0]['event'] === TagService::EVENT_ARCHIVED && (int) $auditRows[0]['actor_id'] === $uidMod
        && $auditRows[1]['event'] === TagService::EVENT_RESTORED && (int) $auditRows[1]['actor_id'] === $uidMod,
        'TT-05 both executed transitions are audited with their actor',
        ['rows' => $auditRows]);

    // ---- TT-06: the browse index lists active tags only, deterministically.
    $idxA = TagService::ensure('tta' . $run);
    $idxB = TagService::ensure('ttb' . $run);
    TagService::archive((int) $idxB, $uidMod);
    $active = array_map(static fn (array $r): string => (string) $r['name'], TagService::activeTags());
    ok(in_array('tta' . $run, $active, true) && ! in_array('ttb' . $run, $active, true),
        'TT-06a the index carries active tags and hides archived ones',
        ['active' => array_slice($active, 0, 10)]);
    $sorted = $active;
    sort($sorted);
    ok($active === $sorted, 'TT-06b the index order is deterministic (name ASC)');
    $bounded = TagService::activeTags(5);
    ok(count($bounded) <= 5, 'TT-06c the index is bounded', ['count' => count($bounded)]);

    // ---- TT-07: suggestions exclude archived tags.
    $sugUser = $mkUser('s');
    $sugWrit = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $sugUser,
        'content' => "Suggestions fixture {$run}: #ttsug" . $run . ' and #ttarch' . $run,
        'status' => 'published',
        'visibility' => 'public',
    ]);
    TagService::ensure('ttsug' . $run);
    $archTagId = TagService::ensure('ttarch' . $run);
    TagService::archive((int) $archTagId, $uidMod);
    $suggestions = Hashtag::search('tt');
    ok(in_array('ttsug' . $run, $suggestions, true) && ! in_array('ttarch' . $run, $suggestions, true),
        'TT-07a suggestions carry discoverable tags and drop archived ones',
        ['sample' => array_slice($suggestions, 0, 10)]);
    ok(Hashtag::search('ttnever' . $run) === [],
        'TT-07b an unmaterialised tag with no content is not suggested (existing rule intact)');

    // ---- TT-08: an archived tag's page still resolves and lists its content.
    $archPage = http_req('GET', $base . '/hashtags/ttarch' . $run, [], $jarAnon);
    ok($archPage['code'] === 200 && str_contains((string) $archPage['body'], 'archived'),
        'TT-08a the archived tag page resolves with its notice',
        ['code' => $archPage['code']]);
    ok(str_contains((string) $archPage['body'], 'Suggestions fixture'),
        'TT-08b the archived tag still lists the public content that carries it (D-010 rule)');

    // ---- TT-09: the browse surface is public and navigable.
    $browse = http_req('GET', $base . '/tags', [], $jarAnon);
    ok($browse['code'] === 200 && str_contains((string) $browse['body'], 'Topics'),
        'TT-09a the topic index is a public surface',
        ['code' => $browse['code']]);
    $home = http_req('GET', $base . '/', [], $jarUser);
    ok(str_contains((string) $home['body'], 'href="/tags"'),
        'TT-09b navigation carries the topic index (no dead-end route)');

    // ---- TT-10: the archive route is permissioned.
    $anonArchive = http_req('POST', $base . '/tags/' . $idxA . '/archive', [], $jarAnon);
    ok($anonArchive['code'] === 401, 'TT-10a the archive route refuses an anonymous caller',
        ['code' => $anonArchive['code']]);
    $ordinaryAttempt = http_req('POST', $base . '/tags/' . $idxA . '/archive', [
        '_token' => (string) extract_csrf((string) http_req('GET', $base . '/hashtags/tta' . $run, [], $jarUser)['body']),
    ], $jarUser);
    ok($ordinaryAttempt['code'] === 403, 'TT-10b the archive route refuses an ordinary signed-in user',
        ['code' => $ordinaryAttempt['code']]);
    $tagPage = http_req('GET', $base . '/hashtags/tta' . $run, [], $jarMod);
    $modAttempt = http_req('POST', $base . '/tags/' . $idxA . '/archive', [
        '_token' => (string) extract_csrf((string) $tagPage['body']),
    ], $jarMod);
    ok(in_array($modAttempt['code'], [302, 303], true), 'TT-10c the archive route acts for a moderator',
        ['code' => $modAttempt['code']]);
    ok(TagService::statusOf('tta' . $run) === 'archived',
        'TT-10d the tag is archived after the moderator action');

    // ---- TT-11: the restore route restores.
    $tagPage2 = http_req('GET', $base . '/hashtags/tta' . $run, [], $jarMod);
    $restoreAttempt = http_req('POST', $base . '/tags/' . $idxA . '/restore', [
        '_token' => (string) extract_csrf((string) $tagPage2['body']),
    ], $jarMod);
    ok(in_array($restoreAttempt['code'], [302, 303], true)
        && TagService::statusOf('tta' . $run) === 'active',
        'TT-11 the restore route restores the tag for a moderator',
        ['code' => $restoreAttempt['code']]);

    // ---- TT-12: the lifecycle routes enforce CSRF.
    $noToken = http_req('POST', $base . '/tags/' . $idxA . '/archive', [], $jarMod);
    ok($noToken['code'] === 403, 'TT-12 the archive route refuses a request without a CSRF token',
        ['code' => $noToken['code']]);

    // ---- TT-13: the backfill materialises public content's tags, never drafts.
    // The reconcile command asserts its target through the migration target
    // guard, which fails closed when the environment is undeclared - the
    // subprocess therefore inherits WZ_ENVIRONMENT=test, exactly as an
    // operator's shell would declare it.
    putenv('WZ_ENVIRONMENT=test');
    $bfUser = $mkUser('b');
    $bfPub = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $bfUser,
        'content' => "Backfill fixture {$run}: #ttbfpub" . $run,
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $bfDraft = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $bfUser,
        'content' => "Backfill fixture {$run}: #ttbfdraft" . $run,
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $reconcile = proc_open(
        [PHP_BINARY, $root . '/scripts/tags/reconcile.php'],
        [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $rpipes,
        $root
    );
    $reconOut = '';
    $reconRc = -1;
    if (is_resource($reconcile)) {
        $reconOut = (string) stream_get_contents($rpipes[1]) . (string) stream_get_contents($rpipes[2]);
        $reconRc = proc_close($reconcile);
    }
    ok($reconRc === 0, 'TT-13a the backfill command runs cleanly', ['rc' => $reconRc, 'out' => substr($reconOut, 0, 200)]);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tags WHERE name = :n');
    $stmt->execute([':n' => 'ttbfpub' . $run]);
    $pubRows = (int) $stmt->fetchColumn();
    $stmt->execute([':n' => 'ttbfdraft' . $run]);
    $draftRows = (int) $stmt->fetchColumn();
    ok($pubRows === 1 && $draftRows === 0,
        'TT-13b the backfill materialises the public tag and never the draft/private one',
        ['pub' => $pubRows, 'draft' => $draftRows]);
    // Idempotence: a second run changes nothing.
    $before = (int) $pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn();
    $reconcile2 = proc_open(
        [PHP_BINARY, $root . '/scripts/tags/reconcile.php'],
        [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
        $rpipes2,
        $root
    );
    if (is_resource($reconcile2)) {
        proc_close($reconcile2);
    }
    $after = (int) $pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn();
    ok($before === $after, 'TT-13c the backfill is idempotent', ['before' => $before, 'after' => $after]);

    // ---- TT-14: no new feature switch; the nav entry carries none.
    $switchRefused = false;
    try {
        FeatureSwitches::enabled('taxonomy.enabled');
    } catch (\Throwable $e) {
        $switchRefused = true;
    }
    ok($switchRefused, 'TT-14a no taxonomy switch exists (no new switch without a genuine requirement)');
    $navEntries = Navigation::entries(true);
    $tagsEntry = array_values(array_filter($navEntries, static fn ($e) => ($e['label'] ?? '') === 'Tags'));
    ok(count($tagsEntry) === 1 && ($tagsEntry[0]['switch'] ?? null) === null,
        'TT-14b the nav carries the topic index with no switch (D-010 placement)');

    // ---- TT-15: existing tag behaviour intact.
    $normalPage = http_req('GET', $base . '/hashtags/ttcore' . $run, [], $jarAnon);
    ok($normalPage['code'] === 200 && str_contains((string) $normalPage['body'], '#' . $tagName),
        'TT-15a an ordinary tag page renders as before',
        ['code' => $normalPage['code']]);
    ok(HashtagService::render('#abc') === '<a href="/hashtags/abc">#abc</a>',
        'TT-15b the extraction/rendering contract is unchanged');

    // ---- TT-16: KG derivation still works through the entity (not gated by it).
    $kgA = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $uidAuthor,
        'content' => "KG fixture {$run} alpha: #ttkg" . $run,
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $kgB = (int) Writ::create([
        'public_id' => Writ::generatePublicId(),
        'user_id' => $uidAuthor,
        'content' => "KG fixture {$run} beta: #ttkg" . $run,
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $edges = KnowledgeGraphService::deriveHashtagEdges($kgA);
    ok($edges >= 1, 'TT-16a derivation still produces the shared-hashtag edge', ['edges' => $edges]);
    $related = KnowledgeGraphService::relatedContent('writ', $kgA);
    $found = false;
    foreach ($related as $row) {
        if ((int) ($row['id'] ?? 0) === $kgB) {
            $found = true;
            break;
        }
    }
    ok($found, 'TT-16b the derived edge is visible through the related surface');

    // ---- cleanup.
    try {
        $in = implode(',', array_map('intval', [$uidAuthor, $uidUser, $uidMod, $sugUser, $bfUser]));
        $writIn = implode(',', array_map('intval', [$sugWrit, $bfPub, $bfDraft, $kgA, $kgB]));
        $pdo->exec("DELETE FROM tag_lifecycle_audit WHERE tag_id IN (SELECT id FROM tags WHERE name LIKE 'tt%" . $run . "')");
        $pdo->exec("DELETE FROM tags WHERE name LIKE 'tt%" . $run . "'");
        $pdo->exec("DELETE FROM knowledge_edges WHERE (from_type = 'writ' AND from_id IN ($writIn)) OR (to_type = 'writ' AND to_id IN ($writIn))");
        $pdo->exec("DELETE FROM writs WHERE id IN ($writIn)");
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM user_roles WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM domain_events WHERE actor_id IN ($in) OR recipient_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in)");
    } catch (\Throwable $e) {
        cleanupFail('row cleanup: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    ok(false, 'the suite completed without an unhandled error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    try {
        $pdo2 = \Core\Database\Connection::getInstance();
        $pdo2->exec("DELETE FROM tag_lifecycle_audit WHERE tag_id IN (SELECT id FROM tags WHERE name LIKE 'tt%" . $run . "')");
        $pdo2->exec("DELETE FROM tags WHERE name LIKE 'tt%" . $run . "'");
        $pdo2->exec("DELETE FROM users WHERE email LIKE 'tt%\\_" . $run . "@example.invalid'");
    } catch (\Throwable $e2) {
        cleanupFail('emergency cleanup: ' . $e2->getMessage());
    }
}

echo "SUMMARY {\"PASS\":$pass,\"FAIL\":$fail,\"CLEANUP-ERRORS\":$cleanupErrors}\n";
exit($fail > 0 || $cleanupErrors > 0 ? 1 : 0);