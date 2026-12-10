<?php
declare(strict_types=1);

/**
 * PHP half: model_type / codename columns.
 *
 * Adds model display-type and pre-release codename support. Introspected via
 * PRAGMA table_info(), so fresh installs (schema.sql) and re-runs are no-ops.
 */
return [
    [
        'add_column' => [
            'models' => [
                'model_type' => "TEXT NOT NULL DEFAULT 'chat'",
                'is_codename' => 'INTEGER NOT NULL DEFAULT 0',
                'codename_label' => 'TEXT',
            ],
        ],
    ],
];
