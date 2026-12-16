-- chataiopensource migration: 20261216_api_keys.sql
--
-- API key permissions, quotas and usage logging (Phase 1).
--
-- The api_keys table is authoritative for what the *server's own* provider
-- keys may do. A key is matched by prefix rather than by full value: one row
-- can cover several tools (CHATAIOPS_GROQ_API_KEY serves both the text and
-- vision endpoints), and an operator can rotate the suffix in .env without
-- needing a migration.
--
-- A key that matches no row is treated as BYOK (bring-your-own-key): the
-- visitor's own provider key, used for that one request and never written to
-- the database. See includes/api_keys.php.
--
-- Quotas are per-key, per-day, in USD. 0 means unlimited; -1 blocks the key
-- outright. The global daily budget (includes/cost_guard.php) is a separate,
-- coarser limit: a quota can cap one key below the global budget, or block a
-- key that the global budget would still fund.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    -- The stored prefix, NOT the full key. A prefix match is intentional: it
    -- lets one row cover multiple tools, and it lets an operator rotate the
    -- suffix in .env without a migration.
    prefix TEXT NOT NULL UNIQUE,
    -- Which tools this key may call (web_search, imagegen, ...). Comma
    -- separated. Empty means no tools are permitted. The names come from
    -- includes/tools.php.
    allowed_tools TEXT NOT NULL DEFAULT '',
    -- Daily spend cap for this key, in USD. 0 = unlimited, -1 = blocked.
    quota_usd_per_day REAL NOT NULL DEFAULT 0 CHECK (quota_usd_per_day >= -1),
    -- Spend attributed to this key today, in USD. Reset by the daily cron.
    spend_usd_today REAL NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_api_keys_prefix ON api_keys(prefix);

-- Usage log: one row per tool call made with a server key. BYOK calls are
-- deliberately NOT recorded here - a visitor's own key must never be written
-- to the database, and its spend is the visitor's, not the operator's.
CREATE TABLE IF NOT EXISTS api_key_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_prefix TEXT NOT NULL,
    tool TEXT NOT NULL,
    cost_usd REAL NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_api_key_usage_prefix ON api_key_usage(key_prefix);
CREATE INDEX IF NOT EXISTS idx_api_key_usage_created ON api_key_usage(created_at);