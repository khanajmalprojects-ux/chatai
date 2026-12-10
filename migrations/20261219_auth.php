<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261219_auth.sql.
 *
 * SQLite has no `ALTER TABLE ... ADD COLUMN IF NOT EXISTS`, so the column is
 * added through an `add_column` operation (a no-op when schema.sql already
 * includes it, e.g. on a fresh install), and the index is created only after
 * the column exists.
 */
return [
    [
        'add_column' => [
            'access_codes' => [
                'user_id' => 'INTEGER',
            ],
        ],
    ],
    [
        'sql' => 'CREATE INDEX IF NOT EXISTS idx_access_codes_user ON access_codes(user_id)',
    ],
];
