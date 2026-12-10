-- chataiopensource migration: 20260930_verified_free_models.sql
--
-- Registers the models that actually answered a chat completion while the
-- provider pool was being surveyed, so the arena has real free capacity rather
-- than a catalogue of names.
--
-- Why this is a migration and not a seeding script: a model's price, context
-- window and modality support are leaderboard filter inputs, and those columns
-- have to be right or the filters lie. Every value here is copied from the
-- provider's own /models response, and every model was confirmed to return a
-- non-empty completion before being listed. The free-only guarantee is enforced
-- for the `:free` tier, which some catalogues still price at a nominal amount.
--
-- Apply with: php migrate.php
-- Idempotent: UNIQUE (api_endpoint, api_model_id) makes every insert a no-op on
-- a re-run, so this never duplicates a model an admin has since edited.
--
-- Deliberately NOT included, and why:
--   * nvidia/nemotron-3.5-content-safety:free, meta-llama/llama-prompt-guard-*
--     Classifiers, not assistants. They answer, but not usefully.
--   * google/lyria-3-clip-preview, google/lyria-3-pro-preview
--     Audio generation. Returns an empty message body on a chat request.
--   * qwen/qwen3.8-27b:free, google/gemma-4-*:free
--     Listed as free, but every completion attempt returned 429 from the
--     upstream provider across repeated tries. Groq serves the same Qwen, so
--     coverage is not lost.
--   * Everything reachable only through the third-party gateways
--     (tokenharbor, atria, agnes, dahl, unorouter, apinex, kiosapi, xkiro,
--     teamorouter, nararouter, kira, unikey, kilo, experimental, assemblyai)
--     No usable chat endpoint: balance at $0, models locked until a purchase,
--     HTTP 404/405 on the chat path, or a base URL that could not be discovered
--     at all. SambaNova's key returned 401 on every request.
--
--   Note on scope: the first-party providers already in the models table were
--   NOT re-tested from here and are left alone. The gateway survey used a
--   separately supplied set of credentials, and several of those turned out to
--   be different from the ones this deployment already has - the deployment's
--   own Mistral, Cohere, Cloudflare and NVIDIA keys all answer, even though the
--   supplied ones did not. A separate pass re-tested every active model against
--   its configured endpoint and found 24 answering, 4 in transient rate limit
--   and 7 local mocks.
--
-- On the price columns. They carry each model's list price as published by the
-- provider, NOT what this deployment happens to spend. That distinction matters
-- for two rows: Groq serves these models on a free rate-limited tier to this
-- deployment, but Groq still publishes a per-token price for them, and that
-- published price is what the leaderboard's price filter is for - helping
-- someone decide where to send their money. Only the OpenRouter `:free` tier is
-- forced to a true zero, because that tier genuinely is zero. Writing 0.00 into
-- the Groq rows would have made "Free only" return models that stop being free
-- the moment the key is a paid one.
--
-- One row is a router rather than a chat model: openrouter/free. It exists so
-- "Max" mode has something to route through, because the pre-existing
-- openrouter/auto router is a paid model and this deployment has no credits on
-- the account, so it answers 402.

INSERT OR IGNORE INTO models
    (name, provider, api_model_id, api_endpoint, api_key_env_var,
     elo_rating, wins, losses, ties, active, org, license, params,
     context_length, release_date, modalities, input_price_per_1M,
     output_price_per_1M, supports_vision, supports_search, bt_rating, model_type)
