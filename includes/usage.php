<?php
declare(strict_types=1);

/**
 * Free-chat usage gate + paid monthly unlimited plans + API proxy pass checks.
 *
 * Free visitors get a per-IP cap of model chats (default 55). Paid access
 * codes lift the cap. Monthly passes (plan_type = 'monthly') carry an
 * expires_at timestamp (default 30 days) and also authenticate the OpenAI-
 * compatible AI proxy in api/proxy.php. Legacy lifetime codes have no expiry.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/env.php';

if (!function_exists('usage_hash_ip')) {
    function usage_hash_ip(string $ip): string
    {
        return hash('sha256', $ip);
    }
}

if (!function_exists('usage_free_limit')) {
    function usage_free_limit(): int
    {
        return env_int('CHATAIOPS_FREE_CHAT_LIMIT', 55);
    }
}

if (!function_exists('access_pass_days')) {
    /** Length of a monthly pass in days (default 30, clamped 1..365). */
    function access_pass_days(): int
    {
        $days = env_int('CHATAIOPS_PASS_DAYS', 30);
        return max(1, min(365, $days));
    }
}

if (!function_exists('access_code_expired')) {
    /** True when a code row carries an expires_at timestamp in the past. */
    function access_code_expired(array $row): bool
    {
        $expires = $row['expires_at'] ?? null;
        if ($expires === null || $expires === '') {
            return false;
        }
        $ts = strtotime((string) $expires . ' UTC');
        return $ts !== false && $ts <= time();
    }
}

if (!function_exists('access_pass_active')) {
    /** True when a code row is activated and its pass has not expired. */
    function access_pass_active(array $row): bool
    {
        if ((string) ($row['status'] ?? '') !== 'activated') {
            return false;
        }
        return !access_code_expired($row);
    }
}

if (!function_exists('usage_count')) {
    function usage_count(string $ip): int
    {
        $row = db_row('SELECT total FROM chat_usage WHERE ip_hash = ?', [usage_hash_ip($ip)]);
        return $row === null ? 0 : (int) $row['total'];
    }
}

if (!function_exists('usage_record')) {
    function usage_record(string $ip, int $n = 1): void
    {
        $n = max(1, $n);
        $hash = usage_hash_ip($ip);
        db_exec(
            'INSERT INTO chat_usage (ip_hash, total) VALUES (?, ?)
             ON CONFLICT(ip_hash) DO UPDATE SET total = total + excluded.total, updated_at = CURRENT_TIMESTAMP',
            [$hash, $n]
        );
    }
}

if (!function_exists('usage_premium_info')) {
    /**
     * The active plan for this visitor: premium flag, plan name, and (for a
     * monthly pass) the expiry timestamp. A lifetime code wins over a monthly
     * one when both are active.
     *
     * @return array{premium:bool,plan:string,expires_at:?string}
     */
    function usage_premium_info(string $ip, ?int $userId = null): array
    {
        $rows = [];
        if ($userId !== null) {
            $rows = array_merge($rows, db_all(
                "SELECT status, plan_type, expires_at FROM access_codes
                  WHERE status = 'activated' AND user_id = ?",
                [$userId]
            ));
        }
        $rows = array_merge($rows, db_all(
            "SELECT status, plan_type, expires_at FROM access_codes
              WHERE status = 'activated' AND activated_ip_hash = ?",
            [usage_hash_ip($ip)]
        ));
        $monthly = null;
        foreach ($rows as $row) {
            if (!access_pass_active($row)) {
                continue;
            }
            $plan = (string) ($row['plan_type'] ?? 'lifetime');
            if ($plan !== 'monthly') {
                return ['premium' => true, 'plan' => 'lifetime', 'expires_at' => null];
            }
            $expires = $row['expires_at'] ?? null;
            if ($monthly === null || (string) $expires > (string) $monthly) {
                $monthly = $expires !== null ? (string) $expires : null;
            }
        }
        if ($monthly !== null) {
            return ['premium' => true, 'plan' => 'monthly', 'expires_at' => $monthly];
        }
        if ($userId !== null) {
            // Order-based subscriptions (20261225_subscriptions) grant the
            // account unlimited access until expires_at.
            try {
                $sub = db_row(
                    "SELECT expires_at FROM subscriptions
                      WHERE user_id = ? AND status = 'active' AND expires_at > CURRENT_TIMESTAMP
                      ORDER BY expires_at DESC LIMIT 1",
                    [$userId]
                );
                if ($sub !== null) {
                    return ['premium' => true, 'plan' => 'monthly', 'expires_at' => (string) $sub['expires_at']];
                }
            } catch (Throwable $e) {
                // Table may not exist before migrations run; ignore.
            }
        }
        // An active monthly row with no expiry should not happen, but if one
        // exists treat it as active rather than locking a payer out.
        foreach ($rows as $row) {
            if (access_pass_active($row) && (string) ($row['plan_type'] ?? '') === 'monthly') {
                return ['premium' => true, 'plan' => 'monthly', 'expires_at' => null];
            }
        }
        return ['premium' => false, 'plan' => 'free', 'expires_at' => null];
    }
}

