-- chataiopensource - SQLite schema
--
-- Fresh-install schema for the complete Arena app: blind battles, named
-- side-by-side and direct chats, multi-turn history, categories, both-bad
-- votes, model presentation metadata, and Elo ratings.
-- Run: sqlite3 database.db < schema.sql
--
-- Existing databases created by the original minimal schema should instead run:
--   sqlite3 database.db < migrations/20260925_arena_features.sql

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS models (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    provider TEXT NOT NULL,
    api_model_id TEXT NOT NULL,
    api_endpoint TEXT NOT NULL,
    api_key_env_var TEXT NOT NULL,
    elo_rating REAL NOT NULL DEFAULT 1000,
    bt_rating REAL NOT NULL DEFAULT 1000,
    wins INTEGER NOT NULL DEFAULT 0,
    losses INTEGER NOT NULL DEFAULT 0,
    ties INTEGER NOT NULL DEFAULT 0,
    active INTEGER NOT NULL DEFAULT 1,
    org TEXT,
    license TEXT,
    params TEXT,
    context_length INTEGER,
    release_date TEXT,
    modalities TEXT NOT NULL DEFAULT 'text',
    model_type TEXT NOT NULL DEFAULT 'chat',
    is_codename INTEGER NOT NULL DEFAULT 0,
    codename_label TEXT,
    input_price_per_1M REAL,
    output_price_per_1M REAL,
    max_output_tokens INTEGER,
    min_output_tokens INTEGER,
    supports_vision INTEGER NOT NULL DEFAULT 0,
    supports_search INTEGER NOT NULL DEFAULT 0,
    UNIQUE (api_endpoint, api_model_id)
);

CREATE TABLE IF NOT EXISTS arenas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    modality TEXT NOT NULL DEFAULT 'text',
    ranked INTEGER NOT NULL DEFAULT 1,
    description TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL DEFAULT 100
);

CREATE TABLE IF NOT EXISTS categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100
);

CREATE TABLE IF NOT EXISTS votes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    battle_id TEXT,
    model_a_id INTEGER NOT NULL,
    model_b_id INTEGER NOT NULL,
    winner_id INTEGER NULL,
    prompt TEXT NOT NULL,
    response_a TEXT,
    response_b TEXT,
    category TEXT NOT NULL DEFAULT 'overall',
    arena_slug TEXT NOT NULL DEFAULT 'text',
    both_bad INTEGER NOT NULL DEFAULT 0,
    turns INTEGER NOT NULL DEFAULT 1,
    temperature REAL,
    max_tokens INTEGER,
    style_preset TEXT,
    style_prompt TEXT,
    client_ip TEXT,
    voted_at DATETIME,
    -- Unique per-attempt claim token. api/vote.php writes it in the same UPDATE
    -- that marks the battle voted, then reads it back after commit to tell
    -- "my write won" from "a concurrent vote won". NULL means unclaimed.
    -- See migrations/20260929_vote_token.php for why a token is needed.
    vote_token TEXT,
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (model_a_id) REFERENCES models(id),
    FOREIGN KEY (model_b_id) REFERENCES models(id)
);

-- Named starting points for the composer. A client sending `style_preset`
-- without its own `style_prompt` gets this prompt prepended to its system
-- message.
CREATE TABLE IF NOT EXISTS style_presets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    prompt TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100
);

-- Why the user picked a side, collected after the vote. `applies_to` says which
-- reasons make sense for which outcome: "winner" for a normal vote, "either"
-- for a tie, "both" for a both-bad vote. Ratings never depend on any of this.
CREATE TABLE IF NOT EXISTS vote_reasons (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    applies_to TEXT NOT NULL DEFAULT 'winner' CHECK (applies_to IN ('winner', 'either', 'both')),
    sort_order INTEGER NOT NULL DEFAULT 100
);

-- One row per (vote, reason). UNIQUE makes a resubmitted form idempotent.
CREATE TABLE IF NOT EXISTS vote_feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    vote_id INTEGER NOT NULL,
    reason_slug TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (vote_id, reason_slug),
    FOREIGN KEY (vote_id) REFERENCES votes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS battle_turns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    battle_id INTEGER NOT NULL,
    turn_index INTEGER NOT NULL,
    prompt TEXT NOT NULL,
    response_a TEXT,
    response_b TEXT,
    error_a TEXT,
    error_b TEXT,
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (battle_id, turn_index),
    FOREIGN KEY (battle_id) REFERENCES votes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS conversations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    model_id INTEGER NOT NULL,
    prompt TEXT NOT NULL,
    response TEXT NOT NULL,
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (model_id) REFERENCES models(id)
);

-- NOTE: battle_media deliberately has NO foreign key to votes(id). Media rows
-- are inserted as orphans with battle_id = 0 (api/upload.php) and claimed into
-- a real battle later by media_claim_orphans(); a FK would forbid the 0 sentinel
-- and break every upload. The app owns the battle_id lifecycle itself.
CREATE TABLE IF NOT EXISTS battle_media (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    battle_id INTEGER NOT NULL,
    turn_index INTEGER NOT NULL DEFAULT 1,
    side TEXT NOT NULL DEFAULT 'a' CHECK (side IN ('a', 'b', 'prompt')),
    url TEXT NOT NULL,
    mime TEXT NOT NULL DEFAULT '',
    kind TEXT NOT NULL DEFAULT 'input' CHECK (kind IN ('input', 'output')),
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS citations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    vote_id INTEGER NOT NULL,
    turn_index INTEGER NOT NULL DEFAULT 1,
    side TEXT NOT NULL DEFAULT 'a' CHECK (side IN ('a', 'b')),
    url TEXT NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    snippet TEXT NOT NULL DEFAULT '',
    FOREIGN KEY (vote_id) REFERENCES votes(id) ON DELETE CASCADE
);

