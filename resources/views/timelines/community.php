<?php
/**
 * WZ-AZ-17 / WP-04: the community timeline.
 *
 * The community's actual content - discussions and questions - each attributed
 * by type and author, newest first, with cursor pagination. Empty communities
 * get an honest empty state; every item links to an authorised destination
 * (the discussion/question pages re-check access on their own routes).
 *
 * @var array<string, mixed> $community
 * @var array<int, array<string, mixed>> $items
 * @var array{0:string,1:string,2:int}|null $nextCursor
 * @var string $heading
 * @var string $subheading
 */
?>
<h1 class="page-title">
    <?= htmlspecialchars((string) $community['name']) ?>
    <span class="writ-meta"><?= htmlspecialchars((string) $heading) ?></span>
</h1>

<p class="writ-meta">
    <?= htmlspecialchars((string) $subheading) ?>
</p>

<?php if (empty($items)): ?>

    <div class="card">
        No discussions or questions in this community yet.
    </div>

<?php else: ?>

    <?php foreach ($items as $item): ?>
        <?php
        $isQuestion = ($item['kind'] ?? '') === 'question';
        $typeLabel = $isQuestion ? 'Question' : 'Discussion';
        $typeIcon = $isQuestion ? 'fa-circle-question' : 'fa-comments';
        $url = $isQuestion
            ? '/questions/' . (int) $item['id']
            : '/discussions/' . (int) $item['id'];
        ?>
        <article class="writ-card">
            <div class="writ-header">
                <span class="writ-meta">
                    <i class="fa-solid <?= htmlspecialchars($typeIcon) ?>"></i>
                    <?= htmlspecialchars($typeLabel) ?>
                </span>
                <a
                    class="writ-author"
                    href="/@<?= htmlspecialchars((string) $item['handle']) ?>"
                >
                    <i class="fa-solid fa-user"></i>
                    @<?= htmlspecialchars((string) $item['handle']) ?>
                </a>
                <span class="writ-meta">
                    <?= htmlspecialchars((string) $item['created_at']) ?>
                </span>
            </div>

            <div class="writ-content">
                <a href="<?= htmlspecialchars($url) ?>">
                    <strong><?= htmlspecialchars((string) $item['title']) ?></strong>
                </a>
                <br>
                <?= nl2br(htmlspecialchars(mb_substr((string) $item['body'], 0, 280))) ?><?= mb_strlen((string) $item['body']) > 280 ? '...' : '' ?>
            </div>

            <div class="writ-actions">
                <a href="<?= htmlspecialchars($url) ?>" aria-label="<?= htmlspecialchars($typeLabel) ?>: <?= htmlspecialchars((string) $item['title']) ?>">
                    <i class="fa-solid fa-eye"></i>
                    View
                </a>
            </div>
        </article>
    <?php endforeach; ?>

    <?php if ($nextCursor !== null): ?>
        <?php
        $cursorValue = implode('|', [
            (string) $nextCursor[0],
            (string) $nextCursor[1],
            (int) $nextCursor[2],
        ]);
        ?>
        <form method="GET" action="" class="mt-3">
            <input type="hidden" name="cursor" value="<?= htmlspecialchars($cursorValue) ?>">
            <button type="submit" class="btn" aria-label="Older community activity">Older</button>
        </form>
    <?php endif; ?>

<?php endif; ?>