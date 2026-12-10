<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261208_media_fk.sql.
 *
 * Rebuilds battle_media WITHOUT the foreign key to votes(id). Battle media rows
 * are inserted as orphans (battle_id = 0) and claimed into a real battle later
 * (api/upload.php -> media_claim_orphans); the FK forbids the 0 sentinel and
 * broke every upload once foreign_keys=ON (the PDO path always enables it).
 *
 * SQLite cannot drop a constraint in place, so the table is rebuilt via the
 * standard create-copy-drop-rename sequence. Nothing references battle_media,
 * so the rebuild is safe under FK enforcement. The sequence is idempotent: it
 * always ends with a correct FK-less battle_media, and re-running (or a fresh
 * schema.sql install that already lacks the FK) simply rebuilds the same shape.
 */
return [
    [
        'sql' => <<<'SQL'
            DROP TABLE IF EXISTS battle_media_new;
            CREATE TABLE battle_media_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                battle_id INTEGER NOT NULL,
                turn_index INTEGER NOT NULL DEFAULT 1,
                side TEXT NOT NULL DEFAULT 'a' CHECK (side IN ('a', 'b', 'prompt')),
                url TEXT NOT NULL,
                mime TEXT NOT NULL DEFAULT '',
                kind TEXT NOT NULL DEFAULT 'input' CHECK (kind IN ('input', 'output')),
                timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO battle_media_new (id, battle_id, turn_index, side, url, mime, kind, timestamp)
                SELECT id, battle_id, turn_index, side, url, mime, kind, timestamp FROM battle_media;
            DROP TABLE battle_media;
            ALTER TABLE battle_media_new RENAME TO battle_media;
            CREATE INDEX IF NOT EXISTS idx_media_battle ON battle_media(battle_id, turn_index);
            SQL,
    ],
];