if (!function_exists('usage_is_premium')) {
    /**
     * True when the IP has an active code, or when the logged-in user does
     * (portable premium — follows the account across devices). Monthly passes
     * stop being premium when expires_at is in the past.
     */
    function usage_is_premium(string $ip, ?int $userId = null): bool
    {
        return usage_premium_info($ip, $userId)['premium'];
    }
}

if (!function_exists('usage_check')) {
    /**
     * @return array{allowed:bool,premium:bool,used:int,limit:int}
     */
    function usage_check(string $ip, ?int $userId = null): array
    {
        $premium = usage_is_premium($ip, $userId);
        $used = usage_count($ip);
        $limit = usage_free_limit();
        return [
            'allowed' => $premium || $limit <= 0 || $used < $limit,
            'premium' => $premium,
            'used'    => $used,
            'limit'   => $limit,
        ];
    }
}

if (!function_exists('access_code_generate')) {
    /**
     * Generate $count fresh, unused access codes. $monthly marks them as
     * monthly passes (plan_type = 'monthly').
     *
     * @return string[] the generated codes
     */
    function access_code_generate(int $count, bool $monthly = false): array
    {
        $count = max(1, min(200, $count));
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O/1/I
        $alphaLen = strlen($alphabet);
        $planType = $monthly ? 'monthly' : 'lifetime';
        $codes = [];
        $insert = null;
        for ($i = 0; $i < $count; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, $alphaLen - 1)];
            }
            $codes[] = $code;
            if ($insert === null) {
                $insert = db()->prepare('INSERT INTO access_codes (code, plan_type) VALUES (?, ?)');
            }
            $insert->execute([$code, $planType]);
        }
        return $codes;
    }
}

if (!function_exists('access_code_redeem')) {
    /**
     * Bind a code to an IP. Returns ok:true on success (idempotent for the
     * same IP while the pass is active), or ok:false with an error message.
     * An activated monthly code with no owner yet (e.g. fulfilled by the
     * webhook) can be claimed once by the first redeemer.
     *
     * @return array{ok:bool,error?:string}
     */
    function access_code_redeem(string $code, string $ip): array
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/', '', $code) ?? '');
        if ($code === '') {
            return ['ok' => false, 'error' => 'Enter your access code.'];
        }
        $hash = usage_hash_ip($ip);
        $row = db_row(
            'SELECT id, status, activated_ip_hash, user_id, plan_type, expires_at FROM access_codes WHERE code = ?',
            [$code]
        );
        if ($row === null) {
            return ['ok' => false, 'error' => 'That code is not valid.'];
        }
        $isMonthly = (string) ($row['plan_type'] ?? 'lifetime') === 'monthly';
        if ($row['status'] === 'activated') {
            if ($row['activated_ip_hash'] === $hash) {
                if (access_pass_active($row)) {
                    return ['ok' => true]; // idempotent
                }
                return ['ok' => false, 'error' => 'This monthly pass has expired. Buy a new pass to continue.'];
            }
            $unowned = ($row['activated_ip_hash'] === null || $row['activated_ip_hash'] === '')
                && ((int) ($row['user_id'] ?? 0)) === 0;
            if ($isMonthly && $unowned) {
                if (!access_pass_active($row)) {
                    return ['ok' => false, 'error' => 'This monthly pass has expired. Buy a new pass to continue.'];
                }
                db_exec('UPDATE access_codes SET activated_ip_hash = ? WHERE id = ?', [$hash, (int) $row['id']]);
                return ['ok' => true];
            }
            return ['ok' => false, 'error' => 'That code has already been used.'];
        }
        if ($isMonthly) {
            db_exec(
                "UPDATE access_codes
                    SET status = 'activated', activated_ip_hash = ?, activated_at = CURRENT_TIMESTAMP,
                        expires_at = COALESCE(expires_at, datetime('now', ?))
                  WHERE id = ?",
                [$hash, '+' . access_pass_days() . ' days', (int) $row['id']]
            );
        } else {
            db_exec(
                'UPDATE access_codes SET status = \'activated\', activated_ip_hash = ?, activated_at = CURRENT_TIMESTAMP WHERE id = ?',
                [$hash, (int) $row['id']]
            );
        }
        return ['ok' => true];
    }
}

