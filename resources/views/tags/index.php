<?php
/**
 * WZ-AZ-21 / WP-07: topic discovery over the canonical tag entity.
 *
 * Active tags only, deterministic order, bounded (D-010). An archived tag
 * is hidden from discovery here by rule - its content page still resolves.
 */
?>
<h1 class="page-title">
    <i class="fa-solid fa-tags"></i>
    Topics
</h1>

<?php if (empty($tags)): ?>
    <div class="card">
        <p>
            No topics yet. Topics appear as published public writs carry
            #hashtags, or when a tag page is first visited.
        </p>
    </div>
<?php else: ?>
    <p>
        <?= count($tags) ?>
        active topic<?= count($tags) === 1 ? '' : 's' ?>.
    </p>

    <div class="card">
        <ul>
            <?php foreach ($tags as $tag): ?>
                <li>
                    <a href="/hashtags/<?= htmlspecialchars((string) $tag['name']) ?>">
                        #<?= htmlspecialchars((string) $tag['name']) ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>