<?php
declare(strict_types=1);

/**
 * chataiopensource - API key permissions, quotas and BYOK (Phase 1).
 *
 * Two kinds of key reach the server:
 *
 *   Server key - the operator's own provider key, from .env. The api_keys
 *                 table is authoritative for what it may do: which tools it
 *                 may call, and how much it may spend per day. A server key
 *                 is matched by PREFIX rather than by full value, so one row
 *                 can cover several tools (CHATAIOPS_GROQ_API_KEY serves both
 *                 the text and vision endpoints) and an operator can rotate
 *                 the suffix in .env without needing a migration.
 *
 *   BYOK       - the visitor's own provider key, sent per request in a
 *                 header. It is used for that one request and never written
 *                 to the database, never logged, and never counted against
 *                 the operator's budget: the visitor pays for it.
 *
 * A key that matches no api_keys row is BYOK. That is the safe default: an
 * unrecognised key cannot spend the operator's money, and it cannot reach a
 * tool the operator has not explicitly granted.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/cost_guard.php';

if (!function_exists('api_key_lookup')) {
    /**
     * The api_keys row for a server key, or null when the key is BYOK.
     *
     * The prefix only FINDS the candidate row; the row's key_hash (sha256 of
     * the full key) is what actually VERIFIES it. A candidate with an empty
     * key_hash is a legacy prefix-only row and is accepted on prefix alone -
     * that is the transitional state, counted by api_key_hash_pending(). No
     * candidate that verifies is returned as BYOK (null).
     *
     * @return array{id:int,prefix:string,allowed_tools:string,quota_usd_per_day:float,spend_usd_today:float,key_hash:string,reset_day:string}|null
     */
    function api_key_lookup(string $key): ?array
    {
        if ($key === '') {
            return null;
        }
        // substr() rather than LIKE: a prefix containing '_' or '%' would
        // otherwise act as a wildcard and match keys it was never meant to.
        // length(prefix) > 0: an empty prefix would match every key, because
        // substr(key, 1, 0) is the empty string.
        // Fetch every candidate, not just the first, longest-prefix-first: when
        // the most specific candidate's hash does not verify, a shorter prefix
        // may still be the real row. (ORDER BY length(prefix) DESC must be
        // re-verified under CliSqlite once the -json double-document bug is fixed.)
        $rows = db_all(
            'SELECT id, prefix, allowed_tools, quota_usd_per_day, spend_usd_today, key_hash, reset_day
               FROM api_keys
              WHERE length(prefix) > 0 AND substr(?, 1, length(prefix)) = prefix
              ORDER BY length(prefix) DESC',
            [$key]
        );
        $presented = hash('sha256', $key);
        foreach ($rows as $row) {
            $keyHash = (string) ($row['key_hash'] ?? '');
            if ($keyHash !== '') {
                if (!hash_equals($keyHash, $presented)) {
                    continue;
                }
            }
            return [
                'id' => (int) $row['id'],
                'prefix' => (string) $row['prefix'],
                'allowed_tools' => (string) ($row['allowed_tools'] ?? ''),
                'quota_usd_per_day' => (float) ($row['quota_usd_per_day'] ?? 0),
                'spend_usd_today' => (float) ($row['spend_usd_today'] ?? 0),
                'key_hash' => $keyHash,
                'reset_day' => (string) ($row['reset_day'] ?? ''),
            ];
        }
        return null;
    }
}

if (!function_exists('api_key_spend')) {
    /**
     * The key's spend for its CURRENT day.
     *
     * A row stamped with a NON-EMPTY reset_day that is not today still carries
     * yesterday's counter, so it counts as 0 spend until something is recorded
     * on the new day. This makes the quota correct even when the daily cron is
     * late or missing: cron is a hygiene job, not a correctness dependency.
     *
     * A blank reset_day is the pre-reset-day column default (and what existing
     * rows/tests carry): it means "no day stamp yet", so the raw counter is
     * used as-is. Only a real, stale stamp triggers the lazy rollover.
     *
     * @param array{reset_day:string,spend_usd_today:float} $row
     */
    function api_key_spend(array $row): float
    {
        $day = (string) ($row['reset_day'] ?? '');
        if ($day !== '' && $day !== cost_guard_day()) {
            return 0.0;
        }
        return (float) ($row['spend_usd_today'] ?? 0);
    }
}

