<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261223_models_review_queue.sql.
 *
 * Creates the models_review_queue table if it does not already exist.
 * Idempotent: a second run is a no-op because of CREATE TABLE IF NOT EXISTS.
 */
return [
    [
        'sql' => 'CREATE TABLE IF NOT EXISTS models_review_queue (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            provider      TEXT NOT NULL,
            model_id      TEXT NOT NULL,
            name          TEXT NOT NULL,
            provider_name TEXT NOT NULL,
            context_length INTEGER,
            input_price_per_1m   REAL,
            output_price_per_1m  REAL,
            license       TEXT,
            status        TEXT NOT NULL DEFAULT "pending",
            submitted_at  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at   TEXT,
            reviewed_by   TEXT,
            notes         TEXT,
            UNIQUE(provider, model_id)
        )',
    ],
    [
        'sql' => 'CREATE INDEX IF NOT EXISTS idx_models_review_queue_status
            ON models_review_queue(status)',
    ],
];
