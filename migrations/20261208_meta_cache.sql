-- Cache versioning + leaderboard read-path indexes.
--
-- meta.data_version is bumped by bump_data_version() on every vote and model
-- mutation; the leaderboard/standings caches are keyed on it so they are
-- invalidated in bulk the moment ratings move.
--
-- The votes indexes speed up the per-request scans the (now-cached) leaderboard
-- previously ran: filtering by arena/category and finding a model's games.

CREATE TABLE IF NOT EXISTS meta (
    k TEXT PRIMARY KEY,
    v TEXT NOT NULL
);

INSERT OR IGNORE INTO meta (k, v) VALUES ('data_version', '1');

CREATE INDEX IF NOT EXISTS idx_votes_arena_category ON votes (arena_slug, category);
CREATE INDEX IF NOT EXISTS idx_votes_model_a ON votes (model_a_id);
CREATE INDEX IF NOT EXISTS idx_votes_model_b ON votes (model_b_id);
CREATE INDEX IF NOT EXISTS idx_votes_rated
    ON votes (winner_id, both_bad)
    WHERE winner_id IS NOT NULL OR both_bad = 1;
