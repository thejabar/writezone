<?php

declare(strict_types=1);

/**
 * WZ-37 Stage 2: Q&A engine tests.
 *
 * Accepted-answer state must be enforced in the backend: only the question's author,
 * never on their own answer, and exactly one.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

use App\Models\User;
use App\Services\QaService;

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

$pass = 0;
$fail = 0;
function record(bool $ok, string $id, string $scenario, array $detail = []): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] $id $scenario\n";
        return;
    }
    $fail++;
    echo "[FAIL] $id $scenario\n";
    foreach ($detail as $k => $v) {
        $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : var_export($v, true);
        echo "      $k: " . (strlen((string) $v) > 400 ? substr((string) $v, 0, 400) . '...' : $v) . "\n";
    }
}

function mk(string $l): int
{
    $h = 'wzq' . $l . bin2hex(random_bytes(3));
    return User::create([
        'username' => $h, 'handle' => $h, 'email' => $h . '@example.invalid',
        'password' => password_hash('x', PASSWORD_BCRYPT),
    ]);
}

try {
    $asker = mk('asker');
    $answerer = mk('answerer');
    $second = mk('second');
    $outsider = mk('out');
    $svc = new QaService();
    $topic = 'wzqa' . bin2hex(random_bytes(3));

    // ---- Q1 a question can be asked ------------------------------------
    $q = $svc->ask($asker, 'How does one ' . $topic . '?', 'the body', null, null, $topic);
    record((int) $q['id'] > 0, 'Q1', 'A question can be asked with a topic');

    // ---- Q2 an answer can be submitted ----------------------------------
    $a1 = $svc->answer((int) $q['id'], $answerer, 'you do it like this');
    record((int) $a1['id'] > 0, 'Q2', 'An answer can be submitted');

    // ---- Q3 the question author can accept ------------------------------
    $accepted = $svc->accept((int) $q['id'], $asker, (int) $a1['id']);
    record((int) $accepted['accepted'] === (int) $a1['id'], 'Q3', 'The question author can accept an answer');

    // ---- Q4 an unauthorised user cannot accept ---------------------------
    $refused = false;
    try {
        $svc->accept((int) $q['id'], $outsider, (int) $a1['id']);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    record($refused, 'Q4', 'A user who is not the question author cannot accept an answer');

    // ---- Q5 an author cannot accept their own answer ---------------------
    $q2 = $svc->ask($asker, 'Another about ' . $topic, 'body', null, null, $topic);
    $selfAnswer = $svc->answer((int) $q2['id'], $asker, 'my own answer');
    $selfRefused = false;
    try {
        $svc->accept((int) $q2['id'], $asker, (int) $selfAnswer['id']);
    } catch (RuntimeException $e) {
        $selfRefused = true;
    }
    record($selfRefused, 'Q5', 'The question author cannot accept their own answer');

    // ---- Q6 accepting a second answer replaces the first ------------------
    $a2 = $svc->answer((int) $q['id'], $second, 'a better answer');
    $svc->accept((int) $q['id'], $asker, (int) $a2['id']);
    $answers = $svc->answers((int) $q['id'], $asker);
    $qAfter = $svc->findVisible((int) $q['id'], $asker);
    record((int) $qAfter['accepted_answer_id'] === (int) $a2['id']
        && count($answers) === 2, 'Q6', 'Accepting a new answer replaces the previously accepted one',
        ['accepted' => $qAfter['accepted_answer_id']]);

    // ---- Q7 answers are listed in order ------------------------------------
    record(count($answers) === 2 && (int) $answers[0]['id'] < (int) $answers[1]['id'],
        'Q7', 'Answers are listed chronologically', ['count' => count($answers)]);

    // ---- Q8 an empty answer is refused -------------------------------------
    $emptyRefused = false;
    try {
        $svc->answer((int) $q['id'], $second, '  ');
    } catch (RuntimeException $e) {
        $emptyRefused = true;
    }
    record($emptyRefused, 'Q8', 'An empty answer is refused');

    // ---- Q9 a following user is tracked --------------------------------------
    $svc->follow((int) $q['id'], $outsider);
    $svc->follow((int) $q['id'], $outsider); // idempotent
    $pdo = \Core\Database\Connection::getInstance();
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM question_followers WHERE question_id = :q AND user_id = :u');
    $cnt->execute([':q' => (int) $q['id'], ':u' => $outsider]);
    record((int) $cnt->fetchColumn() === 1, 'Q9', 'Following a question is idempotent');

    // ---- Q10 unanswered questions surface ----------------------------------
    $q3 = $svc->ask($asker, 'Unanswered about ' . $topic, 'nobody has answered', null, null, $topic);
    $open = $svc->unanswered($outsider);
    $ids = array_map(static fn ($r) => (int) $r['id'], $open);
    record(in_array((int) $q3['id'], $ids, true) && !in_array((int) $q['id'], $ids, true),
        'Q10', 'Unanswered questions are surfaced and answered ones are not');

    // ---- Q11 questions are discoverable by topic -----------------------------
    $byTopic = $svc->listVisible($outsider, $topic, null);
    record(count($byTopic) === 3, 'Q11', 'Questions are discoverable by topic and others are excluded', ['count' => count($byTopic)]);

    // ---- Q12 a nonexistent answer cannot be accepted --------------------------
    $badRefused = false;
    try {
        $svc->accept((int) $q['id'], $asker, 999999);
    } catch (RuntimeException $e) {
        $badRefused = true;
    }
    record($badRefused, 'Q12', 'Accepting a nonexistent answer is refused');
} catch (Throwable $e) {
    record(false, 'Q-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);