<?php
declare(strict_types=1);

/**
 * CLI: refresh the stored Bradley-Terry ratings (models.bt_rating) across all
 * models. Intended to run from a Hostinger cron job so the heavy global fit does
 * not run inline on every vote; the leaderboard endpoint falls back to its own
 * per-request fit if this never runs.
 *
 * Usage:
 *   php tools/bt_refresh.php
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/bt.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$pdo = db();
$allIds = array_map(
    static fn (array $r): int => (int) $r['id'],
    $pdo->query('SELECT id FROM models')->fetchAll()
);
$votes = bt_rated_votes($pdo);
bt_refresh_models($pdo, $votes, $allIds);

echo 'Refreshed Bradley-Terry ratings for ' . count($allIds) . ' models ('
   . count($votes) . ' rated votes).' . PHP_EOL;