if (!function_exists('monthly_pass_activate')) {
    /**
     * Create and activate a monthly pass for a paid Razorpay order.
     * Idempotent per order via paid_orders. The pass binds to the buyer's
     * account (when signed in) and/or IP (when known); a webhook has no IP,
     * so the code stays claimable until the first redeem.
     *
     * @return array{code:string,created:bool,expires_at:?string}
     */
    function monthly_pass_activate(string $orderId, string $ip, string $email = '', ?int $userId = null): array
    {
        $existing = db_row('SELECT code FROM paid_orders WHERE order_id = ?', [$orderId]);
        if ($existing !== null) {
            $code = (string) $existing['code'];
            $row = db_row('SELECT id, status, activated_ip_hash, user_id, expires_at FROM access_codes WHERE code = ?', [$code]);
            if ($row !== null) {
                $bindHash = ($ip !== '' && $ip !== '0.0.0.0' && filter_var($ip, FILTER_VALIDATE_IP) !== false)
                    ? usage_hash_ip($ip) : null;
                $unowned = ($row['activated_ip_hash'] === null || $row['activated_ip_hash'] === '')
                    && ((int) ($row['user_id'] ?? 0)) === 0;
                if ($unowned && ($bindHash !== null || $userId !== null)) {
                    db_exec(
                        "UPDATE access_codes
                            SET status = 'activated',
                                activated_ip_hash = COALESCE(?, activated_ip_hash),
                                user_id = COALESCE(?, user_id),
                                activated_at = COALESCE(activated_at, CURRENT_TIMESTAMP)
                          WHERE id = ?",
                        [$bindHash, $userId, (int) $row['id']]
                    );
                }
            }
            return ['code' => $code, 'created' => false, 'expires_at' => $row['expires_at'] ?? null];
        }
        $pdo = db();
        $startedTx = false;
        try {
            $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
        } catch (Throwable $e) {
            $startedTx = false;
        }
        try {
            $again = db_row('SELECT code FROM paid_orders WHERE order_id = ?', [$orderId]);
            if ($again !== null) {
                $code = (string) $again['code'];
                $row = db_row('SELECT expires_at FROM access_codes WHERE code = ?', [$code]);
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return ['code' => $code, 'created' => false, 'expires_at' => $row['expires_at'] ?? null];
            }
            $codes = access_code_generate(1, true);
            $code = $codes[0];
            $bindHash = null;
            if ($ip !== '' && $ip !== '0.0.0.0' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $bindHash = usage_hash_ip($ip);
            }
            db_exec(
                "UPDATE access_codes
                    SET status = 'activated', activated_ip_hash = ?, user_id = ?,
                        activated_at = CURRENT_TIMESTAMP, expires_at = datetime('now', ?)
                  WHERE code = ? AND status = 'available'",
                [$bindHash, $userId !== null ? $userId : null, '+' . access_pass_days() . ' days', $code]
            );
            db_exec(
                "INSERT OR IGNORE INTO paid_orders (order_id, email, code, plan_type) VALUES (?, ?, ?, 'monthly')",
                [$orderId, $email !== '' ? $email : null, $code]
            );
            $winner = db_row('SELECT code FROM paid_orders WHERE order_id = ?', [$orderId]);
            if ($winner !== null && (string) $winner['code'] !== $code) {
                db_exec('DELETE FROM access_codes WHERE code = ?', [$code]);
                $winnerCode = (string) $winner['code'];
                $row = db_row('SELECT expires_at FROM access_codes WHERE code = ?', [$winnerCode]);
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return ['code' => $winnerCode, 'created' => false, 'expires_at' => $row['expires_at'] ?? null];
            }
            $row = db_row('SELECT expires_at FROM access_codes WHERE code = ?', [$code]);
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return ['code' => $code, 'created' => true, 'expires_at' => $row['expires_at'] ?? null];
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $ignored) {
                }
            }
            throw $e;
        }
    }
}

