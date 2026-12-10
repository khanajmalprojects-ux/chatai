<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20260926_style_control.sql.
 *
 * SQLite has no `ALTER TABLE ... ADD COLUMN IF NOT EXISTS`, so the runner adds
 * these through an `add_column` operation instead. It introspects the table with
 * PRAGMA table_info() and only issues an ALTER for columns that are genuinely
 * missing, which makes this a no-op on a fresh install created from schema.sql
 * (once schema.sql is updated to include them) and on a re-run.
 */
return [
    [
        'add_column' => [
            'votes' => [
                // Which composer preset produced this battle, and any free-text
                // system prompt the user typed. Both are metadata about how the
                // battle was run; neither affects the stored responses or the
                // Elo update.
                'style_preset' => 'TEXT',
                'style_prompt' => 'TEXT',
            ],
        ],
    ],
];
