<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20260927_arenas.sql.
 *
 * SQLite has no `ALTER TABLE ... ADD COLUMN IF NOT EXISTS`, so new columns go
 * through `add_column` (introspected via PRAGMA table_info). The arena index
 * is created as a step after the column exists.
 */
return [
    [
        'add_column' => [
            'votes' => [
                'arena_slug' => "TEXT NOT NULL DEFAULT 'text'",
            ],
            'models' => [
                'modalities' => "TEXT NOT NULL DEFAULT 'text'",
                'model_type' => "TEXT NOT NULL DEFAULT 'chat'",
                'is_codename' => 'INTEGER NOT NULL DEFAULT 0',
                'codename_label' => 'TEXT',
                'input_price_per_1M' => 'REAL',
                'output_price_per_1M' => 'REAL',
                'max_output_tokens' => 'INTEGER',
                'supports_vision' => 'INTEGER NOT NULL DEFAULT 0',
                'supports_search' => 'INTEGER NOT NULL DEFAULT 0',
                'bt_rating' => 'REAL NOT NULL DEFAULT 1000',
            ],
        ],
    ],
    [
        'sql' => "UPDATE votes SET arena_slug = 'text' WHERE arena_slug IS NULL OR arena_slug = '';
UPDATE models SET modalities = 'text' WHERE modalities IS NULL OR modalities = '';
UPDATE models SET bt_rating = 1000 WHERE bt_rating IS NULL;
CREATE INDEX IF NOT EXISTS idx_votes_arena ON votes(arena_slug);
CREATE INDEX IF NOT EXISTS idx_media_battle ON battle_media(battle_id, turn_index);
CREATE INDEX IF NOT EXISTS idx_citations_vote ON citations(vote_id, turn_index);",
    ],
];