if (!function_exists('api_key_hash_pending')) {
    /**
     * How many api_keys rows are still legacy prefix-only rows, i.e. their
     * key_hash is empty. A non-zero count means the migration is incomplete:
     * those rows still authenticate on the prefix alone.
     */
    function api_key_hash_pending(): int
    {
        $row = db_row("SELECT COUNT(*) AS n FROM api_keys WHERE key_hash = '' OR key_hash IS NULL");
        return (int) ($row['n'] ?? 0);
    }
}

if (!function_exists('api_key_set_hash')) {
    /**
     * Store the sha256 of the full key on a row, so it authenticates by hash
     * rather than by prefix. The full key is used only to compute the hash and
     * is never written to the database or a log.
     */
    function api_key_set_hash(int $id, string $fullKey): void
    {
        db_exec(
            'UPDATE api_keys SET key_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [hash('sha256', $fullKey), $id]
        );
    }
}

if (!function_exists('api_key_is_byok')) {
    /**
     * True when the key is the visitor's own rather than a server key.
     *
     * An empty key is not BYOK - it is no key at all, and callers must treat
     * it as "no credentials" rather than "the visitor's credentials".
     */
    function api_key_is_byok(string $key): bool
    {
        if ($key === '') {
            return false;
        }
        return api_key_lookup($key) === null;
    }
}

if (!function_exists('api_key_tools')) {
    /**
     * The tools a server key may call. Empty for a BYOK key: a visitor's own
     * key is not governed by the operator's table.
     *
     * @return list<string>
     */
    function api_key_tools(string $key): array
    {
        $row = api_key_lookup($key);
        if ($row === null) {
            return [];
        }
        $tools = array_map('trim', explode(',', $row['allowed_tools']));
        return array_values(array_filter($tools, static fn (string $t): bool => $t !== ''));
    }
}

if (!function_exists('api_key_can_call')) {
    /**
     * Whether a key is permitted to call this tool.
     *
     * A BYOK key is allowed: the visitor brought their own credential and
     * pays for the call, so the operator's table does not apply. A server key
     * must be granted the tool explicitly and must be within its quota.
     *
     * @return array{allowed:bool,reason:string}
     */
    function api_key_can_call(string $key, string $tool): array
    {
        if ($key === '') {
            return ['allowed' => false, 'reason' => 'no key'];
        }
        // Lazy rollover: observe the UTC day boundary even when the nightly cron
        // is late or missing. The stamp is the source of truth.
        api_key_rollover_if_new_day();
        $row = api_key_lookup($key);
        if ($row === null) {
            return ['allowed' => true, 'reason' => 'byok'];
        }
        if (!in_array($tool, api_key_tools($key), true)) {
            return ['allowed' => false, 'reason' => 'tool not permitted'];
        }
        if ($row['quota_usd_per_day'] < 0) {
            return ['allowed' => false, 'reason' => 'key blocked'];
        }
        // The spend is the CURRENT day's spend: a row whose reset_day is stale
        // still carries yesterday's counter, so it counts as 0 until something
        // is recorded on the new day.
        if ($row['quota_usd_per_day'] > 0 && api_key_spend($row) >= $row['quota_usd_per_day']) {
            return ['allowed' => false, 'reason' => 'quota exceeded'];
        }
        return ['allowed' => true, 'reason' => ''];
    }
}

if (!function_exists('api_key_record_call')) {
    /**
     * Record one tool call made with a server key.
     *
     * BYOK calls are deliberately NOT recorded: a visitor's own key must
     * never be written to the database, and its spend is the visitor's, not
     * the operator's.
     */
    function api_key_record_call(string $key, string $tool, float $costUsd): void
    {
        $row = api_key_lookup($key);
        if ($row === null) {
            return;
        }
        if ($row['quota_usd_per_day'] < 0) {
            return;
        }
        $today = cost_guard_day();
        $day = (string) ($row['reset_day'] ?? '');
        // Stale means "stamped with a real day that is not today". A blank
        // reset_day is the pre-column default: no day stamp yet, so the raw
        // counter stands until the daily cron stamps it.
        $stale = ($day !== '' && $day !== $today);
        $spend = $stale ? 0.0 : (float) ($row['spend_usd_today'] ?? 0);
        if ($row['quota_usd_per_day'] > 0 && $spend >= $row['quota_usd_per_day']) {
            return;
        }
        db_exec(
            'INSERT INTO api_key_usage (key_prefix, tool, cost_usd) VALUES (?, ?, ?)',
            [$row['prefix'], $tool, round($costUsd, 6)]
        );
        // A stale row is rolled over here rather than added to: yesterday's
        // spend must not be carried into today's counter.
        if ($stale) {
            db_exec(
                'UPDATE api_keys SET spend_usd_today = ?, reset_day = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                [round($costUsd, 6), $today, $row['id']]
            );
            return;
        }
        // A blank reset_day is the pre-column default: the raw counter may be
        // from a day with no stamp, so stamping today makes the row explicit
        // and gives the daily rollover (api_key_rollover_if_new_day /
        // api_key_daily_reset) a day to compare against.
        if ($day === '') {
            db_exec(
                'UPDATE api_keys SET spend_usd_today = spend_usd_today + ?, reset_day = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                [round($costUsd, 6), $today, $row['id']]
            );
            return;
        }
        db_exec(
            'UPDATE api_keys SET spend_usd_today = spend_usd_today + ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [round($costUsd, 6), $row['id']]
        );
    }
}

