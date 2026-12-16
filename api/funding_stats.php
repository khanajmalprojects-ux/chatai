<?php
declare(strict_types=1);

/**
 * GET endpoint returning live fund-bar data and public supporters for the supporters page.
 */

require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/funding.php';

// GET only — return 405 for any other method.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

// Client cache header (30 seconds) since the supporters page polls every ~15s.
header('Cache-Control: max-age=30');

$raisedPaise     = 0;
$spendTodayUsd   = 0.0;
$capUsd          = 0.0;
$callsToday      = 0;
$supportersCount = 0;
$supporters      = [];

try {
    $stats = funding_stats();
    $raisedPaise     = (int) ($stats['raised_paise'] ?? 0);
    $spendTodayUsd   = (float) ($stats['spend_today_usd'] ?? 0.0);
    $capUsd          = (float) ($stats['cap_usd'] ?? 0.0);
    $callsToday      = (int) ($stats['calls_today'] ?? 0);
    $supportersCount = (int) ($stats['supporters_count'] ?? 0);
} catch (Throwable) {
    // Falls back to zeros on any error (e.g. missing table).
}

try {
    $supporters = funding_supporters_public(100);
} catch (Throwable) {
    // Falls back to empty array.
}

json_response([
    'ok'               => true,
    'raised_paise'     => $raisedPaise,
    'spend_today_usd'  => $spendTodayUsd,
    'cap_usd'          => $capUsd,
    'calls_today'      => $callsToday,
    'supporters_count' => $supportersCount,
    'supporters'       => $supporters,
]);
