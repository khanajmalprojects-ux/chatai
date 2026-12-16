<?php
declare(strict_types=1);

/**
 * chataiopensource - daily spend guard (Phase 1).
 *
 * The guard tracks today's estimated spend in cost_guard_daily and blocks
 * paid calls once the cap is reached. It is a separate, coarser limit than
 * the per-key quotas in includes/api_keys.php: the guard enforces the global
 * budget (CHATAIOPS_DAILY_BUDGET_USD), while a per-key quota can cap one key
 * below that budget.
 *
 * The cap is stored per row rather than read from .env so that the cap that
 * was actually in force when the spend happened is recoverable later. A row
 * whose cap is NULL means "the global budget was in force"; a row with a
 * positive cap means a stricter per-key or per-day limit applied.
 *
 * Threshold alerts are recorded in cost_guard_alerts so an operator can see
 * that the guard fired without having to reconstruct it from the ledger.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/env.php';

if (!function_exists('cost_guard_day')) {
    /** Today's UTC date, YYYY-MM-DD. */
    function cost_guard_day(): string
    {
        return gmdate('Y-m-d');
    }
}

if (!function_exists('cost_guard_cap')) {
    /**
     * The global daily cap in USD. 0 means no paid calls at all: only models
     * priced at $0 per 1M tokens (free tiers) may run. A positive value allows
     * up to that much paid spend per day.
     */
    function cost_guard_cap(): float
    {
        $raw = trim((string) env('CHATAIOPS_DAILY_BUDGET_USD', '0'));
        // is_numeric, not a (float) cast: a cast partially parses typos such
        // as "10usd" into 10.0, silently enabling spend the operator never
        // asked for. Anything that is not a clean number is a cap of 0.
        if (!is_numeric($raw)) {
            return 0.0;
        }
        $v = (float) $raw;
        // A value above the ceiling is a typo or a runaway, not a budget:
        // "1e308" would otherwise disable the guard entirely.
        return is_finite($v) && $v > 0 && $v <= 100000.0 ? $v : 0.0;
    }
}

if (!function_exists('cost_guard_today')) {
    /**
     * Today's spend row, creating it if needed.
     *
     * @return array{day:string,spend_usd:float,calls:int,cap_usd:?float}
     */
    function cost_guard_today(): array
    {
        $day = cost_guard_day();
        $row = db_row('SELECT day, spend_usd, calls, cap_usd FROM cost_guard_daily WHERE day = ?', [$day]);
        if ($row === null) {
            $cap = cost_guard_cap();
            // ON CONFLICT DO NOTHING: two concurrent first-requests of a UTC
            // day would otherwise both insert the same primary key, and the
            // loser would raise a UNIQUE violation - a 500 on the chat path,
            // which has no try/catch around this call.
            db_exec(
                'INSERT INTO cost_guard_daily (day, spend_usd, calls, cap_usd) VALUES (?, 0, 0, ?)
                 ON CONFLICT(day) DO NOTHING',
                [$day, $cap > 0 ? $cap : null]
            );
            // Re-read: if another request inserted the row first, its values
            // are the ones that count.
            $row = db_row('SELECT day, spend_usd, calls, cap_usd FROM cost_guard_daily WHERE day = ?', [$day]);
            if ($row === null) {
                return ['day' => $day, 'spend_usd' => 0.0, 'calls' => 0, 'cap_usd' => $cap > 0 ? $cap : null];
            }
        }
        return [
            'day' => (string) $row['day'],
            'spend_usd' => (float) ($row['spend_usd'] ?? 0),
            'calls' => (int) ($row['calls'] ?? 0),
            'cap_usd' => $row['cap_usd'] !== null ? (float) $row['cap_usd'] : null,
        ];
    }
}

if (!function_exists('cost_guard_spend_today')) {
    /** Sum of today's estimated spend in USD. */
    function cost_guard_spend_today(): float
    {
        return cost_guard_today()['spend_usd'];
    }
}

if (!function_exists('cost_guard_exceeded')) {
    /**
     * True when today's spend has reached the cap. A cap of 0 means paid spend
     * is disabled entirely, so any positive spend exceeds it.
     */
    function cost_guard_exceeded(): bool
    {
        $cap = cost_guard_cap();
        if ($cap <= 0) {
            return true;
        }
        return cost_guard_spend_today() >= $cap;
    }
}

if (!function_exists('cost_guard_record')) {
    /**
     * Record one paid call's estimated cost. Fires a threshold alert the first
     * time today's spend crosses 50%, 80% or 100% of the cap.
     */
    function cost_guard_record(float $costUsd): void
    {
        if ($costUsd <= 0) {
            return;
        }
        $today = cost_guard_today();
        $day = $today['day'];
        $before = $today['spend_usd'];
        $after = $before + $costUsd;

        db_exec(
            'UPDATE cost_guard_daily SET spend_usd = spend_usd + ?, calls = calls + 1, updated_at = CURRENT_TIMESTAMP WHERE day = ?',
            [round($costUsd, 6), $day]
        );

        $cap = cost_guard_cap();
        if ($cap > 0) {
            foreach ([50, 80, 100] as $pct) {
                $threshold = $cap * $pct / 100;
                if ($before < $threshold && $after >= $threshold) {
                    // NOT EXISTS: two concurrent calls can both observe spend
                    // below the threshold and both try to fire the alert. The
                    // guard keeps it to one row per day/threshold without
                    // needing a unique index on the alerts table.
                    db_exec(
                        'INSERT INTO cost_guard_alerts (day, threshold_pct, spend_usd)
                         SELECT ?, ?, ?
                         WHERE NOT EXISTS (
                             SELECT 1 FROM cost_guard_alerts WHERE day = ? AND threshold_pct = ?
                         )',
                        [$day, $pct, round($after, 6), $day, $pct]
                    );
                }
            }
        }
    }
}

if (!function_exists('cost_guard_alerts_today')) {
    /**
     * @return list<array{threshold_pct:int,spend_usd:float,created_at:string}>
     */
    function cost_guard_alerts_today(): array
    {
        $rows = db_all(
            'SELECT threshold_pct, spend_usd, created_at FROM cost_guard_alerts WHERE day = ? ORDER BY id',
            [cost_guard_day()]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'threshold_pct' => (int) ($row['threshold_pct'] ?? 0),
                'spend_usd' => (float) ($row['spend_usd'] ?? 0),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
        return $out;
    }
}
