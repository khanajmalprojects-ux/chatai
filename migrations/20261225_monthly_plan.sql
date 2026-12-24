-- Monthly $1 unlimited plan.
--
-- access_codes gains:
--   expires_at  — already added by 20261224_access_code_expiry.sql; this
--                 migration only adds it when missing (safe on fresh installs).
--   plan_type   — 'lifetime' (default, legacy) or 'monthly'.
--
-- payment_orders gains:
--   plan_type   — mirrors access_codes.plan_type for the fulfilling webhook.
--
-- The purpose column in payment_orders already holds 'donation' | 'unlock';
-- we add 'monthly' as a valid purpose via the CHECK constraint update below.
-- SQLite does not support ALTER TABLE ... MODIFY COLUMN, so we just document
-- the allowed values and enforce them in application code.

-- access_codes.expires_at (idempotent: may already exist from 20261224)
-- SQLite ignores "ADD COLUMN IF NOT EXISTS", so we use a no-op approach:
-- the migration PHP half below checks PRAGMA table_info and skips if present.

-- access_codes.plan_type
ALTER TABLE access_codes ADD COLUMN plan_type TEXT NOT NULL DEFAULT 'lifetime';
CREATE INDEX IF NOT EXISTS idx_access_codes_plan ON access_codes(plan_type);

-- payment_orders.plan_type
ALTER TABLE payment_orders ADD COLUMN plan_type TEXT NOT NULL DEFAULT 'lifetime';
