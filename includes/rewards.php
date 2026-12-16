<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/env.php';

/**
 * chataiopensource - Community Rewards.
 *
 * Members earn points for browsing the site, running battles, voting and
 * sharing. Points are a claim on a share of the monthly ad pool: your share =
 * (your points / total points) * pool. The pool is configured by env
 * (CHATAIOPS_REWARD_POOL_USD); it defaults to a placeholder that the owner
 * updates once the ad network reports real revenue.
 *
 * There are no accounts. A member is an anonymous, device-generated id, so the
 * ledger is intentionally private and low-stakes.
 */

if (!function_exists('rewards_kinds')) {
    /**
     * Activity kinds and their point values. Keep points small - this is a
     * goodwill share, not a currency.
     *
     * @return array<string,int>
     */
    function rewards_kinds(): array
    {
        return [
            'view' => 1,
            'battle' => 3,
            'vote' => 5,
            'share' => 2,
        ];
    }
}

if (!function_exists('rewards_normalize_member')) {
    /**
     * Validate a member id. Returns it clean, or null when malformed.
     */
    function rewards_normalize_member(mixed $id): ?string
    {
        if (!is_string($id)) {
            return null;
        }
        $id = trim($id);
        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) !== 1) {
            return null;
        }
        return $id;
    }
}

if (!function_exists('rewards_ensure_member')) {
    function rewards_ensure_member(string $memberId): void
    {
        db_exec(
            'INSERT OR IGNORE INTO rewards_members (member_id) VALUES (:m)',
            [':m' => $memberId]
        );
    }
}

if (!function_exists('rewards_record')) {
    /**
     * Record an activity event. Returns the points awarded, or 0 when the kind
     * is unknown or the member id is malformed.
     */
    function rewards_record(string $memberId, string $kind): int
    {
        $kind = strtolower(trim($kind));
        $kinds = rewards_kinds();
        if (!isset($kinds[$kind])) {
            return 0;
        }
        if (rewards_normalize_member($memberId) === null) {
            return 0;
        }
        rewards_ensure_member($memberId);
        $points = $kinds[$kind];
        db_exec(
            'INSERT INTO rewards_ledger (member_id, kind, points) VALUES (:m, :k, :p)',
            [':m' => $memberId, ':k' => $kind, ':p' => $points]
        );
        return $points;
    }
}

if (!function_exists('rewards_points')) {
    /**
     * A member's total points.
     */
    function rewards_points(string $memberId): int
    {
        return (int) (db_row(
            'SELECT COALESCE(SUM(points), 0) AS n FROM rewards_ledger WHERE member_id = :m',
            [':m' => $memberId]
        )['n'] ?? 0);
    }
}

if (!function_exists('rewards_total_points')) {
    function rewards_total_points(): int
    {
        return (int) (db_row('SELECT COALESCE(SUM(points), 0) AS n FROM rewards_ledger')['n'] ?? 0);
    }
}

if (!function_exists('rewards_pool_usd_cents')) {
    /**
     * The configured monthly ad pool in USD cents.
     */
    function rewards_pool_usd_cents(): int
    {
        // Same validation as the daily budget parser: a (float) cast would
        // partially parse "10usd" as 10.0 and let "1e308" overflow the cents
        // conversion into a garbage member-facing figure.
        $raw = trim((string) env('CHATAIOPS_REWARD_POOL_USD', '0'));
        if (!is_numeric($raw)) {
            return 0;
        }
        $pool = (float) $raw;
        if (!is_finite($pool) || $pool < 0 || $pool > 100000.0) {
            return 0;
        }
        return (int) round($pool * 100);
    }
}

if (!function_exists('rewards_estimate_report')) {
    /**
     * A member-facing estimate report.
     *
     * @return array<string,mixed>
     */
    function rewards_estimate_report(string $memberId): array
    {
        $memberId = rewards_normalize_member($memberId) ?? $memberId;
        $your = rewards_points($memberId);
        $total = rewards_total_points();
        $pool = rewards_pool_usd_cents();
        $shareCents = 0;
        if ($total > 0 && $pool > 0) {
            $shareCents = (int) floor($your / $total * $pool);
        }
        return [
            'member_id' => $memberId,
            'points' => $your,
            'total_points' => $total,
            'pool_usd_cents' => $pool,
            'share_usd_cents' => $shareCents,
            'estimate' => $pool > 0,
        ];
    }
}
