-- LLM spend ledger (Phase D). Every live (non-mock) provider call records an
-- estimated cost so the site can see what it actually spends and enforce the
-- daily budget guard in includes/llm.php. Tokens come from the provider's
-- usage block when present, otherwise from a characters-per-token estimate;
-- cost uses the model's input/output price per 1M tokens from the models table.
CREATE TABLE IF NOT EXISTS llm_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    model_id INTEGER NOT NULL DEFAULT 0,
    tokens_in INTEGER NOT NULL DEFAULT 0,
    tokens_out INTEGER NOT NULL DEFAULT 0,
    est_cost_usd REAL NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_llm_usage_created ON llm_usage(created_at);
