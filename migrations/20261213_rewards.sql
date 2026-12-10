-- chataiopensource migration: 20261213_rewards.sql
--
-- Community Rewards: members earn a share of the site's ad revenue by being
-- active (views, battles, votes, shares). Activity is attributed to an
-- anonymous device-generated member id (no account needed) and recorded in a
-- ledger. The estimated payout is a fraction of a configured monthly ad pool,
-- proportional to a member's points. Real payout requires importing the ad
-- network's actual revenue report (admin reconcile) - this table stores the
-- points and the math that drives the member-facing estimate.
--
-- Apply with: php migrate.php   (idempotent)

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS rewards_members (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS rewards_ledger (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL,
    kind TEXT NOT NULL,
    points INTEGER NOT NULL DEFAULT 0,
    amount_usd_cents INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_rewards_member ON rewards_ledger(member_id, created_at);
CREATE INDEX IF NOT EXISTS idx_rewards_kind ON rewards_ledger(kind);
