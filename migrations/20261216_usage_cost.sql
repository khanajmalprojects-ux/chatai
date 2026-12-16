-- chataiopensource migration: 20261216_usage_cost.sql
--
-- Daily spend ledger for the cost guard (Phase 1).
--
-- llm_usage (20261216_llm_usage.sql) already records per-call estimated cost,
-- but it is a raw append-only log: summing it per day is O(rows) and it
-- cannot express a budget that is *enforced* rather than merely reported.
--
-- This table is the guard's own state: one row per UTC day, holding the spend
-- so far and the cap that applies to it. The guard reads and writes this row
-- on every paid call, so the check is a single indexed read instead of a scan
-- over the whole ledger.
--
-- The cap is stored per row rather than read from .env so that the cap that
-- was actually in force when the spend happened is recoverable later. A row
-- whose cap is NULL means "the global budget was in force"; a row with a
-- positive cap means a stricter per-key or per-day limit applied.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS cost_guard_daily (
    day TEXT PRIMARY KEY,
    spend_usd REAL NOT NULL DEFAULT 0,
    calls INTEGER NOT NULL DEFAULT 0,
    -- The cap in force for this day, in USD. NULL = the global budget applies.
    cap_usd REAL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Budget alerts: one row per threshold crossing, so an operator can see that
-- the guard fired without having to reconstruct it from the ledger.
CREATE TABLE IF NOT EXISTS cost_guard_alerts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    day TEXT NOT NULL,
    threshold_pct INTEGER NOT NULL,
    spend_usd REAL NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_cost_guard_alerts_day ON cost_guard_alerts(day);