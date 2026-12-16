<?php

declare(strict_types=1);

/**
 * WZ-AZ-18 / WP-05: read-only operational evidence for the durable event
 * reader.
 *
 *   php scripts/events/status.php
 *
 * Prints the event-store statistics (eligible/pending, claimed/processing,
 * processed, failed, attempt ceiling, recent failures) and the complete
 * event-to-consumer mapping. It processes nothing, claims nothing and
 * mutates nothing: an operator can inspect the queue's health at any time.
 * No event payload is ever printed - diagnostics stay free of content.
 *
 * Exit 0 on success, 1 on usage, 2 when the environment is undeclared.
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

use App\Services\EventConsumers;
use App\Services\EventStore;
use App\Services\DomainEvents;
use Core\Database\MigrationTargetGuard;

try {
    $target = MigrationTargetGuard::describeTargetFromEnvironment();
    MigrationTargetGuard::assertAllowed($target, 'status');
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Declare WZ_ENVIRONMENT=local|test|staging and the DB_* target before inspecting.\n");
    exit(2);
}

$store = new EventStore();

$mapping = [];
foreach (DomainEvents::all() as $name) {
    $mapping[$name] = EventConsumers::consumersFor($name);
}

fwrite(STDOUT, json_encode([
    'stats' => $store->stats(),
    'consumer_mapping' => $mapping,
    'contracted_events' => array_keys(EventConsumers::CONTRACTS),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
exit(0);