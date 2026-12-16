<?php

declare(strict_types=1);

/**
 * WZ-AZ-21 / WP-07: the tag-entity backfill command (T-11, D-010).
 *
 * Materialises every tag carried by a published, public writ as a row in the
 * canonical tag entity, using the one extractor every surface shares
 * (HashtagService::extractTags). Idempotent by construction (INSERT IGNORE
 * on the unique name): running it again changes nothing. It never mutates
 * content, never touches drafts/private/archived/unlisted/restricted writs
 * (a tag whose only sources are such content is not materialised - the same
 * rule the suggestion surface already enforces), and never deletes: the
 * entity only grows from what public content actually carries.
 *
 * Lazy reconciliation (ensure-on-view) keeps the entity current for tags
 * that are visited; this command is the operator's way to materialise the
 * existing corpus in one bounded pass.
 *
 *   php scripts/tags/reconcile.php
 *
 * The same target guard the migrator and the event scripts use: the command
 * asserts the declared environment and database target before any work, so
 * it can only ever run against an approved disposable target.
 *
 * Exit 0 on a clean run, 2 when the environment is undeclared or refused.
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use App\Services\HashtagService;
use App\Services\TagService;
use Core\Database\Connection;
use Core\Database\MigrationTargetGuard;

// The same target guard the migrator and the event scripts use.
try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'status');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before reconciling.\n");
    exit(2);
}

$pdo = Connection::getInstance();
$stmt = $pdo->query(
    "SELECT content FROM writs
     WHERE status = 'published' AND visibility = 'public'"
);

$names = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    foreach (HashtagService::extractTags((string) $row['content']) as $tag) {
        $names[$tag] = true;
    }
}

$ensured = TagService::ensureAll(array_keys($names));

fwrite(STDOUT, json_encode([
    'tags_seen_in_public_content' => count($names),
    'entities_ensured' => $ensured,
    'total_entity_rows' => (int) $pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn(),
], JSON_UNESCAPED_SLASHES) . "\n");
exit(0);