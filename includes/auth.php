<?php
declare(strict_types=1);

/**
 * Email + password accounts with portable premium.
 *
 * A logged-in user's premium status is stored on the access code (user_id),
 * so unlimited access follows the account instead of an IP. The free-chat
 * gate (includes/usage.php) treats a logged-in premium user as unlimited on
 * every device they sign in from.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/usage.php';

if (!function_exists('auth_session_start')) {
    function auth_session_start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            // Same-site navigation and API calls use this cookie. Lax blocks
            // cross-site POSTs while allowing normal same-site navigation.
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);
        session_name('CHATAIO_AUTH');
        session_start();
    }
}

if (!function_exists('auth_user')) {
    /**
     * The currently logged-in user (assoc array) or null.
     *
     * @return array{id:int,email:string}|null
     */
    function auth_user(): ?array
    {
        auth_session_start();
        if (empty($_SESSION['auth_user_id'])) {
            return null;
        }
        $row = db_row('SELECT id, email FROM users WHERE id = ?', [(int) $_SESSION['auth_user_id']]);
        if ($row === null) {
            unset($_SESSION['auth_user_id']);
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
        ];
    }
}

if (!function_exists('auth_register')) {
    /**
     * Create an account. Returns ok:true on success, or ok:false with an error.
     *
     * @return array{ok:bool,error?:string,user?:array}
     */
    function auth_register(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Enter a valid email address.'];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }
        if (strlen($password) > 200) {
            return ['ok' => false, 'error' => 'Password is too long (max 200 characters).'];
        }
        if (preg_match('/\s/', $password)) {
            return ['ok' => false, 'error' => 'Password cannot contain spaces.'];
        }
        $exists = db_row('SELECT 1 FROM users WHERE email = ?', [$email]);
        if ($exists !== null) {
            return ['ok' => false, 'error' => 'An account with that email already exists.'];
        }
        db_exec('INSERT INTO users (email, password_hash) VALUES (?, ?)', [$email, password_hash($password, PASSWORD_DEFAULT)]);
        $id = (int) db()->lastInsertId();
        auth_session_start();
        @session_regenerate_id(true);
        $_SESSION['auth_user_id'] = $id;
        return ['ok' => true, 'user' => ['id' => $id, 'email' => $email]];
    }
}

if (!function_exists('auth_login')) {
    /**
     * Log in. Returns ok:true on success, or ok:false with an error.
     *
     * @return array{ok:bool,error?:string,user?:array}
     */
    function auth_login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $row = db_row('SELECT id, email, password_hash FROM users WHERE email = ?', [$email]);
        if ($row === null || !password_verify($password, (string) $row['password_hash'])) {
            return ['ok' => false, 'error' => 'Incorrect email or password.'];
        }
        auth_session_start();
        @session_regenerate_id(true);
        $_SESSION['auth_user_id'] = (int) $row['id'];
        return ['ok' => true, 'user' => ['id' => (int) $row['id'], 'email' => (string) $row['email']]];
    }
}

if (!function_exists('auth_logout')) {
    function auth_logout(): void
    {
        auth_session_start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }
}

if (!function_exists('auth_delete_account')) {
    /**
     * Delete the logged-in user's account and revoke their access codes.
     *
     * @return array{ok:bool,error?:string}
     */
    function auth_delete_account(int $userId): array
    {
        db_exec('DELETE FROM users WHERE id = ?', [$userId]);
        db_exec('UPDATE access_codes SET user_id = NULL, status = \'revoked\' WHERE user_id = ?', [$userId]);
        auth_logout();
        return ['ok' => true];
    }
}

if (!function_exists('auth_user_redeem_code')) {
    /**
     * Redeem a code for the logged-in user (portable). Returns ok:true, or
     * ok:false with an error. Called from api/redeem.php when a session exists.
     *
     * @return array{ok:bool,error?:string}
     */
    function auth_user_redeem_code(string $code, int $userId): array
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/', '', $code) ?? '');
        if ($code === '') {
            return ['ok' => false, 'error' => 'Enter your access code.'];
        }
        $row = db_row('SELECT id, status, user_id, activated_ip_hash, plan_type, expires_at FROM access_codes WHERE code = ?', [$code]);
        if ($row === null) {
            return ['ok' => false, 'error' => 'That code is not valid.'];
        }
        $isMonthly = (string) ($row['plan_type'] ?? 'lifetime') === 'monthly';
        if ($row['status'] === 'activated') {
            if ((int) $row['user_id'] === $userId) {
                if (access_pass_active($row)) {
                    return ['ok' => true]; // idempotent
                }
                return ['ok' => false, 'error' => 'This thank-you gift has expired. Donate $1 again to continue.'];
            }
            // A monthly pass not yet bound to any account can be attached to
            // this account (e.g. bought on another device).
            if ($isMonthly && ((int) ($row['user_id'] ?? 0)) === 0) {
                if (!access_pass_active($row)) {
                    return ['ok' => false, 'error' => 'This thank-you gift has expired. Donate $1 again to continue.'];
                }
                db_exec('UPDATE access_codes SET user_id = ? WHERE id = ?', [$userId, (int) $row['id']]);
                return ['ok' => true];
            }
            return ['ok' => false, 'error' => 'That code has already been used.'];
        }
        if ($isMonthly) {
            db_exec(
                "UPDATE access_codes
                    SET status = 'activated', user_id = ?, activated_at = CURRENT_TIMESTAMP,
                        expires_at = COALESCE(expires_at, datetime('now', ?))
                  WHERE id = ?",
                [$userId, '+' . access_pass_days() . ' days', (int) $row['id']]
            );
        } else {
            db_exec(
                'UPDATE access_codes SET status = \'activated\', user_id = ?, activated_at = CURRENT_TIMESTAMP WHERE id = ?',
                [$userId, (int) $row['id']]
            );
        }
        return ['ok' => true];
    }
}
