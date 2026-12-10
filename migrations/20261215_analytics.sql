-- First-party analytics beacon (Phase B). Consent-gated: the JS beacon only
-- fires when the visitor accepted the consent dialog. Rows carry no IP,
-- user-agent or other personal data — just an event kind, the visited path,
-- and an optional referrer, so the site can see what is actually being used
-- without tracking individuals.
CREATE TABLE IF NOT EXISTS analytics_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event TEXT NOT NULL,
    path TEXT NOT NULL DEFAULT '',
    referrer TEXT NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_analytics_created ON analytics_events(created_at);
CREATE INDEX IF NOT EXISTS idx_analytics_event ON analytics_events(event, created_at);
