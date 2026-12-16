<?php
declare(strict_types=1);

/**
 * CLI: reset the per-key daily spend quota across all API keys.
 * Intended to run from a Hostinger cron job nightly at 00:05 UTC.
 *
 * Usage:
 *   php tools/api_key_reset.php
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/cost_guard.php';
require_once __DIR__ . '/../includes/api_keys.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

api_key_daily_reset();

$day = cost_guard_day();
echo 'Daily api_key quota reset complete (UTC day ' . $day . ').' . PHP_EOL;