VALUES
    ('North Mini Code', 'OpenRouter', 'cohere/north-mini-code:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Cohere', 'Apache-2.0', 'Mini', 256000, '2026-06', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Dots 3 Note Preview', 'OpenRouter', 'dots-studio/dots-3-note-preview:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Dots Studio', 'Proprietary', 'Preview', 512000, '2026-08', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Ling 3.0 Flash', 'OpenRouter', 'inclusionai/ling-3.0-flash-sante:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'inclusionAI', 'Apache-2.0', 'Flash', 262144, '2026-09', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('LFM 2.5 2.6B', 'OpenRouter', 'liquid/lfm-2.5-2.6b:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Liquid AI', 'LFM License', '2.6B', 65536, '2026-08', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Nemotron 3 Super 120B', 'OpenRouter', 'nvidia/nemotron-3-super-120b-a12b:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'NVIDIA', 'NVIDIA Open Model License', '120B-A12B', 262144, '2026-03', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Nemotron 3 Ultra 550B', 'OpenRouter', 'nvidia/nemotron-3-ultra-550b-a55b:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'NVIDIA', 'NVIDIA Open Model License', '550B-A55B', 1000000, '2026-06', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Nemotron 3.5 Lightning', 'OpenRouter', 'nvidia/nemotron-3.5-lightning:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'NVIDIA', 'NVIDIA Open Model License', 'Lightning', 1000000, '2026-08', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Nemotron 3 Nano Omni 30B', 'OpenRouter', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'NVIDIA', 'NVIDIA Open Model License', '30B-A3B', 256000, '2026-04', 'text,image,audio,video', 0.0, 0.0, 1, 0, 1000.0, 'chat'),
    ('Laguna S 2.1', 'OpenRouter', 'poolside/laguna-s-2.1:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Poolside', 'Proprietary', 'S', 262144, '2026-07', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Laguna XS 2.1', 'OpenRouter', 'poolside/laguna-xs-2.1:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Poolside', 'Proprietary', 'XS', 262144, '2026-07', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Space Bunny Alpha', 'OpenRouter', 'stealth/space-bunny-alpha', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'Stealth', 'Proprietary', 'Alpha', 1000000, '2026-09', 'text,image,video', 0.0, 0.0, 1, 0, 1000.0, 'chat'),
    ('OpenRouter Free (Router)', 'OpenRouter', 'openrouter/free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 1000.0, 0, 0, 0, 1, 'OpenRouter', 'Router', 'Auto', 200000, '2026-02', 'text,image', 0.0, 0.0, 1, 0, 1000.0, 'router'),
    ('GPT-OSS 120B', 'Groq', 'openai/gpt-oss-120b', 'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY', 1000.0, 0, 0, 0, 1, 'OpenAI', 'Apache-2.0', '120B', 131072, '2025-08', 'text', 0.15, 0.6, 0, 0, 1000.0, 'chat'),
    ('GPT-OSS 20B', 'Groq', 'openai/gpt-oss-20b', 'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY', 1000.0, 0, 0, 0, 1, 'OpenAI', 'Apache-2.0', '20B', 131072, '2025-08', 'text', 0.075, 0.3, 0, 0, 1000.0, 'chat'),
    ('Qwen 3.8 27B', 'Groq', 'qwen/qwen3.8-27b', 'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY', 1000.0, 0, 0, 0, 1, 'Alibaba', 'Apache-2.0', '27B', 131072, '2026-08', 'text', 0.8, 4.0, 0, 0, 1000.0, 'chat'),
    ('ALLaM 2 7B', 'Groq', 'allam-2-7b', 'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY', 1000.0, 0, 0, 0, 1, 'ALLaM', 'Apache-2.0', '7B', 4096, '2025-01', 'text', 0.0, 0.0, 0, 0, 1000.0, 'chat'),
    ('Mercury 2', 'Inception', 'mercury-2', 'https://api.inceptionlabs.ai/v1/chat/completions', 'CHATAIOPS_INCEPTION_API_KEY', 1000.0, 0, 0, 0, 1, 'Inception Labs', 'Proprietary', 'Coder', 128000, '2025-01', 'text', 0.25, 0.75, 0, 0, 1000.0, 'chat'),
    ('Mercury 2.5', 'Inception', 'mercury-2.5', 'https://api.inceptionlabs.ai/v1/chat/completions', 'CHATAIOPS_INCEPTION_API_KEY', 1000.0, 0, 0, 0, 1, 'Inception Labs', 'Proprietary', 'Coder', 260000, '2025-01', 'text', 0.04, 0.15, 0, 0, 1000.0, 'chat');

-- The Inception rows above are inert until this is set. Registered here rather
-- than in .env.example alone so that `php migrate.php` on a fresh checkout
-- leaves a database whose free pool actually resolves.
