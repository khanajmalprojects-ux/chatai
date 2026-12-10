-- chataiopensource migration: 20260930_gemma_free_models.sql
--
-- Registers the two Google Gemma :free models that the 2026-09-30 catalogue
-- survey found answering real completions ("OK" to the probe prompt) on this
-- deployment's OpenRouter key.
--
-- The earlier free-models migration deliberately excluded google/gemma-4-*:free
-- because every completion attempt 429'd at the time. The rate limit has since
-- cleared and both models now complete, so the exclusion is lifted here rather
-- than edited there: migrations are history, and history should show the limit
-- clearing, not pretend it never happened.
--
-- Still excluded, and why:
--   * thinkingmachines/inkling:free, thinkingmachines/inkling-small:free
--     HTTP 403: "only available on agentic harnesses". Listed as free but not
--     servable on this key, so registering them would only add battles that
--     always fail into fallback.
--   * nvidia/nemotron-3.5-content-safety:free
--     Answers, but only with safety ratings ("User Safety: ... / Response
--     Safety: ..."). A classifier is not a battle model.
--
-- Apply with: php migrate.php
-- Idempotent: UNIQUE (api_endpoint, api_model_id) makes re-runs a no-op.

INSERT OR IGNORE INTO models
    (name, provider, api_model_id, api_endpoint, api_key_env_var,
     elo_rating, wins, losses, ties, active, org, license, params,
     context_length, release_date, modalities, input_price_per_1M,
     output_price_per_1M, supports_vision, supports_search, bt_rating, model_type)
VALUES
    ('Gemma 4 26B', 'OpenRouter', 'google/gemma-4-26b-a4b-it:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Google', 'Gemma Terms of Use', '26B-A4B', 262144, '2026-04', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Gemma 4 31B', 'OpenRouter', 'google/gemma-4-31b-it:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Google', 'Gemma Terms of Use', '31B', 262144, '2026-04', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat');
