<?php
/**
 * Community Rewards API.
 *
 * GET /api/rewards.php?member_id=...&balance=1
 *   -> a member's balance + share estimate.
 *
 * POST /api/rewards.php {action:'record', member_id, kind, '}
 *   -> award points for an activity event; returns the new balance.
 *
 * Member ids are anonymous device ids; there are no accounts. Points are a
 * goodwill claim on a share of the configured monthly ad pool (an estimate
 * until the ad network's actual revenue is reconciled in admin).
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/rewards.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    handle_cors();
    require_method('GET');
    require_proxy();
    $memberId = rewards_normalize_member($_GET['member_id'] ?? null);
    if ($memberId === null) {
        json_error('A valid member_id is required.', 400);
    }
    json_response(['ok' => true] + rewards_estimate_report($memberId));
}

require_method('POST');
require_proxy();
if (!rate_limit('rewards_' . client_ip(), 60, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];

$memberId = rewards_normalize_member($body['member_id'] ?? null);
if ($memberId === null) {
    json_error('A valid member_id is required.', 400);
}

switch ((string) ($body['action'] ?? '')) {
    case 'record':
        $kind = (string) ($body['kind'] ?? '');
        $points = rewards_record($memberId, $kind);
        if ($points === 0 && !isset(rewards_kinds()[$kind])) {
            json_error('Unknown activity kind.', 422);
        }
        json_response(['ok' => true, 'awarded' => $points] + rewards_estimate_report($memberId));
        // no break

    case 'balance':
        json_response(['ok' => true] + rewards_estimate_report($memberId));
        // no break

    default:
        json_error('Unknown action.', 400);
}
