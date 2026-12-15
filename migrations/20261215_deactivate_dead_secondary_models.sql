-- chataiopensource migration: 20261215_deactivate_dead_secondary_models.sql
--
-- Deactivate secondary-key models whose upstream model no longer exists.
--
-- 20261220_wire_unused_keys wired up secondary API keys (Groq_2, OpenRouter_2,
-- Cohere_2, ...). Live verification on 2026-12-15 showed most of those model
-- ids are gone upstream:
--
--   id 61  llama-3.1-8b-instant              Groq 404 (no access)
--   id 62  llama-3.3-70b-versatile           Groq 404 (no access)
--   id 63  moonshotai/kimi-k2                Groq 404 (no access)
--   id 64  deepseek-r1-distill-llama-70b     Groq 400 (decommissioned)
--   id 66  meta-llama/llama-3.1-8b-instruct:free  OpenRouter 404 (free gone)
--   id 67  qwen/qwen3-4b:free                OpenRouter 404 (retired)
--   id 68  google/gemma-3-27b-it:free        OpenRouter 404 (free gone)
--
-- An active row for a dead model means a battle can open on it and fail.
-- The circuit breaker would eventually cool it down, but deactivating at the
-- source is honest. id 65 (Cohere command-a-03-2025 on CHATAIOPS_COHERE_API_KEY_2)
-- verified live with HTTP 200 and stays active.
--
-- The rows are kept (not deleted) so their Elo history is preserved and an
-- admin can re-enable them if the upstream model returns.
--
-- Rows are matched by (api_model_id, api_key_env_var), NOT by id: ids are
-- only stable within one database. In the production DB these models are
-- ids 61-68, but in a fresh schema.sql seed ids 62/63 are the Agent Arena
-- demo models - an id-based UPDATE deactivated them and emptied the agent
-- pool in the test suite.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

UPDATE models SET active = 0
 WHERE (api_model_id = 'llama-3.1-8b-instant'               AND api_key_env_var = 'CHATAIOPS_GROQ_API_KEY_2')
    OR (api_model_id = 'llama-3.3-70b-versatile'            AND api_key_env_var = 'CHATAIOPS_GROQ_API_KEY_2')
    OR (api_model_id = 'moonshotai/kimi-k2'                 AND api_key_env_var = 'CHATAIOPS_GROQ_API_KEY_2')
    OR (api_model_id = 'deepseek-r1-distill-llama-70b'      AND api_key_env_var = 'CHATAIOPS_GROQ_API_KEY_2')
    OR (api_model_id = 'meta-llama/llama-3.1-8b-instruct:free' AND api_key_env_var = 'CHATAIOPS_OPENROUTER_API_KEY_2')
    OR (api_model_id = 'qwen/qwen3-4b:free'                 AND api_key_env_var = 'CHATAIOPS_OPENROUTER_API_KEY_2')
    OR (api_model_id = 'google/gemma-3-27b-it:free'         AND api_key_env_var = 'CHATAIOPS_OPENROUTER_API_KEY_2');