if (!function_exists('access_pass_lookup')) {
    /**
     * Look up an access code row for the AI proxy. Returns the row or null.
     *
     * @return array<string,mixed>|null
     */
    function access_pass_lookup(string $code): ?array
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/', '', $code) ?? '');
        if ($code === '') {
            return null;
        }
        return db_row(
            'SELECT id, code, status, plan_type, expires_at FROM access_codes WHERE code = ?',
            [$code]
        );
    }
}

if (!function_exists('access_pass_check')) {
    /**
     * Validate a code row for API proxy use. Only an activated, unexpired
     * monthly pass is accepted.
     *
     * @return array{ok:bool,status:int,error?:string,expires_at?:?string,code?:string}
     */
    function access_pass_check(array $row): array
    {
        if ((string) ($row['plan_type'] ?? '') !== 'monthly') {
            return ['ok' => false, 'status' => 403, 'error' => 'This code is not a monthly API pass.'];
        }
        if ((string) ($row['status'] ?? '') !== 'activated') {
            return ['ok' => false, 'status' => 403, 'error' => 'Redeem your pass on the support page first, then use the same code as your API key.'];
        }
        $expires = isset($row['expires_at']) && $row['expires_at'] !== null
            ? (string) $row['expires_at']
            : '';
        $ts = $expires !== '' ? strtotime($expires . ' UTC') : false;
        if ($ts === false || $ts <= time()) {
            return ['ok' => false, 'status' => 403, 'error' => 'This monthly pass has expired. Buy a new pass to continue.'];
        }
        return [
            'ok' => true,
            'status' => 200,
            'expires_at' => $expires,
            'code' => (string) ($row['code'] ?? ''),
        ];
    }
}

if (!function_exists('access_code_for_payment')) {
    /**
     * Get (or create) the access code for a Razorpay order. Idempotent: a
     * second call for the same order returns the code already issued.
     *
     * @param string $orderId
     * @param string $email
     * @param bool $monthly When true, the code is a monthly pass with an
     *                      expires_at set to now + CHATAIOPS_PASS_DAYS.
     * @return array{code:string,created:bool}
     */
    function access_code_for_payment(string $orderId, string $email = '', bool $monthly = false): array
    {
        $row = db_row('SELECT code FROM paid_orders WHERE order_id = ?', [$orderId]);
        if ($row !== null) {
            return ['code' => (string) $row['code'], 'created' => false];
        }
        $pdo = db();
        $startedTx = false;
        try {
            $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
        } catch (Throwable $e) {
            $startedTx = false;
        }
        try {
            $existing = db_row('SELECT code FROM paid_orders WHERE order_id = ?', [$orderId]);
            if ($existing !== null) {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return ['code' => (string) $existing['code'], 'created' => false];
            }
            $codes = access_code_generate(1, $monthly);
            $code = $codes[0];
            $planType = $monthly ? 'monthly' : 'lifetime';
            if ($monthly) {
                db_exec(
                    'UPDATE access_codes SET expires_at = ? WHERE code = ?',
                    [gmdate('Y-m-d H:i:s', time() + access_pass_days() * 86400), $code]
                );
            }
            db_exec(
                'INSERT OR IGNORE INTO paid_orders (order_id, email, code, plan_type) VALUES (?, ?, ?, ?)',
                [$orderId, $email !== '' ? $email : null, $code, $planType]
            );
            $winner = db_row('SELECT code FROM paid_orders WHERE order_id = ?', [$orderId]);
            if ($winner !== null && (string) $winner['code'] !== $code) {
                db_exec("DELETE FROM access_codes WHERE code = ? AND status = 'available'", [$code]);
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
                return ['code' => (string) $winner['code'], 'created' => false];
            }
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return ['code' => $code, 'created' => true];
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $ignored) {
                }
            }
            throw $e;
        }
    }
}

if (!function_exists('access_codes_list')) {
    /**
     * All access codes for operator tooling, newest first.
     *
     * @return array<int,array{code:string,status:string,activated_at:?string}>
     */
    function access_codes_list(): array
    {
        $rows = db_all('SELECT code, status, activated_at FROM access_codes ORDER BY id DESC LIMIT 500');
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'code' => (string) $row['code'],
                'status' => (string) $row['status'],
                'activated_at' => $row['activated_at'] !== null ? (string) $row['activated_at'] : null,
            ];
        }
        return $out;
    }
}
