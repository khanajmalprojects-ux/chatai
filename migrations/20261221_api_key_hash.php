<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261221_api_key_hash.sql.
 *
 * SQLite has no `ALTER TABLE ... ADD COLUMN IF NOT EXISTS`, so the columns are
 * added through an `add_column` operation. It introspects the table with
 * PRAGMA table_info and skips columns that already exist, so this is a no-op on
 * a fresh install (where schema.sql already declares them) and on a database
 * where the migration has already run.
 */
return [
    [
        'add_column' => [
            'api_keys' => [
                'key_hash' => "TEXT NOT NULL DEFAULT ''",
                'reset_day' => "TEXT NOT NULL DEFAULT ''",
            ],
        ],
    ],
];
