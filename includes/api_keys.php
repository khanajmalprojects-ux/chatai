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

if (!function_exists('api_key_lookup')) {
    /**
     * The api_keys row for a server key, or null when the key is BYOK.
     *
     * @return array{id:int,prefix:string,allowed_tools:string,quota_usd_per_day:float,spend_usd_today:float}|null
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
        // ORDER BY length(prefix) DESC: when prefixes overlap, the most
        // specific one must win, not whichever row the planner returns first.
        $row = db_row(
            'SELECT id, prefix, allowed_tools, quota_usd_per_day, spend_usd_today
               FROM api_keys
              WHERE length(prefix) > 0 AND substr(?, 1, length(prefix)) = prefix
              ORDER BY length(prefix) DESC
              LIMIT 1',
            [$key]
        );
        if ($row === null) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'prefix' => (string) $row['prefix'],
            'allowed_tools' => (string) ($row['allowed_tools'] ?? ''),
            'quota_usd_per_day' => (float) ($row['quota_usd_per_day'] ?? 0),
            'spend_usd_today' => (float) ($row['spend_usd_today'] ?? 0),
        ];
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
        if ($row['quota_usd_per_day'] > 0 && $row['spend_usd_today'] >= $row['quota_usd_per_day']) {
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
        if ($row['quota_usd_per_day'] > 0 && $row['spend_usd_today'] >= $row['quota_usd_per_day']) {
            return;
        }
        db_exec(
            'INSERT INTO api_key_usage (key_prefix, tool, cost_usd) VALUES (?, ?, ?)',
            [$row['prefix'], $tool, round($costUsd, 6)]
        );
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
            'spend' => $row['spend_usd_today'],
        ];
    }
}

if (!function_exists('api_key_daily_reset')) {
    /** Reset today's spend for every server key. Called by the daily cron. */
    function api_key_daily_reset(): void
    {
        db_exec('UPDATE api_keys SET spend_usd_today = 0');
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
