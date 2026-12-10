-- chataiopensource migration: 20261208_agents.sql
--
-- Agent Arena (Phase 3B): a ranked arena where two autonomous agents work the
-- same goal blind side-by-side, each free to use its tools (web search, URL
-- fetch, calculator, datetime), and voters pick the better agent.
--
-- The `agents` table holds the agent *definition* (persona, tool list, which
-- underlying model runs it). Every active agent ALSO gets a `models` row with
-- model_type='agent' so the existing vote/Elo/Bradley-Terry pipeline is reused
-- unchanged: battles pair two such rows and votes update their ratings exactly
-- like any other model.
--
-- Local demo agents are seeded pointing at the on-device mock (same pattern as
-- the Arena Alpha/Beta demo chat models), so the Agent Arena is functional even
-- with zero provider API keys set. Admins can later add real agents whose
-- model_id references a real provider row.
--
-- Apply with: php migrate.php   (both halves idempotent)

PRAGMA foreign_keys = ON;

-- ------------------------------------------------------------------ agents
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

-- ------------------------------------------------------------------ agent_steps
-- The per-step transcript of an agent's tool use during a battle. One row per
-- tool call; the final answer text lives in battle_turns as usual. This lets a
-- natural vote be examined (did the agent actually use its tools?) without mixing
-- structured tool data into the public answer columns.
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

-- ------------------------------------------------------------------ arenas
-- The Agent Arena row. INSERT OR IGNORE is safe on a schema.sql that already
-- seeds it, and on re-runs.
INSERT OR IGNORE INTO arenas (slug, label, modality, ranked, description, sort_order)
VALUES ('agents', 'Agent Arena', 'text', 1,
        'Autonomous agents work a goal with tools, blind side-by-side.', 80);

-- ------------------------------------------------------------------ demo agent models
-- Two local demo agents. They share the on-device mock endpoint, so they always
-- resolve even without external keys, but they are registered as model_type
-- 'agent' so they only ever appear in the Agent Arena pool and never get picked
-- for a text/code battle.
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

-- ------------------------------------------------------------------ demo agent definitions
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
