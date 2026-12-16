<?php
declare(strict_types=1);

/**
 * Voluntary funding rails — supporter tier definitions, hall-of-fame rows,
 * deletion by token, and live fund-bar stats.
 *
 * Every DB call goes through the includes/db.php helpers so both the
 * pdo_sqlite and cli-sqlite paths work. Money is integer paise everywhere;
 * USD figures are display-only, sourced from the cost guard.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/cost_guard.php';

if (!function_exists('funding_tiers')) {
    /**
     * Voluntary gift tiers shown on the support page.
     *
     * Tiers are *suggestions*, not prices — the Razorpay button accepts any
     * amount ≥ 100 paise (₹1), the existing create-order.php floor.
     *
     * @return list<array{label:string,paise:int}>
     */
    function funding_tiers(): array
    {
        return [
            ['label' => '₹50',   'paise' => 5000],
            ['label' => '₹100',  'paise' => 10000],
            ['label' => '₹250',  'paise' => 25000],
            ['label' => '₹500',  'paise' => 50000],
            ['label' => 'Custom', 'paise' => 0],
        ];
    }
}

if (!function_exists('funding_record_supporter')) {
    /**
     * Insert a supporter row. Returns the row id.
     *
     * Accepts keys: display_name, email, amount_paise, currency, source,
     * public_ok, consent_at, delete_token, provider_payment_id. A blank
     * email is stored as NULL. An empty delete_token triggers generation
     * of a random 64-char hex token. provider_payment_id is optional
     * (nullable string): the raw provider payment ID, used as the
     * idempotency key for provider-sourced rows.
     *
     * Idempotency: when provider_payment_id is a non-empty string, the DB
     * unique constraint idx_supporters_source_payment
     * (source, provider_payment_id WHERE provider_payment_id IS NOT NULL)
     * is the authoritative guard against duplicate delivery. The SELECT
     * fast path below is best-effort only — the real guarantee comes from
     * the INSERT-then-check-rowCount pattern; if rowCount() === 0 the
     * constraint fired and the existing row's id is returned instead of a
     * new one. For rows without a provider_payment_id (manual entries),
     * dedup falls back to the (source, delete_token) check.
     *
     * @param array<string,mixed> $data
     * @return int The existing or new supporter row id (never 0 / false).
     */
    function funding_record_supporter(array $data): int
    {
        $displayName     = trim((string) ($data['display_name'] ?? ''));
        $email           = trim((string) ($data['email'] ?? ''));
        $paise           = (int) ($data['amount_paise'] ?? 0);
        $currency        = trim((string) ($data['currency'] ?? 'INR')) ?: 'INR';
        $source          = trim((string) ($data['source'] ?? 'manual')) ?: 'manual';
        $publicOk        = (int) ($data['public_ok'] ?? 0) === 1 ? 1 : 0;
        $consentAt       = $data['consent_at'] ?? null;
        $deleteToken     = trim((string) ($data['delete_token'] ?? ''));
        $providerPayId  = trim((string) ($data['provider_payment_id'] ?? ''));

        // Normalize the delete token: the API endpoint (api/supporter_delete.php)
        // validates tokens against /^[0-9a-f]{64}$/ before calling the funding
        // layer, so we must ensure that any token we store (hashed) matches
        // that format. A caller that passes a non-empty token that is not 64
        // lowercase hex chars would otherwise cause the endpoint to reject it
        // with 400 even though the funding layer would have stored it fine.
        // The fix: only keep a caller-provided token that already passes the
        // endpoint regex; otherwise generate a fresh canonical token.
        $canonicallyValid = preg_match('/^[0-9a-f]{64}$/', $deleteToken) === 1;
        if ($deleteToken === '' || !$canonicallyValid) {
            $deleteToken = bin2hex(random_bytes(32));
        }

        // Store the hash, not the plaintext. The plaintext is the caller's
        // responsibility (typically emailed once and discarded).
        $deleteHash = hash('sha256', $deleteToken);

        $pdo = db();

        // Fast path: skip the INSERT entirely when the row is already there.
        // This is best-effort — two concurrent callers can both miss here,
        // but the DB unique constraint catches the race on the second INSERT.
        // Provider-sourced rows dedupe on the raw payment ID; manual rows
        // fall back to the delete_token hash.
        if ($providerPayId !== '') {
            $existing = db_row(
                'SELECT id FROM supporters WHERE source = ? AND provider_payment_id = ? LIMIT 1',
                [$source, $providerPayId]
            );
        } else {
            $existing = db_row(
                'SELECT id FROM supporters WHERE source = ? AND delete_token = ? LIMIT 1',
                [$source, $deleteHash]
            );
        }
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $stmt = $pdo->prepare(
            'INSERT OR IGNORE INTO supporters
                (display_name, email, amount_paise, currency, provider_payment_id, source, public_ok, consent_at, delete_token)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $displayName,
            $email !== '' ? $email : null,
            $paise,
            $currency,
            $providerPayId !== '' ? $providerPayId : null,
            $source,
            $publicOk,
            $consentAt,
            $deleteHash,
        ]);

        $changes = (int) $stmt->rowCount();
        if ($changes === 1) {
            // Fresh insert; the CliSqlite fallback buffers writes until
            // commit(); lastInsertId() immediately after is safe here.
            return (int) $pdo->lastInsertId();
        }

        // $changes === 0: the unique constraint fired (a concurrent insert
        // won the race). Re-SELECT by the unique key to get the existing id.
        if ($providerPayId !== '') {
            $row = db_row(
                'SELECT id FROM supporters WHERE source = ? AND provider_payment_id = ? LIMIT 1',
                [$source, $providerPayId]
            );
        } else {
            $row = db_row(
                'SELECT id FROM supporters WHERE source = ? AND delete_token = ? LIMIT 1',
                [$source, $deleteHash]
            );
        }
        return $row !== null ? (int) $row['id'] : 0;
    }
}

