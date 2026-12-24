<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261224_access_code_expiry.sql.
 * Adds expires_at to access_codes (no-op when schema.sql already has it).
 */
return [
    [
        'add_column' => [
            'access_codes' => [
                'expires_at' => 'DATETIME',
            ],
        ],
    ],
    [
        'sql' => 'CREATE INDEX IF NOT EXISTS idx_access_codes_expires ON access_codes(expires_at)',
    ],
];