if (!function_exists('api_key_quota')) {
    /**
     * @return array{quota:float,spend:float}
     */
    function api_key_quota(string $key): array
    {
        $row = api_key_lookup($key);
        if ($row === null) {
            return ['quota' => 0, 'spend' => 0];
        }
        return [
            'quota' => $row['quota_usd_per_day'],
            'spend' => api_key_spend($row),
        ];
    }
}

if (!function_exists('api_key_rollover_if_new_day')) {
    /**
     * Clear the spend counter on every row still stamped with a day that is
     * not today, then stamp that row with today. Call this before recording
     * or reading key spend so the UTC day boundary is observed even when the
     * nightly cron (tools/api_key_reset.php) is late or missing: the stamp is
     * the source of truth, the cron stays a hygiene job.
     *
     * Day-aware, like api_key_daily_reset(): only rows with reset_day <> today
     * are touched, so a second call on the same day does not wipe spend that
     * was recorded since the first.
     */
    function api_key_rollover_if_new_day(): void
    {
        $today = cost_guard_day();
        db_exec(
            'UPDATE api_keys SET spend_usd_today = 0, reset_day = ? WHERE reset_day <> ?',
            [$today, $today]
        );
    }
}

if (!function_exists('api_key_daily_reset')) {
    /**
     * Reset today's spend for every server key. Called by the daily cron.
     *
     * Blind: it clears spend_usd_today on EVERY row - including the
     * pre-column blank-day rows that api_key_rollover_if_new_day() leaves
     * alone - and stamps every row with today, so the next cron run on the
     * same day does not wipe spend recorded since this one.
     */
    function api_key_daily_reset(): void
    {
        $today = cost_guard_day();
        db_exec(
            'UPDATE api_keys SET spend_usd_today = 0, reset_day = ?',
            [$today]
        );
    }
}

/* ------------------------------------------------------------------ *
 * BYOK - the visitor's own key
 * ------------------------------------------------------------------ */

if (!function_exists('byok_key')) {
    /**
     * The BYOK key for this request, or null.
     *
     * Read from the X-API-Key header, or from an Authorization: Bearer token
     * when the header is absent. The value lives in a request-scoped global
     * and is never written to the database or to a log line.
     */
    function byok_key(): ?string
    {
        if (array_key_exists('chataiops_byok_key', $GLOBALS)) {
            $cached = $GLOBALS['chataiops_byok_key'];
            return $cached === null ? null : (string) $cached;
        }

        $header = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
        if ($header === '') {
            $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
            if (stripos($auth, 'bearer ') === 0) {
                $header = trim(substr($auth, 7));
            }
        }
        $header = trim($header);
        // A key long enough to be a real credential, and short enough not to
        // be a pasted document.
        $key = ($header !== '' && strlen($header) <= 512) ? $header : null;
        $GLOBALS['chataiops_byok_key'] = $key;
        return $key;
    }
}

if (!function_exists('byok_set_key')) {
    /**
     * Override the BYOK key for this request. Used by the tests and by any
     * endpoint that accepts the key in the request body instead of a header.
     */
    function byok_set_key(?string $key): void
    {
        $key = $key === null ? null : trim($key);
        if ($key !== null && ($key === '' || strlen($key) > 512)) {
            $key = null;
        }
        $GLOBALS['chataiops_byok_key'] = $key;
    }
}

if (!function_exists('byok_effective_key')) {
    /**
     * The key to use for a provider call: the visitor's own key when they
     * sent one, otherwise the server's key for this model.
     *
     * @return string The key, or '' when neither is available.
     */
    function byok_effective_key(array $model): string
    {
        $visitor = byok_key();
        if ($visitor !== null && $visitor !== '') {
            return $visitor;
        }
        return (string) (env((string) ($model['api_key_env_var'] ?? '')) ?? '');
    }
}
