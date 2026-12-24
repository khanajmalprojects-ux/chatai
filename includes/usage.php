<?php
declare(strict_types=1);

/**
 * Free-chat usage gate + paid unlimited access codes.
 *
 * Free visitors get a per-IP cap of model chats (default 55). Redeeming an
 * access code binds it to the redeeming IP and lifts the cap for that IP. The
 * gate is enforced by api/chat.php for every model response site-wide.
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

if (!function_exists('usage_is_premium')) {
    /**
     * True when the IP has an activated code, or when the logged-in user does
     * (portable premium — follows the account across devices).
     */
    function usage_is_premium(string $ip, ?int $userId = null): bool
    {
        if ($userId !== null) {
            $row = db_row(
                'SELECT 1 FROM access_codes WHERE status = \'activated\' AND user_id = ? LIMIT 1',
                [$userId]
            );
            if ($row !== null) {
                return true;
            }
        }
        $row = db_row(
            'SELECT 1 FROM access_codes WHERE status = \'activated\' AND activated_ip_hash = ? LIMIT 1',
            [usage_hash_ip($ip)]
        );
        return $row !== null;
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
     * Generate $count fresh, unused access codes.
     *
     * @return string[] the generated codes
     */
    function access_code_generate(int $count): array
    {
        $count = max(1, min(200, $count));
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O/1/I
        $alphaLen = strlen($alphabet);
        $codes = [];
        $insert = null;
        for ($i = 0; $i < $count; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, $alphaLen - 1)];
            }
            $codes[] = $code;
            if ($insert === null) {
                $insert = db()->prepare('INSERT INTO access_codes (code) VALUES (?)');
            }
            $insert->execute([$code]);
        }
        return $codes;
    }
}

if (!function_exists('access_code_redeem')) {
    /**
     * Bind a code to an IP. Returns ok:true on success (idempotent for the
     * same IP), or ok:false with an error message.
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
        $row = db_row('SELECT id, status, activated_ip_hash FROM access_codes WHERE code = ?', [$code]);
        if ($row === null) {
            return ['ok' => false, 'error' => 'That code is not valid.'];
        }
        if ($row['status'] === 'activated') {
            if ($row['activated_ip_hash'] === $hash) {
                return ['ok' => true]; // idempotent
            }
            return ['ok' => false, 'error' => 'That code has already been used.'];
        }
        db_exec(
            'UPDATE access_codes SET status = \'activated\', activated_ip_hash = ?, activated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$hash, (int) $row['id']]
        );
        return ['ok' => true];
    }
}

if (!function_exists('access_code_for_payment')) {
    /**
     * Get (or create) the access code for a Razorpay order. Idempotent: a
     * second call for the same order returns the code already issued.
     *
     * @return array{code:string,created:bool}
     */
    function access_code_for_payment(string $orderId, string $email = ''): array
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
            $codes = access_code_generate(1);
            $code = $codes[0];
            db_exec(
                'INSERT OR IGNORE INTO paid_orders (order_id, email, code) VALUES (?, ?, ?)',
                [$orderId, $email !== '' ? $email : null, $code]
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
