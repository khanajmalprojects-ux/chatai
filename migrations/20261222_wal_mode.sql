-- Enable WAL mode and busy_timeout for SQLite database
-- This migration ensures robust concurrent write handling

-- Set journal mode to WAL (fallback to DELETE if filesystem doesn't support it)
PRAGMA journal_mode = WAL;

-- Set busy_timeout to 10 seconds for write contention handling
PRAGMA busy_timeout = 10000;

-- Ensure foreign keys are enabled
PRAGMA foreign_keys = ON;

-- Set synchronous to NORMAL for balanced safety/performance
PRAGMA synchronous = NORMAL;
