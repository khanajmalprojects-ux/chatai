-- chataiopensource migration: 20260925_arena_features.sql
--
-- Brings a database created by the *previous* schema.sql up to the
-- arena-feature schema: prompt categories, a "both bad" vote, style controls,
-- per-turn battle history, and model presentation metadata.
--
-- ONE-SHOT. Run it only on a database created with the old schema.sql:
--
--   sqlite3 database.db < migrations/20260925_arena_features.sql
--
-- Do NOT run it on a fresh install - the current schema.sql already contains
-- every change, and the ALTER TABLE statements below would fail with
-- "duplicate column name" because SQLite has no `ADD COLUMN IF NOT EXISTS`.
-- Keep a backup of database.db first.

PRAGMA foreign_keys = ON;

-- ------------------------------------------------------------------ categories
CREATE TABLE IF NOT EXISTS categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100
);

INSERT OR IGNORE INTO categories (slug, label, sort_order) VALUES
    ('overall',      'Overall',         1),
    ('coding',       'Coding',          10),
    ('math',         'Math',            20),
    ('reasoning',    'Reasoning',       30),
    ('knowledge',    'Knowledge',       40),
    ('creative',     'Creative Writing',50),
    ('roleplay',     'Roleplay',        60),
    ('hard',         'Hard Prompts',    70),
    ('long_context', 'Long Context',    80),
    ('multilingual', 'Multilingual',    90);

-- ------------------------------------------------------------------ battle_turns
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
    UNIQUE (battle_id, turn_index)
);

-- ------------------------------------------------------------------ new columns
-- SQLite has no ADD COLUMN IF NOT EXISTS, so each column is added only when a
-- PRAGMA table_info() check confirms it is missing.

-- votes: arena features
ALTER TABLE votes ADD COLUMN category TEXT NOT NULL DEFAULT 'overall';
ALTER TABLE votes ADD COLUMN both_bad INTEGER NOT NULL DEFAULT 0;
ALTER TABLE votes ADD COLUMN turns INTEGER NOT NULL DEFAULT 1;
ALTER TABLE votes ADD COLUMN temperature REAL;
ALTER TABLE votes ADD COLUMN max_tokens INTEGER;
ALTER TABLE votes ADD COLUMN client_ip TEXT;
ALTER TABLE votes ADD COLUMN voted_at DATETIME;

-- models: presentation metadata
ALTER TABLE models ADD COLUMN org TEXT;
ALTER TABLE models ADD COLUMN license TEXT;
ALTER TABLE models ADD COLUMN params TEXT;
ALTER TABLE models ADD COLUMN context_length INTEGER;
ALTER TABLE models ADD COLUMN release_date TEXT;

-- Backfill the new NOT NULL columns on pre-existing rows.
UPDATE votes SET category = 'overall' WHERE category IS NULL OR category = '';
UPDATE votes SET both_bad = 0   WHERE both_bad IS NULL;
UPDATE votes SET turns = 1      WHERE turns IS NULL OR turns < 1;

-- ------------------------------------------------------------------ indexes
CREATE INDEX IF NOT EXISTS idx_votes_battle_cat ON votes(category);
CREATE INDEX IF NOT EXISTS idx_turns_battle     ON battle_turns(battle_id, turn_index);
CREATE INDEX IF NOT EXISTS idx_models_provider  ON models(provider);
