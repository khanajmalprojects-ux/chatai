<?php
declare(strict_types=1);

/**
 * POST /api/auth.php
 *   { action: 'register'|'login'|'logout'|'me', ... }
 *
 * Email + password accounts. Sessions are httpOnly + SameSite=Lax. Never
 * returns the password hash.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';

require_method('POST');
require_proxy();

$data = request_json();
$action = (string) ($data['action'] ?? '');

// Brute-force guard: limit failed login guesses and account creation per IP.
$authLimits = [
    'login' => [10, 60],
    'register' => [5, 300],
];
if (isset($authLimits[$action])) {
    [$max, $window] = $authLimits[$action];
    if (!rate_limit('auth_' . $action . '_' . client_ip(), $max, $window)) {
        json_error('Too many attempts. Please try again later.', 429);
    }
}

switch ($action) {
    case 'register':
        $user = auth_register(
            (string) ($data['email'] ?? ''),
            (string) ($data['password'] ?? '')
        );
        if (!$user['ok']) {
            json_error($user['error'] ?? 'Could not create the account.', 400);
        }
        json_ok(['user' => $user['user'], 'message' => 'Account created and signed in.']);
        break;

    case 'login':
        $user = auth_login(
            (string) ($data['email'] ?? ''),
            (string) ($data['password'] ?? '')
        );
        if (!$user['ok']) {
            json_error($user['error'] ?? 'Could not sign in.', 401);
        }
        json_ok(['user' => $user['user'], 'message' => 'Signed in.']);
        break;

    case 'logout':
        auth_logout();
        json_ok(['message' => 'Signed out.']);
        break;

    case 'me':
        $user = auth_user();
        json_ok(['user' => $user]);
        break;

    case 'delete':
        $user = auth_user();
        if ($user === null) {
            json_error('Not signed in.', 401);
        }
        $result = auth_delete_account((int) $user['id']);
        if (!$result['ok']) {
            json_error($result['error'] ?? 'Could not delete account.', 400);
        }
        json_ok(['message' => 'Account deleted.']);
        break;

    default:
        json_error('Unknown action.', 400);
}
