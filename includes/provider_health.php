<?php
declare(strict_types=1);

/**
 * chataiopensource - provider health tracking.
 *
 * A battle needs two answers. When the provider that was going to supply one of
 * them is rate-limiting, out of credit, or simply down, the right behaviour is
 * not to show the visitor an error, and it is certainly not to silently show
 * them the wrong model's answer. So every call records its outcome here, and a
 * model that just failed is put in a cooldown instead of being handed out again
 * on the very next battle.
 *
 * The store is a table rather than a static array on purpose: a battle is two
 * HTTP requests plus provider round-trips that can take 30 seconds, so an
 * in-memory record would not survive long enough to stop the retry storm. It
 * also means a PHP-FPM worker restart does not reset the picture.
 *
 * What this file does NOT do: it never fabricate a model, and it never present
 * a substituted answer as the original. Selecting a replacement is one thing;
 * telling the truth about which one produced the text is handled by the caller,
 * which owns the response payload.
 */

/**
 * Which failures are worth trying a different model for.
 *
 * The distinction that matters is "this model is unhappy right now" versus
 * "this request will never work". A 429 or a 502 will probably succeed on
 * another host in a few seconds. A 401 means the key is wrong and a retry just
 * burns the visitor's time; a 400 means the prompt itself is the problem, and
 * sending it to a different model will fail the same way. Those get reported,
 * never retried.
 *
 * @return bool
 */
if (!function_exists('health_is_retryable')) {
    function health_is_retryable(int $status, string $error = ''): bool
    {
        $low = strtolower($error);
        // A transport failure (DNS, TLS, connect timeout, reset) arrives as 0.
        if ($status === 0) {
            return true;
        }
        if ($status === 408 || $status === 425 || $status === 429) {
            return true;
        }
        // 404 is the "no such interface/model" status — a provider that does
        // not know the model, not a client mistake, so another model can try.
        if ($status === 404) {
            return true;
        }
        // Upstream gateway / edge failures. 529 and 524 are the non-standard
        // ones Cloudflare and friends emit when they give up on an origin.
        if (in_array($status, [500, 502, 503, 504, 520, 521, 522, 523, 524, 529], true)) {
            return true;
        }
        // The model itself is no longer served — renamed, removed, or moved to
        // a paid tier ("This model is unavailable for free… use this slug").
        // That is a property of the *model*, not the prompt, so a different
        // model can still fight, and a replacement is worth one try no matter
        // which HTTP status the provider used to say so.
        foreach (['model not found', 'model not available', 'not available for free',
                  'unavailable for free', 'does not exist', 'doesn\'t exist',
                  'model does not exist', 'no access to', 'access to this model',
                  'paid version is available', 'use this slug instead'] as $needle) {
            if ($needle !== '' && str_contains($low, $needle)) {
                return true;
            }
        }
        // Some providers answer 200 with a body that is really an error, e.g.
        // a JSON error object instead of a completion. That is an upstream
        // problem, not a bad prompt, so it is worth one more model.
        if ($status >= 200 && $status < 300) {
            foreach (['rate limit', 'overloaded', 'temporarily unavailable', 'try again',
                      'service unavailable', 'capacity', 'no capacity', 'timeout',
                      'upstream', 'internal error'] as $needle) {
                if ($needle !== '' && str_contains($low, $needle)) {
                    return true;
                }
            }
        }
        return false;
    }
}

if (!function_exists('health_cooldown_seconds')) {
    /**
     * How long to stay away from a model after this failure.
     *
     * Credit and authentication problems are separated out because they are not
     * capacity problems: adding a key to an account that has none does not
     * recover by waiting a minute, so the circuit stays open much longer and
     * stops generating traffic that is certain to fail.
     */
    function health_cooldown_seconds(int $status): int
    {
        return match (true) {
            $status === 429 => 60,
            $status === 0 => 30,
            $status === 401, $status === 403 => 900,
            $status === 402 => 1800,
            in_array($status, [408, 425], true) => 60,
            default => 120,
        };
    }
}

if (!function_exists('health_now')) {
    function health_now(): int
    {
        return time();
    }
}

