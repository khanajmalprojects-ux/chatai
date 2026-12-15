-- chataiopensource migration: 20261215_explicit_model_prices.sql
--
-- Give every model an explicit price. The free-only gate (model_has_cost in
-- includes/db.php) is fail-closed: a NULL price means "unknown" and the model
-- is ineligible for server-funded access. That is correct, but it left 24
-- models in limbo -- active in the roster yet never served. This migration
-- records a real price for each so the gate's answer is a decision, not an
-- accident of missing data.
--
-- Policy:
--   * Local mock models (provider 'Local') cost nothing to run: 0 / 0.
--   * Direct paid providers (Cohere, Mistral, DeepSeek, Together, Fireworks,
--     SambaNova, Cerebras, NVIDIA, AI21, Anyscale) charge per token. Their
--     published list prices are recorded so the gate excludes them from the
--     free pool on purpose. They stay inactive or demo-only.
--   * Groq direct models 1 and 2 and Google model 5 are served on the
--     operator's own key. Groq's free tier and Google AI Studio's free tier
--     are quota-limited rather than per-token billed, so they are recorded
--     as 0 / 0 -- but only while the operator keeps them on a free tier.
--     If either account moves to paid billing, set a real price here and
--     the gate will exclude them automatically.
--
-- Prices are USD per 1M tokens, published list prices at time of writing.
-- They are a gate input, not a billing ledger: llm_cost_per_million() reads
-- the same columns for spend reporting.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

-- Local mock models: no upstream call, no cost.
UPDATE models SET input_price_per_1M = 0, output_price_per_1M = 0
 WHERE provider = 'Local' AND (input_price_per_1M IS NULL OR output_price_per_1M IS NULL);

-- Free-tier direct models (Groq free tier, Google AI Studio free tier).
UPDATE models SET input_price_per_1M = 0, output_price_per_1M = 0
 WHERE id IN (1, 2, 5);

-- Paid direct providers: published list prices (USD / 1M tokens).
UPDATE models SET input_price_per_1M = 0.15, output_price_per_1M = 0.60
 WHERE id = 7;   -- Cohere Command R
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.40
 WHERE id = 30;  -- Cohere Command R7B
UPDATE models SET input_price_per_1M = 0.30, output_price_per_1M = 1.20
 WHERE id = 31;  -- Cohere Command R+
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20
 WHERE id = 32;  -- Cohere Command A Vision
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.60
 WHERE id = 6;   -- Mistral Small
UPDATE models SET input_price_per_1M = 0.07, output_price_per_1M = 0.07
 WHERE id = 29;  -- Mistral Ministral 8B
UPDATE models SET input_price_per_1M = 0.27, output_price_per_1M = 1.10
 WHERE id = 11;  -- DeepSeek Chat
UPDATE models SET input_price_per_1M = 0.88, output_price_per_1M = 0.88
 WHERE id = 13;  -- Together Llama 3.3 70B Turbo
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20
 WHERE id = 14;  -- Fireworks Llama 3.1 8B
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.10
 WHERE id = 12;  -- SambaNova Llama 3.3 70B
UPDATE models SET input_price_per_1M = 0.05, output_price_per_1M = 0.05
 WHERE id = 15;  -- Cerebras Llama 3.1 8B
UPDATE models SET input_price_per_1M = 0.04, output_price_per_1M = 0.04
 WHERE id = 16;  -- NVIDIA Nemotron 3.5 Lightning
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.10
 WHERE id = 17;  -- AI21 Jamba Mini
UPDATE models SET input_price_per_1M = 0.15, output_price_per_1M = 0.15
 WHERE id = 18;  -- Anyscale Llama 3.1 8B
UPDATE models SET input_price_per_1M = 0.05, output_price_per_1M = 0.05
 WHERE id = 3;   -- OpenRouter Llama 3.1 8B (non-:free variant)
UPDATE models SET input_price_per_1M = 0.05, output_price_per_1M = 0.05
 WHERE id = 4;   -- OpenRouter Qwen 2.5 7B (non-:free variant)
