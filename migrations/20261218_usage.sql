-- Free-chat usage gate + paid unlimited access codes (see includes/usage.php).
-- Free visitors get a per-IP cap of chats; redeeming an access code binds it to
-- an IP and lifts the cap for that IP.

CREATE TABLE IF NOT EXISTS access_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'available' CHECK (status IN ('available', 'activated')),
    activated_ip_hash TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    activated_at DATETIME
);

CREATE INDEX IF NOT EXISTS idx_access_codes_status ON access_codes(status);

CREATE TABLE IF NOT EXISTS chat_usage (
    ip_hash TEXT PRIMARY KEY,
    total INTEGER NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
