<?php
/**
 * WZ-AZ-16 / WP-03: the unified search results page.
 *
 * Every domain the authoritative search service supports is rendered with a
 * clear attribution (creator, writ, discussion, question, answer, community,
 * topic), a type filter that narrows the search, and an empty state per
 * domain. Every result links to an authorised destination - the same routes
 * the rest of the application uses, which re-check access on their own.
 * WZ-AZ-22 / WP-08: the topic domain renders the canonical entity's results
 * (archived topics never appear); the domain key stays 'hashtags' by
 * contract.
 *
 * @var string $query
 * @var array<string, array<int, array<string, mixed>>> $results
 * @var string[] $domains
 */
use App\Services\MentionService;
?>
<h1>
    <i class="fa-solid fa-magnifying-glass"></i>
    Search
</h1>
<form
    method="GET"
    action="/search"
>
    <label for="search-q">
        Search the Knowledge Network
    </label>
    <input
        type="search"
        id="search-q"
        name="q"
        value="<?= htmlspecialchars($query) ?>"
        placeholder="Search writs, questions, answers, discussions, creators, communities and topics..."
        autocomplete="off"
    >
    <label for="search-type">
        Type
    </label>
    <select id="search-type" name="type">
        <option value="all">
            All types
        </option>
        <?php
        $labels = [
            'writs'        => 'Writs',
            'questions'    => 'Questions',
            'answers'      => 'Answers',
            'discussions'  => 'Discussions',
            'users'        => 'Creators',
            'communities'  => 'Communities',
            // WZ-AZ-22 / WP-08: the domain key stays 'hashtags' (contract);
            // the results it returns are topics from the canonical entity.
            'hashtags'     => 'Topics',
        ];
        foreach ($labels as $value => $label):
            $selected = in_array($value, $domains, true) && count($domains) < 7 ? 'selected' : '';
            ?>
            <option value="<?= htmlspecialchars($value) ?>" <?= $selected ?>>
                <?= htmlspecialchars($label) ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button type="submit">
        Search
    </button>
</form>
<?php if ($query !== ''): ?>
<hr>
<p>
    Results for &ldquo;<?= htmlspecialchars($query) ?>&rdquo;
</p>

<?php if (in_array('users', $domains, true)): ?>
<h2>
    Creators
</h2>
<?php if (empty($results['users'])): ?>
    <p>No creators found.</p>
<?php else: ?>
    <?php foreach ($results['users'] as $user): ?>
        <article class="card">
            <a href="/@<?= htmlspecialchars((string) $user['handle']) ?>">
                <strong>
                    @<?= htmlspecialchars((string) $user['handle']) ?>
                </strong>
            </a>
            <br>
            <?= htmlspecialchars((string) $user['username']) ?>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (in_array('writs', $domains, true)): ?>
<hr>
<h2>
    Writs
</h2>
<?php if (empty($results['writs'])): ?>
    <p>No writs found.</p>
<?php else: ?>
    <?php foreach ($results['writs'] as $writ): ?>
        <article class="writ-card">
            <div class="writ-header">
                <a
                    class="writ-author"
                    href="/@<?= htmlspecialchars((string) $writ['handle']) ?>"
                >
                    @<?= htmlspecialchars((string) $writ['handle']) ?>
                </a>
                <span class="writ-meta">
                    <?= htmlspecialchars((string) $writ['created_at']) ?>
                </span>
            </div>
            <div class="writ-content">
                <?= MentionService::render(
                    (string) $writ['content']
                ) ?>
            </div>
            <div class="writ-actions">
                <a href="/writs/<?= htmlspecialchars((string) $writ['public_id']) ?>">
                    View
                </a>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (in_array('questions', $domains, true)): ?>
<hr>
<h2>
    Questions
</h2>
<?php if (empty($results['questions'])): ?>
    <p>No questions found.</p>
<?php else: ?>
    <?php foreach ($results['questions'] as $question): ?>
        <article class="card">
            <a href="/questions/<?= (int) $question['id'] ?>">
                <strong>
                    <?= htmlspecialchars((string) $question['title']) ?>
                </strong>
            </a>
            <br>
            by
            <a href="/@<?= htmlspecialchars((string) $question['handle']) ?>">
                @<?= htmlspecialchars((string) $question['handle']) ?>
            </a>
            <span>
                <?= htmlspecialchars((string) $question['created_at']) ?>
            </span>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (in_array('answers', $domains, true)): ?>
<hr>
<h2>
    Answers
</h2>
<?php if (empty($results['answers'])): ?>
    <p>No answers found.</p>
<?php else: ?>
    <?php foreach ($results['answers'] as $answer): ?>
        <article class="card">
            <a href="/questions/<?= (int) $answer['question_id'] ?>">
                <?= htmlspecialchars((string) mb_substr((string) $answer['body'], 0, 160)) ?><?= mb_strlen((string) $answer['body']) > 160 ? '...' : '' ?>
            </a>
            <br>
            <span>
                on &ldquo;<?= htmlspecialchars((string) $answer['question_title']) ?>&rdquo;
                by
                <a href="/@<?= htmlspecialchars((string) $answer['handle']) ?>">
                    @<?= htmlspecialchars((string) $answer['handle']) ?>
                </a>
            </span>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (in_array('discussions', $domains, true)): ?>
<hr>
<h2>
    Discussions
</h2>
<?php if (empty($results['discussions'])): ?>
    <p>No discussions found.</p>
<?php else: ?>
    <?php foreach ($results['discussions'] as $discussion): ?>
        <article class="card">
            <a href="/discussions/<?= (int) $discussion['id'] ?>">
                <strong>
                    <?= htmlspecialchars((string) $discussion['title']) ?>
                </strong>
            </a>
            <br>
            by
            <a href="/@<?= htmlspecialchars((string) $discussion['handle']) ?>">
                @<?= htmlspecialchars((string) $discussion['handle']) ?>
            </a>
            <span>
                <?= htmlspecialchars((string) $discussion['created_at']) ?>
            </span>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (in_array('communities', $domains, true)): ?>
<hr>
<h2>
    Communities
</h2>
<?php if (empty($results['communities'])): ?>
    <p>No communities found.</p>
<?php else: ?>
    <?php foreach ($results['communities'] as $community): ?>
        <article class="card">
            <a href="/communities/<?= (int) $community['id'] ?>">
                <strong>
                    <?= htmlspecialchars((string) $community['name']) ?>
                </strong>
            </a>
            <br>
            <?= htmlspecialchars((string) mb_substr((string) $community['description'], 0, 160)) ?>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (in_array('hashtags', $domains, true)): ?>
<hr>
<h2>
    Topics
</h2>
<?php if (empty($results['hashtags'])): ?>
    <p>No topics found. Topics come from the hashtags on published public
    writs; archived topics are hidden from discovery.</p>
<?php else: ?>
    <?php foreach ($results['hashtags'] as $tagRow): ?>
        <article class="card">
            <a href="/hashtags/<?= urlencode((string) $tagRow['tag']) ?>">
                #<?= htmlspecialchars((string) $tagRow['tag']) ?>
            </a>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>