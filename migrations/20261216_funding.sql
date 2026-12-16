-- chataiopensource migration: 20261216_funding.sql
--
-- Supporters table for voluntary funding rails.
--
-- amount_paise is integer paise (Razorpay's unit) so no float rounding ever
-- touches money. delete_token stores a SHA-256 hash of a random token; the
-- plaintext is emailed once and never stored.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS supporters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    display_name TEXT NOT NULL DEFAULT '',
    email TEXT,
    amount_paise INTEGER NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'INR',
    source TEXT NOT NULL DEFAULT 'manual',
    public_ok INTEGER NOT NULL DEFAULT 0,
    consent_at DATETIME,
    delete_token TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_supporters_public ON supporters(public_ok, created_at);

CREATE UNIQUE INDEX IF NOT EXISTS idx_supporters_source_delete
    ON supporters(source, delete_token)
    WHERE delete_token IS NOT NULL;
