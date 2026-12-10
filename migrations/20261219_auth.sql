-- Email + password accounts for portable premium (see includes/auth.php).
-- The access_codes.user_id column and its index are added by the .php half
-- (SQLite's ALTER TABLE lacks IF NOT EXISTS); this half only creates the users
-- table, which never predates this migration.

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
