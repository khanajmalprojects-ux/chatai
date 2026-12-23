-- chataiopensource migration: 20261224_leaderboard_indexes.sql
--
-- Indexes for the leaderboard and model-page vote scans. The leaderboard
-- replays every completed vote in chronological order, so a compound index on
-- (arena_slug, category, voted_at) lets SQLite serve the rated-vote filter
-- without scanning the whole table. A separate index on (model_a_id,
-- model_b_id) supports the per-model battle replay on model pages.
--
-- Apply with: php migrate.php
-- Idempotent: CREATE INDEX IF NOT EXISTS.

PRAGMA foreign_keys = ON;

CREATE INDEX IF NOT EXISTS idx_votes_arena_category_voted
    ON votes(arena_slug, category, voted_at);

CREATE INDEX IF NOT EXISTS idx_votes_models_battle
    ON votes(model_a_id, model_b_id, id);
