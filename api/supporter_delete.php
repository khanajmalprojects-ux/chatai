<?php
declare(strict_types=1);

/**
 * GET endpoint for supporter self-service deletion.
 *
 * A supporter is emailed a plaintext delete token (64-char lowercase hex)
 * once after donation. This endpoint accepts that token, hashes it with
 * SHA-256, and deletes the matching row from `supporters`.
 *
 * The plaintext token is never stored in the DB — only its SHA-256 hash is.
 *
 * To avoid token enumeration, both "row deleted" and "no matching row"
 * return HTTP 200 (not 404), with different `deleted` boolean values.
 */

require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/funding.php';

// GET only — return 405 for any other method.
if ((($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

// Never cache this endpoint.
header('Cache-Control: no-store');

if (!rate_limit('supporter_delete_' . client_ip(), 30, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

// Read and validate the token query parameter.
$token = $_GET['token'] ?? '';

// Must be exactly 64 characters of lowercase hex.
// /: start/end anchors prevent trailing content.
// preg_match returns 1 on match, 0 on non-match.
$valid = preg_match('/^[0-9a-f]{64}$/', $token) === 1;

if (!$valid) {
    json_response(['ok' => false, 'error' => 'Invalid token.'], 400);
}

// Call the funding layer — it hashes the token internally.
$deleted = funding_delete_by_token($token);

if ($deleted) {
    json_response([
        'ok'      => true,
        'deleted' => true,
        'message' => 'Your supporter entry has been removed.',
    ]);
} else {
    json_response([
        'ok'      => true,
        'deleted' => false,
        'message' => 'No supporter entry found for this token.',
    ]);
}
