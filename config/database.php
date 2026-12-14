<?php

return [

    'driver' => 'mysql',

    // WZ-39: the environment is read from getenv() as well as $_ENV. PHP's
    // default variables_order excludes E, so a variable exported into a child
    // process - an isolated test run, a spawned HTTP server - reaches getenv()
    // but never populates $_ENV, and the database then resolves to an empty name
    // instead of the one that was asked for. Both sources are read so a caller's
    // choice is honoured rather than silently ignored.
    'host' => $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost',

    'port' => (int) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: 3306),

    'database' => $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: '',

    'username' => $_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: '',

    'password' => $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '',

    'charset' => 'utf8mb4',

];