-- chataiopensource migration: 20261215_explicit_model_prices.sql
--
-- Give every model an explicit price. The free-only gate (model_has_cost in
-- includes/db.php) is fail-closed: a NULL price means "unknown" and the model
-- is ineligible for server-funded access. That is correct, but it left models
-- in limbo -- active in the roster yet never served. This migration records a
-- real price for each so the gate's answer is a decision, not an accident of
-- missing data.
--
-- Policy:
--   * Local mock models (provider 'Local') cost nothing to run: 0 / 0.
--   * Direct paid providers (Cohere, Mistral, DeepSeek, Together, Fireworks,
--     SambaNova, Cerebras, NVIDIA, AI21, Anyscale) charge per token. Their
--     published list prices are recorded so the gate excludes them from the
--     free pool on purpose. They stay inactive or demo-only.
--   * Groq direct models and Google model 5 are served on the operator's own
--     key. Groq's free tier and Google AI Studio's free tier are quota-limited
--     rather than per-token billed, so they are recorded as 0 / 0 -- but only
--     while the operator keeps them on a free tier. If either account moves
--     to paid billing, set a real price here and the gate will exclude them
--     automatically.
--   * Any remaining NULL-priced row (e.g. models added by later migrations on
--     a database whose row ids differ from the author's) gets a conservative
--     non-zero placeholder so the fail-closed gate keeps it out of the free
--     pool until an operator records a real price. A placeholder is honest:
--     it says "unknown", which is exactly what NULL meant.
--
-- Rows are matched by (api_model_id, api_key_env_var), NOT by id: ids are
-- only stable within one database. The production DB's ids differ from a
-- fresh schema.sql seed, and an id-based UPDATE priced the wrong rows there.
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
 WHERE (api_model_id = 'qwen/qwen3.8-27b'      AND api_key_env_var = 'CHATAIOPS_GROQ_API_KEY')
    OR (api_model_id = 'openai/gpt-oss-120b'   AND api_key_env_var = 'CHATAIOPS_GROQ_API_KEY')
    OR (api_model_id = 'gemini-3.5-flash-lite' AND api_key_env_var = 'CHATAIOPS_GEMINI_API_KEY');

-- Paid direct providers: published list prices (USD / 1M tokens).
UPDATE models SET input_price_per_1M = 0.15, output_price_per_1M = 0.60
 WHERE api_model_id = 'command-r-08-2024'        AND api_key_env_var = 'CHATAIOPS_COHERE_API_KEY';   -- Cohere Command R
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.40
 WHERE api_model_id = 'command-r7b-12-2024'      AND api_key_env_var = 'CHATAIOPS_COHERE_API_KEY';   -- Cohere Command R7B
UPDATE models SET input_price_per_1M = 0.30, output_price_per_1M = 1.20
 WHERE api_model_id = 'command-r-plus-08-2024'   AND api_key_env_var = 'CHATAIOPS_COHERE_API_KEY';   -- Cohere Command R+
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20
 WHERE api_model_id = 'command-a-vision-07-2025' AND api_key_env_var = 'CHATAIOPS_COHERE_API_KEY';   -- Cohere Command A Vision
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.60
 WHERE api_model_id = 'mistral-small-latest'     AND api_key_env_var = 'CHATAIOPS_MISTRAL_API_KEY';  -- Mistral Small
UPDATE models SET input_price_per_1M = 0.07, output_price_per_1M = 0.07
 WHERE api_model_id = 'ministral-8b-latest'      AND api_key_env_var = 'CHATAIOPS_MISTRAL_API_KEY';  -- Mistral Ministral 8B
UPDATE models SET input_price_per_1M = 0.27, output_price_per_1M = 1.10
 WHERE api_model_id = 'deepseek-chat'            AND api_key_env_var = 'CHATAIOPS_DEEPSEEK_API_KEY'; -- DeepSeek Chat
UPDATE models SET input_price_per_1M = 0.88, output_price_per_1M = 0.88
 WHERE api_model_id = 'meta-llama/Llama-3.3-70B-Instruct-Turbo' AND api_key_env_var = 'CHATAIOPS_TOGETHER_API_KEY'; -- Together Llama 3.3 70B Turbo
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20
 WHERE api_model_id = 'accounts/fireworks/models/llama-v3p1-8b-instruct' AND api_key_env_var = 'CHATAIOPS_FIREWORKS_API_KEY'; -- Fireworks Llama 3.1 8B
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.10
 WHERE api_model_id = 'Meta-Llama-3.3-70B-Instruct' AND api_key_env_var = 'CHATAIOPS_SAMBANOVA_API_KEY'; -- SambaNova Llama 3.3 70B
UPDATE models SET input_price_per_1M = 0.05, output_price_per_1M = 0.05
 WHERE api_model_id = 'llama3.1-8b'             AND api_key_env_var = 'CHATAIOPS_CEREBRAS_API_KEY';  -- Cerebras Llama 3.1 8B
UPDATE models SET input_price_per_1M = 0.04, output_price_per_1M = 0.04
 WHERE api_model_id = 'nvidia/nemotron-3.5-lightning-30b-a3b' AND api_key_env_var = 'CHATAIOPS_NVIDIA_API_KEY'; -- NVIDIA Nemotron 3.5 Lightning
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.10
 WHERE api_model_id = 'jamba-mini'              AND api_key_env_var = 'CHATAIOPS_AI21_API_KEY';      -- AI21 Jamba Mini
UPDATE models SET input_price_per_1M = 0.15, output_price_per_1M = 0.15
 WHERE api_model_id = 'meta-llama/Llama-3.1-8B-Instruct' AND api_key_env_var = 'CHATAIOPS_ANYSCALE_API_KEY'; -- Anyscale Llama 3.1 8B
UPDATE models SET input_price_per_1M = 0.05, output_price_per_1M = 0.05
 WHERE api_model_id = 'meta-llama/llama-3.1-8b-instruct' AND api_key_env_var = 'CHATAIOPS_OPENROUTER_API_KEY'; -- OpenRouter Llama 3.1 8B (non-:free variant)
UPDATE models SET input_price_per_1M = 0.05, output_price_per_1M = 0.05
 WHERE api_model_id = 'qwen/qwen-2.5-7b-instruct' AND api_key_env_var = 'CHATAIOPS_OPENROUTER_API_KEY'; -- OpenRouter Qwen 2.5 7B (non-:free variant)

-- Catch-all: any row still NULL-priced on this database gets a conservative
-- non-zero placeholder. The fail-closed gate then keeps it out of the free
-- pool until an operator records a real price. This is what makes the
-- migration safe on databases whose roster differs from the author's.
UPDATE models SET input_price_per_1M = 1.00, output_price_per_1M = 1.00
 WHERE input_price_per_1M IS NULL OR output_price_per_1M IS NULL;
