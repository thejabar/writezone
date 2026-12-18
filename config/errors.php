<?php
declare(strict_types=1);

/**
 * Error-handler configuration. WZ-AZ-29 / batch 6 (BT6-03): the structured
 * logging keys are the R-10 remediation — redaction, rotation and retention
 * are now owned here rather than left unspecified.
 *
 *   - `log_max_bytes`: the active log file is rotated when it exceeds this
 *     size before a write. Default 1 MiB.
 *   - `log_keep`: how many rotated files are retained (app.log.1, app.log.2,
 *     ...); older rotations are deleted. Default 3.
 *   - `log_permissions`: file mode applied to created log files (0600 — the
 *     log may contain stack context, so it is not world-readable).
 */
return [
    'debug' => filter_var(
        $_ENV['APP_DEBUG'] ?? false,
        FILTER_VALIDATE_BOOLEAN
    ),
    'log_file' => BASE_PATH . '/storage/logs/app.log',
    'log_max_bytes' => 1048576,
    'log_keep' => 3,
    'log_permissions' => 0600,
];
