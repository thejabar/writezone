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
use App\Services\ModerationService;
use App\Services\QaService;
use App\Services\ReportingService;
use Core\Database\Connection;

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

    // ---- Q13-Q17 question editing (WZ-AZ-08 / T-16) ------------------------------------
    // The edit routes existed since WZ-37 with no method behind them;
    // QaService::update is the method they point at. These assertions pin its
    // rules: the author only, open questions only, non-empty, and a restricted
    // question is not editable by its author (T-01's convention applied to the
    // write path - the remediation route is a moderator's audited restore).

    $pdo = Connection::getInstance();
    $titleOf = static function (int $qid) use ($pdo): string {
        $stmt = $pdo->prepare('SELECT title FROM questions WHERE id = :i');
        $stmt->execute([':i' => $qid]);
        return (string) $stmt->fetchColumn();
    };

    // Q13: the author edits an open question; the edit is trimmed and persisted.
    $openQ = $svc->ask($asker, 'Editable question ' . $topic, 'original body', null, null, $topic);
    $upd = $svc->update((int) $openQ['id'], $asker, '  Edited title  ', '  edited body  ');
    $stored = $pdo->prepare('SELECT title, body FROM questions WHERE id = :i');
    $stored->execute([':i' => (int) $openQ['id']]);
    $storedRow = $stored->fetch(\PDO::FETCH_ASSOC) ?: [];
    record(
        $upd['title'] === 'Edited title'
        && ($storedRow['title'] ?? '') === 'Edited title'
        && ($storedRow['body'] ?? '') === 'edited body',
        'Q13', 'The author edits an open question; the edit is trimmed and persisted',
        ['stored' => $storedRow]
    );

    // Q14: a stranger cannot edit, and the content is unchanged. The question
    // is public, so the refusal confirms nothing the question page does not.
    $strangerRefused = false;
    try {
        $svc->update((int) $openQ['id'], $outsider, 'hijacked', 'hijacked');
    } catch (RuntimeException $e) {
        $strangerRefused = true;
    }
    record(
        $strangerRefused && $titleOf((int) $openQ['id']) === 'Edited title',
        'Q14', 'A stranger cannot edit the question and the content is unchanged',
        ['title_now' => $titleOf((int) $openQ['id'])]
    );

    // Q15: an empty title or body is refused, and nothing changes.
    $emptyRefused = false;
    try {
        $svc->update((int) $openQ['id'], $asker, '   ', 'x');
    } catch (RuntimeException $e) {
        $emptyRefused = true;
    }
    record(
        $emptyRefused && $titleOf((int) $openQ['id']) === 'Edited title',
        'Q15', 'An empty title or body is refused for editing and nothing changes',
        ['title_now' => $titleOf((int) $openQ['id'])]
    );

    // Q16: a closed question is settled and cannot be rewritten. $q was closed
    // by the accepted answer above (Q3-Q6), so the status guard is exercised.
    $closedRefused = false;
    try {
        $svc->update((int) $q['id'], $asker, 'revised', 'revised');
    } catch (RuntimeException $e) {
        $closedRefused = true;
    }
    record($closedRefused, 'Q16', 'A closed question cannot be edited');

    // Q17: a restricted question is not editable by its author. The restriction
    // hides it from everyone (R11's convention), so findVisible returns null
    // and the edit is refused before any authorship question arises.
    $restrictedQ = $svc->ask($asker, 'Restricted question ' . $topic, 'body', null, null, $topic);
    $moderator = mk('mod');
    ReportingService::report('question', (int) $restrictedQ['id'], $outsider, ReportingService::SPAM);
    ModerationService::restrict('question', (int) $restrictedQ['id'], $moderator, 'Spam under current policy');
    $restrictedRefused = false;
    try {
        $svc->update((int) $restrictedQ['id'], $asker, 'sneaky', 'sneaky');
    } catch (RuntimeException $e) {
        $restrictedRefused = true;
    }
    record(
        $restrictedRefused,
        'Q17', 'A restricted question is not editable by its author (T-01 convention on the write path)'
    );
} catch (Throwable $e) {
    record(false, 'Q-EXCEPTION', 'Harness exception: ' . $e->getMessage(), [
        'exception' => $e::class, 'message' => $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
}

$summary = ['PASS' => $pass, 'FAIL' => $fail, 'BLOCKED' => 0, 'INCONCLUSIVE' => 0];
echo 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($fail > 0 ? 1 : 0);