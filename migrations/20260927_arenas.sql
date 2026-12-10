-- chataiopensource migration: 20260927_arenas.sql
--
-- LMArena parity: separate ranked arenas per modality (text, code, webdev,
-- vision, search, image, image-edit, video), per-model pricing/context metadata
-- for leaderboard filters, Bradley-Terry rating storage, and media + citation
-- tables for vision/image/video/search battles.
--
-- Apply with: php migrate.php
-- Both halves are idempotent. `votes.arena_slug` and the new `models` columns
-- are added by the .php half (SQLite has no ADD COLUMN IF NOT EXISTS);
-- everything below is guarded inline.

PRAGMA foreign_keys = ON;

-- ------------------------------------------------------------------ arenas
CREATE TABLE IF NOT EXISTS arenas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    modality TEXT NOT NULL DEFAULT 'text',
    ranked INTEGER NOT NULL DEFAULT 1,
    description TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL DEFAULT 100
);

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
    ('video',      'Text-to-Video', 'video', 1, 'Generating video from text or from images.', 70);

-- ------------------------------------------------------------------ media
-- Uploaded inputs (vision / image-edit) and generated outputs (image / video).
CREATE TABLE IF NOT EXISTS battle_media (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    battle_id INTEGER NOT NULL,
    turn_index INTEGER NOT NULL DEFAULT 1,
    side TEXT NOT NULL DEFAULT 'a' CHECK (side IN ('a', 'b', 'prompt')),
    url TEXT NOT NULL,
    mime TEXT NOT NULL DEFAULT '',
    kind TEXT NOT NULL DEFAULT 'input' CHECK (kind IN ('input', 'output')),
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (battle_id) REFERENCES votes(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_media_battle ON battle_media(battle_id, turn_index);

-- ------------------------------------------------------------------ citations
-- Grounded search results attached to search-arena battles.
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

CREATE INDEX IF NOT EXISTS idx_citations_vote ON citations(vote_id, turn_index);