-- One agent definition per Agent-Arena contender. An active agent also has a
-- `models` row with model_type='agent' so votes/Elo/BT reuse the normal pipeline.
CREATE TABLE IF NOT EXISTS agents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    codename_label TEXT,
    is_codename INTEGER NOT NULL DEFAULT 0,
    model_id INTEGER NOT NULL,
    tools TEXT NOT NULL DEFAULT '[]',
    system_prompt TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1,
    description TEXT NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (model_id) REFERENCES models(id)
);

CREATE INDEX IF NOT EXISTS idx_agents_active ON agents(active);
CREATE INDEX IF NOT EXISTS idx_agents_model ON agents(model_id);

-- Per-step tool-use transcript for an Agent-Arena battle (see 20261208_agents).
CREATE TABLE IF NOT EXISTS agent_steps (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    battle_id INTEGER NOT NULL,
    turn_index INTEGER NOT NULL DEFAULT 1,
    side TEXT NOT NULL DEFAULT 'a' CHECK (side IN ('a', 'b')),
    step INTEGER NOT NULL,
    tool TEXT NOT NULL DEFAULT '',
    args_json TEXT NOT NULL DEFAULT '[]',
    ok INTEGER NOT NULL DEFAULT 0,
    output TEXT NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (battle_id) REFERENCES votes(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_agent_steps_battle ON agent_steps(battle_id, turn_index, side);

-- Coding Sandbox workspace (see 20261210_sandbox): a virtual file store for the
-- "Claude Code in the browser" page. Sessions scope a project to one side of one
-- build; files live one row per (session, side, path).
CREATE TABLE IF NOT EXISTS sandbox_sessions (
    id TEXT PRIMARY KEY,
    prompt TEXT NOT NULL DEFAULT '',
    model_a_id INTEGER,
    model_b_id INTEGER,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS sandbox_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id TEXT NOT NULL,
    side TEXT NOT NULL DEFAULT 'a' CHECK (side IN ('a', 'b')),
    path TEXT NOT NULL,
    content TEXT NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (session_id, side, path)
);

CREATE INDEX IF NOT EXISTS idx_sandbox_session ON sandbox_files(session_id, side);
CREATE INDEX IF NOT EXISTS idx_sandbox_side ON sandbox_files(session_id, side, path);

-- Sandbox votes (see 20261215_sandbox_votes). One vote per session; the
-- reveal endpoint returns model identities only when a row exists here.
CREATE TABLE IF NOT EXISTS sandbox_votes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id TEXT NOT NULL,
    winner TEXT NOT NULL CHECK (winner IN ('a', 'b', 'tie', 'both_bad')),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (session_id)
);

CREATE INDEX IF NOT EXISTS idx_sandbox_votes_session ON sandbox_votes(session_id);

CREATE INDEX IF NOT EXISTS idx_models_active ON models(active);
CREATE INDEX IF NOT EXISTS idx_models_elo ON models(elo_rating DESC);
CREATE INDEX IF NOT EXISTS idx_models_provider ON models(provider);
CREATE INDEX IF NOT EXISTS idx_votes_timestamp ON votes(timestamp);
CREATE INDEX IF NOT EXISTS idx_votes_models ON votes(model_a_id, model_b_id);
CREATE INDEX IF NOT EXISTS idx_votes_battle_id ON votes(battle_id);
CREATE INDEX IF NOT EXISTS idx_votes_battle_cat ON votes(category);
CREATE INDEX IF NOT EXISTS idx_votes_arena ON votes(arena_slug);
CREATE INDEX IF NOT EXISTS idx_votes_token ON votes(vote_token);
CREATE INDEX IF NOT EXISTS idx_turns_battle ON battle_turns(battle_id, turn_index);
CREATE INDEX IF NOT EXISTS idx_media_battle ON battle_media(battle_id, turn_index);
CREATE INDEX IF NOT EXISTS idx_citations_vote ON citations(vote_id, turn_index);
CREATE INDEX IF NOT EXISTS idx_feedback_vote ON vote_feedback(vote_id);
CREATE INDEX IF NOT EXISTS idx_feedback_reason ON vote_feedback(reason_slug);

INSERT OR IGNORE INTO arenas (slug, label, modality, ranked, description, sort_order) VALUES
    ('text',       'Text Arena',    'text',  1, 'General conversation: writing, reasoning, questions.', 1),
    ('code',       'Code Arena',    'text',  1, 'Generating and fixing programming code.', 10),
    ('webdev',     'WebDev Arena',  'text',  1, 'Building working web interfaces and mini apps.', 20),
    ('copilot',    'Copilot Arena', 'text',  1, 'Multi-turn pair programming: iterate on code together.', 25),
    ('vision',     'Vision Arena',  'vision',1, 'Understanding images supplied with the question.', 30),
    ('search',     'Search Arena',  'text',  1, 'Answers grounded in real-time web search with citations.', 40),
    ('document',   'Document Arena','text',  1, 'Q&A over pasted documents and long context.', 45),
    ('image',      'Text-to-Image', 'image', 1, 'AI image generation from written instructions.', 50),
    ('image-edit', 'Image Edit',    'image', 1, 'Single- and multi-image editing from instructions.', 60),
    ('video',      'Text-to-Video', 'video', 1, 'Generating video from text or from images.', 70),
    ('agents',     'Agent Arena',    'text',  1, 'Autonomous agents work a goal with tools, blind side-by-side.', 80);

INSERT OR IGNORE INTO categories (slug, label, sort_order) VALUES
    ('overall',      'Overall',          1),
    ('coding',       'Coding',          10),
    ('math',         'Math',            20),
    ('reasoning',    'Reasoning',       30),
    ('knowledge',    'Knowledge',       40),
    ('creative',     'Creative Writing',50),
    ('roleplay',     'Roleplay',        60),
    ('hard',         'Hard Prompts',    70),
    ('long_context', 'Long Context',    80),
    ('multilingual', 'Multilingual',    90);

INSERT OR IGNORE INTO style_presets (slug, label, prompt, sort_order) VALUES
    ('default',   'Default',   '', 1),
    ('concise',   'Concise',   'Answer as briefly as possible. Skip preamble, filler and summaries. Give only the substance.', 10),
    ('detailed',  'Detailed',  'Be thorough. Show your reasoning, call out edge cases, and state assumptions explicitly.', 20),
    ('step_by_step', 'Step by step', 'Work through the problem in numbered steps, showing each intermediate result before giving the final answer.', 30),
    ('creative',  'Creative',  'Answer with imagination. Prefer an original angle, vivid concrete detail and a memorable opening line over the safest phrasing.', 40),
    ('formal',    'Formal',    'Write in a precise, professional register. Avoid contractions, slang and rhetorical questions.', 50),
    ('eli5',      'ELI5',      'Explain to a curious twelve-year-old. Use everyday words, one concrete analogy, and no jargon without defining it.', 60),
    ('critic',    'Critic',    'Answer, then critique your own answer: name the weakest claim, the likeliest error, and what you would verify.', 70);

INSERT OR IGNORE INTO vote_reasons (slug, label, applies_to, sort_order) VALUES
    ('more_coherent',    'More coherent',          'winner', 10),
    ('more_helpful',     'More helpful',           'winner', 20),
    ('more_creative',    'More creative',          'winner', 30),
    ('more_accurate',    'More accurate',          'winner', 40),
    ('better_coding',    'Better code',            'winner', 50),
    ('shorter_better',   'Shorter and just as good','winner', 60),
    ('followed_instructions', 'Followed the prompt better', 'winner', 70),
    ('less_hallucinated','Fewer made-up facts',    'winner', 80),
    ('tie_reason',       'Genuinely equivalent',   'either', 90),
    ('style_preference', 'Just a style preference','either', 100),
    ('language_match',   'Better in my language',  'either', 110),
    ('hard_to_compare',  'Too similar to call',    'either', 120),
    ('refused',          'Refused or deflected',   'both', 130),
    ('truncated',        'Cut off / incomplete',   'both', 140),
    ('nonsense',         'Nonsense or looping',    'both', 150),
    ('wrong_task',       'Did not do what I asked','both', 160),
    ('unsafe',           'Unsafe content',         'both', 170);

INSERT OR IGNORE INTO models
    (name, provider, api_model_id, api_endpoint, api_key_env_var, org, license, params, context_length, release_date)
VALUES
    -- Groq (all free-tier chat models — requires CHATAIOPS_GROQ_API_KEY)
    ('Llama 3.1 8B Instant',     'Groq',       'llama-3.1-8b-instant',                    'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Meta',     'Llama 3.1',    '8B',    131072, '2024-07'),
    ('Llama 3.3 70B Versatile',  'Groq',       'llama-3.3-70b-versatile',                  'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Meta',     'Llama 3.3',    '70B',   131072, '2024-12'),
    ('GPT-OSS 120B',             'Groq',       'openai/gpt-oss-120b',                       'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'OpenAI',   'Open weights', '120B',  131072, '2025-10'),
    ('GPT-OSS 20B',              'Groq',       'openai/gpt-oss-20b',                        'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'OpenAI',   'Open weights', '20B',   131072, '2025-10'),
    ('Qwen 3.6 27B (Groq)',      'Groq',       'qwen/qwen3.6-27b',                          'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Alibaba',  'Qwen',         '27B',   131072, '2025-08'),
    ('MiniMax M2.7',             'Groq',       'minimaxai/minimax-m2.7',                    'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'MiniMax',  'Proprietary',  '2.7B',  196608, '2025-06'),
    ('Gemma 2 9B IT',            'Groq',       'gemma2-9b-it',                              'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Google',   'Apache 2.0',   '9B',     8192, '2024-06'),
    ('DeepSeek R1 Distill 70B',  'Groq',       'deepseek-r1-distill-llama-70b',              'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'DeepSeek', 'MIT',          '70B',   128000, '2025-03'),
    ('Mistral Saba 24B',         'Groq',       'mistral-saba-24b',                          'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Mistral',  'Apache 2.0',   '24B',    32768, '2024-12'),
    ('Llama 3 8B',               'Groq',       'llama3-8b-8192',                            'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Meta',     'Llama 3',      '8B',      8192, '2024-04'),
    ('Mixtral 8x7B',             'Groq',       'mixtral-8x7b-32768',                        'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Mistral',  'Apache 2.0',   '8x7B',   32768, '2023-12'),
    ('Moonshot Kimi K2',         'Groq',       'moonshotai/kimi-k2',                         'https://api.groq.com/openai/v1/chat/completions', 'CHATAIOPS_GROQ_API_KEY',       'Moonshot', 'Proprietary',  '—',    1000000, '2025-06'),

    -- OpenRouter (:free suffix — requires CHATAIOPS_OPENROUTER_API_KEY)
    ('Llama 3.1 8B Instruct (OR Free)',    'OpenRouter', 'meta-llama/llama-3.1-8b-instruct:free',      'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Meta',             'Llama 3.1',         '8B',   131072, '2024-07'),
    ('Llama 4 Scout 17B (OR Free)',        'OpenRouter', 'meta-llama/llama-4-scout:free',               'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Meta',             'Llama 4',           '17B',  131072, '2025-07'),
    ('Qwen 3.8 27B (OR Free)',             'OpenRouter', 'qwen/qwen3.8-27b:free',                       'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Alibaba',          'Qwen',              '27B',  262144, '2025-08'),
    ('Gemini 2.0 Flash Exp (OR Free)',     'OpenRouter', 'google/gemini-2.0-flash-exp:free',            'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Google',           'Proprietary',       'Flash', 1048576, '2025-01'),
    ('Gemma 4 31B IT (OR Free)',           'OpenRouter', 'google/gemma-4-31b-it:free',                 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Google',           'Apache 2.0',        '31B',  262144, '2025-04'),
    ('Gemma 4 26B A4B IT (OR Free)',       'OpenRouter', 'google/gemma-4-26b-a4b-it:free',             'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Google',           'Apache 2.0',        '26B',  262144, '2025-04'),
    ('DeepSeek V4 Flash 0731 (OR Free)',   'OpenRouter', 'deepseek/deepseek-v4-flash-0731:free',        'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'DeepSeek',         'MIT',               'Flash', 1048576, '2025-07'),
    ('Nemotron 3 Ultra 550B (OR Free)',    'OpenRouter', 'nvidia/nemotron-3-ultra-550b-a55b:free',      'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'NVIDIA',           'Apache 2.0',        '550B', 1048576, '2025-05'),
    ('Nemotron 3 Super 120B (OR Free)',    'OpenRouter', 'nvidia/nemotron-3-super-120b-a12b:free',      'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'NVIDIA',           'Apache 2.0',        '120B',  262144, '2025-03'),
    ('Nemotron 3.5 Lightning (OR Free)',   'OpenRouter', 'nvidia/nemotron-3.5-lightning:free',          'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'NVIDIA',           'Apache 2.0',        '—',    1048576, '2025-07'),
    ('Nemotron 3 Nano Omni (OR Free)',     'OpenRouter', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free', 'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 'NVIDIA',      'Apache 2.0',        '30B',   262144, '2025-04'),
    ('Nemotron 3.5 Content Safety',        'OpenRouter', 'nvidia/nemotron-3.5-content-safety:free',     'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'NVIDIA',           'Apache 2.0',        '—',     131072, '2025-06'),
    ('Inkling (OR Free)',                  'OpenRouter', 'thinkingmachines/inkling:free',               'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Thinking Machines','Proprietary',       '—',    1048576, '2025-07'),
    ('Inkling Small (OR Free)',            'OpenRouter', 'thinkingmachines/inkling-small:free',         'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Thinking Machines','Proprietary',       '—',    1048576, '2025-07'),
    ('Nex-N2.5-Pro (OR Free)',             'OpenRouter', 'nex-agi/nex-n2.5-pro:free',                    'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Nex AGI',          'Proprietary',       '—',     262144, '2025-09'),
    ('Nex-N2.5-Mini (OR Free)',            'OpenRouter', 'nex-agi/nex-n2.5-mini:free',                   'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Nex AGI',          'Proprietary',       '—',     262144, '2025-09'),
    ('Ling 3.0 Flash VL (OR Free)',        'OpenRouter', 'inclusionai/ling-3.0-flash-vl:free',          'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'InclusionAI',      'Proprietary',       '—',     262144, '2025-09'),
    ('Ling 3.0 Flash Fin (OR Free)',       'OpenRouter', 'inclusionai/ling-3.0-flash-fin:free',         'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'InclusionAI',      'Proprietary',       '—',     262144, '2025-08'),
    ('Ling 3.0 Flash Sante (OR Free)',     'OpenRouter', 'inclusionai/ling-3.0-flash-sante:free',       'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'InclusionAI',      'Proprietary',       '—',     262144, '2025-09'),
    ('North Mini Code (OR Free)',          'OpenRouter', 'cohere/north-mini-code:free',                  'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Cohere',           'Proprietary',       '—',     262144, '2025-06'),
    ('Liquid LFM2.5-2.6B (OR Free)',       'OpenRouter', 'liquid/lfm-2.5-2.6b:free',                    'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'LiquidAI',         'Apache 2.0',        '2.6B',   65536, '2025-08'),
    ('Laguna S 2.1 (OR Free)',             'OpenRouter', 'poolside/laguna-s-2.1:free',                   'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Poolside',         'Proprietary',       '—',     262144, '2025-07'),
    ('Laguna XS 2.1 (OR Free)',            'OpenRouter', 'poolside/laguna-xs-2.1:free',                  'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Poolside',         'Proprietary',       '—',     262144, '2025-07'),
    ('Dots3-Note Preview (OR Free)',       'OpenRouter', 'dots-studio/dots-3-note-preview:free',        'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Dots Studio',      'Proprietary',       '—',     524288, '2025-08'),
    ('GLM 5.2 (OR Free)',                  'OpenRouter', 'z-ai/glm-5.2:free',                            'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Z.ai',             'Proprietary',       '—',      32768, '2025-06'),
    ('OpenRouter Free Router',             'OpenRouter', 'openrouter/free:free',                         'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'OpenRouter',       'Router',            '—',     200000, '2025-02'),
    ('Llama 3 8B Instruct (OR Free)',      'OpenRouter', 'meta-llama/llama-3-8b-instruct:free',         'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Meta',             'Llama 3',           '8B',      8192, '2024-04'),
    ('Qwen 3 4B (OR Free)',                'OpenRouter', 'qwen/qwen3-4b:free',                           'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY',  'Alibaba',          'Qwen',              '4B',     32768, '2025-04'),

    -- Google Gemini free tier (requires CHATAIOPS_GEMINI_API_KEY)
    -- Older Gemini generation ids (1.5/2.0 flash, 2.5 flash-lite) return 404 on
    -- the OpenAI-compatible endpoint (retired / not available to new users);
    -- 3.5 Flash Lite is the current free-tier model.
    ('Gemini 3.5 Flash Lite',    'Google',     'gemini-3.5-flash-lite',                       'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'CHATAIOPS_GEMINI_API_KEY', 'Google', 'Proprietary', 'Flash', 1048576, '2026-03'),

    -- Mistral (trial/free-credit tier — requires CHATAIOPS_MISTRAL_API_KEY)
    ('Mistral Small',            'Mistral',    'mistral-small-latest',                        'https://api.mistral.ai/v1/chat/completions', 'CHATAIOPS_MISTRAL_API_KEY',    'Mistral',  'Proprietary',  'Small',   32768, '2024-09'),
    ('Open Mistral 7B',          'Mistral',    'open-mistral-7b',                             'https://api.mistral.ai/v1/chat/completions', 'CHATAIOPS_MISTRAL_API_KEY',    'Mistral',  'Apache 2.0',   '7B',      32768, '2023-12'),
    ('Open Mixtral 8x7B',        'Mistral',    'open-mixtral-8x7b',                           'https://api.mistral.ai/v1/chat/completions', 'CHATAIOPS_MISTRAL_API_KEY',    'Mistral',  'Apache 2.0',   '8x7B',    32768, '2023-12'),

    -- Cohere (trial/free-credit tier — requires CHATAIOPS_COHERE_API_KEY)
    ('Command R',                'Cohere',     'command-r',                                   'https://api.cohere.ai/compatibility/v1/chat/completions', 'CHATAIOPS_COHERE_API_KEY', 'Cohere', 'Proprietary', 'Command R', 128000, '2024-03'),
    ('Command R+',               'Cohere',     'command-r-plus',                              'https://api.cohere.ai/compatibility/v1/chat/completions', 'CHATAIOPS_COHERE_API_KEY', 'Cohere', 'Proprietary', 'Command R+', 128000, '2024-04'),
    ('Command Light',            'Cohere',     'command-light',                               'https://api.cohere.ai/compatibility/v1/chat/completions', 'CHATAIOPS_COHERE_API_KEY', 'Cohere', 'Proprietary', 'Light',     32768, '2023-11'),

    -- Together (free-credit tier — requires CHATAIOPS_TOGETHER_API_KEY)
    ('Llama 3.1 8B Instruct (Together)', 'Together',   'meta-llama/Meta-Llama-3.1-8B-Instruct-Turbo',  'https://api.together.xyz/v1/chat/completions', 'CHATAIOPS_TOGETHER_API_KEY',   'Meta',    'Llama 3.1',    '8B',    131072, '2024-07'),
    ('Llama 3.3 70B (Together)',        'Together',   'meta-llama/Llama-3.3-70B-Instruct-Turbo',     'https://api.together.xyz/v1/chat/completions', 'CHATAIOPS_TOGETHER_API_KEY',   'Meta',    'Llama 3.3',    '70B',   131072, '2024-12'),

    --
    -- LOCAL FALLBACK MODELS (always ready — no API key required)
    --
    -- These are the deterministic, no-network-required replies that power
    -- the replica whenever zero provider API keys are set in `.env`.
    -- A full dozen distinct personalities so Battle mode never runs out of
    -- pairings, Direct Chat has a real menu, and Side-by-Side mode always
    -- has two visibly different styles to compare.
    --
    ('Arena Alpha',              'Local', 'arena-alpha',       'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  32000, '2026-09'),
    ('Arena Beta',               'Local', 'arena-beta',        'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  32000, '2026-09'),
    ('Arena Gamma',              'Local', 'arena-gamma',       'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  16000, '2026-08'),
    ('Arena Coder',              'Local', 'arena-coder',       'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  64000, '2026-09'),
    ('Arena Reasoning',          'Local', 'arena-reasoning',   'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  64000, '2026-09'),
    ('Arena Creative',           'Local', 'arena-creative',    'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  32000, '2026-09'),
    ('Arena ELI5',               'Local', 'arena-eli5',        'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  16000, '2026-09'),
    ('Arena Formal',             'Local', 'arena-formal',      'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  32000, '2026-09'),
    ('Arena Critic',             'Local', 'arena-critic',      'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  32000, '2026-09'),
    ('Arena Concise',            'Local', 'arena-concise',     'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  16000, '2026-09'),
    ('Arena Step-by-Step',       'Local', 'arena-step',        'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  32000, '2026-09'),
    ('Arena Detailed',           'Local', 'arena-detailed',    'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo',  64000, '2026-09');

-- Agent Arena demo agents (model_type 'agent' so they only appear in the Agent
-- Arena pool). Each has a matching row in the `agents` table below.
INSERT OR IGNORE INTO models
    (name, provider, api_model_id, api_endpoint, api_key_env_var,
     elo_rating, wins, losses, ties, active, org, license, params,
     context_length, release_date, modalities, input_price_per_1M,
     output_price_per_1M, supports_vision, supports_search, bt_rating, model_type)
VALUES
    ('Agent Alpha (Demo)', 'Local', 'agent-alpha', 'local://mock', 'CHATAIOPS_MOCK_API_KEY',
     1000.0, 0, 0, 0, 1, 'Arena', 'Open weights', 'Demo', 32000, '2026-12',
     'text', 0.0, 0.0, 0, 0, 1000.0, 'agent'),
    ('Agent Beta (Demo)', 'Local', 'agent-beta', 'local://mock', 'CHATAIOPS_MOCK_API_KEY',
     1000.0, 0, 0, 0, 1, 'Arena', 'Open weights', 'Demo', 32000, '2026-12',
     'text', 0.0, 0.0, 0, 0, 1000.0, 'agent');

INSERT OR IGNORE INTO agents
    (name, display_name, codename_label, is_codename, model_id, tools, system_prompt, active, description)
VALUES
    ('agent-alpha', 'Agent Alpha', 'Agent Alpha', 0,
     (SELECT id FROM models WHERE api_model_id = 'agent-alpha' AND model_type = 'agent' LIMIT 1),
     '["web_search","url_fetch","calculator","current_datetime"]',
     'You are a capable autonomous agent. Use your tools to gather up-to-date information, fetch pages, or do math. Work toward the goal efficiently, then give a complete, well-structured final answer.',
     1, 'Local demo agent. Gathers and synthesises information with tools.'),
    ('agent-beta', 'Agent Beta', 'Agent Beta', 0,
     (SELECT id FROM models WHERE api_model_id = 'agent-beta' AND model_type = 'agent' LIMIT 1),
     '["web_search","url_fetch","calculator","current_datetime"]',
     'You are a careful autonomous agent. Verify facts with your tools before answering. Prefer precision and clear structure. Then give a complete final answer.',
     1, 'Local demo agent. Emphasis on verification and precision.');

-- Multimodal + router models (LMArena parity — vision input, image output,
-- provider-side routing). Same rows the live database gained during the
-- multimodal build; INSERT OR IGNORE keeps re-seeds idempotent.
INSERT OR IGNORE INTO models
    (name, provider, api_model_id, api_endpoint, api_key_env_var, org, license, params, context_length, release_date,
     model_type, supports_vision, input_price_per_1M, output_price_per_1M)
VALUES
    ('Qwen 3.8 27B (OR Free Vision)', 'OpenRouter', 'qwen/qwen3.8-27b:free',
     'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 'Alibaba', 'Qwen', '27B', 131072, '2025-08',
     'chat', 1, 0, 0),
    ('Gemini 2.5 Flash Image', 'OpenRouter', 'google/gemini-2.5-flash-image',
     'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 'Google', 'Proprietary', 'Flash', 32768, '2025-08',
     'image', 1, 0.30, 2.50),
    ('OpenRouter Auto (Router)', 'OpenRouter', 'openrouter/auto',
     'https://openrouter.ai/api/v1/chat/completions', 'CHATAIOPS_OPENROUTER_API_KEY', 'OpenRouter', 'Router', 'Auto', 200000, '2025-02',
     'router', 1, 0, 0),
    ('Nemotron 3.5 Lightning (NVIDIA)', 'NVIDIA', 'nvidia/nemotron-3.5-lightning-30b-a3b',
     'https://integrate.api.nvidia.com/v1/chat/completions', 'CHATAIOPS_NVIDIA_API_KEY', 'NVIDIA', 'Nemotron 3.5', '30B', 131072, '2025-09',
     'chat', 1, NULL, NULL),
    ('Arena Image (Demo)', 'Local', 'arena-image',
     'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo', 16000, '2026-09',
     'image', 0, 0, 0),
    ('Arena Image B (Demo)', 'Local', 'arena-image-b',
     'local://mock', 'CHATAIOPS_MOCK_API_KEY', 'Arena', 'Open weights', 'Demo', 16000, '2026-09',
     'image', 0, 0, 0);

-- Capability flags for seeded rows that predate the multimodal columns.
UPDATE models SET model_type = 'router' WHERE api_model_id = 'openrouter/free:free';
UPDATE models SET input_price_per_1M = 0, output_price_per_1M = 0 WHERE api_model_id LIKE '%:free';

-- Explicit prices for every seeded row. The free-only gate (model_has_cost in
-- includes/db.php) is fail-closed: a NULL price means "unknown" and the model
-- is ineligible for server-funded access. Seeding NULLs therefore silently
-- removed models from the pool. Local mocks and free-tier direct models are
-- 0/0; paid direct providers carry their published list prices so the gate
-- excludes them on purpose. Mirrors migrations/20261215_explicit_model_prices.
UPDATE models SET input_price_per_1M = 0, output_price_per_1M = 0
 WHERE provider = 'Local' AND (input_price_per_1M IS NULL OR output_price_per_1M IS NULL);
UPDATE models SET input_price_per_1M = 0, output_price_per_1M = 0
 WHERE provider IN ('Groq', 'Google') AND (input_price_per_1M IS NULL OR output_price_per_1M IS NULL);
UPDATE models SET input_price_per_1M = 0.15, output_price_per_1M = 0.60 WHERE api_model_id = 'command-r';
UPDATE models SET input_price_per_1M = 0.30, output_price_per_1M = 1.20 WHERE api_model_id = 'command-r-plus';
UPDATE models SET input_price_per_1M = 0.10, output_price_per_1M = 0.40 WHERE api_model_id = 'command-light';
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.60 WHERE api_model_id = 'mistral-small-latest';
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20 WHERE api_model_id = 'open-mistral-7b';
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20 WHERE api_model_id = 'open-mixtral-8x7b';
UPDATE models SET input_price_per_1M = 0.88, output_price_per_1M = 0.88 WHERE api_model_id = 'meta-llama/Llama-3.3-70B-Instruct-Turbo';
UPDATE models SET input_price_per_1M = 0.20, output_price_per_1M = 0.20 WHERE api_model_id = 'meta-llama/Meta-Llama-3.1-8B-Instruct-Turbo';
UPDATE models SET input_price_per_1M = 0.04, output_price_per_1M = 0.04 WHERE api_model_id = 'nvidia/nemotron-3.5-lightning-30b-a3b';
UPDATE models SET supports_vision = 1 WHERE api_model_id IN (
    'google/gemma-4-31b-it:free', 'google/gemma-4-26b-a4b-it:free',
    'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free', 'inclusionai/ling-3.0-flash-vl:free',
    'qwen/qwen3.8-27b:free', 'thinkingmachines/inkling:free', 'thinkingmachines/inkling-small:free',
    'dots-studio/dots-3-note-preview:free'
);

-- OpenRouter free slugs that have been retired (404) or moved behind a paywall
-- (402) by the provider. Keep them out of the battle pool so a battle never
-- opens on a dead model; the circuit breaker also catches anything that
-- changes after seed time.
UPDATE models SET active = 0 WHERE api_model_id IN (
    'meta-llama/llama-3.1-8b-instruct',
    'qwen/qwen-2.5-7b-instruct',
    'qwen/qwen3.8-27b:free',
    'cohere/north-mini-code:free',
    'dots-studio/dots-3-note-preview:free',
    'inclusionai/ling-3.0-flash-sante:free',
    'liquid/lfm-2.5-2.6b:free',
    'nvidia/nemotron-3-super-120b-a12b:free',
    'poolside/laguna-s-2.1:free',
    'poolside/laguna-xs-2.1:free',
    'stealth/space-bunny-alpha',
    -- Cloudflare retired this 1B host (410).
    '@cf/meta/llama-3.2-1b-instruct'
);

-- Mistral's trial tier needs a paid subscription (402) and the direct NVIDIA
-- Nemotron endpoint returns 403 without account access, so keep them out of the
-- battle pool until credit/access is added. They can be re-enabled in admin.
UPDATE models SET active = 0 WHERE provider = 'Mistral' OR api_model_id = 'nvidia/nemotron-3.5-lightning-30b-a3b';

-- ------------------------------------------------------------------ threads
-- Persistent chat threads (workspace). A thread is a saved multi-turn chat
-- history; messages are appended as the user and the model talk. This is the
-- foundation of the all-in-one workspace (see 20261211_threads).
CREATE TABLE IF NOT EXISTS threads (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL DEFAULT 'New chat',
    model_id INTEGER,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (model_id) REFERENCES models(id)
);

CREATE TABLE IF NOT EXISTS thread_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    thread_id INTEGER NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('user', 'assistant')),
    content TEXT NOT NULL DEFAULT '',
    model_label TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (thread_id) REFERENCES threads(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_thread_messages_thread ON thread_messages(thread_id, id);
CREATE INDEX IF NOT EXISTS idx_threads_updated ON threads(updated_at DESC);

CREATE TABLE IF NOT EXISTS rewards_members (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS rewards_ledger (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    member_id TEXT NOT NULL,
    kind TEXT NOT NULL,
    points INTEGER NOT NULL DEFAULT 0,
    amount_usd_cents INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_rewards_member ON rewards_ledger(member_id, created_at);
CREATE INDEX IF NOT EXISTS idx_rewards_kind ON rewards_ledger(kind);

-- First-party analytics beacon (see 20261215_analytics.sql). Consent-gated
-- client-side; rows carry no IP or user-agent — just an event kind, the visited
-- path, and an optional referrer.
CREATE TABLE IF NOT EXISTS analytics_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event TEXT NOT NULL,
    path TEXT NOT NULL DEFAULT '',
    referrer TEXT NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_analytics_created ON analytics_events(created_at);
CREATE INDEX IF NOT EXISTS idx_analytics_event ON analytics_events(event, created_at);

-- LLM spend ledger (see 20261216_llm_usage.sql). One row per live provider
-- call; tokens from provider usage when reported, else estimated; cost from
-- the model's per-1M prices. Powers the daily budget guard in includes/llm.php.
CREATE TABLE IF NOT EXISTS llm_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    model_id INTEGER NOT NULL DEFAULT 0,
    tokens_in INTEGER NOT NULL DEFAULT 0,
    tokens_out INTEGER NOT NULL DEFAULT 0,
    est_cost_usd REAL NOT NULL DEFAULT 0,
    user_id INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_llm_usage_created ON llm_usage(created_at);
CREATE INDEX IF NOT EXISTS idx_llm_usage_user ON llm_usage(user_id, created_at);

-- Free-chat usage gate + paid unlimited access codes (see includes/usage.php).
CREATE TABLE IF NOT EXISTS access_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'available' CHECK (status IN ('available', 'activated')),
    activated_ip_hash TEXT,
    user_id INTEGER,
    plan_type TEXT NOT NULL DEFAULT 'lifetime',
    expires_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    activated_at DATETIME
);

CREATE INDEX IF NOT EXISTS idx_access_codes_status ON access_codes(status);
CREATE INDEX IF NOT EXISTS idx_access_codes_user ON access_codes(user_id);
CREATE INDEX IF NOT EXISTS idx_access_codes_plan ON access_codes(plan_type);
CREATE INDEX IF NOT EXISTS idx_access_codes_expires ON access_codes(expires_at);

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS chat_usage (
    ip_hash TEXT PRIMARY KEY,
    total INTEGER NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS paid_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id TEXT NOT NULL UNIQUE,
    payment_id TEXT,
    email TEXT,
    code TEXT NOT NULL,
    plan_type TEXT NOT NULL DEFAULT 'lifetime',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_paid_orders_email ON paid_orders(email);
CREATE INDEX IF NOT EXISTS idx_paid_orders_plan ON paid_orders(plan_type);

-- Paid monthly subscriptions ($1/month unlimited AI), order-based.
-- Created by migrations/20261225_subscriptions.sql; declared here for fresh installs.
CREATE TABLE IF NOT EXISTS subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    ip_hash TEXT,
    plan TEXT NOT NULL DEFAULT 'unlimited_monthly',
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'cancelled', 'expired')),
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    razorpay_order_id TEXT NOT NULL UNIQUE,
    amount_paise INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE INDEX IF NOT EXISTS idx_subscriptions_user ON subscriptions(user_id);
CREATE INDEX IF NOT EXISTS idx_subscriptions_ip ON subscriptions(ip_hash);
CREATE INDEX IF NOT EXISTS idx_subscriptions_order ON subscriptions(razorpay_order_id);
CREATE INDEX IF NOT EXISTS idx_subscriptions_expires ON subscriptions(expires_at);

-- API key permissions, quotas and usage logging (see 20261216_api_keys.sql).
-- The api_keys table is authoritative for what the server's own provider keys
-- may do. A key is matched by PREFIX rather than by full value: one row can
-- cover several tools, and an operator can rotate the suffix in .env without
-- needing a migration. The prefix only finds the candidate row - the row's
-- key_hash (sha256 of the full key) is what actually verifies it, so a leaked
-- prefix does not authenticate. A key that matches no row is BYOK - the
-- visitor's own key, used for one request and never written to the database.
CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    prefix TEXT NOT NULL UNIQUE,
    allowed_tools TEXT NOT NULL DEFAULT '',
    quota_usd_per_day REAL NOT NULL DEFAULT 0 CHECK (quota_usd_per_day >= -1),
    spend_usd_today REAL NOT NULL DEFAULT 0,
    -- sha256 hex of the full key; '' is a legacy prefix-only row (transitional).
    key_hash TEXT NOT NULL DEFAULT '',
    -- The UTC day (Y-m-d) that spend_usd_today belongs to.
    reset_day TEXT NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_api_keys_prefix ON api_keys(prefix);

-- One row per tool call made with a server key. BYOK calls are deliberately
-- NOT recorded here: a visitor's own key must never be written to the
-- database, and its spend is the visitor's, not the operator's.
CREATE TABLE IF NOT EXISTS api_key_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_prefix TEXT NOT NULL,
    tool TEXT NOT NULL,
    cost_usd REAL NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_api_key_usage_prefix ON api_key_usage(key_prefix);
CREATE INDEX IF NOT EXISTS idx_api_key_usage_created ON api_key_usage(created_at);

-- Daily spend ledger for the cost guard (see 20261216_usage_cost.sql). One
-- row per UTC day, holding the spend so far and the cap that applied to it.
-- The guard reads and writes this row on every paid call, so the budget check
-- is a single indexed read instead of a scan over the whole llm_usage ledger.
CREATE TABLE IF NOT EXISTS cost_guard_daily (
    day TEXT PRIMARY KEY,
    spend_usd REAL NOT NULL DEFAULT 0,
    calls INTEGER NOT NULL DEFAULT 0,
    cap_usd REAL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Budget alerts: one row per threshold crossing, so an operator can see that
-- the guard fired without having to reconstruct it from the ledger.
CREATE TABLE IF NOT EXISTS cost_guard_alerts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    day TEXT NOT NULL,
    threshold_pct INTEGER NOT NULL,
    spend_usd REAL NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_cost_guard_alerts_day ON cost_guard_alerts(day);

-- Supporters: voluntary gifts that fund the arena. amount_paise is integer
-- paise so no float rounding ever touches money. delete_token stores a
-- SHA-256 hash; the plaintext is emailed once and never stored.
CREATE TABLE IF NOT EXISTS supporters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    display_name TEXT NOT NULL DEFAULT '',
    email TEXT,
    amount_paise INTEGER NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'INR',
    provider_payment_id TEXT,
    source TEXT NOT NULL DEFAULT 'manual',
    public_ok INTEGER NOT NULL DEFAULT 0,
    refunded INTEGER NOT NULL DEFAULT 0,
    consent_at DATETIME,
    delete_token TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_supporters_public ON supporters(public_ok, created_at);

CREATE UNIQUE INDEX IF NOT EXISTS idx_supporters_source_payment
    ON supporters(source, provider_payment_id)
    WHERE provider_payment_id IS NOT NULL;

-- Payment orders: local tracking of Razorpay orders created via
-- api/create-order.php. Razorpay's payment.captured webhook contains
-- only the payment entity (no order entity, no receipt); the payment
-- entity carries order_id, which joins to this table for classification.
CREATE TABLE IF NOT EXISTS payment_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id TEXT NOT NULL UNIQUE,
    purpose TEXT NOT NULL DEFAULT 'donation',
    amount_paise INTEGER NOT NULL DEFAULT 0,
    receipt TEXT,
    email TEXT,
    plan_type TEXT NOT NULL DEFAULT 'lifetime',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_payment_orders_order ON payment_orders(order_id);

-- Payment refunds: idempotency guard for refund.processed webhooks.
-- The UNIQUE constraint on refund_id prevents double-subtraction when
-- Razorpay redelivers the same webhook.
CREATE TABLE IF NOT EXISTS payment_refunds (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    refund_id TEXT NOT NULL UNIQUE,
    payment_id TEXT NOT NULL,
    amount_paise INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