if (!function_exists('health_debug_log')) {
    /**
     * Record a swallowed bookkeeping failure when debugging is on.
     *
     * Health writes are wrapped in catch-all so that a bookkeeping problem can
     * never be the reason a battle fails. But a silent catch is exactly how the
     * empty-string-literal bug in this file survived: the upsert threw on every
     * success, the circuit never closed, and the tests that mattered were
     * asserting on something else. Swallow the error, yes - log it, no.
     */
    function health_debug_log(string $context, Throwable $e): void
    {
        $debug = env_bool('CHATAIOPS_DEBUG', false);
        if ($debug) {
            error_log('[provider_health] ' . $context . ': ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
}

if (!function_exists('health_table_ready')) {
    /**
     * Create the store on first use.
     *
     * The table is created lazily rather than shipped in schema.sql so that an
     * existing install gains the fallback behaviour without needing a migration
     * to be run before the app is useful. A failure here is never fatal: the
     * worst case is that the app keeps retrying a dead provider, which is the
     * behaviour it already had.
     */
    function health_table_ready(): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        try {
            db_exec(
                'CREATE TABLE IF NOT EXISTS provider_health (
                    model_id    INTEGER PRIMARY KEY,
                    provider    TEXT NOT NULL DEFAULT "",
                    status      INTEGER NOT NULL DEFAULT 0,
                    fail_count  INTEGER NOT NULL DEFAULT 0,
                    ok_count    INTEGER NOT NULL DEFAULT 0,
                    last_error  TEXT NOT NULL DEFAULT "",
                    opened_at   INTEGER NOT NULL DEFAULT 0,
                    checked_at  INTEGER NOT NULL DEFAULT 0
                )'
            );
            $ready = true;
        } catch (Throwable $e) {
            health_debug_log('table_ready', $e);
            return false;
        }
        return true;
    }
}

if (!function_exists('health_is_open')) {
    /**
     * Is this model currently in cooldown?
     *
     * @param int $modelId
     * @return bool True when the caller should not hand this model out.
     */
    function health_is_open(int $modelId): bool
    {
        if ($modelId <= 0 || !health_table_ready()) {
            return false;
        }
        $row = db_row('SELECT opened_at FROM provider_health WHERE model_id = ?', [$modelId]);
        if (!is_array($row)) {
            return false;
        }
        $until = (int) ($row['opened_at'] ?? 0);
        return $until > health_now();
    }
}

if (!function_exists('health_seconds_left')) {
    /**
     * Seconds until this model's cooldown expires, 0 when it is usable.
     */
    function health_seconds_left(int $modelId): int
    {
        if ($modelId <= 0 || !health_table_ready()) {
            return 0;
        }
        $row = db_row('SELECT opened_at FROM provider_health WHERE model_id = ?', [$modelId]);
        if (!is_array($row)) {
            return 0;
        }
        return max(0, (int) ($row['opened_at'] ?? 0) - health_now());
    }
}

if (!function_exists('health_note_failure')) {
    /**
     * Record a failed call and (re)open the circuit for this model.
     *
     * The cooldown grows with each consecutive failure, so a provider that is
     * genuinely down is left alone for progressively longer instead of being
     * retried on every battle for the next hour.
     */
    function health_note_failure(int $modelId, int $status, string $error = '', string $provider = ''): void
    {
        if ($modelId <= 0 || !health_table_ready()) {
            return;
        }
        try {
            $existing = db_row('SELECT fail_count FROM provider_health WHERE model_id = ?', [$modelId]);
            $fails = ((int) ($existing['fail_count'] ?? 0)) + 1;
            $base = health_cooldown_seconds($status);
            // Back off, but cap it: a model that comes back after 40 minutes
            // should not then be untestable for another hour.
            $cooldown = (int) min($base * min($fails, 4), 3600);
            $now = health_now();
            db_exec(
                'INSERT INTO provider_health (model_id, provider, status, fail_count, ok_count, last_error, opened_at, checked_at)
                 VALUES (?, ?, ?, ?, 0, ?, ?, ?)
                 ON CONFLICT(model_id) DO UPDATE SET
                    provider = excluded.provider,
                    status = excluded.status,
                    fail_count = excluded.fail_count,
                    last_error = excluded.last_error,
                    opened_at = excluded.opened_at,
                    checked_at = excluded.checked_at',
                [$modelId, $provider, $status, $fails, truncate(clean_text($error, 300), 300), $now + $cooldown, $now]
            );
        } catch (Throwable $e) {
            // Health bookkeeping must never be the reason a battle fails.
            health_debug_log('note_failure', $e);
        }
    }
}

if (!function_exists('health_note_success')) {
    /**
     * Clear the circuit after a call that worked.
     *
     * The failure counter is kept as a short audit trail of how flaky a model
     * is, but the circuit closes immediately - a model that just answered is
     * usable right now, whatever happened five minutes ago.
     */
    function health_note_success(int $modelId, string $provider = ''): void
    {
        if ($modelId <= 0 || !health_table_ready()) {
            return;
        }
        try {
            $now = health_now();
            db_exec(
                'INSERT INTO provider_health (model_id, provider, status, fail_count, ok_count, last_error, opened_at, checked_at)
                 VALUES (?, ?, 200, 0, 1, \'\', 0, ?)
                 ON CONFLICT(model_id) DO UPDATE SET
                    status = 200,
                    ok_count = provider_health.ok_count + 1,
                    last_error = \'\',
                    opened_at = 0,
                    checked_at = excluded.checked_at',
                [$modelId, $provider, $now]
            );
        } catch (Throwable $e) {
            // See health_note_failure().
            health_debug_log('note_success', $e);
        }
    }
}

if (!function_exists('health_sweep')) {
    /**
     * Forget rows that have been healthy for a long time.
     *
     * Called opportunistically. Without it the table would keep one row per
     * model that has ever failed, which is small but pointless, and the
     * fail_count would keep growing for a model that recovered.
     */
    function health_sweep(int $olderThanSeconds = 86400): void
    {
        if (!health_table_ready()) {
            return;
        }
        try {
            db_exec('DELETE FROM provider_health WHERE checked_at > 0 AND checked_at < ?', [health_now() - $olderThanSeconds]);
        } catch (Throwable $e) {
            // Best effort.
            health_debug_log('sweep', $e);
        }
    }
}

if (!function_exists('health_status_for')) {
    /**
     * The recorded state of a model, for the admin page.
     *
     * @return array{status:int,fail_count:int,ok_count:int,last_error:string,seconds_left:int}
     */
    function health_status_for(int $modelId): array
    {
        $empty = ['status' => 0, 'fail_count' => 0, 'ok_count' => 0, 'last_error' => '', 'seconds_left' => 0];
        if ($modelId <= 0 || !health_table_ready()) {
            return $empty;
        }
        $row = db_row('SELECT * FROM provider_health WHERE model_id = ?', [$modelId]);
        if (!is_array($row)) {
            return $empty;
        }
        return [
            'status'       => (int) ($row['status'] ?? 0),
            'fail_count'   => (int) ($row['fail_count'] ?? 0),
            'ok_count'     => (int) ($row['ok_count'] ?? 0),
            'last_error'   => (string) ($row['last_error'] ?? ''),
            'seconds_left' => health_seconds_left($modelId),
        ];
    }
}

if (!function_exists('health_retry_after')) {
    /**
     * Seconds before the worst of these models is worth trying again.
     *
     * Used to tell a visitor "try again shortly" instead of an unexplained
     * failure. When nothing is in cooldown the answer is 0, meaning retry now.
     *
     * @param array<int,array<string,mixed>> $models
     */
    function health_retry_after(array $models): int
    {
        $wait = 0;
        foreach ($models as $model) {
            $id = (int) ($model['id'] ?? 0);
            if ($id > 0) {
                $wait = max($wait, health_seconds_left($id));
            }
        }
        return $wait;
    }
}

if (!function_exists('health_open_models')) {
    /**
     * Every model currently in cooldown, worst first. Used by the admin page
     * and by the "is anything even working" check.
     *
     * @return array<int,array<string,mixed>>
     */
    function health_open_models(): array
    {
        if (!health_table_ready()) {
            return [];
        }
        try {
            return db_all(
                'SELECT h.*, m.name AS model_name, m.provider AS model_provider
                   FROM provider_health h
                   LEFT JOIN models m ON m.id = h.model_id
                  WHERE h.opened_at > ?
                  ORDER BY h.opened_at DESC',
                [health_now()]
            );
        } catch (Throwable $e) {
            health_debug_log('open_models', $e);
            return [];
        }
    }
}