if (!function_exists('funding_supporters_public')) {
    /**
     * Hall-of-fame rows: every supporter with public_ok = 1, newest first.
     * Blank display names fall back to "Anonymous supporter".
     *
     * @param int $limit
     * @return array<int,array{display_name:string,amount_paise:int,currency:string,source:string,created_at:?string}>
     */
    function funding_supporters_public(int $limit = 100): array
    {
        $rows = db_all(
            'SELECT display_name, amount_paise, currency, source, created_at
             FROM supporters
             WHERE public_ok = 1 AND refunded = 0 AND amount_paise > 0
             ORDER BY created_at DESC, id DESC
             LIMIT ?',
            [$limit]
        );
        return array_map(static function (array $row): array {
            $name = trim((string) $row['display_name']);
            return [
                'display_name'   => $name !== '' ? $name : 'Anonymous supporter',
                'amount_paise'   => (int) $row['amount_paise'],
                'currency'       => (string) $row['currency'],
                'source'         => (string) $row['source'],
                'created_at'     => $row['created_at'] !== null ? (string) $row['created_at'] : null,
            ];
        }, $rows);
    }
}

if (!function_exists('funding_delete_by_token')) {
    /**
     * Delete a supporter row by its (SHA-256) delete token.
     *
     * @param string $token Plaintext token; hashed before lookup.
     * @return bool True when a row was deleted, false when nothing matched.
     */
    function funding_delete_by_token(string $token): bool
    {
        $hash   = hash('sha256', $token);
        $rows   = db_exec('DELETE FROM supporters WHERE delete_token = ?', [$hash]);
        return $rows > 0;
    }
}

