<?php
declare(strict_types=1);

/**
 * POST /api/redeem.php  { code }
 *
 * Redeems an access code. When a user is signed in, the code binds to the
 * account (portable across devices); otherwise it binds to the client's IP.
 * Idempotent for the same code + user/IP.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/auth.php';

require_method('POST');
require_proxy();

if (!rate_limit('redeem_' . client_ip(), 10, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$data = request_json();
$code = (string) ($data['code'] ?? '');

$user = auth_user();
if ($user !== null) {
    $result = auth_user_redeem_code($code, $user['id']);
    $portable = true;
} else {
    $result = access_code_redeem($code, client_ip());
    $portable = false;
}

if (!$result['ok']) {
    json_error($result['error'] ?? 'Could not redeem the code.', 400);
}

json_ok([
    'premium' => true,
    'portable' => $portable,
    'message' => $portable
        ? 'Unlimited chats unlocked for your account — available on every device where you are signed in.'
        : 'Unlimited chats unlocked for this device. Sign in to carry it across devices.',
]);
