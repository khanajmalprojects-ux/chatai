-- chataiopensource migration: 20261215_sandbox_votes.sql
--
-- Persist sandbox votes server-side.
--
-- Before this migration the sandbox "vote" was client-side theatre: the
-- browser set a flag and called the reveal endpoint, which returned the two
-- model names for any valid session id. Anyone could read the identities
-- without voting, and no vote was ever recorded.
--
-- Now:
--   * POST /api/sandbox.php?action=vote records the vote in sandbox_votes
--     (one vote per session; a second vote is rejected).
--   * GET  /api/sandbox.php?action=reveal returns the model names only when
--     a vote row exists for that session.
--
-- The sandbox is standalone: it does not create a `votes` row and does not
-- feed the Elo leaderboard. This table is the sandbox's own record.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS sandbox_votes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id TEXT NOT NULL,
    winner TEXT NOT NULL CHECK (winner IN ('a', 'b', 'tie', 'both_bad')),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (session_id)
);

CREATE INDEX IF NOT EXISTS idx_sandbox_votes_session ON sandbox_votes(session_id);