if (!function_exists('funding_stats')) {
    /**
     * Live fund-bar data.
     *
     * All DB reads are best-effort: a missing supporters table yields zeros,
     * never a fatal.
     *
     * @return array{raised_paise:int,spend_today_usd:float,cap_usd:float,calls_today:int,supporters_count:int}
     */
    function funding_stats(): array
    {
        $raisedPaise     = 0;
        $supportersCount = 0;

        try {
            $row = db_row(
                'SELECT COALESCE(SUM(amount_paise), 0) AS total, COUNT(*) AS n FROM supporters WHERE refunded = 0'
            );
            if ($row !== null) {
                $raisedPaise     = (int) $row['total'];
                $supportersCount = (int) $row['n'];
            }
        } catch (Throwable) {
            // Table not migrated yet — zeros are the honest answer.
        }

        $spendTodayUsd = 0.0;
        $capUsd        = 0.0;
        $callsToday    = 0;

        try {
            $spendTodayUsd = cost_guard_spend_today();
            $capUsd        = cost_guard_cap();
            $todayRow      = cost_guard_today();
            $callsToday    = (int) $todayRow['calls'];
        } catch (Throwable) {
            // Cost guard not migrated — display zeros.
        }

        return [
            'raised_paise'     => $raisedPaise,
            'spend_today_usd'  => $spendTodayUsd,
            'cap_usd'          => $capUsd,
            'calls_today'      => $callsToday,
            'supporters_count' => $supportersCount,
        ];
    }
}

if (!function_exists('funding_classify_payment')) {
    /**
     * Classify a Razorpay payment entity for the webhook.
     *
     * Razorpay's payment.captured payload contains ONLY the payment
     * entity — there is no order entity and the payment entity has no
     * receipt field. The payment entity carries order_id, which joins
     * to the local payment_orders table (populated by api/create-order.php).
     *
     * Returns:
     *   ['action' => 'record', 'order' => array, 'reason' => 'donation']
     *     — known order with purpose='donation'; record a supporter row.
     *   ['action' => 'skip', 'order' => null, 'reason' => 'unknown_order']
     *     — order_id not found in payment_orders; not created by this app.
     *   ['action' => 'skip', 'order' => array, 'reason' => 'not_donation']
     *     — known order but purpose != 'donation' (e.g. 'unlock').
     *
     * @param array<string,mixed> $paymentEntity The payload.payment.entity array.
     * @return array{action:string,order:?array,reason:string}
     */
    function funding_classify_payment(array $paymentEntity): array
    {
        $orderId = trim((string) ($paymentEntity['order_id'] ?? ''));
        if ($orderId === '') {
            return ['action' => 'skip', 'order' => null, 'reason' => 'unknown_order'];
        }

        $order = db_row(
            'SELECT order_id, purpose, amount_paise, receipt, email FROM payment_orders WHERE order_id = ? LIMIT 1',
            [$orderId]
        );
        if ($order === null) {
            return ['action' => 'skip', 'order' => null, 'reason' => 'unknown_order'];
        }

        if ((string) ($order['purpose'] ?? '') !== 'donation') {
            return ['action' => 'skip', 'order' => $order, 'reason' => 'not_donation'];
        }

        return ['action' => 'record', 'order' => $order, 'reason' => 'donation'];
    }
}

if (!function_exists('funding_refund_effect')) {
    /**
     * Decide the effect of a refund on a supporter row.
     *
     * Pure function — no DB access. The webhook calls this with the
     * refund amount, the original payment amount, and the currently
     * stored supporter amount.
     *
     * Rules (fail-safe toward full refund):
     *   - refund <= 0          → full (new_amount 0)
     *   - refund >= payment    → full (new_amount 0)
     *   - refund >= stored     → full (new_amount 0)
     *   - otherwise            → partial (new_amount = stored - refund)
     *
     * @return array{full:bool,new_amount:int}
     */
    function funding_refund_effect(int $refundAmount, int $paymentAmount, int $storedAmount): array
    {
        if ($refundAmount <= 0 || $refundAmount >= $paymentAmount || $refundAmount >= $storedAmount) {
            return ['full' => true, 'new_amount' => 0];
        }
        return ['full' => false, 'new_amount' => $storedAmount - $refundAmount];
    }
}

if (!function_exists('funding_supporter_email_link')) {
    /**
     * Build the deletion link that goes in a supporter email.
     *
     * @param string $token Plaintext delete token (never stored).
     * @return string
     */
    function funding_supporter_email_link(string $token): string
    {
        // Use the current site base URL; fall back to a relative path.
        $base = env('CHATAIOPS_BASE_URL') ?? '';
        $base = rtrim($base, '/');
        if ($base !== '') {
            return $base . '/api/supporter_delete.php?token=' . rawurlencode($token);
        }
        return '/api/supporter_delete.php?token=' . rawurlencode($token);
    }
}
