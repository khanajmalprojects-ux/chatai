-- chataiopensource migration: 20261210_sandbox.sql
--
-- Coding Sandbox: a "Claude Code in the browser" workspace. Two agents build a
-- small project (a virtual file tree) from the same prompt, and their work is
-- stored so the page can render a file tree, a live preview, and a step
-- timeline. The sandbox is intentionally standalone: it is not a ranked arena
-- and does not feed the Elo/Bradley-Terry leaderboard. It reuses the shared
-- agent runner (includes/agent.php) and tool registry (includes/tools.php),
-- adding a virtual-filesystem tool set scoped to a session.
--
-- A session is just a key that scopes a project to one side of one build. Files
-- live in sandbox_files, one row per (session, side, path). Paths are
-- validated by the sandbox tool handlers, never trusted from the model.
--
-- Apply with: php migrate.php   (idempotent)

PRAGMA foreign_keys = ON;

-- ------------------------------------------------------------------ sessions
CREATE TABLE IF NOT EXISTS sandbox_sessions (
    id TEXT PRIMARY KEY,
    prompt TEXT NOT NULL DEFAULT '',
    model_a_id INTEGER,
    model_b_id INTEGER,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ------------------------------------------------------------------ files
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
