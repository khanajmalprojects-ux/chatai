<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261223_vote_integrity.sql.
 *
 * Creates the vote_integrity table if it does not already exist. Idempotent:
 * a second run is a no-op because of CREATE TABLE IF NOT EXISTS.
 */
return [
    [
        'sql' => 'CREATE TABLE IF NOT EXISTS vote_integrity (
            ip_hash      TEXT NOT NULL,
            vote_date    TEXT NOT NULL,
            vote_count   INTEGER NOT NULL DEFAULT 0,
            last_pair    TEXT NOT NULL DEFAULT "",
            last_pair_ts INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (ip_hash, vote_date)
        )',
    ],
    [
        'sql' => 'CREATE INDEX IF NOT EXISTS idx_vote_integrity_ip_date
            ON vote_integrity(ip_hash, vote_date)',
    ],
];
