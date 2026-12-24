<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261224_llm_usage_user_id.sql.
 *
 * The raw ALTER in the .sql half fails on fresh installs where schema.sql
 * already declares user_id, so the SQL half is skipped and the idempotent
 * add_column steps do the work instead.
 */
return [
    'sql' => false,
    'steps' => [
        [
            'add_column' => [
                'llm_usage' => [
                    'user_id' => 'INTEGER NOT NULL DEFAULT 0',
                ],
            ],
        ],
        [
            'sql' => 'CREATE INDEX IF NOT EXISTS idx_llm_usage_user ON llm_usage(user_id, created_at)',
        ],
    ],
];
