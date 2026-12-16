-- chataiopensource migration: 20261217_deactivate_removed_models.sql
--
-- Deactivate models whose upstream provider has REMOVED them.
--
-- Verified live on 2026-12-17 by calling each provider's chat endpoint with
-- the model's own api_model_id. Only models that answered "does not exist",
-- "has been decommissioned" or "is no longer available" are listed here.
--
-- A model that merely rate-limits (HTTP 429), needs a subscription (HTTP 402),
-- is consent-gated (HTTP 403) or is missing a key is NOT removed, so those
-- rows stay active and are deliberately absent from this list:
--
--   google/gemma-4-31b-it:free          OpenRouter 429 (upstream rate limit)
--   google/gemma-4-26b-a4b-it:free       OpenRouter 429 (upstream rate limit)
--   google/gemini-2.5-flash-image        OpenRouter 402 (needs credits)
--   openrouter/auto                      OpenRouter 402 (needs credits)
--   openrouter/free:free                 OpenRouter 200 (works)
--   command-r / command-r-plus /         Cohere 429 (trial key quota)
--     command-light / command-a-03-2025
--   meta-llama/Meta-Llama-3.1-8B-        Together 401 (key invalid)
--     Instruct-Turbo, meta-llama/
--     Llama-3.3-70B-Instruct-Turbo
--   gemini-3.1-flash-lite:free           UnoRouter 403 (consent required)
--
-- The rows are kept (not deleted) so their Elo history is preserved and an
-- admin can re-enable them if the upstream model returns.
--
-- Rows are matched by (provider, api_model_id), NOT by id: ids are only
-- stable within one database. In the production DB these models are ids
-- 61-68, but in a fresh schema.sql seed ids 62/63 are the Agent Arena demo
-- models - an id-based UPDATE deactivated them and emptied the agent pool in
-- the test suite.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

UPDATE models SET active = 0
 WHERE (provider = 'Groq' AND api_model_id = 'llama-3.1-8b-instant')
    OR (provider = 'Groq' AND api_model_id = 'llama-3.3-70b-versatile')
    OR (provider = 'Groq' AND api_model_id = 'qwen/qwen3.6-27b')
    OR (provider = 'Groq' AND api_model_id = 'minimaxai/minimax-m2.7')
    OR (provider = 'Groq' AND api_model_id = 'gemma2-9b-it')
    OR (provider = 'Groq' AND api_model_id = 'deepseek-r1-distill-llama-70b')
    OR (provider = 'Groq' AND api_model_id = 'mistral-saba-24b')
    OR (provider = 'Groq' AND api_model_id = 'llama3-8b-8192')
    OR (provider = 'Groq' AND api_model_id = 'mixtral-8x7b-32768')
    OR (provider = 'Groq' AND api_model_id = 'moonshotai/kimi-k2')
    OR (provider = 'OpenRouter' AND api_model_id = 'meta-llama/llama-3.1-8b-instruct:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'meta-llama/llama-4-scout:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'qwen/qwen3.8-27b:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'google/gemini-2.0-flash-exp:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'deepseek/deepseek-v4-flash-0731:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'nvidia/nemotron-3-super-120b-a12b:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'nvidia/nemotron-3.5-content-safety:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'thinkingmachines/inkling:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'thinkingmachines/inkling-small:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'nex-agi/nex-n2.5-pro:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'nex-agi/nex-n2.5-mini:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'inclusionai/ling-3.0-flash-vl:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'inclusionai/ling-3.0-flash-fin:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'inclusionai/ling-3.0-flash-sante:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'cohere/north-mini-code:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'liquid/lfm-2.5-2.6b:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'poolside/laguna-s-2.1:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'poolside/laguna-xs-2.1:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'dots-studio/dots-3-note-preview:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'z-ai/glm-5.2:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'meta-llama/llama-3-8b-instruct:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'qwen/qwen3-4b:free')
    OR (provider = 'OpenRouter' AND api_model_id = 'stealth/space-bunny-alpha')
    OR (provider = 'OpenRouter' AND api_model_id = 'google/gemma-3-27b-it:free');
