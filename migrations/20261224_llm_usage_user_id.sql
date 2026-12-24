-- chataiopensource - add user_id to llm_usage for per-user token tracking
--
-- Adds a user_id column to llm_usage so chat/token spend can be attributed
-- to the subscribing user. Idempotent: add_column skips columns that already
-- exist (no-op on fresh installs where schema.sql already declares it).

ALTER TABLE llm_usage ADD COLUMN user_id INTEGER NOT NULL DEFAULT 0;

CREATE INDEX IF NOT EXISTS idx_llm_usage_user ON llm_usage(user_id, created_at);
